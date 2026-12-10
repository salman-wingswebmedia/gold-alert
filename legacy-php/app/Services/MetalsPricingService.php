<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Settings;

/**
 * Module B: Dynamic Metals & FX Pricing Engine
 * Tracks XAU, XAG, XPT, XPD in GBP (per troy ounce & per gram),
 * GBP/USD and GBP/EUR FX rates, 9ct-24ct gold breakdown, and rate history.
 */
final class MetalsPricingService
{
    public const TROY_OZ_GRAMS = 31.1034768;

    public const CARAT_FRACTIONS = [
        '9ct'  => 0.37500,
        '14ct' => 0.58500,
        '18ct' => 0.75000,
        '21ct' => 0.87500,
        '22ct' => 0.91667,
        '24ct' => 1.00000,
    ];

    public static function latest(): ?array
    {
        $row = Database::fetchOne('SELECT * FROM metal_rate_history ORDER BY fetched_at DESC, id DESC LIMIT 1');
        if (!$row) {
            return null;
        }
        return self::decorateRateRow($row);
    }

    public static function history(int $hours = 168, int $limit = 120): array
    {
        $rows = Database::fetchAll(
            'SELECT id, provider, xau_gbp_oz, xag_gbp_oz, xpt_gbp_oz, xpd_gbp_oz,
                    xau_gbp_g, xag_gbp_g, xpt_gbp_g, xpd_gbp_g,
                    gbp_usd, gbp_eur, carat_9_gbp_g, carat_14_gbp_g, carat_18_gbp_g,
                    carat_21_gbp_g, carat_22_gbp_g, carat_24_gbp_g,
                    is_simulated, status, error_message, fetched_at
             FROM metal_rate_history
             WHERE fetched_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
             ORDER BY fetched_at ASC, id ASC
             LIMIT ?',
            [$hours, $limit]
        );
        return array_map([self::class, 'decorateRateRow'], $rows);
    }

    public static function recentSnapshots(int $limit = 25): array
    {
        $rows = Database::fetchAll(
            'SELECT id, provider, xau_gbp_oz, xag_gbp_oz, xpt_gbp_oz, xpd_gbp_oz,
                    xau_gbp_g, gbp_usd, gbp_eur, carat_9_gbp_g, carat_18_gbp_g, carat_22_gbp_g, carat_24_gbp_g,
                    is_simulated, status, error_message, fetched_at
             FROM metal_rate_history
             ORDER BY fetched_at DESC, id DESC
             LIMIT ?',
            [$limit]
        );
        return array_map([self::class, 'decorateRateRow'], $rows);
    }

    public static function refreshIfStale(): array
    {
        $latest = self::latest();
        $interval = max(30, (int)Settings::get('pricing_refresh_seconds', 300));
        if ($latest && $latest['rate_age_seconds'] < $interval) {
            return $latest;
        }
        return self::fetchAndStore();
    }

    public static function fetchAndStore(?string $forceMode = null): array
    {
        $provider = $forceMode ?? (string)Settings::get('metals_provider', 'simulator');
        $apiKey = trim((string)Settings::get('metalpriceapi_key', ''));
        $goldApiKey = trim((string)Settings::get('goldapi_key', ''));
        $fxApiKey = trim((string)Settings::get('exchangerate_api_key', ''));

        $payload = null;
        $status = 'ok';
        $errorMessage = null;
        $isSimulated = false;
        $rawJson = null;
        $usedProvider = $provider;

        if ($provider === 'metalpriceapi' && $apiKey !== '') {
            try {
                $res = self::fetchFromMetalpriceApi($apiKey);
                $payload = $res['rates'];
                $rawJson = $res['raw'];
                $usedProvider = 'MetalpriceAPI';
            } catch (\Throwable $e) {
                $errorMessage = 'MetalpriceAPI error: ' . $e->getMessage();
            }
        } elseif ($provider === 'goldapi' && $goldApiKey !== '') {
            try {
                $res = self::fetchFromGoldApi($goldApiKey, $fxApiKey);
                $payload = $res['rates'];
                $rawJson = $res['raw'];
                $usedProvider = 'GoldAPI.io';
            } catch (\Throwable $e) {
                $errorMessage = 'GoldAPI.io error: ' . $e->getMessage();
            }
        } elseif ($provider !== 'simulator') {
            $errorMessage = "Provider '{$provider}' selected without API credentials; using fallback simulated rates.";
        }

        if ($payload === null) {
            $isSimulated = true;
            $status = ($errorMessage !== null) ? 'fallback' : 'ok';
            $usedProvider = ($errorMessage !== null) ? ($usedProvider . ' (Fallback Sim)') : 'Simulator Feed';
            $payload = self::generateSimulatedRates();
        }

        $recordId = self::storeSnapshot($usedProvider, $payload, $isSimulated, $status, $errorMessage, $rawJson);
        $stored = Database::fetchOne('SELECT * FROM metal_rate_history WHERE id = ?', [$recordId]);
        return self::decorateRateRow($stored);
    }

    public static function storeSnapshot(
        string $provider,
        array $ozRates,
        bool $isSimulated = false,
        string $status = 'ok',
        ?string $errorMessage = null,
        ?string $rawPayload = null,
        ?string $fetchedAt = null
    ): int {
        $ozG = self::TROY_OZ_GRAMS;

        $xauOz = round((float)$ozRates['xau_gbp_oz'], 4);
        $xagOz = round((float)$ozRates['xag_gbp_oz'], 4);
        $xptOz = round((float)$ozRates['xpt_gbp_oz'], 4);
        $xpdOz = round((float)$ozRates['xpd_gbp_oz'], 4);

        $xauG = round($xauOz / $ozG, 4);
        $xagG = round($xagOz / $ozG, 4);
        $xptG = round($xptOz / $ozG, 4);
        $xpdG = round($xpdOz / $ozG, 4);

        $gbpUsd = round((float)$ozRates['gbp_usd'], 6);
        $gbpEur = round((float)$ozRates['gbp_eur'], 6);

        $c9  = round($xauG * self::CARAT_FRACTIONS['9ct'], 4);
        $c14 = round($xauG * self::CARAT_FRACTIONS['14ct'], 4);
        $c18 = round($xauG * self::CARAT_FRACTIONS['18ct'], 4);
        $c21 = round($xauG * self::CARAT_FRACTIONS['21ct'], 4);
        $c22 = round($xauG * self::CARAT_FRACTIONS['22ct'], 4);
        $c24 = round($xauG * self::CARAT_FRACTIONS['24ct'], 4);

        return Database::insert(
            'INSERT INTO metal_rate_history
             (provider, base_currency, xau_gbp_oz, xag_gbp_oz, xpt_gbp_oz, xpd_gbp_oz,
              xau_gbp_g, xag_gbp_g, xpt_gbp_g, xpd_gbp_g, gbp_usd, gbp_eur,
              carat_9_gbp_g, carat_14_gbp_g, carat_18_gbp_g, carat_21_gbp_g, carat_22_gbp_g, carat_24_gbp_g,
              is_simulated, status, error_message, raw_payload, fetched_at)
             VALUES (?, "GBP", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()))',
            [
                $provider, $xauOz, $xagOz, $xptOz, $xpdOz,
                $xauG, $xagG, $xptG, $xpdG, $gbpUsd, $gbpEur,
                $c9, $c14, $c18, $c21, $c22, $c24,
                $isSimulated ? 1 : 0, $status, $errorMessage, $rawPayload, $fetchedAt,
            ]
        );
    }

    private static function fetchFromMetalpriceApi(string $apiKey): array
    {
        $url = 'https://api.metalpriceapi.com/v1/latest?' . http_build_query([
            'api_key' => $apiKey,
            'base' => 'GBP',
            'currencies' => 'XAU,XAG,XPT,XPD,USD,EUR',
        ]);
        $raw = self::httpGet($url);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['success']) || empty($data['rates'])) {
            $msg = $data['error']['info'] ?? ($data['message'] ?? 'Invalid MetalpriceAPI response.');
            throw new \RuntimeException((string)$msg);
        }

        $rates = $data['rates'];
        $extractMetalOz = static function (string $sym) use ($rates): float {
            if (!empty($rates['GBP' . $sym]) && (float)$rates['GBP' . $sym] > 1.0) {
                return (float)$rates['GBP' . $sym];
            }
            if (!empty($rates[$sym]) && (float)$rates[$sym] > 0.0) {
                return 1.0 / (float)$rates[$sym];
            }
            throw new \RuntimeException("Missing {$sym} quote in MetalpriceAPI payload.");
        };

        return [
            'raw' => $raw,
            'rates' => [
                'xau_gbp_oz' => $extractMetalOz('XAU'),
                'xag_gbp_oz' => $extractMetalOz('XAG'),
                'xpt_gbp_oz' => $extractMetalOz('XPT'),
                'xpd_gbp_oz' => $extractMetalOz('XPD'),
                'gbp_usd' => (float)($rates['USD'] ?? 1.275),
                'gbp_eur' => (float)($rates['EUR'] ?? 1.192),
            ],
        ];
    }

    private static function fetchFromGoldApi(string $apiKey, string $fxApiKey = ''): array
    {
        $headers = ['x-access-token: ' . $apiKey, 'Content-Type: application/json'];
        $metals = [];
        $rawBag = [];
        foreach (['XAU', 'XAG', 'XPT', 'XPD'] as $sym) {
            $raw = self::httpGet("https://www.goldapi.io/api/{$sym}/GBP", $headers);
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || empty($decoded['price'])) {
                throw new \RuntimeException("GoldAPI missing {$sym}/GBP price.");
            }
            $metals[$sym] = (float)$decoded['price'];
            $rawBag[$sym] = $decoded;
        }

        $gbpUsd = 1.2750;
        $gbpEur = 1.1920;
        if ($fxApiKey !== '') {
            try {
                $fxRaw = self::httpGet("https://v6.exchangerate-api.com/v6/{$fxApiKey}/latest/GBP");
                $fxData = json_decode($fxRaw, true);
                if (!empty($fxData['conversion_rates'])) {
                    $gbpUsd = (float)($fxData['conversion_rates']['USD'] ?? $gbpUsd);
                    $gbpEur = (float)($fxData['conversion_rates']['EUR'] ?? $gbpEur);
                }
            } catch (\Throwable) {
                // Keep baseline FX if optional FX key fails
            }
        }

        return [
            'raw' => json_encode($rawBag),
            'rates' => [
                'xau_gbp_oz' => $metals['XAU'],
                'xag_gbp_oz' => $metals['XAG'],
                'xpt_gbp_oz' => $metals['XPT'],
                'xpd_gbp_oz' => $metals['XPD'],
                'gbp_usd' => $gbpUsd,
                'gbp_eur' => $gbpEur,
            ],
        ];
    }

    private static function generateSimulatedRates(): array
    {
        $prev = Database::fetchOne('SELECT * FROM metal_rate_history ORDER BY id DESC LIMIT 1');
        $base = [
            'xau_gbp_oz' => $prev ? (float)$prev['xau_gbp_oz'] : 2125.40,
            'xag_gbp_oz' => $prev ? (float)$prev['xag_gbp_oz'] : 24.85,
            'xpt_gbp_oz' => $prev ? (float)$prev['xpt_gbp_oz'] : 784.60,
            'xpd_gbp_oz' => $prev ? (float)$prev['xpd_gbp_oz'] : 819.30,
            'gbp_usd'    => $prev ? (float)$prev['gbp_usd'] : 1.2745,
            'gbp_eur'    => $prev ? (float)$prev['gbp_eur'] : 1.1918,
        ];

        $drift = static function (float $val, float $pctRange, float $min, float $max): float {
            $factor = 1.0 + (random_int(-1000, 1000) / 1000.0) * $pctRange;
            return max($min, min($max, $val * $factor));
        };

        return [
            'xau_gbp_oz' => $drift($base['xau_gbp_oz'], 0.0028, 1950.0, 2350.0),
            'xag_gbp_oz' => $drift($base['xag_gbp_oz'], 0.0045, 20.0, 32.0),
            'xpt_gbp_oz' => $drift($base['xpt_gbp_oz'], 0.0035, 680.0, 950.0),
            'xpd_gbp_oz' => $drift($base['xpd_gbp_oz'], 0.0040, 680.0, 1020.0),
            'gbp_usd'    => $drift($base['gbp_usd'], 0.0012, 1.18, 1.38),
            'gbp_eur'    => $drift($base['gbp_eur'], 0.0012, 1.10, 1.28),
        ];
    }

    public static function convertToGbp(float $amount, string $currency, ?array $rate = null): float
    {
        $curr = strtoupper(trim($currency));
        if ($curr === 'GBP' || $curr === '') {
            return round($amount, 2);
        }
        $rate ??= self::latest();
        if (!$rate) {
            return round($amount, 2);
        }
        if ($curr === 'USD' && (float)$rate['gbp_usd'] > 0) {
            return round($amount / (float)$rate['gbp_usd'], 2);
        }
        if ($curr === 'EUR' && (float)$rate['gbp_eur'] > 0) {
            return round($amount / (float)$rate['gbp_eur'], 2);
        }
        return round($amount, 2);
    }

    private static function decorateRateRow(array $row): array
    {
        $fetchedTs = strtotime((string)$row['fetched_at']) ?: time();
        $ageSec = max(0, time() - $fetchedTs);

        $row['id'] = (int)$row['id'];
        $row['is_simulated'] = (int)$row['is_simulated'] === 1;
        $row['rate_age_seconds'] = $ageSec;
        $row['rate_age_label'] = self::formatAge($ageSec);

        foreach ([
            'xau_gbp_oz', 'xag_gbp_oz', 'xpt_gbp_oz', 'xpd_gbp_oz',
            'xau_gbp_g', 'xag_gbp_g', 'xpt_gbp_g', 'xpd_gbp_g',
            'gbp_usd', 'gbp_eur',
            'carat_9_gbp_g', 'carat_14_gbp_g', 'carat_18_gbp_g',
            'carat_21_gbp_g', 'carat_22_gbp_g', 'carat_24_gbp_g',
        ] as $numCol) {
            if (isset($row[$numCol])) {
                $row[$numCol] = (float)$row[$numCol];
            }
        }

        $row['carats'] = [
            '9ct'  => ['label' => '9ct (375)',  'purity' => 0.375,   'per_g' => $row['carat_9_gbp_g'],  'per_oz' => round($row['carat_9_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
            '14ct' => ['label' => '14ct (585)', 'purity' => 0.585,   'per_g' => $row['carat_14_gbp_g'], 'per_oz' => round($row['carat_14_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
            '18ct' => ['label' => '18ct (750)', 'purity' => 0.750,   'per_g' => $row['carat_18_gbp_g'], 'per_oz' => round($row['carat_18_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
            '21ct' => ['label' => '21ct (875)', 'purity' => 0.875,   'per_g' => $row['carat_21_gbp_g'], 'per_oz' => round($row['carat_21_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
            '22ct' => ['label' => '22ct (916)', 'purity' => 0.91667, 'per_g' => $row['carat_22_gbp_g'], 'per_oz' => round($row['carat_22_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
            '24ct' => ['label' => '24ct (999)', 'purity' => 1.000,   'per_g' => $row['carat_24_gbp_g'], 'per_oz' => round($row['carat_24_gbp_g'] * self::TROY_OZ_GRAMS, 2)],
        ];

        return $row;
    }

    private static function formatAge(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's ago';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'm ago';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . 'h ago';
        }
        return intdiv($seconds, 86400) . 'd ago';
    }

    private static function httpGet(string $url, array $headers = []): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP cURL extension is required.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'AurumDesk-PricingEngine/1.0',
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException($err !== '' ? $err : 'HTTP request failed');
        }
        if ($code >= 400) {
            throw new \RuntimeException("HTTP {$code}: " . substr((string)$body, 0, 200));
        }
        return (string)$body;
    }
}
