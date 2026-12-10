<?php
declare(strict_types=1);

namespace App\Services\Connectors;

use App\Core\Database;
use App\Core\Security;
use App\Services\AlertDispatcher;
use App\Services\ArbitrageCalculator;
use App\Services\DeduplicationService;
use App\Services\MetalsPricingService;
use App\Services\PurityWeightParser;

/**
 * Unified Listing Ingestion, Parsing, Valuation, Deduplication & Alert Pipeline
 */
final class ListingIngestionPipeline
{
    public static function ingestBatch(array $source, array $rawListings): array
    {
        $rate = MetalsPricingService::refreshIfStale();
        $created = 0;
        $updated = 0;
        $alerted = 0;

        $sourceId = (int)$source['id'];
        $defaultPremiumPct = (float)($source['default_buyer_premium_pct'] ?? 0);
        $defaultTaxPct = (float)($source['default_tax_pct'] ?? 0);

        foreach ($rawListings as $raw) {
            $extId = trim((string)($raw['external_listing_id'] ?? ''));
            if ($extId === '') {
                continue;
            }

            $existing = Database::fetchOne(
                'SELECT * FROM listings WHERE source_id = ? AND external_listing_id = ?',
                [$sourceId, $extId]
            );

            $askNative = round((float)($raw['ask_price_native'] ?? 0), 2);
            $shipNative = round((float)($raw['shipping_native'] ?? 0), 2);
            $premNative = isset($raw['buyer_premium_native'])
                ? round((float)$raw['buyer_premium_native'], 2)
                : round($askNative * ($defaultPremiumPct / 100.0), 2);
            $taxesNative = isset($raw['taxes_native'])
                ? round((float)$raw['taxes_native'], 2)
                : round($premNative * ($defaultTaxPct / 100.0), 2);

            $curr = strtoupper((string)($raw['native_currency'] ?? 'GBP'));

            // If staff manually overrode weight/purity, preserve their manual assay overrides and only update market price/availability
            if ($existing && (int)$existing['is_manually_overridden'] === 1) {
                $calc = ArbitrageCalculator::calculate([
                    'native_currency' => $curr,
                    'ask_price_native' => $askNative,
                    'shipping_native' => $shipNative,
                    'buyer_premium_native' => $premNative,
                    'taxes_native' => $taxesNative,
                    'testing_refining_cost_gbp' => (float)$existing['testing_refining_cost_gbp'],
                    'other_costs_gbp' => (float)$existing['other_costs_gbp'],
                    'stated_carat' => $existing['stated_carat'],
                    'purity_fraction' => $existing['purity_fraction'],
                    'net_gold_weight_g' => $existing['net_gold_weight_g'],
                    'is_plated_suspect' => (int)$existing['is_plated_suspect'],
                    'refiner_id' => $existing['refiner_id'],
                    'refiner_payout_pct' => $existing['refiner_payout_pct'],
                ], $rate);

                Database::execute(
                    'UPDATE listings SET
                        availability_status = ?, ask_price_native = ?, shipping_native = ?,
                        buyer_premium_native = ?, taxes_native = ?,
                        ask_price_gbp = ?, shipping_gbp = ?, buyer_premium_gbp = ?, taxes_gbp = ?,
                        fine_gold_grams = ?, melt_value_gbp = ?, estimated_payout_gbp = ?,
                        total_cost_gbp = ?, estimated_profit_gbp = ?, margin_pct = ?,
                        rate_snapshot_id = ?, last_seen_at = NOW(), last_checked_at = NOW()
                     WHERE id = ?',
                    [
                        $raw['availability_status'] ?? 'active',
                        $askNative, $shipNative, $premNative, $taxesNative,
                        $calc['ask_price_gbp'], $calc['shipping_gbp'], $calc['buyer_premium_gbp'], $calc['taxes_gbp'],
                        $calc['fine_gold_grams'], $calc['melt_value_gbp'], $calc['estimated_payout_gbp'],
                        $calc['total_cost_gbp'], $calc['estimated_profit_gbp'], $calc['margin_pct'],
                        $calc['rate_snapshot_id'], $existing['id'],
                    ]
                );
                $updated++;
                continue;
            }

            $parsed = PurityWeightParser::parse($raw);
            $calc = ArbitrageCalculator::calculate([
                'native_currency' => $curr,
                'ask_price_native' => $askNative,
                'shipping_native' => $shipNative,
                'buyer_premium_native' => $premNative,
                'taxes_native' => $taxesNative,
                'stated_carat' => $parsed['stated_carat'],
                'purity_fraction' => $parsed['purity_fraction'],
                'net_gold_weight_g' => $parsed['net_gold_weight_g'],
                'is_plated_suspect' => $parsed['is_plated_suspect'],
            ], $rate);

            $dedupHash = DeduplicationService::computeHash(
                (string)$raw['title'],
                $raw['seller_or_house'] ?? null,
                $askNative,
                $parsed['stated_carat'],
                $parsed['net_gold_weight_g']
            );

            $listingUrl = Security::sanitizeUrl($raw['listing_url'] ?? null);
            $imageUrl = self::sanitizeImageOrLocal($raw['image_url'] ?? null);

            if ($existing) {
                Database::execute(
                    'UPDATE listings SET
                        lot_number = ?, dedup_hash = ?, seller_or_house = ?, title = ?, description = ?,
                        listing_url = ?, image_url = ?, extra_images_json = ?, category = ?,
                        availability_status = ?, auction_end_time = ?, native_currency = ?,
                        ask_price_native = ?, shipping_native = ?, buyer_premium_native = ?, taxes_native = ?,
                        ask_price_gbp = ?, shipping_gbp = ?, buyer_premium_gbp = ?, taxes_gbp = ?,
                        testing_refining_cost_gbp = ?, other_costs_gbp = ?,
                        stated_carat = ?, fineness_mark = ?, purity_fraction = ?,
                        gross_weight_g = ?, stone_deduction_g = ?, net_gold_weight_g = ?,
                        purity_evidence = ?, weight_evidence = ?,
                        confidence_status = ?, confidence_score = ?,
                        is_plated_suspect = ?, plated_flags_json = ?,
                        has_non_gold_components = ?, non_gold_flags_json = ?, review_reasons_json = ?,
                        fine_gold_grams = ?, melt_value_gbp = ?, refiner_id = ?, refiner_payout_pct = ?,
                        estimated_payout_gbp = ?, total_cost_gbp = ?, estimated_profit_gbp = ?, margin_pct = ?,
                        rate_snapshot_id = ?, last_seen_at = NOW(), last_checked_at = NOW()
                     WHERE id = ?',
                    [
                        $raw['lot_number'] ?? null,
                        $dedupHash,
                        $raw['seller_or_house'] ?? null,
                        substr((string)$raw['title'], 0, 500),
                        $raw['description'] ?? null,
                        $listingUrl,
                        $imageUrl,
                        !empty($raw['extra_images']) ? json_encode($raw['extra_images']) : null,
                        $raw['category'] ?? null,
                        $raw['availability_status'] ?? 'active',
                        $raw['auction_end_time'] ?? null,
                        $curr,
                        $askNative, $shipNative, $premNative, $taxesNative,
                        $calc['ask_price_gbp'], $calc['shipping_gbp'], $calc['buyer_premium_gbp'], $calc['taxes_gbp'],
                        $calc['testing_refining_cost_gbp'], $calc['other_costs_gbp'],
                        $parsed['stated_carat'], $parsed['fineness_mark'], $parsed['purity_fraction'],
                        $parsed['gross_weight_g'], $parsed['stone_deduction_g'], $parsed['net_gold_weight_g'],
                        $parsed['purity_evidence'], $parsed['weight_evidence'],
                        $parsed['confidence_status'], $parsed['confidence_score'],
                        $parsed['is_plated_suspect'] ? 1 : 0, json_encode($parsed['plated_flags']),
                        $parsed['has_non_gold_components'] ? 1 : 0, json_encode($parsed['non_gold_flags']),
                        json_encode($parsed['review_reasons']),
                        $calc['fine_gold_grams'], $calc['melt_value_gbp'], $calc['refiner_id'], $calc['refiner_payout_pct'],
                        $calc['estimated_payout_gbp'], $calc['total_cost_gbp'], $calc['estimated_profit_gbp'], $calc['margin_pct'],
                        $calc['rate_snapshot_id'],
                        $existing['id'],
                    ]
                );
                $listingId = (int)$existing['id'];
                $alreadyAlerted = (int)$existing['alert_sent'] === 1;
                $updated++;
            } else {
                $listingId = Database::insert(
                    'INSERT INTO listings (
                        source_id, external_listing_id, lot_number, dedup_hash, seller_or_house,
                        title, description, listing_url, image_url, extra_images_json, category,
                        availability_status, auction_end_time, quantity, native_currency,
                        ask_price_native, shipping_native, buyer_premium_native, taxes_native,
                        ask_price_gbp, shipping_gbp, buyer_premium_gbp, taxes_gbp, testing_refining_cost_gbp, other_costs_gbp,
                        stated_carat, fineness_mark, purity_fraction, gross_weight_g, stone_deduction_g, net_gold_weight_g,
                        purity_evidence, weight_evidence, confidence_status, confidence_score,
                        is_plated_suspect, plated_flags_json, has_non_gold_components, non_gold_flags_json, review_reasons_json,
                        fine_gold_grams, melt_value_gbp, refiner_id, refiner_payout_pct,
                        estimated_payout_gbp, total_cost_gbp, estimated_profit_gbp, margin_pct, rate_snapshot_id,
                        workflow_status, first_seen_at, last_seen_at, last_checked_at
                    ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?,
                        ?, ?, 1, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        "new", NOW(), NOW(), NOW()
                    )',
                    [
                        $sourceId, $extId, $raw['lot_number'] ?? null, $dedupHash, $raw['seller_or_house'] ?? null,
                        substr((string)$raw['title'], 0, 500), $raw['description'] ?? null, $listingUrl, $imageUrl,
                        !empty($raw['extra_images']) ? json_encode($raw['extra_images']) : null,
                        $raw['category'] ?? null,
                        $raw['availability_status'] ?? 'active', $raw['auction_end_time'] ?? null, $curr,
                        $askNative, $shipNative, $premNative, $taxesNative,
                        $calc['ask_price_gbp'], $calc['shipping_gbp'], $calc['buyer_premium_gbp'], $calc['taxes_gbp'],
                        $calc['testing_refining_cost_gbp'], $calc['other_costs_gbp'],
                        $parsed['stated_carat'], $parsed['fineness_mark'], $parsed['purity_fraction'],
                        $parsed['gross_weight_g'], $parsed['stone_deduction_g'], $parsed['net_gold_weight_g'],
                        $parsed['purity_evidence'], $parsed['weight_evidence'],
                        $parsed['confidence_status'], $parsed['confidence_score'],
                        $parsed['is_plated_suspect'] ? 1 : 0, json_encode($parsed['plated_flags']),
                        $parsed['has_non_gold_components'] ? 1 : 0, json_encode($parsed['non_gold_flags']),
                        json_encode($parsed['review_reasons']),
                        $calc['fine_gold_grams'], $calc['melt_value_gbp'], $calc['refiner_id'], $calc['refiner_payout_pct'],
                        $calc['estimated_payout_gbp'], $calc['total_cost_gbp'], $calc['estimated_profit_gbp'], $calc['margin_pct'],
                        $calc['rate_snapshot_id'],
                    ]
                );
                $alreadyAlerted = false;
                $created++;
            }

            if (!$alreadyAlerted) {
                $row = Database::fetchOne('SELECT * FROM listings WHERE id = ?', [$listingId]);
                if ($row && ArbitrageCalculator::meetsAlertThreshold($row)) {
                    $res = AlertDispatcher::dispatchForListing($row, (string)$source['name'], false);
                    if (!empty($res['ok']) && ($res['status'] ?? '') !== 'skipped') {
                        $alerted++;
                    }
                }
            }
        }

        // Update source total count
        Database::execute(
            'UPDATE sources SET listings_total = (SELECT COUNT(*) FROM listings WHERE source_id = ?) WHERE id = ?',
            [$sourceId, $sourceId]
        );

        return [
            'fetched' => count($rawListings),
            'created' => $created,
            'updated' => $updated,
            'alerts' => $alerted,
        ];
    }

    private static function sanitizeImageOrLocal(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $trim = trim($url);
        if (str_starts_with($trim, 'assets/')) {
            return $trim;
        }
        return Security::sanitizeUrl($trim);
    }
}
