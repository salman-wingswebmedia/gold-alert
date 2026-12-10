<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Auth;
use App\Core\Database;
use App\Core\QrCodeSvg;
use App\Core\Security;
use App\Core\Totp;

final class AuthController
{
    public static function login(): void
    {
        $input = jsonInput();
        $email = trim((string)($input['email'] ?? ''));
        $password = (string)($input['password'] ?? '');

        if ($email === '' || $password === '') {
            jsonResponse(['ok' => false, 'error' => 'Email and password are required.'], 422);
        }

        $res = Auth::attemptLogin($email, $password);
        if (!$res['ok']) {
            jsonResponse($res, 401);
        }
        jsonResponse($res);
    }

    public static function verifyMfa(): void
    {
        $input = jsonInput();
        $code = trim((string)($input['code'] ?? ''));
        if ($code === '') {
            jsonResponse(['ok' => false, 'error' => 'Authenticator or recovery code is required.'], 422);
        }
        $res = Auth::verifyMfaLogin($code);
        if (!$res['ok']) {
            jsonResponse($res, 401);
        }
        jsonResponse($res);
    }

    public static function logout(): void
    {
        Auth::logout(true);
        jsonResponse(['ok' => true]);
    }

    public static function me(): void
    {
        $user = Auth::requireApiUser();
        jsonResponse([
            'ok' => true,
            'user' => $user,
            'csrf_token' => Security::csrfToken(),
            'client_ip' => Security::clientIp(),
        ]);
    }

    public static function setupMfa(): void
    {
        $user = Auth::requireApiUser();
        $secret = Totp::generateSecret(20);
        $_SESSION['mfa_pending_secret'] = $secret;
        $uri = Totp::provisioningUri('AurumDesk', $user['email'], $secret);
        $svg = QrCodeSvg::render($uri, 210);

        jsonResponse([
            'ok' => true,
            'secret' => $secret,
            'provisioning_uri' => $uri,
            'qr_svg' => $svg,
        ]);
    }

    public static function confirmMfa(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $code = trim((string)($input['code'] ?? ''));
        $secret = (string)($_SESSION['mfa_pending_secret'] ?? '');

        if ($secret === '') {
            jsonResponse(['ok' => false, 'error' => 'No pending MFA enrollment. Click Generate QR first.'], 400);
        }
        if (!Totp::verifyCode($secret, $code, 1)) {
            jsonResponse(['ok' => false, 'error' => 'Invalid 6-digit code. Check device clock and try again.'], 422);
        }

        $recovery = Totp::generateRecoveryCodes(8);
        Database::execute(
            'UPDATE users SET mfa_enabled = 1, mfa_secret_enc = ?, mfa_recovery_codes_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [Security::encrypt($secret), json_encode($recovery['hashed']), $user['id']]
        );
        unset($_SESSION['mfa_pending_secret']);

        // Keep current session aligned with bumped session_version
        $ver = (int)Database::fetchValue('SELECT session_version FROM users WHERE id = ?', [$user['id']]);
        $_SESSION['auth_user']['session_version'] = $ver;

        AuditLogger::log('mfa_enabled', 'user', $user['id']);
        jsonResponse(['ok' => true, 'recovery_codes' => $recovery['plain']]);
    }

    public static function disableMfa(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $password = (string)($input['password'] ?? '');

        $row = Database::fetchOne('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
        if (!$row || !Security::verifyPassword($password, (string)$row['password_hash'])) {
            jsonResponse(['ok' => false, 'error' => 'Current password is incorrect.'], 403);
        }

        Database::execute(
            'UPDATE users SET mfa_enabled = 0, mfa_secret_enc = NULL, mfa_recovery_codes_hash = NULL, session_version = session_version + 1 WHERE id = ?',
            [$user['id']]
        );
        $ver = (int)Database::fetchValue('SELECT session_version FROM users WHERE id = ?', [$user['id']]);
        $_SESSION['auth_user']['session_version'] = $ver;

        AuditLogger::log('mfa_disabled', 'user', $user['id']);
        jsonResponse(['ok' => true]);
    }

    public static function changePassword(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $current = (string)($input['current_password'] ?? '');
        $next = (string)($input['new_password'] ?? '');

        if (strlen($next) < 8) {
            jsonResponse(['ok' => false, 'error' => 'New password must be at least 8 characters.'], 422);
        }
        $row = Database::fetchOne('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
        if (!$row || !Security::verifyPassword($current, (string)$row['password_hash'])) {
            jsonResponse(['ok' => false, 'error' => 'Current password is incorrect.'], 403);
        }

        Database::execute(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [Security::hashPassword($next), $user['id']]
        );
        $ver = (int)Database::fetchValue('SELECT session_version FROM users WHERE id = ?', [$user['id']]);
        $_SESSION['auth_user']['session_version'] = $ver;

        AuditLogger::log('password_changed', 'user', $user['id']);
        jsonResponse(['ok' => true]);
    }
}
