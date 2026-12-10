<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use App\Services\InstallerService;

$result = InstallerService::ensureInstalled();

if (PHP_SAPI === 'cli') {
    echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result, JSON_PRETTY_PRINT);
}
