<?php
declare(strict_types=1);

/**
 * Application Configuration Loader
 * Reads config/.env if present, falls back to XAMPP localhost defaults,
 * and ensures a persistent server-side encryption key exists in storage/app.key.
 */

$baseDir = dirname(__DIR__);
$envFile = __DIR__ . '/.env';

if (is_file($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $name = trim(substr($trimmed, 0, $eqPos));
            $value = trim(substr($trimmed, $eqPos + 1));
            $value = trim($value, "\"'");
            if ($name !== '' && getenv($name) === false) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
            }
        }
    }
}

$env = static function (string $key, string $default = ''): string {
    $val = getenv($key);
    return ($val !== false && $val !== '') ? (string)$val : $default;
};

// Persistent server-side master key for AES-256-GCM encryption of API keys & TOTP secrets
$appKey = $env('APP_KEY');
if ($appKey === '') {
    $keyPath = $baseDir . '/storage/app.key';
    if (!is_dir(dirname($keyPath))) {
        @mkdir(dirname($keyPath), 0750, true);
    }
    if (is_file($keyPath)) {
        $appKey = trim((string)file_get_contents($keyPath));
    }
    if ($appKey === '') {
        $appKey = bin2hex(random_bytes(32));
        @file_put_contents($keyPath, $appKey . PHP_EOL);
    }
}

return [
    'app' => [
        'name' => $env('APP_NAME', 'AurumDesk • Gold Arbitrage & Pricing'),
        'env' => $env('APP_ENV', 'local'),
        'url' => rtrim($env('APP_URL', 'http://localhost/gold-alert'), '/'),
        'timezone' => $env('APP_TIMEZONE', 'Europe/London'),
        'key' => $appKey,
        'worker_token' => $env('WORKER_TOKEN', 'aurum-worker-local-token'),
        'session_lifetime' => 28800, // 8 hours
    ],
    'db' => [
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => (int)$env('DB_PORT', '3306'),
        'name' => $env('DB_NAME', 'gold_alert'),
        'user' => $env('DB_USER', 'root'),
        'pass' => $env('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    'metals' => [
        'troy_oz_grams' => 31.1034768,
        'carats' => [
            '9ct'  => ['label' => '9ct (375)',  'fineness' => '375', 'purity' => 0.37500],
            '14ct' => ['label' => '14ct (585)', 'fineness' => '585', 'purity' => 0.58500],
            '18ct' => ['label' => '18ct (750)', 'fineness' => '750', 'purity' => 0.75000],
            '21ct' => ['label' => '21ct (875)', 'fineness' => '875', 'purity' => 0.87500],
            '22ct' => ['label' => '22ct (916)', 'fineness' => '916', 'purity' => 0.91667],
            '24ct' => ['label' => '24ct (999)', 'fineness' => '999', 'purity' => 1.00000],
        ],
    ],
];
