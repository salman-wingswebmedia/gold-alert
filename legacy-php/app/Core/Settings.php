<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Server-side Configuration & Encrypted Secret Store
 */
final class Settings
{
    private static ?array $cache = null;

    public static function clearCache(): void
    {
        self::$cache = null;
    }

    public static function all(bool $decryptSecrets = false): array
    {
        if (self::$cache === null) {
            $rows = Database::fetchAll('SELECT * FROM system_settings');
            self::$cache = [];
            foreach ($rows as $row) {
                self::$cache[$row['setting_key']] = $row;
            }
        }

        $out = [];
        foreach (self::$cache as $key => $row) {
            $val = $row['setting_value'];
            if ((int)$row['is_secret'] === 1) {
                $val = $decryptSecrets
                    ? Security::decrypt($val)
                    : Security::maskSecret(Security::decrypt($val));
            }
            $out[$key] = [
                'key' => $key,
                'value' => self::castValue($val, $row['value_type'], (int)$row['is_secret'] === 1 && !$decryptSecrets),
                'raw_configured' => $row['setting_value'] !== null && $row['setting_value'] !== '',
                'is_secret' => (int)$row['is_secret'] === 1,
                'value_type' => $row['value_type'],
                'description' => $row['description'],
                'updated_at' => $row['updated_at'],
            ];
        }
        return $out;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all(true);
        if (!isset($all[$key])) {
            return $default;
        }
        $val = $all[$key]['value'];
        return ($val === null || $val === '') ? $default : $val;
    }

    public static function set(string $key, mixed $value, ?int $userId = null, ?bool $isSecret = null, ?string $valueType = null, ?string $description = null): void
    {
        $existing = Database::fetchOne('SELECT * FROM system_settings WHERE setting_key = ?', [$key]);
        $secretFlag = $isSecret ?? ($existing ? ((int)$existing['is_secret'] === 1) : false);
        $type = $valueType ?? ($existing['value_type'] ?? 'string');
        $desc = $description ?? ($existing['description'] ?? null);

        $strVal = is_array($value)
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (is_bool($value) ? ($value ? '1' : '0') : (string)$value);

        if ($secretFlag && $strVal !== '') {
            $strVal = Security::encrypt($strVal);
        }

        Database::execute(
            'INSERT INTO system_settings (setting_key, setting_value, is_secret, value_type, description, updated_by, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
               setting_value = VALUES(setting_value),
               is_secret = VALUES(is_secret),
               value_type = VALUES(value_type),
               description = COALESCE(VALUES(description), description),
               updated_by = VALUES(updated_by),
               updated_at = NOW()',
            [$key, $strVal, $secretFlag ? 1 : 0, $type, $desc, $userId]
        );
        self::clearCache();
    }

    private static function castValue(?string $val, string $type, bool $isMasked): mixed
    {
        if ($isMasked) {
            return $val ?? '';
        }
        if ($val === null) {
            return null;
        }
        return match ($type) {
            'number' => is_numeric($val) ? (float)$val : 0,
            'boolean' => in_array(strtolower($val), ['1', 'true', 'yes', 'on'], true),
            'json' => json_decode($val, true) ?? [],
            default => $val,
        };
    }
}
