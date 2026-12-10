<?php
declare(strict_types=1);

namespace App\Services\Connectors;

/**
 * Approved Partner Auction / Catalogue Feed Importer (JSON & CSV)
 * Used for partner feeds (e.g., Invaluable partner export, authorised auction house catalogues).
 */
final class PartnerFeedConnector
{
    public static function parseJsonFeed(string $jsonContent, array $source): array
    {
        $decoded = json_decode($jsonContent, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid JSON feed format.');
        }
        $items = $decoded['items'] ?? $decoded['lots'] ?? $decoded['listings'] ?? $decoded;
        if (!is_array($items)) {
            throw new \InvalidArgumentException('JSON feed must contain an array of listings/lots.');
        }

        $out = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = self::normalizeFeedRow($item, $source, $idx);
        }
        return $out;
    }

    public static function parseCsvFeed(string $csvContent, array $source): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent));
        if (!$lines || count($lines) < 2) {
            throw new \InvalidArgumentException('CSV feed must contain a header row and at least one data row.');
        }

        $headers = array_map(static fn($h) => strtolower(trim((string)$h)), str_getcsv(array_shift($lines)));
        $out = [];

        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line);
            $assoc = [];
            foreach ($headers as $i => $key) {
                $assoc[$key] = $cols[$i] ?? '';
            }
            $out[] = self::normalizeFeedRow($assoc, $source, $idx);
        }
        return $out;
    }

    private static function normalizeFeedRow(array $row, array $source, int $idx): array
    {
        $ask = (float)($row['ask_price'] ?? $row['price'] ?? $row['current_bid'] ?? $row['estimate_low'] ?? 0);
        $premPct = isset($row['buyer_premium_pct']) && $row['buyer_premium_pct'] !== ''
            ? (float)$row['buyer_premium_pct']
            : (float)($source['default_buyer_premium_pct'] ?? 0);

        $buyerPrem = isset($row['buyer_premium']) && $row['buyer_premium'] !== ''
            ? (float)$row['buyer_premium']
            : round($ask * ($premPct / 100.0), 2);

        $taxPct = (float)($source['default_tax_pct'] ?? 0);
        $taxes = isset($row['taxes']) && $row['taxes'] !== ''
            ? (float)$row['taxes']
            : round($buyerPrem * ($taxPct / 100.0), 2);

        return [
            'external_listing_id' => (string)($row['listing_id'] ?? $row['external_id'] ?? $row['lot_number'] ?? ('FEED-' . time() . '-' . $idx)),
            'lot_number' => $row['lot_number'] ?? null,
            'seller_or_house' => (string)($row['auction_house'] ?? $row['seller'] ?? $source['name']),
            'title' => (string)($row['title'] ?? 'Untitled Lot'),
            'description' => (string)($row['description'] ?? ''),
            'listing_url' => (string)($row['listing_url'] ?? $row['url'] ?? ''),
            'image_url' => (string)($row['image_url'] ?? 'assets/img/gold-ring.svg'),
            'category' => (string)($row['category'] ?? 'Auction Catalogue'),
            'availability_status' => (string)($row['status'] ?? 'active'),
            'native_currency' => strtoupper((string)($row['currency'] ?? 'GBP')),
            'ask_price_native' => $ask,
            'shipping_native' => (float)($row['shipping'] ?? 0),
            'buyer_premium_native' => $buyerPrem,
            'taxes_native' => $taxes,
            'explicit_carat' => $row['carat'] ?? $row['purity'] ?? null,
            'explicit_weight_g' => isset($row['weight_g']) && $row['weight_g'] !== '' ? (float)$row['weight_g'] : null,
            'explicit_net_weight_g' => isset($row['net_weight_g']) && $row['net_weight_g'] !== '' ? (float)$row['net_weight_g'] : null,
        ];
    }
}
