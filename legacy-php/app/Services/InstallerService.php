<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Security;
use App\Core\Settings;
use App\Services\Connectors\ListingIngestionPipeline;
use App\Services\Connectors\SourceRegistry;
use PDO;

/**
 * Idempotent Database Installer & Realistic Demo Seeder
 */
final class InstallerService
{
    public static function ensureInstalled(): array
    {
        $dbCfg = appConfig('db');
        $dbName = $dbCfg['name'] ?? 'gold_alert';

        // 1. Ensure database exists
        $rootPdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbCfg['host'], (int)$dbCfg['port']),
            $dbCfg['user'],
            $dbCfg['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        // 2. Apply schema if tables don't exist yet
        $pdo = Database::connection();
        $hasUsersTable = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($dbName) . " AND table_name = 'users'")->fetchColumn() > 0;

        if (!$hasUsersTable) {
            $schemaSql = file_get_contents(BASE_PATH . '/sql/schema.sql');
            if ($schemaSql !== false) {
                $statements = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $schemaSql))));
                foreach ($statements as $stmt) {
                    if ($stmt !== '' && !str_starts_with($stmt, '--')) {
                        $pdo->exec($stmt);
                    }
                }
            }
        }

        // 3. Seed baseline records if empty
        $seeded = [];
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM users') === 0) {
            self::seedUsers();
            $seeded[] = 'users';
        }
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM system_settings') === 0) {
            self::seedSettings();
            $seeded[] = 'system_settings';
        }
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM refiners') === 0) {
            self::seedRefiners();
            $seeded[] = 'refiners';
        }
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM sources') === 0) {
            self::seedSources();
            $seeded[] = 'sources';
        }
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM metal_rate_history') === 0) {
            self::seedRateHistory();
            $seeded[] = 'metal_rate_history';
        }
        if ((int)Database::fetchValue('SELECT COUNT(*) FROM listings') === 0) {
            self::seedInitialListings();
            $seeded[] = 'listings';
        }

        return ['ok' => true, 'database' => $dbName, 'seeded' => $seeded];
    }

    private static function seedUsers(): void
    {
        Database::insert(
            'INSERT INTO users (name, email, password_hash, role, mfa_enabled, is_active, created_at) VALUES (?, ?, ?, "admin", 0, 1, NOW())',
            ['Platform Admin', 'admin@aurumdesk.local', Security::hashPassword('AurumAdmin!2026')]
        );
        Database::insert(
            'INSERT INTO users (name, email, password_hash, role, mfa_enabled, is_active, created_at) VALUES (?, ?, ?, "staff", 0, 1, NOW())',
            ['Deal Desk Staff', 'staff@aurumdesk.local', Security::hashPassword('AurumStaff!2026')]
        );
    }

    private static function seedSettings(): void
    {
        $defaults = [
            ['metals_provider', 'simulator', false, 'string', 'Active metals/FX provider (metalpriceapi | goldapi | simulator)'],
            ['pricing_refresh_seconds', '300', false, 'number', 'Auto-refresh interval in seconds (60s requires eligible paid plan)'],
            ['metalpriceapi_key', '', true, 'string', 'MetalpriceAPI secret key'],
            ['goldapi_key', '', true, 'string', 'GoldAPI.io secret access token'],
            ['exchangerate_api_key', '', true, 'string', 'Optional ExchangeRate-API key'],
            ['ebay_environment', 'sandbox', false, 'string', 'eBay Browse API environment (sandbox | production)'],
            ['ebay_client_id', '', true, 'string', 'eBay OAuth Client ID'],
            ['ebay_client_secret', '', true, 'string', 'eBay OAuth Client Secret'],
            ['min_profit_gbp', '50', false, 'number', 'Minimum net profit (£) to qualify for alerts'],
            ['min_margin_pct', '20', false, 'number', 'Minimum return/margin (%) to qualify for alerts'],
            ['default_refiner_payout_pct', '96.5', false, 'number', 'Fallback refiner payout %'],
            ['default_testing_fee_gbp', '0', false, 'number', 'Default XRF/acid testing & refining fee (£)'],
            ['alert_exclude_manual_review', '1', false, 'boolean', 'Block automated alerts for manual_review or plated-risk listings'],
            ['telegram_enabled', '1', false, 'boolean', 'Enable Telegram Bot alert dispatch'],
            ['telegram_bot_token', '', true, 'string', 'Telegram Bot API Token'],
            ['telegram_chat_id', '', false, 'string', 'Target Telegram Chat / Channel ID'],
            ['openai_enrichment_enabled', '0', false, 'boolean', 'Enable optional OpenAI extraction for ambiguous listings'],
            ['openai_model', 'gpt-4o-mini', false, 'string', 'OpenAI model ID'],
            ['openai_api_key', '', true, 'string', 'OpenAI API key'],
            ['whatsapp_enabled', '0', false, 'boolean', 'Optional WhatsApp Cloud API alerts'],
            ['whatsapp_access_token', '', true, 'string', 'WhatsApp Cloud API Bearer token'],
            ['whatsapp_phone_number_id', '', false, 'string', 'WhatsApp Phone Number ID'],
            ['whatsapp_recipient', '', false, 'string', 'WhatsApp recipient E.164 number'],
            ['twilio_enabled', '0', false, 'boolean', 'Optional Twilio SMS alerts'],
            ['twilio_account_sid', '', true, 'string', 'Twilio Account SID'],
            ['twilio_auth_token', '', true, 'string', 'Twilio Auth Token'],
            ['twilio_from_number', '', false, 'string', 'Twilio From number'],
            ['twilio_to_number', '', false, 'string', 'Twilio To number'],
        ];

        foreach ($defaults as [$k, $v, $sec, $type, $desc]) {
            Settings::set($k, $v, null, $sec, $type, $desc);
        }
    }

    private static function seedRefiners(): void
    {
        $r1 = Database::insert(
            'INSERT INTO refiners (name, code, is_default, is_active, notes) VALUES (?, ?, 1, 1, ?)',
            ['UK Bullion & Assay Refiners Ltd', 'uk_bullion_assay', 'Primary Birmingham Jewellery Quarter bullion refiner payout schedule.']
        );
        $r2 = Database::insert(
            'INSERT INTO refiners (name, code, is_default, is_active, notes) VALUES (?, ?, 0, 1, ?)',
            ['Hatton Garden Scrap Trade Desk', 'hatton_scrap', 'Same-day London trade counter payout schedule.']
        );

        $rules = [
            [$r1, 'XAU', '9ct',  95.50, 0.00],
            [$r1, 'XAU', '14ct', 96.50, 0.00],
            [$r1, 'XAU', '18ct', 97.20, 0.00],
            [$r1, 'XAU', '21ct', 97.50, 0.00],
            [$r1, 'XAU', '22ct', 98.00, 0.00],
            [$r1, 'XAU', '24ct', 98.50, 0.00],
            [$r1, 'XAG', 'ALL',  92.00, 0.00],
            [$r1, 'XPT', 'ALL',  93.50, 0.00],
            [$r1, 'XPD', 'ALL',  91.00, 0.00],

            [$r2, 'XAU', '9ct',  94.50, 5.00],
            [$r2, 'XAU', '14ct', 95.50, 5.00],
            [$r2, 'XAU', '18ct', 96.50, 5.00],
            [$r2, 'XAU', '21ct', 96.80, 5.00],
            [$r2, 'XAU', '22ct', 97.20, 5.00],
            [$r2, 'XAU', '24ct', 97.80, 5.00],
        ];

        foreach ($rules as [$rid, $metal, $carat, $pct, $fee]) {
            Database::execute(
                'INSERT INTO refiner_payout_rules (refiner_id, metal, carat, payout_pct, testing_fee_gbp) VALUES (?, ?, ?, ?, ?)',
                [$rid, $metal, $carat, $pct, $fee]
            );
        }
    }

    private static function seedSources(): void
    {
        $defaultTerms = json_encode([
            '9ct scrap gold', '9ct gold 375', '14ct gold 585', '18ct gold 750',
            '22ct gold 916', '24ct gold 999', 'gold sovereign coin', 'krugerrand gold',
        ]);

        $sources = [
            [
                'ebay_uk', 'eBay UK (Browse API)', 'https://www.ebay.co.uk/', 'UK',
                'official_api', 'approved', 1, $defaultTerms, 60, 0.00, 0.00,
                'Official eBay Buy Browse API (EBAY_GB). Requires Client ID/Secret; runs Simulator feed until keys are entered.',
            ],
            [
                'ebay_us', 'eBay US (Browse API)', 'https://www.ebay.com/', 'US',
                'official_api', 'approved', 1, json_encode(['14k gold chain', '18k gold scrap', 'krugerrand gold coin']), 60, 0.00, 0.00,
                'Official eBay Buy Browse API (EBAY_US) with automatic USD to GBP FX conversion.',
            ],
            [
                'partner_feed', 'Approved Partner Auction Feed (CSV/JSON)', 'https://localhost/gold-alert', 'UK',
                'partner_feed', 'approved', 1, json_encode(['auction lot', 'estate jewellery']), 120, 15.00, 20.00,
                'Direct authorised partner JSON/CSV catalogue uploader (supports buyer premium % and VAT on premium).',
            ],
            [
                'invaluable', 'Invaluable', 'https://www.invaluable.com/', 'GLOBAL',
                'partner_feed', 'partner_required', 0, $defaultTerms, 30, 22.00, 20.00,
                'Partner onboarding / software partner API approval required; not an open public API. Use Partner Feed import once onboarded.',
            ],
            [
                'the_saleroom', 'The Saleroom', 'https://www.the-saleroom.com/', 'UK',
                'candidate_restricted', 'pending_approval', 0, $defaultTerms, 20, 20.00, 20.00,
                'Candidate auction source. No general public API verified; request written API/data partnership before enabling.',
            ],
            [
                'easy_live_auction', 'Easy Live Auction', 'https://www.easyliveauction.com/', 'UK',
                'candidate_restricted', 'restricted_by_terms', 0, $defaultTerms, 15, 18.00, 20.00,
                'Site usage terms expressly prohibit systematic/automated collection without written consent. Scraping disabled.',
            ],
            [
                'liveauctioneers', 'LiveAuctioneers', 'https://www.liveauctioneers.com/', 'US',
                'candidate_restricted', 'restricted_by_terms', 0, $defaultTerms, 15, 22.00, 0.00,
                'Terms prohibit robots, spiders, scrapers and automated access without express written permission. Scraping disabled.',
            ],
            [
                'ebid', 'eBid', 'https://www.ebid.net/', 'UK',
                'candidate_restricted', 'pending_approval', 0, $defaultTerms, 20, 0.00, 0.00,
                'Potential marketplace source. Public API and automated collection permission unverified; awaiting written confirmation.',
            ],
            [
                'estatesales', 'EstateSales.net', 'https://www.estatesales.net/', 'US',
                'candidate_restricted', 'restricted_by_terms', 0, $defaultTerms, 15, 0.00, 0.00,
                'Published terms restrict automated tools and commercial collection. Do not scrape unless written authorisation obtained.',
            ],
            [
                'proxibid', 'Proxibid', 'https://www.proxibid.com/', 'US',
                'candidate_restricted', 'pending_approval', 0, $defaultTerms, 20, 18.00, 0.00,
                'Potential auction source. Request commercial integration/data agreement before activating.',
            ],
            [
                'bidspirit', 'BidSpirit', 'https://www.bidspirit.com/', 'GLOBAL',
                'candidate_restricted', 'pending_approval', 0, $defaultTerms, 20, 20.00, 20.00,
                'Potential auction source. Public API and automated access permission unverified; request written approval.',
            ],
            [
                'facebook_marketplace', 'Facebook Marketplace (Meta Partner API)', 'https://developers.facebook.com/docs/marketplace/partnerships/itemAPI/', 'UK',
                'candidate_restricted', 'partner_required', 0, $defaultTerms, 30, 0.00, 0.00,
                'Meta Graph / Marketplace Partner Item API requires partner eligibility approval; ordinary Marketplace scraping is excluded.',
            ],
        ];

        foreach ($sources as $s) {
            Database::execute(
                'INSERT INTO sources (code, name, website_url, country_site, integration_type, permission_status, is_enabled, search_terms_json, rate_limit_rpm, default_buyer_premium_pct, default_tax_pct, compliance_notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                $s
            );
        }
    }

    private static function seedRateHistory(): void
    {
        // Generate 24 smooth historical snapshots over the last 48 hours for realistic trend charts
        $xau = 2108.50;
        $xag = 24.40;
        $xpt = 779.00;
        $xpd = 812.00;
        $usd = 1.2720;
        $eur = 1.1895;

        for ($i = 24; $i >= 0; $i--) {
            $ts = date('Y-m-d H:i:s', time() - ($i * 7200));
            $xau += (mt_rand(-45, 52) / 10.0);
            $xag += (mt_rand(-18, 20) / 100.0);
            $xpt += (mt_rand(-30, 34) / 10.0);
            $xpd += (mt_rand(-35, 38) / 10.0);
            $usd += (mt_rand(-8, 8) / 10000.0);
            $eur += (mt_rand(-7, 7) / 10000.0);

            MetalsPricingService::storeSnapshot(
                'Simulator Feed',
                [
                    'xau_gbp_oz' => $xau,
                    'xag_gbp_oz' => $xag,
                    'xpt_gbp_oz' => $xpt,
                    'xpd_gbp_oz' => $xpd,
                    'gbp_usd' => $usd,
                    'gbp_eur' => $eur,
                ],
                true,
                'ok',
                null,
                null,
                $ts
            );
        }
    }

    private static function seedInitialListings(): void
    {
        SourceRegistry::runPollCycle(null, null, 'simulator');

        // Also seed 2 sample Partner Auction Feed lots to demonstrate buyer premium & VAT calculations
        $partnerSource = Database::fetchOne('SELECT * FROM sources WHERE code = "partner_feed"');
        if ($partnerSource) {
            ListingIngestionPipeline::ingestBatch($partnerSource, [
                [
                    'external_listing_id' => 'LOT-2026-441',
                    'lot_number' => '441',
                    'seller_or_house' => 'Regional Fine Art & Estate Auctioneers',
                    'title' => 'Lot 441: 18ct Gold Heavy Belcher Chain & Sovereign T-Bar, 32.4g',
                    'description' => 'Estate clearance lot: 18ct yellow gold belcher link chain with hallmarked 750 swivel clasp. Gross and net gold weight 32.4 grams. Hammer estimate £1,100.',
                    'listing_url' => 'https://localhost/gold-alert#lot-441',
                    'image_url' => 'assets/img/gold-chain.svg',
                    'category' => 'Auction Catalogue',
                    'availability_status' => 'active',
                    'native_currency' => 'GBP',
                    'ask_price_native' => 1120.00,
                    'shipping_native' => 15.00,
                    'buyer_premium_native' => 168.00, // 15%
                    'taxes_native' => 33.60, // 20% VAT on buyer premium
                    'explicit_carat' => '18ct',
                    'explicit_weight_g' => 32.40,
                ],
                [
                    'external_listing_id' => 'LOT-2026-488',
                    'lot_number' => '488',
                    'seller_or_house' => 'Mayfair Probate Auction Partners',
                    'title' => 'Lot 488: Mixed Tray of 9ct & 14ct Gold Rings & Brooches, 28.0g',
                    'description' => 'Probate estate tray containing mixed 9ct (375) and 14ct (585) items, several set with cameos and seed pearls. Total gross tray weight 28.0g.',
                    'listing_url' => 'https://localhost/gold-alert#lot-488',
                    'image_url' => 'assets/img/gold-ring.svg',
                    'category' => 'Auction Catalogue',
                    'availability_status' => 'active',
                    'native_currency' => 'GBP',
                    'ask_price_native' => 420.00,
                    'shipping_native' => 14.00,
                    'buyer_premium_native' => 63.00,
                    'taxes_native' => 12.60,
                ],
            ]);
        }
    }
}
