<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Auth;
use App\Core\Database;
use App\Services\AlertDispatcher;
use App\Services\ArbitrageCalculator;
use App\Services\PurityWeightParser;

final class DealsController
{
    public static function index(): void
    {
        Auth::requireApiUser();

        $where = ['1=1'];
        $params = [];

        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(l.title LIKE ? OR l.description LIKE ? OR l.external_listing_id LIKE ? OR l.seller_or_house LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }
        if (!empty($_GET['source_id'])) {
            $where[] = 'l.source_id = ?';
            $params[] = (int)$_GET['source_id'];
        }
        if (!empty($_GET['carat'])) {
            $where[] = 'l.stated_carat = ?';
            $params[] = (string)$_GET['carat'];
        }
        if (!empty($_GET['confidence'])) {
            $where[] = 'l.confidence_status = ?';
            $params[] = (string)$_GET['confidence'];
        }
        if (!empty($_GET['workflow'])) {
            $where[] = 'l.workflow_status = ?';
            $params[] = (string)$_GET['workflow'];
        }
        if (!empty($_GET['availability'])) {
            $where[] = 'l.availability_status = ?';
            $params[] = (string)$_GET['availability'];
        }
        if (($_GET['hide_plated'] ?? '0') === '1') {
            $where[] = 'l.is_plated_suspect = 0';
        }
        if (isset($_GET['min_profit']) && $_GET['min_profit'] !== '') {
            $where[] = 'l.estimated_profit_gbp >= ?';
            $params[] = (float)$_GET['min_profit'];
        }

        $sortMap = [
            'profit_desc' => 'l.is_plated_suspect ASC, COALESCE(l.estimated_profit_gbp, -999999) DESC',
            'margin_desc' => 'l.is_plated_suspect ASC, COALESCE(l.margin_pct, -999999) DESC',
            'newest'      => 'l.first_seen_at DESC',
            'price_asc'   => 'l.ask_price_gbp ASC',
        ];
        $orderBy = $sortMap[(string)($_GET['sort'] ?? 'profit_desc')] ?? $sortMap['profit_desc'];

        $whereSql = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT l.*, s.name AS source_name, s.code AS source_code, r.name AS refiner_name
             FROM listings l
             JOIN sources s ON s.id = l.source_id
             LEFT JOIN refiners r ON r.id = l.refiner_id
             WHERE {$whereSql}
             ORDER BY {$orderBy}
             LIMIT 200",
            $params
        );

        foreach ($rows as &$row) {
            $row['plated_flags'] = json_decode((string)$row['plated_flags_json'], true) ?: [];
            $row['non_gold_flags'] = json_decode((string)$row['non_gold_flags_json'], true) ?: [];
            $row['review_reasons'] = json_decode((string)$row['review_reasons_json'], true) ?: [];
        }

        jsonResponse(['ok' => true, 'deals' => $rows]);
    }

    public static function show(int $id): void
    {
        Auth::requireApiUser();
        $row = Database::fetchOne(
            'SELECT l.*, s.name AS source_name, s.code AS source_code, r.name AS refiner_name
             FROM listings l
             JOIN sources s ON s.id = l.source_id
             LEFT JOIN refiners r ON r.id = l.refiner_id
             WHERE l.id = ?',
            [$id]
        );
        if (!$row) {
            jsonResponse(['ok' => false, 'error' => 'Listing not found.'], 404);
        }

        $row['plated_flags'] = json_decode((string)$row['plated_flags_json'], true) ?: [];
        $row['non_gold_flags'] = json_decode((string)$row['non_gold_flags_json'], true) ?: [];
        $row['review_reasons'] = json_decode((string)$row['review_reasons_json'], true) ?: [];
        $row['extra_images'] = json_decode((string)$row['extra_images_json'], true) ?: [];

        $overrides = Database::fetchAll(
            'SELECT o.*, u.name AS user_name, u.email AS user_email
             FROM deal_overrides o
             JOIN users u ON u.id = o.user_id
             WHERE o.listing_id = ?
             ORDER BY o.created_at DESC',
            [$id]
        );
        $alerts = Database::fetchAll(
            'SELECT * FROM alert_logs WHERE listing_id = ? ORDER BY created_at DESC',
            [$id]
        );

        jsonResponse(['ok' => true, 'deal' => $row, 'overrides' => $overrides, 'alerts' => $alerts]);
    }

    public static function override(int $id): void
    {
        $user = Auth::requireApiUser();
        $existing = Database::fetchOne('SELECT * FROM listings WHERE id = ?', [$id]);
        if (!$existing) {
            jsonResponse(['ok' => false, 'error' => 'Listing not found.'], 404);
        }

        $input = jsonInput();
        $changes = [];

        $statedCarat = $existing['stated_carat'];
        $finenessMark = $existing['fineness_mark'];
        $purityFraction = $existing['purity_fraction'] !== null ? (float)$existing['purity_fraction'] : null;

        if (!empty($input['stated_carat'])) {
            $norm = PurityWeightParser::normalizeCarat((string)$input['stated_carat']);
            if ($norm) {
                if ($norm['carat'] !== $statedCarat) {
                    $changes['stated_carat'] = [$statedCarat, $norm['carat']];
                }
                $statedCarat = $norm['carat'];
                $finenessMark = $norm['fineness'];
                $purityFraction = $norm['fraction'];
            }
        }

        $grossW = isset($input['gross_weight_g']) && $input['gross_weight_g'] !== '' ? (float)$input['gross_weight_g'] : ($existing['gross_weight_g'] !== null ? (float)$existing['gross_weight_g'] : null);
        $stoneDed = isset($input['stone_deduction_g']) && $input['stone_deduction_g'] !== '' ? max(0.0, (float)$input['stone_deduction_g']) : (float)$existing['stone_deduction_g'];
        $netW = isset($input['net_gold_weight_g']) && $input['net_gold_weight_g'] !== ''
            ? max(0.0, (float)$input['net_gold_weight_g'])
            : ($grossW !== null ? max(0.0, round($grossW - $stoneDed, 3)) : null);

        if ($netW != $existing['net_gold_weight_g']) {
            $changes['net_gold_weight_g'] = [$existing['net_gold_weight_g'], $netW];
        }

        $shipGbp = isset($input['shipping_gbp']) ? (float)$input['shipping_gbp'] : (float)$existing['shipping_gbp'];
        $premGbp = isset($input['buyer_premium_gbp']) ? (float)$input['buyer_premium_gbp'] : (float)$existing['buyer_premium_gbp'];
        $taxesGbp = isset($input['taxes_gbp']) ? (float)$input['taxes_gbp'] : (float)$existing['taxes_gbp'];
        $testGbp = isset($input['testing_refining_cost_gbp']) ? (float)$input['testing_refining_cost_gbp'] : (float)$existing['testing_refining_cost_gbp'];
        $otherGbp = isset($input['other_costs_gbp']) ? (float)$input['other_costs_gbp'] : (float)$existing['other_costs_gbp'];
        $isPlated = isset($input['is_plated_suspect']) ? ((bool)$input['is_plated_suspect'] ? 1 : 0) : (int)$existing['is_plated_suspect'];
        $confStatus = (string)($input['confidence_status'] ?? 'explicit');
        if (!in_array($confStatus, ['explicit', 'parsed', 'ai_inferred', 'manual_review'], true)) {
            $confStatus = 'explicit';
        }
        $refinerId = isset($input['refiner_id']) && $input['refiner_id'] !== '' ? (int)$input['refiner_id'] : ($existing['refiner_id'] ? (int)$existing['refiner_id'] : null);
        $staffNotes = (string)($input['staff_notes'] ?? $existing['staff_notes'] ?? '');
        $reason = trim((string)($input['reason'] ?? 'Staff manual verification override'));

        if ($confStatus !== $existing['confidence_status']) {
            $changes['confidence_status'] = [$existing['confidence_status'], $confStatus];
        }
        if ($isPlated !== (int)$existing['is_plated_suspect']) {
            $changes['is_plated_suspect'] = [(int)$existing['is_plated_suspect'], $isPlated];
        }

        $calc = ArbitrageCalculator::calculate([
            'ask_price_gbp' => (float)$existing['ask_price_gbp'],
            'shipping_gbp' => $shipGbp,
            'buyer_premium_gbp' => $premGbp,
            'taxes_gbp' => $taxesGbp,
            'testing_refining_cost_gbp' => $testGbp,
            'other_costs_gbp' => $otherGbp,
            'stated_carat' => $statedCarat,
            'purity_fraction' => $purityFraction,
            'net_gold_weight_g' => $netW,
            'is_plated_suspect' => $isPlated,
            'refiner_id' => $refinerId,
        ]);

        Database::transaction(static function () use (
            $id, $user, $statedCarat, $finenessMark, $purityFraction, $grossW, $stoneDed, $netW,
            $shipGbp, $premGbp, $taxesGbp, $testGbp, $otherGbp, $isPlated, $confStatus, $staffNotes,
            $calc, $changes, $reason
        ): void {
            Database::execute(
                'UPDATE listings SET
                    stated_carat = ?, fineness_mark = ?, purity_fraction = ?,
                    gross_weight_g = ?, stone_deduction_g = ?, net_gold_weight_g = ?,
                    shipping_gbp = ?, buyer_premium_gbp = ?, taxes_gbp = ?,
                    testing_refining_cost_gbp = ?, other_costs_gbp = ?,
                    is_plated_suspect = ?, confidence_status = ?, confidence_score = ?,
                    fine_gold_grams = ?, melt_value_gbp = ?, refiner_id = ?, refiner_payout_pct = ?,
                    estimated_payout_gbp = ?, total_cost_gbp = ?, estimated_profit_gbp = ?, margin_pct = ?,
                    rate_snapshot_id = ?, is_manually_overridden = 1, staff_notes = ?, last_checked_at = NOW()
                 WHERE id = ?',
                [
                    $statedCarat, $finenessMark, $purityFraction,
                    $grossW, $stoneDed, $netW,
                    $shipGbp, $premGbp, $taxesGbp,
                    $testGbp, $otherGbp,
                    $isPlated, $confStatus, $confStatus === 'explicit' ? 100 : 75,
                    $calc['fine_gold_grams'], $calc['melt_value_gbp'], $calc['refiner_id'], $calc['refiner_payout_pct'],
                    $calc['estimated_payout_gbp'], $calc['total_cost_gbp'], $calc['estimated_profit_gbp'], $calc['margin_pct'],
                    $calc['rate_snapshot_id'], $staffNotes, $id,
                ]
            );

            Database::insert(
                'INSERT INTO deal_overrides (listing_id, user_id, field_changes_json, reason, created_at) VALUES (?, ?, ?, ?, NOW())',
                [$id, $user['id'], json_encode($changes ?: ['reverified' => true]), $reason]
            );
        });

        AuditLogger::log('deal_manual_override', 'listing', $id, ['changes' => $changes, 'reason' => $reason], $user['id'], $user['email']);
        self::show($id);
    }

    public static function updateWorkflow(int $id): void
    {
        $user = Auth::requireApiUser();
        $existing = Database::fetchOne('SELECT id, workflow_status FROM listings WHERE id = ?', [$id]);
        if (!$existing) {
            jsonResponse(['ok' => false, 'error' => 'Listing not found.'], 404);
        }

        $input = jsonInput();
        $status = (string)($input['workflow_status'] ?? 'watchlist');
        if (!in_array($status, ['new', 'watchlist', 'verified', 'dismissed', 'purchased'], true)) {
            jsonResponse(['ok' => false, 'error' => 'Invalid workflow status.'], 422);
        }

        $purchasedPrice = isset($input['purchased_price_gbp']) && $input['purchased_price_gbp'] !== ''
            ? (float)$input['purchased_price_gbp']
            : null;
        $notes = $input['staff_notes'] ?? null;

        Database::execute(
            'UPDATE listings SET
                workflow_status = ?,
                purchased_price_gbp = COALESCE(?, purchased_price_gbp),
                purchased_at = IF(? = "purchased", COALESCE(purchased_at, NOW()), purchased_at),
                staff_notes = COALESCE(?, staff_notes)
             WHERE id = ?',
            [$status, $purchasedPrice, $status, $notes, $id]
        );

        AuditLogger::log('deal_workflow_updated', 'listing', $id, [
            'from' => $existing['workflow_status'],
            'to' => $status,
        ], $user['id'], $user['email']);

        jsonResponse(['ok' => true, 'workflow_status' => $status]);
    }

    public static function sendAlert(int $id): void
    {
        $user = Auth::requireApiUser();
        $row = Database::fetchOne(
            'SELECT l.*, s.name AS source_name FROM listings l JOIN sources s ON s.id = l.source_id WHERE l.id = ?',
            [$id]
        );
        if (!$row) {
            jsonResponse(['ok' => false, 'error' => 'Listing not found.'], 404);
        }
        $res = AlertDispatcher::dispatchForListing($row, (string)$row['source_name'], true);
        AuditLogger::log('deal_alert_triggered', 'listing', $id, $res, $user['id'], $user['email']);
        jsonResponse(['ok' => true, 'dispatch' => $res]);
    }
}
