<?php
declare(strict_types=1);

namespace App\Services\Connectors;

use App\Core\Database;

/**
 * Marketplace & Auction Source Orchestrator + Compliance Gatekeeper
 * Enforces Section 5 & Section 10 rules: only polls sources with approved API/partner permissions.
 */
final class SourceRegistry
{
    public static function getConnector(string $code): ?SourceConnectorInterface
    {
        return match ($code) {
            'ebay_uk' => new EbayBrowseConnector('ebay_uk', 'EBAY_GB'),
            'ebay_us' => new EbayBrowseConnector('ebay_us', 'EBAY_US'),
            default => null,
        };
    }

    public static function runPollCycle(?int $onlySourceId = null, ?int $userId = null, string $runType = 'manual'): array
    {
        $sql = 'SELECT * FROM sources WHERE is_enabled = 1';
        $params = [];
        if ($onlySourceId !== null) {
            $sql = 'SELECT * FROM sources WHERE id = ?';
            $params[] = $onlySourceId;
        }
        $sources = Database::fetchAll($sql, $params);
        $summary = [];

        foreach ($sources as $source) {
            $summary[] = self::runSingleSource($source, $userId, $runType);
        }

        return $summary;
    }

    public static function runSingleSource(array $source, ?int $userId = null, string $runType = 'manual'): array
    {
        $start = microtime(true);
        $sourceId = (int)$source['id'];
        $runId = Database::insert(
            'INSERT INTO scraper_runs (source_id, run_type, triggered_by, status, started_at) VALUES (?, ?, ?, "running", NOW())',
            [$sourceId, $runType, $userId]
        );

        // Compliance Gate: Never scrape restricted or unapproved sites
        if (in_array($source['permission_status'], ['restricted_by_terms', 'pending_approval'], true) || $source['integration_type'] === 'candidate_restricted') {
            $msg = 'Blocked by compliance policy: ' . ($source['compliance_notes'] ?: 'Automated collection not authorised.');
            $dur = (int)round((microtime(true) - $start) * 1000);
            Database::execute(
                'UPDATE scraper_runs SET status = "blocked", duration_ms = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
                [$dur, $msg, $runId]
            );
            Database::execute(
                'UPDATE sources SET last_run_at = NOW(), last_status = "blocked", last_error = ? WHERE id = ?',
                [$msg, $sourceId]
            );
            return ['source' => $source['name'], 'status' => 'blocked', 'error' => $msg];
        }

        if ($source['integration_type'] === 'partner_feed' || $source['integration_type'] === 'manual_import') {
            $msg = 'Ready for Partner JSON/CSV Feed upload via "Import Partner Feed".';
            $dur = (int)round((microtime(true) - $start) * 1000);
            Database::execute(
                'UPDATE scraper_runs SET status = "warning", duration_ms = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
                [$dur, $msg, $runId]
            );
            Database::execute(
                'UPDATE sources SET last_run_at = NOW(), last_status = "warning", last_error = ? WHERE id = ?',
                [$msg, $sourceId]
            );
            return ['source' => $source['name'], 'status' => 'warning', 'message' => $msg];
        }

        $connector = self::getConnector((string)$source['code']);
        if (!$connector) {
            $msg = 'No automated connector implemented for ' . $source['code'];
            $dur = (int)round((microtime(true) - $start) * 1000);
            Database::execute(
                'UPDATE scraper_runs SET status = "error", duration_ms = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
                [$dur, $msg, $runId]
            );
            return ['source' => $source['name'], 'status' => 'error', 'error' => $msg];
        }

        try {
            $terms = json_decode((string)$source['search_terms_json'], true);
            $result = $connector->fetchListings($source, is_array($terms) ? $terms : []);
            $stats = ListingIngestionPipeline::ingestBatch($source, $result['listings']);
            $dur = (int)round((microtime(true) - $start) * 1000);
            $warnText = !empty($result['warnings']) ? implode('; ', $result['warnings']) : null;
            $status = ($result['mode'] === 'simulator') ? 'success' : (!empty($result['warnings']) ? 'warning' : 'success');

            Database::execute(
                'UPDATE scraper_runs SET
                    run_type = ?, status = ?, listings_fetched = ?, listings_created = ?,
                    listings_updated = ?, alerts_triggered = ?, duration_ms = ?,
                    rate_limit_remaining = ?, error_message = ?, finished_at = NOW()
                 WHERE id = ?',
                [
                    $result['mode'] === 'simulator' ? 'simulator' : $runType,
                    $status,
                    $stats['fetched'],
                    $stats['created'],
                    $stats['updated'],
                    $stats['alerts'],
                    $dur,
                    $result['rate_limit_remaining'],
                    $warnText,
                    $runId,
                ]
            );

            Database::execute(
                'UPDATE sources SET last_run_at = NOW(), last_status = ?, last_error = ? WHERE id = ?',
                [$status, $warnText, $sourceId]
            );

            return [
                'source' => $source['name'],
                'mode' => $result['mode'],
                'status' => $status,
                'stats' => $stats,
                'warnings' => $result['warnings'],
            ];
        } catch (\Throwable $e) {
            $dur = (int)round((microtime(true) - $start) * 1000);
            Database::execute(
                'UPDATE scraper_runs SET status = "error", duration_ms = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
                [$dur, $e->getMessage(), $runId]
            );
            Database::execute(
                'UPDATE sources SET last_run_at = NOW(), last_status = "error", last_error = ? WHERE id = ?',
                [$e->getMessage(), $sourceId]
            );
            return ['source' => $source['name'], 'status' => 'error', 'error' => $e->getMessage()];
        }
    }
}
