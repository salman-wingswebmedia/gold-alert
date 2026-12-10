<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Cryptographic, CSRF, Password, and IP Restriction Helpers
 */
final class Security
{
    private static string $appKey = '';

    public static function setAppKey(string $key): void
    {
        self::$appKey = $key;
    }

    private static function deriveEncryptionKey(): string
    {
        if (self::$appKey === '') {
            throw new RuntimeException('Application encryption key is not configured.');
        }
        return hash('sha256', self::$appKey, true);
    }

    /**
     * Encrypt sensitive server-side secrets (API keys, TOTP seeds) using AES-256-GCM.
     */
    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        $key = self::deriveEncryptionKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Failed to encrypt sensitive data.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(?string $encoded): string
    {
        if ($encoded === null || $encoded === '') {
            return '';
        }
        if (!str_starts_with($encoded, 'v1:')) {
            return $encoded; // Legacy plaintext fallback
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', self::deriveEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        return $plaintext === false ? '' : $plaintext;
    }

    public static function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len === 0) {
            return '';
        }
        if ($len <= 6) {
            return str_repeat('•', $len);
        }
        return substr($secret, 0, 3) . str_repeat('•', min(12, $len - 6)) . substr($secret, -3);
    }

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['csrf_token']) || !$token) {
            return false;
        }
        return hash_equals((string)$_SESSION['csrf_token'], $token);
    }

    public static function clientIp(): string
    {
        // Only trust REMOTE_ADDR in standard single-host XAMPP setups to prevent X-Forwarded-For spoofing
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }

    /**
     * Check if client IP is permitted by comma-separated IP / CIDR list.
     * Empty list means unrestricted.
     */
    public static function isIpAllowed(string $clientIp, ?string $allowedList): bool
    {
        if ($allowedList === null || trim($allowedList) === '') {
            return true;
        }
        $entries = array_filter(array_map('trim', explode(',', $allowedList)));
        if (empty($entries)) {
            return true;
        }
        // Normalize IPv6 loopback to IPv4 loopback when both represent localhost
        $normalizedIp = ($clientIp === '::1') ? '127.0.0.1' : $clientIp;

        foreach ($entries as $entry) {
            $normEntry = ($entry === '::1') ? '127.0.0.1' : $entry;
            if ($normEntry === $normalizedIp || $entry === $clientIp) {
                return true;
            }
            if (str_contains($normEntry, '/') && self::ipInCidr($normalizedIp, $normEntry)) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $bits = (int)$bits;
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
        }
        return true;
    }

    public static function sanitizeUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $url = trim($url);
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        return $url;
    }
}
