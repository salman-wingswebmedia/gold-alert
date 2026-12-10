<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Settings;

/**
 * Module A Arbitrage Valuation & Threshold Calculator
 * Implements exact proposal Section 3.3 calculation methodology.
 */
final class ArbitrageCalculator
{
    public static function getDefaultRefiner(): array
    {
        $row = Database::fetchOne('SELECT * FROM refiners WHERE is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1');
        if ($row) {
            return $row;
        }
        return ['id' => null, 'name' => 'Default Bullion Refiner', 'code' => 'default'];
    }

    public static function getRefinerPayoutRule(?int $refinerId, string $metal = 'XAU', ?string $carat = null): array
    {
        if ($refinerId) {
            if ($carat) {
                $rule = Database::fetchOne(
                    'SELECT payout_pct, testing_fee_gbp FROM refiner_payout_rules WHERE refiner_id = ? AND metal = ? AND carat = ?',
                    [$refinerId, $metal, $carat]
                );
                if ($rule) {
                    return ['payout_pct' => (float)$rule['payout_pct'], 'testing_fee_gbp' => (float)$rule['testing_fee_gbp']];
                }
            }
            $fallback = Database::fetchOne(
                'SELECT payout_pct, testing_fee_gbp FROM refiner_payout_rules WHERE refiner_id = ? AND metal = ? AND carat = "ALL"',
                [$refinerId, $metal]
            );
            if ($fallback) {
                return ['payout_pct' => (float)$fallback['payout_pct'], 'testing_fee_gbp' => (float)$fallback['testing_fee_gbp']];
            }
        }
        return [
            'payout_pct' => (float)Settings::get('default_refiner_payout_pct', 96.5),
            'testing_fee_gbp' => (float)Settings::get('default_testing_fee_gbp', 0.0),
        ];
    }

    /**
     * Compute full melt, payout, acquisition costs, net profit, and margin%.
     */
    public static function calculate(array $input, ?array $rate = null): array
    {
        $rate ??= MetalsPricingService::latest();
        $spot24ctG = $rate ? (float)$rate['carat_24_gbp_g'] : 68.33;
        $rateId = $rate['id'] ?? null;

        $nativeCurrency = strtoupper((string)($input['native_currency'] ?? 'GBP'));
        $askNative = (float)($input['ask_price_native'] ?? 0);
        $shippingNative = (float)($input['shipping_native'] ?? 0);
        $buyerPremiumNative = (float)($input['buyer_premium_native'] ?? 0);
        $taxesNative = (float)($input['taxes_native'] ?? 0);

        $askGbp = isset($input['ask_price_gbp'])
            ? (float)$input['ask_price_gbp']
            : MetalsPricingService::convertToGbp($askNative, $nativeCurrency, $rate);
        $shippingGbp = isset($input['shipping_gbp'])
            ? (float)$input['shipping_gbp']
            : MetalsPricingService::convertToGbp($shippingNative, $nativeCurrency, $rate);
        $buyerPremiumGbp = isset($input['buyer_premium_gbp'])
            ? (float)$input['buyer_premium_gbp']
            : MetalsPricingService::convertToGbp($buyerPremiumNative, $nativeCurrency, $rate);
        $taxesGbp = isset($input['taxes_gbp'])
            ? (float)$input['taxes_gbp']
            : MetalsPricingService::convertToGbp($taxesNative, $nativeCurrency, $rate);

        $refinerId = isset($input['refiner_id']) && $input['refiner_id'] ? (int)$input['refiner_id'] : (self::getDefaultRefiner()['id'] ?? null);
        $statedCarat = $input['stated_carat'] ?? null;
        $rule = self::getRefinerPayoutRule($refinerId ? (int)$refinerId : null, 'XAU', $statedCarat);

        $payoutPct = isset($input['refiner_payout_pct']) && $input['refiner_payout_pct'] !== null
            ? (float)$input['refiner_payout_pct']
            : $rule['payout_pct'];

        $testingCostGbp = isset($input['testing_refining_cost_gbp'])
            ? (float)$input['testing_refining_cost_gbp']
            : $rule['testing_fee_gbp'];
        $otherCostsGbp = (float)($input['other_costs_gbp'] ?? 0);

        $netWeightG = isset($input['net_gold_weight_g']) && $input['net_gold_weight_g'] !== null
            ? max(0.0, (float)$input['net_gold_weight_g'])
            : null;
        $purityFraction = isset($input['purity_fraction']) && $input['purity_fraction'] !== null
            ? (float)$input['purity_fraction']
            : null;

        $totalCostGbp = round($askGbp + $shippingGbp + $buyerPremiumGbp + $taxesGbp + $testingCostGbp + $otherCostsGbp, 2);

        $fineGoldG = null;
        $meltValueGbp = null;
        $estimatedPayoutGbp = null;
        $estimatedProfitGbp = null;
        $marginPct = null;

        $isPlated = !empty($input['is_plated_suspect']);
        if (!$isPlated && $netWeightG !== null && $netWeightG > 0 && $purityFraction !== null && $purityFraction > 0) {
            $fineGoldG = round($netWeightG * $purityFraction, 4);
            $meltValueGbp = round($fineGoldG * $spot24ctG, 2);
            $estimatedPayoutGbp = round($meltValueGbp * ($payoutPct / 100.0), 2);
            $estimatedProfitGbp = round($estimatedPayoutGbp - $totalCostGbp, 2);
            $marginPct = $totalCostGbp > 0
                ? round(($estimatedProfitGbp / $totalCostGbp) * 100.0, 2)
                : 0.0;
        }

        return [
            'rate_snapshot_id' => $rateId,
            'spot_24ct_gbp_g' => $spot24ctG,
            'ask_price_gbp' => round($askGbp, 2),
            'shipping_gbp' => round($shippingGbp, 2),
            'buyer_premium_gbp' => round($buyerPremiumGbp, 2),
            'taxes_gbp' => round($taxesGbp, 2),
            'testing_refining_cost_gbp' => round($testingCostGbp, 2),
            'other_costs_gbp' => round($otherCostsGbp, 2),
            'total_cost_gbp' => $totalCostGbp,
            'refiner_id' => $refinerId,
            'refiner_payout_pct' => round($payoutPct, 3),
            'fine_gold_grams' => $fineGoldG,
            'melt_value_gbp' => $meltValueGbp,
            'estimated_payout_gbp' => $estimatedPayoutGbp,
            'estimated_profit_gbp' => $estimatedProfitGbp,
            'margin_pct' => $marginPct,
        ];
    }

    public static function meetsAlertThreshold(array $listing): bool
    {
        if (!empty($listing['is_plated_suspect'])) {
            return false;
        }
        $requireNonReview = (bool)Settings::get('alert_exclude_manual_review', true);
        if ($requireNonReview && ($listing['confidence_status'] ?? 'manual_review') === 'manual_review') {
            return false;
        }
        if (($listing['availability_status'] ?? 'active') !== 'active') {
            return false;
        }
        $profit = $listing['estimated_profit_gbp'] ?? null;
        $margin = $listing['margin_pct'] ?? null;
        if ($profit === null || $margin === null) {
            return false;
        }

        $minProfit = (float)Settings::get('min_profit_gbp', 50.0);
        $minMargin = (float)Settings::get('min_margin_pct', 20.0);

        return ((float)$profit >= $minProfit) && ((float)$margin >= $minMargin);
    }

    public static function recalculateAllActiveDeals(?array $latestRate = null): int
    {
        $latestRate ??= MetalsPricingService::latest();
        if (!$latestRate) {
            return 0;
        }
        $rows = Database::fetchAll('SELECT * FROM listings WHERE availability_status = "active" AND workflow_status != "purchased"');
        $updated = 0;

        foreach ($rows as $row) {
            $calc = self::calculate($row, $latestRate);
            Database::execute(
                'UPDATE listings SET
                    ask_price_gbp = ?, shipping_gbp = ?, buyer_premium_gbp = ?, taxes_gbp = ?,
                    fine_gold_grams = ?, melt_value_gbp = ?, refiner_payout_pct = ?,
                    estimated_payout_gbp = ?, total_cost_gbp = ?, estimated_profit_gbp = ?,
                    margin_pct = ?, rate_snapshot_id = ?, last_checked_at = NOW()
                 WHERE id = ?',
                [
                    $calc['ask_price_gbp'], $calc['shipping_gbp'], $calc['buyer_premium_gbp'], $calc['taxes_gbp'],
                    $calc['fine_gold_grams'], $calc['melt_value_gbp'], $calc['refiner_payout_pct'],
                    $calc['estimated_payout_gbp'], $calc['total_cost_gbp'], $calc['estimated_profit_gbp'],
                    $calc['margin_pct'], $calc['rate_snapshot_id'], $row['id'],
                ]
            );
            $updated++;
        }
        return $updated;
    }
}
