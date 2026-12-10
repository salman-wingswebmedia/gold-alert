<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use App\Core\AuditLogger;
use App\Services\ArbitrageCalculator;
use App\Services\Connectors\SourceRegistry;
use App\Services\MetalsPricingService;

/**
 * Scheduled Background Worker
 * Run via Windows Task Scheduler / cron:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\gold-alert\worker.php
 * Or via authenticated HTTP token:
 *   GET worker.php?token=YOUR_WORKER_TOKEN
 */

if (PHP_SAPI !== 'cli') {
    $expected = (string)appConfig('app.worker_token', '');
    $provided = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_WORKER_TOKEN'] ?? ''));
    if ($expected === '' || !hash_equals($expected, $provided)) {
        jsonResponse(['ok' => false, 'error' => 'Invalid worker token.'], 403);
    }
}

$rate = MetalsPricingService::refreshIfStale();
$recalculated = ArbitrageCalculator::recalculateAllActiveDeals($rate);
$pollResults = SourceRegistry::runPollCycle(null, null, 'scheduled');

AuditLogger::log('worker_cycle_completed', 'system', null, [
    'rate_id' => $rate['id'] ?? null,
    'recalculated' => $recalculated,
    'sources' => $pollResults,
]);

$output = [
    'ok' => true,
    'timestamp' => date('c'),
    'rate_provider' => $rate['provider'] ?? null,
    'xau_gbp_oz' => $rate['xau_gbp_oz'] ?? null,
    'recalculated_deals' => $recalculated,
    'poll_results' => $pollResults,
];

if (PHP_SAPI === 'cli') {
    echo json_encode($output, JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    jsonResponse($output);
}
