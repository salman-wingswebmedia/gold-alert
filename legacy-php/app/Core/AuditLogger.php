<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Immutable Audit Logger for Security, Overrides & Config Changes
 */
final class AuditLogger
{
    public static function log(
        string $action,
        ?string $entityType = null,
        string|int|null $entityId = null,
        array $details = [],
        ?int $userId = null,
        ?string $userEmail = null
    ): void {
        try {
            if ($userId === null && isset($_SESSION['auth_user']['id'])) {
                $userId = (int)$_SESSION['auth_user']['id'];
                $userEmail = $userEmail ?? ($_SESSION['auth_user']['email'] ?? null);
            }

            $ip = PHP_SAPI === 'cli' ? '127.0.0.1 (CLI)' : Security::clientIp();
            $ua = PHP_SAPI === 'cli' ? 'Worker-CLI' : substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

            Database::insert(
                'INSERT INTO audit_logs (user_id, user_email, action, entity_type, entity_id, ip_address, user_agent, details_json, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [
                    $userId,
                    $userEmail,
                    $action,
                    $entityType,
                    $entityId !== null ? (string)$entityId : null,
                    $ip,
                    $ua,
                    !empty($details) ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                ]
            );
        } catch (\Throwable) {
            // Never crash application flow if audit write fails during pre-install
        }
    }
}
