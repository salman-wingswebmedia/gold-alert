<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Session Authentication, TOTP MFA Challenge, IP Restriction & RBAC
 */
final class Auth
{
    public static function user(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['auth_user']['id'])) {
            return null;
        }
        $userId = (int)$_SESSION['auth_user']['id'];
        $sessVer = (int)($_SESSION['auth_user']['session_version'] ?? 0);

        $row = Database::fetchOne(
            'SELECT id, name, email, role, mfa_enabled, allowed_ips, is_active, session_version, last_login_at, last_login_ip
             FROM users WHERE id = ?',
            [$userId]
        );
        if (!$row || (int)$row['is_active'] !== 1 || (int)$row['session_version'] !== $sessVer) {
            self::logout(false);
            return null;
        }
        if (!Security::isIpAllowed(Security::clientIp(), $row['allowed_ips'])) {
            self::logout(false);
            return null;
        }
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'role' => $row['role'],
            'mfa_enabled' => (int)$row['mfa_enabled'] === 1,
            'allowed_ips' => $row['allowed_ips'],
            'last_login_at' => $row['last_login_at'],
            'last_login_ip' => $row['last_login_ip'],
        ];
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function hasPendingMfa(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['pending_mfa_user_id']);
    }

    public static function attemptLogin(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $ip = Security::clientIp();

        $user = Database::fetchOne('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$user) {
            AuditLogger::log('login_failed', 'user', null, ['email' => $email, 'reason' => 'unknown_email']);
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }

        if ((int)$user['is_active'] !== 1) {
            AuditLogger::log('login_blocked', 'user', $user['id'], ['reason' => 'account_disabled'], (int)$user['id'], $user['email']);
            return ['ok' => false, 'error' => 'Account is disabled. Contact an administrator.'];
        }

        if (!empty($user['locked_until']) && strtotime((string)$user['locked_until']) > time()) {
            return ['ok' => false, 'error' => 'Account temporarily locked after repeated failed attempts. Try again shortly.'];
        }

        if (!Security::isIpAllowed($ip, $user['allowed_ips'])) {
            AuditLogger::log('login_ip_blocked', 'user', $user['id'], ['ip' => $ip], (int)$user['id'], $user['email']);
            return ['ok' => false, 'error' => 'Access denied from your current IP address (' . $ip . ').'];
        }

        if (!Security::verifyPassword($password, (string)$user['password_hash'])) {
            $attempts = (int)$user['failed_login_attempts'] + 1;
            $lockSql = $attempts >= 5 ? 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)' : 'NULL';
            Database::execute(
                "UPDATE users SET failed_login_attempts = ?, locked_until = {$lockSql} WHERE id = ?",
                [$attempts, $user['id']]
            );
            AuditLogger::log('login_failed', 'user', $user['id'], ['attempts' => $attempts], (int)$user['id'], $user['email']);
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }

        Database::execute('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?', [$user['id']]);

        if ((int)$user['mfa_enabled'] === 1 && !empty($user['mfa_secret_enc'])) {
            session_regenerate_id(true);
            $_SESSION['pending_mfa_user_id'] = (int)$user['id'];
            $_SESSION['pending_mfa_at'] = time();
            return ['ok' => true, 'mfa_required' => true, 'email' => $user['email']];
        }

        self::establishSession($user);
        AuditLogger::log('login_success', 'user', $user['id'], ['mfa' => false], (int)$user['id'], $user['email']);
        return ['ok' => true, 'mfa_required' => false];
    }

    public static function verifyMfaLogin(string $code): array
    {
        if (!self::hasPendingMfa()) {
            return ['ok' => false, 'error' => 'MFA session expired. Please sign in again.'];
        }
        if ((time() - (int)($_SESSION['pending_mfa_at'] ?? 0)) > 300) {
            unset($_SESSION['pending_mfa_user_id'], $_SESSION['pending_mfa_at']);
            return ['ok' => false, 'error' => 'MFA verification timed out. Please sign in again.'];
        }

        $userId = (int)$_SESSION['pending_mfa_user_id'];
        $user = Database::fetchOne('SELECT * FROM users WHERE id = ? AND is_active = 1', [$userId]);
        if (!$user) {
            return ['ok' => false, 'error' => 'User account not available.'];
        }

        $secret = Security::decrypt($user['mfa_secret_enc']);
        $codeTrimmed = strtoupper(trim($code));

        // 1) Try standard 6-digit TOTP
        if (Totp::verifyCode($secret, $codeTrimmed, 1)) {
            self::establishSession($user);
            AuditLogger::log('login_mfa_success', 'user', $user['id'], ['method' => 'totp'], (int)$user['id'], $user['email']);
            return ['ok' => true];
        }

        // 2) Try single-use backup recovery code
        $recoveryHashes = json_decode((string)$user['mfa_recovery_codes_hash'], true);
        if (is_array($recoveryHashes)) {
            foreach ($recoveryHashes as $idx => $hash) {
                if (password_verify($codeTrimmed, (string)$hash)) {
                    unset($recoveryHashes[$idx]);
                    Database::execute(
                        'UPDATE users SET mfa_recovery_codes_hash = ? WHERE id = ?',
                        [json_encode(array_values($recoveryHashes)), $user['id']]
                    );
                    self::establishSession($user);
                    AuditLogger::log('login_mfa_recovery', 'user', $user['id'], ['remaining_codes' => count($recoveryHashes)], (int)$user['id'], $user['email']);
                    return ['ok' => true, 'used_recovery_code' => true];
                }
            }
        }

        AuditLogger::log('login_mfa_failed', 'user', $user['id'], [], (int)$user['id'], $user['email']);
        return ['ok' => false, 'error' => 'Invalid authenticator or recovery code.'];
    }

    private static function establishSession(array $user): void
    {
        session_regenerate_id(true);
        unset($_SESSION['pending_mfa_user_id'], $_SESSION['pending_mfa_at']);
        $_SESSION['auth_user'] = [
            'id' => (int)$user['id'],
            'email' => $user['email'],
            'role' => $user['role'],
            'session_version' => (int)$user['session_version'],
        ];
        $_SESSION['last_activity'] = time();
        Database::execute(
            'UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?',
            [Security::clientIp(), $user['id']]
        );
    }

    public static function logout(bool $logEvent = true): void
    {
        if ($logEvent && isset($_SESSION['auth_user']['id'])) {
            AuditLogger::log('logout', 'user', $_SESSION['auth_user']['id']);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function requireApiUser(?string $requiredRole = null): array
    {
        $user = self::user();
        if (!$user) {
            jsonResponse(['ok' => false, 'error' => 'Authentication required.', 'code' => 'UNAUTHENTICATED'], 401);
        }
        if ($requiredRole === 'admin' && $user['role'] !== 'admin') {
            jsonResponse(['ok' => false, 'error' => 'Administrator privileges required.', 'code' => 'FORBIDDEN'], 403);
        }
        return $user;
    }
}
