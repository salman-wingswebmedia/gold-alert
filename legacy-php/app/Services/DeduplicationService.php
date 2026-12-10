<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Listing Deduplication Service
 * Generates deterministic fingerprints across listings and prevents duplicate alert spam.
 */
final class DeduplicationService
{
    public static function computeHash(string $title, ?string $seller, float $askNative, ?string $carat, ?float $weightG): string
    {
        $normTitle = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $title) ?? ''));
        $normSeller = strtolower(trim((string)$seller));
        $sig = implode('|', [
            $normTitle,
            $normSeller,
            number_format($askNative, 2, '.', ''),
            (string)$carat,
            $weightG !== null ? number_format($weightG, 2, '.', '') : '',
        ]);
        return hash('sha256', $sig);
    }

    public static function hasDuplicateAlert(string $dedupHash, int $excludeListingId = 0): bool
    {
        $count = Database::fetchValue(
            'SELECT COUNT(*) FROM listings WHERE dedup_hash = ? AND alert_sent = 1 AND id != ?',
            [$dedupHash, $excludeListingId]
        );
        return ((int)$count) > 0;
    }
}
