<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Security;
use App\Core\Settings;
use App\Services\AlertDispatcher;
use App\Services\ArbitrageCalculator;
use App\Services\Connectors\ListingIngestionPipeline;
use App\Services\Connectors\PartnerFeedConnector;
use App\Services\Connectors\SourceRegistry;

final class AdminController
{
    public static function refinersIndex(): void
    {
        Auth::requireApiUser();
        $refiners = Database::fetchAll('SELECT * FROM refiners ORDER BY is_default DESC, id ASC');
        $rules = Database::fetchAll('SELECT * FROM refiner_payout_rules ORDER BY refiner_id ASC, metal ASC, FIELD(carat, "9ct","14ct","18ct","21ct","22ct","24ct","ALL")');
        jsonResponse([
            'ok' => true,
            'refiners' => $refiners,
            'rules' => $rules,
            'thresholds' => [
                'min_profit_gbp' => (float)Settings::get('min_profit_gbp', 50),
                'min_margin_pct' => (float)Settings::get('min_margin_pct', 20),
                'default_refiner_payout_pct' => (float)Settings::get('default_refiner_payout_pct', 96.5),
                'default_testing_fee_gbp' => (float)Settings::get('default_testing_fee_gbp', 0),
                'alert_exclude_manual_review' => (bool)Settings::get('alert_exclude_manual_review', true),
            ],
        ]);
    }

    public static function saveRefinerRules(): void
    {
        $user = Auth::requireApiUser('admin');
        $input = jsonInput();
        $rules = $input['rules'] ?? [];
        $defaultRefinerId = isset($input['default_refiner_id']) ? (int)$input['default_refiner_id'] : null;

        Database::transaction(static function () use ($rules, $defaultRefinerId, $user): void {
            if ($defaultRefinerId) {
                Database::execute('UPDATE refiners SET is_default = IF(id = ?, 1, 0)', [$defaultRefinerId]);
            }
            foreach ($rules as $rule) {
                if (empty($rule['refiner_id']) || empty($rule['metal']) || empty($rule['carat'])) {
                    continue;
                }
                $pct = max(50.0, min(100.0, (float)$rule['payout_pct']));
                $fee = max(0.0, (float)($rule['testing_fee_gbp'] ?? 0));
                Database::execute(
                    'INSERT INTO refiner_payout_rules (refiner_id, metal, carat, payout_pct, testing_fee_gbp, updated_by, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE payout_pct = VALUES(payout_pct), testing_fee_gbp = VALUES(testing_fee_gbp), updated_by = VALUES(updated_by), updated_at = NOW()',
                    [(int)$rule['refiner_id'], $rule['metal'], $rule['carat'], $pct, $fee, $user['id']]
                );
            }
        });

        $recalc = ArbitrageCalculator::recalculateAllActiveDeals();
        AuditLogger::log('refiner_rules_updated', 'refiner_payout_rules', $defaultRefinerId, ['recalculated' => $recalc], $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'recalculated' => $recalc]);
    }

    public static function saveThresholds(): void
    {
        $user = Auth::requireApiUser('admin');
        $input = jsonInput();

        Settings::set('min_profit_gbp', max(0, (float)($input['min_profit_gbp'] ?? 50)), $user['id']);
        Settings::set('min_margin_pct', max(0, (float)($input['min_margin_pct'] ?? 20)), $user['id']);
        Settings::set('default_refiner_payout_pct', max(50, min(100, (float)($input['default_refiner_payout_pct'] ?? 96.5))), $user['id']);
        Settings::set('default_testing_fee_gbp', max(0, (float)($input['default_testing_fee_gbp'] ?? 0)), $user['id']);
        Settings::set('alert_exclude_manual_review', !empty($input['alert_exclude_manual_review']), $user['id']);

        AuditLogger::log('thresholds_updated', 'system_settings', null, $input, $user['id'], $user['email']);
        jsonResponse(['ok' => true]);
    }

    public static function sourcesIndex(): void
    {
        Auth::requireApiUser();
        $sources = Database::fetchAll('SELECT * FROM sources ORDER BY FIELD(permission_status, "approved","partner_required","pending_approval","restricted_by_terms"), id ASC');
        foreach ($sources as &$s) {
            $s['search_terms'] = json_decode((string)$s['search_terms_json'], true) ?: [];
        }
        $runs = Database::fetchAll(
            'SELECT r.*, s.name AS source_name, s.code AS source_code, u.name AS user_name
             FROM scraper_runs r
             LEFT JOIN sources s ON s.id = r.source_id
             LEFT JOIN users u ON u.id = r.triggered_by
             ORDER BY r.started_at DESC LIMIT 40'
        );
        jsonResponse(['ok' => true, 'sources' => $sources, 'runs' => $runs]);
    }

    public static function toggleSource(int $id): void
    {
        $user = Auth::requireApiUser('admin');
        $source = Database::fetchOne('SELECT * FROM sources WHERE id = ?', [$id]);
        if (!$source) {
            jsonResponse(['ok' => false, 'error' => 'Source not found.'], 404);
        }
        $input = jsonInput();
        $enable = !empty($input['is_enabled']);

        // Compliance safeguard: restricted sites cannot be force-enabled for automated scraping
        if ($enable && $source['permission_status'] === 'restricted_by_terms') {
            jsonResponse([
                'ok' => false,
                'error' => 'Compliance Block: ' . $source['name'] . ' terms prohibit automated collection without written consent. Configure an approved Partner Feed instead.',
            ], 400);
        }

        Database::execute('UPDATE sources SET is_enabled = ? WHERE id = ?', [$enable ? 1 : 0, $id]);
        AuditLogger::log('source_toggled', 'source', $id, ['code' => $source['code'], 'is_enabled' => $enable], $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'is_enabled' => $enable]);
    }

    public static function updateSourceConfig(int $id): void
    {
        $user = Auth::requireApiUser('admin');
        $source = Database::fetchOne('SELECT * FROM sources WHERE id = ?', [$id]);
        if (!$source) {
            jsonResponse(['ok' => false, 'error' => 'Source not found.'], 404);
        }
        $input = jsonInput();
        $terms = $input['search_terms'] ?? [];
        if (is_string($terms)) {
            $terms = array_values(array_filter(array_map('trim', explode(',', $terms))));
        }

        Database::execute(
            'UPDATE sources SET search_terms_json = ?, rate_limit_rpm = ?, default_buyer_premium_pct = ?, default_tax_pct = ?, permission_status = COALESCE(?, permission_status), compliance_notes = COALESCE(?, compliance_notes) WHERE id = ?',
            [
                json_encode($terms),
                max(1, (int)($input['rate_limit_rpm'] ?? $source['rate_limit_rpm'])),
                max(0, (float)($input['default_buyer_premium_pct'] ?? $source['default_buyer_premium_pct'])),
                max(0, (float)($input['default_tax_pct'] ?? $source['default_tax_pct'])),
                $input['permission_status'] ?? null,
                $input['compliance_notes'] ?? null,
                $id,
            ]
        );
        AuditLogger::log('source_config_updated', 'source', $id, ['code' => $source['code']], $user['id'], $user['email']);
        jsonResponse(['ok' => true]);
    }

    public static function pollSources(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $sourceId = !empty($input['source_id']) ? (int)$input['source_id'] : null;
        $results = SourceRegistry::runPollCycle($sourceId, $user['id'], 'manual');
        AuditLogger::log('sources_polled', 'source', $sourceId, ['results' => $results], $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'results' => $results]);
    }

    public static function importPartnerFeed(): void
    {
        $user = Auth::requireApiUser();
        $input = jsonInput();
        $sourceId = (int)($input['source_id'] ?? 0);
        $format = strtolower((string)($input['format'] ?? 'json'));
        $content = (string)($input['content'] ?? '');

        $source = Database::fetchOne('SELECT * FROM sources WHERE id = ?', [$sourceId]);
        if (!$source) {
            jsonResponse(['ok' => false, 'error' => 'Please select a valid target source.'], 422);
        }
        if (trim($content) === '') {
            jsonResponse(['ok' => false, 'error' => 'Feed content cannot be empty.'], 422);
        }

        $start = microtime(true);
        $runId = Database::insert(
            'INSERT INTO scraper_runs (source_id, run_type, triggered_by, status, started_at) VALUES (?, "feed_import", ?, "running", NOW())',
            [$sourceId, $user['id']]
        );

        try {
            $raw = $format === 'csv'
                ? PartnerFeedConnector::parseCsvFeed($content, $source)
                : PartnerFeedConnector::parseJsonFeed($content, $source);
            $stats = ListingIngestionPipeline::ingestBatch($source, $raw);
            $dur = (int)round((microtime(true) - $start) * 1000);

            Database::execute(
                'UPDATE scraper_runs SET status = "success", listings_fetched = ?, listings_created = ?, listings_updated = ?, alerts_triggered = ?, duration_ms = ?, finished_at = NOW() WHERE id = ?',
                [$stats['fetched'], $stats['created'], $stats['updated'], $stats['alerts'], $dur, $runId]
            );
            Database::execute('UPDATE sources SET last_run_at = NOW(), last_status = "success", last_error = NULL WHERE id = ?', [$sourceId]);
            AuditLogger::log('partner_feed_imported', 'source', $sourceId, $stats, $user['id'], $user['email']);
            jsonResponse(['ok' => true, 'stats' => $stats]);
        } catch (\Throwable $e) {
            $dur = (int)round((microtime(true) - $start) * 1000);
            Database::execute(
                'UPDATE scraper_runs SET status = "error", duration_ms = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
                [$dur, $e->getMessage(), $runId]
            );
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function alertsIndex(): void
    {
        $user = Auth::requireApiUser();
        $logs = Database::fetchAll(
            'SELECT a.*, l.title AS listing_title, l.listing_url
             FROM alert_logs a
             LEFT JOIN listings l ON l.id = a.listing_id
             ORDER BY a.created_at DESC LIMIT 80'
        );

        $settingsView = [];
        if ($user['role'] === 'admin') {
            $all = Settings::all(false); // Never reveal raw secrets!
            foreach ($all as $k => $meta) {
                $settingsView[$k] = [
                    'value' => $meta['value'],
                    'configured' => $meta['raw_configured'],
                    'is_secret' => $meta['is_secret'],
                ];
            }
        }

        jsonResponse(['ok' => true, 'logs' => $logs, 'settings' => $settingsView]);
    }

    public static function testTelegram(): void
    {
        $user = Auth::requireApiUser('admin');
        $res = AlertDispatcher::sendTelegramTestMessage();
        AuditLogger::log('telegram_test_sent', 'alert_logs', null, $res, $user['id'], $user['email']);
        jsonResponse($res);
    }

    public static function saveIntegrations(): void
    {
        $user = Auth::requireApiUser('admin');
        $input = jsonInput();

        $plainKeys = [
            'metals_provider', 'pricing_refresh_seconds', 'ebay_environment',
            'telegram_enabled', 'telegram_chat_id',
            'openai_enrichment_enabled', 'openai_model',
            'whatsapp_enabled', 'whatsapp_phone_number_id', 'whatsapp_recipient',
            'twilio_enabled', 'twilio_from_number', 'twilio_to_number',
        ];
        $secretKeys = [
            'metalpriceapi_key', 'goldapi_key', 'exchangerate_api_key',
            'ebay_client_id', 'ebay_client_secret',
            'telegram_bot_token', 'openai_api_key',
            'whatsapp_access_token', 'twilio_account_sid', 'twilio_auth_token',
        ];

        $updatedKeys = [];
        foreach ($plainKeys as $k) {
            if (array_key_exists($k, $input)) {
                Settings::set($k, $input[$k], $user['id']);
                $updatedKeys[] = $k;
            }
        }
        foreach ($secretKeys as $k) {
            if (array_key_exists($k, $input)) {
                $val = trim((string)$input[$k]);
                // Keep existing secret if blank or masked placeholder submitted
                if ($val !== '' && !str_contains($val, '•••')) {
                    Settings::set($k, $val, $user['id'], true);
                    $updatedKeys[] = $k;
                } elseif (isset($input['clear_' . $k]) && $input['clear_' . $k]) {
                    Settings::set($k, '', $user['id'], true);
                    $updatedKeys[] = $k . ' (cleared)';
                }
            }
        }

        AuditLogger::log('integration_settings_updated', 'system_settings', null, ['keys' => $updatedKeys], $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'updated' => $updatedKeys]);
    }

    public static function usersIndex(): void
    {
        Auth::requireApiUser('admin');
        $users = Database::fetchAll(
            'SELECT id, name, email, role, mfa_enabled, allowed_ips, is_active, last_login_at, last_login_ip, created_at FROM users ORDER BY id ASC'
        );
        $auditLogs = Database::fetchAll('SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 80');
        jsonResponse(['ok' => true, 'users' => $users, 'audit_logs' => $auditLogs]);
    }

    public static function createUser(): void
    {
        $admin = Auth::requireApiUser('admin');
        $input = jsonInput();
        $name = trim((string)($input['name'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $password = (string)($input['password'] ?? '');
        $role = in_array($input['role'] ?? 'staff', ['admin', 'staff'], true) ? $input['role'] : 'staff';
        $allowedIps = trim((string)($input['allowed_ips'] ?? ''));

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            jsonResponse(['ok' => false, 'error' => 'Valid name, email, and 8+ character password are required.'], 422);
        }

        $exists = Database::fetchValue('SELECT id FROM users WHERE email = ?', [$email]);
        if ($exists) {
            jsonResponse(['ok' => false, 'error' => 'A user with this email already exists.'], 409);
        }

        $newId = Database::insert(
            'INSERT INTO users (name, email, password_hash, role, allowed_ips, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, NOW())',
            [$name, $email, Security::hashPassword($password), $role, $allowedIps !== '' ? $allowedIps : null]
        );
        AuditLogger::log('user_created', 'user', $newId, ['email' => $email, 'role' => $role], $admin['id'], $admin['email']);
        jsonResponse(['ok' => true, 'id' => $newId], 201);
    }

    public static function updateUser(int $id): void
    {
        $admin = Auth::requireApiUser('admin');
        $target = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$id]);
        if (!$target) {
            jsonResponse(['ok' => false, 'error' => 'User not found.'], 404);
        }
        $input = jsonInput();

        $role = isset($input['role']) && in_array($input['role'], ['admin', 'staff'], true) ? $input['role'] : $target['role'];
        $isActive = array_key_exists('is_active', $input) ? ((bool)$input['is_active'] ? 1 : 0) : (int)$target['is_active'];
        $allowedIps = array_key_exists('allowed_ips', $input) ? (trim((string)$input['allowed_ips']) ?: null) : $target['allowed_ips'];

        if ($id === $admin['id'] && ($isActive === 0 || $role !== 'admin')) {
            jsonResponse(['ok' => false, 'error' => 'You cannot demote or disable your own active Admin account.'], 400);
        }

        $bumpSession = false;
        if (!empty($input['reset_mfa'])) {
            Database::execute('UPDATE users SET mfa_enabled = 0, mfa_secret_enc = NULL, mfa_recovery_codes_hash = NULL WHERE id = ?', [$id]);
            $bumpSession = true;
        }
        if (!empty($input['new_password'])) {
            if (strlen((string)$input['new_password']) < 8) {
                jsonResponse(['ok' => false, 'error' => 'Password must be at least 8 characters.'], 422);
            }
            Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [Security::hashPassword((string)$input['new_password']), $id]);
            $bumpSession = true;
        }
        if ($isActive === 0 || $role !== $target['role']) {
            $bumpSession = true;
        }

        Database::execute(
            'UPDATE users SET role = ?, is_active = ?, allowed_ips = ?, session_version = session_version + ? WHERE id = ?',
            [$role, $isActive, $allowedIps, $bumpSession ? 1 : 0, $id]
        );

        AuditLogger::log('user_updated', 'user', $id, [
            'role' => $role,
            'is_active' => $isActive,
            'reset_mfa' => !empty($input['reset_mfa']),
        ], $admin['id'], $admin['email']);

        jsonResponse(['ok' => true]);
    }
}
