<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Settings;

/**
 * Alert Dispatcher (Telegram Bot API + Optional WhatsApp Cloud API / Twilio SMS)
 * Formats decision-support alerts with full profit breakdown and confidence warnings.
 */
final class AlertDispatcher
{
    public static function formatTelegramMessage(array $listing, string $sourceName): string
    {
        $profit = number_format((float)($listing['estimated_profit_gbp'] ?? 0), 2);
        $margin = number_format((float)($listing['margin_pct'] ?? 0), 1);
        $payout = number_format((float)($listing['estimated_payout_gbp'] ?? 0), 2);
        $askGbp = number_format((float)($listing['ask_price_gbp'] ?? 0), 2);
        $shipGbp = number_format((float)($listing['shipping_gbp'] ?? 0), 2);
        $premGbp = number_format((float)($listing['buyer_premium_gbp'] ?? 0), 2);
        $weight = $listing['net_gold_weight_g'] !== null ? number_format((float)$listing['net_gold_weight_g'], 2) . 'g' : 'Unknown';
        $carat = $listing['stated_carat'] ?? 'Unverified';
        $conf = strtoupper((string)($listing['confidence_status'] ?? 'manual_review'));
        $url = $listing['listing_url'] ?? 'N/A';

        $flags = [];
        if (!empty($listing['is_plated_suspect'])) {
            $flags[] = 'PLATED/FILLED RISK';
        }
        if (!empty($listing['has_non_gold_components'])) {
            $flags[] = 'GEMSTONE/NON-GOLD COMPONENT';
        }
        if (empty($flags)) {
            $flags[] = 'No automated risk flags';
        }

        $titleEsc = htmlspecialchars((string)$listing['title'], ENT_QUOTES, 'UTF-8');
        $srcEsc = htmlspecialchars($sourceName, ENT_QUOTES, 'UTF-8');
        $urlEsc = htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');

        $lines = [
            "<b>GOLD ARBITRAGE ALERT (+£{$profit} | {$margin}%)</b>",
            "",
            "<b>Item:</b> {$titleEsc}",
            "<b>Source:</b> {$srcEsc}",
            "<b>Stated Purity:</b> {$carat} | <b>Net Weight:</b> {$weight}",
            "<b>Ask:</b> £{$askGbp} + Shipping £{$shipGbp}" . ((float)$listing['buyer_premium_gbp'] > 0 ? " + Buyer Prem £{$premGbp}" : ''),
            "<b>Est. Refiner Payout:</b> £{$payout}",
            "<b>Est. Net Profit:</b> £{$profit} ({$margin}% margin)",
            "<b>Confidence:</b> {$conf} | <b>Flags:</b> " . htmlspecialchars(implode(', ', $flags), ENT_QUOTES, 'UTF-8'),
            "<b>Link:</b> {$urlEsc}",
            "",
            "<i>Decision-support alert only. Verify listing, seller terms & physical fineness before buying.</i>",
        ];
        return implode("\n", $lines);
    }

    public static function dispatchForListing(array $listing, string $sourceName, bool $forceTest = false): array
    {
        if (!$forceTest && DeduplicationService::hasDuplicateAlert((string)$listing['dedup_hash'], (int)$listing['id'])) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'Duplicate deal already alerted'];
        }

        $messageHtml = self::formatTelegramMessage($listing, $sourceName);
        $messagePlain = strip_tags($messageHtml);

        $telegramToken = trim((string)Settings::get('telegram_bot_token', ''));
        $telegramChatId = trim((string)Settings::get('telegram_chat_id', ''));
        $telegramEnabled = (bool)Settings::get('telegram_enabled', true);

        $status = 'simulated';
        $providerResp = 'Demo/Simulator mode (Telegram Bot Token & Chat ID not yet configured)';
        $recipient = $telegramChatId !== '' ? $telegramChatId : 'simulator-channel';

        if ($telegramEnabled && $telegramToken !== '' && $telegramChatId !== '') {
            try {
                $providerResp = self::sendTelegram($telegramToken, $telegramChatId, $messageHtml);
                $status = 'sent';
            } catch (\Throwable $e) {
                $status = 'failed';
                $providerResp = $e->getMessage();
            }
        }

        Database::insert(
            'INSERT INTO alert_logs (listing_id, channel, recipient, message_text, profit_gbp_at_alert, margin_pct_at_alert, delivery_status, provider_response, created_at)
             VALUES (?, "telegram", ?, ?, ?, ?, ?, ?, NOW())',
            [
                $listing['id'] ?? null,
                $recipient,
                $messagePlain,
                $listing['estimated_profit_gbp'] ?? null,
                $listing['margin_pct'] ?? null,
                $status,
                $providerResp,
            ]
        );

        if (!$forceTest && !empty($listing['id']) && in_array($status, ['sent', 'simulated'], true)) {
            Database::execute('UPDATE listings SET alert_sent = 1, alert_sent_at = NOW() WHERE id = ?', [$listing['id']]);
        }

        // Optional WhatsApp Cloud API hook
        if ((bool)Settings::get('whatsapp_enabled', false)) {
            self::dispatchWhatsAppOptional($messagePlain, $listing);
        }

        // Optional Twilio SMS hook
        if ((bool)Settings::get('twilio_enabled', false)) {
            self::dispatchTwilioOptional($messagePlain, $listing);
        }

        return ['ok' => $status !== 'failed', 'status' => $status, 'response' => $providerResp];
    }

    public static function sendTelegramTestMessage(): array
    {
        $token = trim((string)Settings::get('telegram_bot_token', ''));
        $chatId = trim((string)Settings::get('telegram_chat_id', ''));
        $text = "<b>AurumDesk Test Alert</b>\nTelegram Bot integration is configured and operational.\nTimestamp: " . date('Y-m-d H:i:s');

        $status = 'simulated';
        $resp = 'Simulated test alert logged (enter Bot Token & Chat ID to send to live Telegram).';
        if ($token !== '' && $chatId !== '') {
            try {
                $resp = self::sendTelegram($token, $chatId, $text);
                $status = 'sent';
            } catch (\Throwable $e) {
                $status = 'failed';
                $resp = $e->getMessage();
            }
        }

        Database::insert(
            'INSERT INTO alert_logs (listing_id, channel, recipient, message_text, delivery_status, provider_response, created_at)
             VALUES (NULL, "test", ?, ?, ?, ?, NOW())',
            [$chatId !== '' ? $chatId : 'simulator-test', strip_tags($text), $status, $resp]
        );

        return ['ok' => $status !== 'failed', 'status' => $status, 'message' => $resp];
    }

    private static function sendTelegram(string $botToken, string $chatId, string $htmlMessage): string
    {
        $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'chat_id' => $chatId,
                'text' => $htmlMessage,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => false,
            ]),
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException($err !== '' ? $err : 'Telegram curl error');
        }
        $decoded = json_decode((string)$body, true);
        if ($code >= 400 || empty($decoded['ok'])) {
            throw new \RuntimeException($decoded['description'] ?? "Telegram HTTP {$code}");
        }
        return 'Message ID ' . ($decoded['result']['message_id'] ?? 'ok');
    }

    private static function dispatchWhatsAppOptional(string $text, array $listing): void
    {
        $token = trim((string)Settings::get('whatsapp_access_token', ''));
        $phoneId = trim((string)Settings::get('whatsapp_phone_number_id', ''));
        $to = trim((string)Settings::get('whatsapp_recipient', ''));
        if ($token === '' || $phoneId === '' || $to === '') {
            return;
        }
        $ch = curl_init("https://graph.facebook.com/v20.0/{$phoneId}/messages");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'text',
                'text' => ['body' => substr($text, 0, 1000)],
            ]),
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        Database::insert(
            'INSERT INTO alert_logs (listing_id, channel, recipient, message_text, profit_gbp_at_alert, margin_pct_at_alert, delivery_status, provider_response, created_at)
             VALUES (?, "whatsapp", ?, ?, ?, ?, ?, ?, NOW())',
            [$listing['id'] ?? null, $to, substr($text, 0, 1000), $listing['estimated_profit_gbp'] ?? null, $listing['margin_pct'] ?? null, ($code >= 200 && $code < 300) ? 'sent' : 'failed', (string)$resp]
        );
    }

    private static function dispatchTwilioOptional(string $text, array $listing): void
    {
        $sid = trim((string)Settings::get('twilio_account_sid', ''));
        $token = trim((string)Settings::get('twilio_auth_token', ''));
        $from = trim((string)Settings::get('twilio_from_number', ''));
        $to = trim((string)Settings::get('twilio_to_number', ''));
        if ($sid === '' || $token === '' || $from === '' || $to === '') {
            return;
        }
        $ch = curl_init("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERPWD => "{$sid}:{$token}",
            CURLOPT_POSTFIELDS => http_build_query([
                'From' => $from,
                'To' => $to,
                'Body' => substr($text, 0, 320),
            ]),
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        Database::insert(
            'INSERT INTO alert_logs (listing_id, channel, recipient, message_text, profit_gbp_at_alert, margin_pct_at_alert, delivery_status, provider_response, created_at)
             VALUES (?, "sms", ?, ?, ?, ?, ?, ?, NOW())',
            [$listing['id'] ?? null, $to, substr($text, 0, 320), $listing['estimated_profit_gbp'] ?? null, $listing['margin_pct'] ?? null, ($code >= 200 && $code < 300) ? 'sent' : 'failed', (string)$resp]
        );
    }
}
