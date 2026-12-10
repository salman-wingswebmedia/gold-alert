<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Settings;
use App\Services\ArbitrageCalculator;
use App\Services\MetalsPricingService;

final class PricingController
{
    public static function overview(): void
    {
        Auth::requireApiUser();

        $rate = MetalsPricingService::latest();
        if (!$rate) {
            $rate = MetalsPricingService::fetchAndStore('simulator');
        }

        $kpis = [
            'active_deals' => (int)Database::fetchValue('SELECT COUNT(*) FROM listings WHERE availability_status = "active" AND workflow_status != "dismissed"'),
            'qualifying_deals' => (int)Database::fetchValue(
                'SELECT COUNT(*) FROM listings WHERE availability_status = "active" AND is_plated_suspect = 0 AND confidence_status != "manual_review" AND estimated_profit_gbp >= ? AND margin_pct >= ?',
                [(float)Settings::get('min_profit_gbp', 50), (float)Settings::get('min_margin_pct', 20)]
            ),
            'manual_review_count' => (int)Database::fetchValue('SELECT COUNT(*) FROM listings WHERE confidence_status = "manual_review" AND workflow_status NOT IN ("dismissed","purchased")'),
            'watchlist_count' => (int)Database::fetchValue('SELECT COUNT(*) FROM listings WHERE workflow_status = "watchlist"'),
            'alerts_today' => (int)Database::fetchValue('SELECT COUNT(*) FROM alert_logs WHERE DATE(created_at) = CURDATE() AND delivery_status IN ("sent","simulated")'),
            'enabled_sources' => (int)Database::fetchValue('SELECT COUNT(*) FROM sources WHERE is_enabled = 1'),
            'pipeline_profit_gbp' => (float)Database::fetchValue(
                'SELECT COALESCE(SUM(estimated_profit_gbp), 0) FROM listings WHERE availability_status = "active" AND is_plated_suspect = 0 AND estimated_profit_gbp > 0 AND workflow_status != "dismissed"'
            ),
        ];

        $topDeals = Database::fetchAll(
            'SELECT l.*, s.name AS source_name, s.code AS source_code
             FROM listings l
             JOIN sources s ON s.id = l.source_id
             WHERE l.availability_status = "active" AND l.is_plated_suspect = 0 AND l.workflow_status != "dismissed"
             ORDER BY l.estimated_profit_gbp DESC
             LIMIT 6'
        );

        $history = MetalsPricingService::history(168, 60);
        $recentAlerts = Database::fetchAll(
            'SELECT a.*, l.title AS listing_title
             FROM alert_logs a
             LEFT JOIN listings l ON l.id = a.listing_id
             ORDER BY a.created_at DESC LIMIT 6'
        );
        $sources = Database::fetchAll('SELECT id, code, name, integration_type, permission_status, is_enabled, last_run_at, last_status, listings_total FROM sources ORDER BY is_enabled DESC, id ASC');

        jsonResponse([
            'ok' => true,
            'rate' => $rate,
            'kpis' => $kpis,
            'top_deals' => $topDeals,
            'history' => $history,
            'recent_alerts' => $recentAlerts,
            'sources' => $sources,
            'thresholds' => [
                'min_profit_gbp' => (float)Settings::get('min_profit_gbp', 50),
                'min_margin_pct' => (float)Settings::get('min_margin_pct', 20),
                'refresh_seconds' => (int)Settings::get('pricing_refresh_seconds', 300),
            ],
        ]);
    }

    public static function index(): void
    {
        Auth::requireApiUser();
        $hours = max(1, min(720, (int)($_GET['hours'] ?? 168)));
        $latest = MetalsPricingService::latest() ?? MetalsPricingService::fetchAndStore('simulator');

        jsonResponse([
            'ok' => true,
            'latest' => $latest,
            'history' => MetalsPricingService::history($hours, 180),
            'snapshots' => MetalsPricingService::recentSnapshots(30),
            'config' => [
                'provider' => (string)Settings::get('metals_provider', 'simulator'),
                'refresh_seconds' => (int)Settings::get('pricing_refresh_seconds', 300),
            ],
        ]);
    }

    public static function refresh(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $recalc = !array_key_exists('recalculate', $input) || (bool)$input['recalculate'];

        $rate = MetalsPricingService::fetchAndStore();
        $recalculatedCount = $recalc ? ArbitrageCalculator::recalculateAllActiveDeals($rate) : 0;

        AuditLogger::log('rates_refreshed', 'metal_rate_history', $rate['id'], [
            'provider' => $rate['provider'],
            'xau_gbp_oz' => $rate['xau_gbp_oz'],
            'recalculated_deals' => $recalculatedCount,
        ], $user['id'], $user['email']);

        jsonResponse([
            'ok' => true,
            'rate' => $rate,
            'recalculated_deals' => $recalculatedCount,
        ]);
    }

    public static function recalculateDeals(): void
    {
        $user = Auth::requireApiUser();
        $count = ArbitrageCalculator::recalculateAllActiveDeals();
        AuditLogger::log('deals_recalculated', 'listings', null, ['count' => $count], $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'updated' => $count]);
    }

    public static function quickCalculate(): void
    {
        Auth::requireApiUser();
        $input = jsonInput();
        $carat = (string)($input['stated_carat'] ?? '9ct');
        $purityMap = MetalsPricingService::CARAT_FRACTIONS;
        $purity = $purityMap[$carat] ?? 0.375;

        $grossG = max(0.0, (float)($input['gross_weight_g'] ?? 0));
        $stoneG = max(0.0, (float)($input['stone_deduction_g'] ?? 0));
        $netG = max(0.0, $grossG - $stoneG);

        $askNative = max(0.0, (float)($input['ask_price'] ?? 0));
        $premPct = max(0.0, (float)($input['buyer_premium_pct'] ?? 0));
        $buyerPrem = round($askNative * ($premPct / 100.0), 2);

        $calc = ArbitrageCalculator::calculate([
            'native_currency' => (string)($input['currency'] ?? 'GBP'),
            'ask_price_native' => $askNative,
            'shipping_native' => max(0.0, (float)($input['shipping'] ?? 0)),
            'buyer_premium_native' => $buyerPrem,
            'taxes_native' => max(0.0, (float)($input['taxes'] ?? 0)),
            'testing_refining_cost_gbp' => max(0.0, (float)($input['testing_cost_gbp'] ?? 0)),
            'other_costs_gbp' => max(0.0, (float)($input['other_costs_gbp'] ?? 0)),
            'stated_carat' => $carat,
            'purity_fraction' => $purity,
            'net_gold_weight_g' => $netG,
            'refiner_id' => !empty($input['refiner_id']) ? (int)$input['refiner_id'] : null,
            'refiner_payout_pct' => isset($input['payout_pct']) && $input['payout_pct'] !== '' ? (float)$input['payout_pct'] : null,
        ]);

        jsonResponse(['ok' => true, 'net_gold_weight_g' => $netG, 'result' => $calc]);
    }
}
