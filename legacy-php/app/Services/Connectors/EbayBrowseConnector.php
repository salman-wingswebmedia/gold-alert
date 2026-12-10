<?php
declare(strict_types=1);

namespace App\Services\Connectors;

use App\Core\Settings;

/**
 * Official eBay Buy Browse API Connector (EBAY_GB / EBAY_US)
 * Implements OAuth2 Client Credentials flow + item_summary/search + item details.
 * Automatically serves realistic Demo/Simulator batches when API keys are not yet configured.
 */
final class EbayBrowseConnector implements SourceConnectorInterface
{
    private string $marketplaceId;
    private string $sourceCode;

    public function __construct(string $sourceCode = 'ebay_uk', string $marketplaceId = 'EBAY_GB')
    {
        $this->sourceCode = $sourceCode;
        $this->marketplaceId = $marketplaceId;
    }

    public function code(): string
    {
        return $this->sourceCode;
    }

    public function fetchListings(array $source, array $searchTerms): array
    {
        $clientId = trim((string)Settings::get('ebay_client_id', ''));
        $clientSecret = trim((string)Settings::get('ebay_client_secret', ''));
        $env = (string)Settings::get('ebay_environment', 'sandbox');

        if ($clientId === '' || $clientSecret === '') {
            return [
                'listings' => $this->generateSimulatorListings(),
                'mode' => 'simulator',
                'rate_limit_remaining' => 5000,
                'warnings' => ['eBay Browse API credentials not configured; running Simulator Feed for ' . $this->marketplaceId],
            ];
        }

        $baseUrl = $env === 'production' ? 'https://api.ebay.com' : 'https://api.sandbox.ebay.com';
        $token = $this->fetchOAuthToken($baseUrl, $clientId, $clientSecret);
        $terms = !empty($searchTerms) ? array_slice($searchTerms, 0, 4) : ['9ct scrap gold', '18ct gold chain', 'gold sovereign coin'];

        $collected = [];
        $seenIds = [];
        $warnings = [];

        foreach ($terms as $query) {
            $url = $baseUrl . '/buy/browse/v1/item_summary/search?' . http_build_query([
                'q' => $query,
                'limit' => 20,
                'filter' => 'buyingOptions:{FIXED_PRICE|AUCTION}',
            ]);

            try {
                $resp = $this->httpJson('GET', $url, [
                    'Authorization: Bearer ' . $token,
                    'X-EBAY-C-MARKETPLACE-ID: ' . $this->marketplaceId,
                    'Accept: application/json',
                ]);
            } catch (\Throwable $e) {
                $warnings[] = "Query '{$query}' failed: " . $e->getMessage();
                continue;
            }

            foreach (($resp['itemSummaries'] ?? []) as $item) {
                $itemId = (string)($item['itemId'] ?? '');
                if ($itemId === '' || isset($seenIds[$itemId])) {
                    continue;
                }
                $seenIds[$itemId] = true;

                // Optionally retrieve full item description & localizedAspects for accuracy
                $detail = null;
                try {
                    $detail = $this->httpJson('GET', $baseUrl . '/buy/browse/v1/item/' . rawurlencode($itemId), [
                        'Authorization: Bearer ' . $token,
                        'X-EBAY-C-MARKETPLACE-ID: ' . $this->marketplaceId,
                    ]);
                } catch (\Throwable) {
                    $detail = null;
                }

                $collected[] = $this->normalizeEbayItem($item, $detail);
            }
        }

        return [
            'listings' => $collected,
            'mode' => 'live_api_' . $env,
            'rate_limit_remaining' => null,
            'warnings' => $warnings,
        ];
    }

    private function fetchOAuthToken(string $baseUrl, string $clientId, string $clientSecret): string
    {
        $ch = curl_init($baseUrl . '/identity/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret),
            ],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
                'scope' => 'https://api.ebay.com/oauth/api_scope',
            ]),
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code >= 400) {
            throw new \RuntimeException('eBay OAuth failed: ' . ($err ?: (string)$body));
        }
        $data = json_decode((string)$body, true);
        if (empty($data['access_token'])) {
            throw new \RuntimeException('Missing eBay access_token in OAuth response.');
        }
        return (string)$data['access_token'];
    }

    private function normalizeEbayItem(array $summary, ?array $detail): array
    {
        $src = $detail ?? $summary;
        $price = (float)($src['price']['value'] ?? ($summary['currentBidPrice']['value'] ?? 0));
        $curr = (string)($src['price']['currency'] ?? ($summary['currentBidPrice']['currency'] ?? ($this->marketplaceId === 'EBAY_US' ? 'USD' : 'GBP')));
        $ship = 0.0;
        if (!empty($src['shippingOptions'][0]['shippingCost']['value'])) {
            $ship = (float)$src['shippingOptions'][0]['shippingCost']['value'];
        }

        $explicitCarat = null;
        $explicitWeight = null;
        $aspectsText = [];
        foreach (($src['localizedAspects'] ?? []) as $aspect) {
            $name = strtolower((string)($aspect['name'] ?? ''));
            $val = (string)($aspect['value'] ?? '');
            $aspectsText[] = ($aspect['name'] ?? '') . ': ' . $val;
            if (str_contains($name, 'purity') || str_contains($name, 'karat') || str_contains($name, 'carat') || str_contains($name, 'fineness')) {
                $explicitCarat = $val;
            }
            if ((str_contains($name, 'weight') || str_contains($name, 'gram')) && preg_match('/(\d+(?:\.\d+)?)/', $val, $wm)) {
                $explicitWeight = (float)$wm[1];
            }
        }

        $desc = strip_tags((string)($detail['shortDescription'] ?? $detail['description'] ?? ''));
        if (!empty($aspectsText)) {
            $desc = trim($desc . "\nItem Specifics: " . implode(' | ', $aspectsText));
        }

        $extraImages = [];
        foreach (($src['additionalImages'] ?? []) as $img) {
            if (!empty($img['imageUrl'])) {
                $extraImages[] = $img['imageUrl'];
            }
        }

        $endDate = null;
        if (!empty($src['itemEndDate'])) {
            $ts = strtotime((string)$src['itemEndDate']);
            if ($ts) {
                $endDate = date('Y-m-d H:i:s', $ts);
            }
        }

        return [
            'external_listing_id' => (string)$summary['itemId'],
            'seller_or_house' => (string)($src['seller']['username'] ?? 'eBay Seller'),
            'title' => (string)($src['title'] ?? ''),
            'description' => $desc,
            'listing_url' => (string)($src['itemWebUrl'] ?? ''),
            'image_url' => (string)($src['image']['imageUrl'] ?? ''),
            'extra_images' => $extraImages,
            'category' => (string)($src['categoryPath'] ?? 'Fine Jewellery'),
            'availability_status' => 'active',
            'auction_end_time' => $endDate,
            'native_currency' => $curr,
            'ask_price_native' => $price,
            'shipping_native' => $ship,
            'buyer_premium_native' => 0.0,
            'taxes_native' => 0.0,
            'explicit_carat' => $explicitCarat,
            'explicit_weight_g' => $explicitWeight,
        ];
    }

    private function generateSimulatorListings(): array
    {
        if ($this->marketplaceId === 'EBAY_US') {
            return [
                [
                    'external_listing_id' => 'SIM-US-14K-ROPE-01',
                    'seller_or_house' => 'heritage_pawn_ny',
                    'title' => 'Solid 14k Yellow Gold Rope Chain Necklace 22" 18.4g Marked 585',
                    'description' => 'Estate find solid 14k yellow gold diamond-cut rope chain. Stamped 585 on clasp, acid & XRF tested solid 14k. Weight 18.4 grams on jeweller scale. No stones.',
                    'listing_url' => 'https://www.ebay.com/itm/000000000001',
                    'image_url' => 'assets/img/gold-chain.svg',
                    'category' => 'Chains & Necklaces',
                    'availability_status' => 'active',
                    'native_currency' => 'USD',
                    'ask_price_native' => 695.00,
                    'shipping_native' => 18.00,
                    'explicit_carat' => '14ct',
                    'explicit_weight_g' => 18.40,
                ],
                [
                    'external_listing_id' => 'SIM-US-KRUGER-02',
                    'seller_or_house' => 'midwest_estate_coins',
                    'title' => '1979 South Africa 1 oz Gold Krugerrand Coin 22k Bullion',
                    'description' => 'Genuine 1979 South African Krugerrand 1 troy ounce fine gold content (33.93g gross weight, 22ct / 916 gold).',
                    'listing_url' => 'https://www.ebay.com/itm/000000000002',
                    'image_url' => 'assets/img/gold-coin.svg',
                    'category' => 'Bullion Coins',
                    'availability_status' => 'active',
                    'native_currency' => 'USD',
                    'ask_price_native' => 2390.00,
                    'shipping_native' => 25.00,
                    'explicit_carat' => '22ct',
                    'explicit_weight_g' => 33.93,
                ],
            ];
        }

        // EBAY_GB simulated realistic feed (mix of profitable solid gold + safety test traps)
        return [
            [
                'external_listing_id' => 'SIM-UK-18CT-CURB-01',
                'seller_or_house' => 'birmingham_estate_clear',
                'title' => '18ct Yellow Gold Curb Bracelet Hallmarked 750 - 24.6g Solid',
                'description' => 'Heavy solid 18ct gold curb link bracelet with full Birmingham 750 hallmark and safety chain. Verified gross & net gold weight 24.6 grams. Clean scrap or wear.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000101',
                'image_url' => 'assets/img/gold-bangle.svg',
                'category' => 'Bracelets & Bangles',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 940.00,
                'shipping_native' => 8.50,
                'explicit_carat' => '18ct',
                'explicit_weight_g' => 24.60,
            ],
            [
                'external_listing_id' => 'SIM-UK-9CT-SCRAP-02',
                'seller_or_house' => 'yorkshire_jewels_uk',
                'title' => '9ct Gold Scrap Jewellery Job Lot Broken Chains Rings 375 Hallmark 31.2 grams',
                'description' => 'Job lot of broken and wearable 9ct solid gold chains, signet rings and a damaged locket. Every piece hallmarked 375. Total net gold weight 31.2g (all stones removed).',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000102',
                'image_url' => 'assets/img/gold-scrap.svg',
                'category' => 'Scrap Gold',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 610.00,
                'shipping_native' => 6.95,
                'explicit_carat' => '9ct',
                'explicit_weight_g' => 31.20,
            ],
            [
                'external_listing_id' => 'SIM-UK-SOVEREIGN-03',
                'seller_or_house' => 'chelsea_coin_cabinet',
                'title' => '1912 George V Full Gold Sovereign Coin 22ct 7.98g',
                'description' => '1912 London Mint Full Gold Sovereign. 22ct gold (916.7 fineness), gross weight 7.98g, fine gold 7.32g. Clean VF condition, unmounted.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000103',
                'image_url' => 'assets/img/gold-coin.svg',
                'category' => 'Gold Coins',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 395.00,
                'shipping_native' => 7.50,
                'explicit_carat' => '22ct',
                'explicit_weight_g' => 7.98,
            ],
            [
                'external_listing_id' => 'SIM-UK-22CT-BANGLE-04',
                'seller_or_house' => 'leicester_bullion_loft',
                'title' => '22ct Indian Gold Kara Bangle Stamped 916 - 19.5g',
                'description' => 'Traditional solid 22ct gold bangle hallmarked 916. Total weight 19.5 grams, plain polished finish without stones.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000104',
                'image_url' => 'assets/img/gold-bangle.svg',
                'category' => 'Bangles',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 995.00,
                'shipping_native' => 9.00,
            ],
            [
                'external_listing_id' => 'SIM-UK-PLATED-TRAP-05',
                'seller_or_house' => 'fashion_chains_direct',
                'title' => '18ct Gold Heavy Curb Chain 52g Luxury Finish',
                'description' => 'Chunky mens curb chain 52g weight. Stamped 18k GP (heavy gold plated over jewellers brass core). Looks identical to solid gold.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000105',
                'image_url' => 'assets/img/gold-chain.svg',
                'category' => 'Chains',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 85.00,
                'shipping_native' => 4.99,
            ],
            [
                'external_listing_id' => 'SIM-UK-GEMSTONE-RING-06',
                'seller_or_house' => 'cotswold_antiques',
                'title' => '18ct Gold Sapphire & Diamond Cluster Ring 750 Hallmark 6.8g',
                'description' => 'Antique 18ct gold ring set with central blue sapphire and surround of old-cut diamonds. Gross weight 6.8 grams including stones.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000106',
                'image_url' => 'assets/img/gold-ring.svg',
                'category' => 'Rings',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 210.00,
                'shipping_native' => 7.50,
            ],
            [
                'external_listing_id' => 'SIM-UK-MISSING-WT-07',
                'seller_or_house' => 'cornwall_estate_finds',
                'title' => '14ct Gold Vintage Figaro Necklace Estate Find',
                'description' => 'Nice vintage 14k (585) yellow gold necklace 18 inches long, inherited estate item, no scales available to weigh.',
                'listing_url' => 'https://www.ebay.co.uk/itm/000000000107',
                'image_url' => 'assets/img/gold-chain.svg',
                'category' => 'Necklaces',
                'availability_status' => 'active',
                'native_currency' => 'GBP',
                'ask_price_native' => 195.00,
                'shipping_native' => 5.00,
            ],
        ];
    }

    private function httpJson(string $method, string $url, array $headers = []): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code >= 400) {
            throw new \RuntimeException($err !== '' ? $err : "eBay HTTP {$code}");
        }
        $decoded = json_decode((string)$body, true);
        return is_array($decoded) ? $decoded : [];
    }
}
