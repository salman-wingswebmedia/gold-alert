<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Module A Parser & Risk Control Engine
 * Extracts stated carat/fineness, gross & net gold weights, detects plated/filled/non-solid items,
 * flags gemstone/non-gold components, preserves evidence snippets, and assigns data confidence.
 */
final class PurityWeightParser
{
    private const PURITY_PATTERNS = [
        '24ct' => ['fineness' => '999', 'fraction' => 1.00000, 'regex' => '/\b(?:24\s*(?:ct|k|kt|karat|carat)|999(?:\.9)?\s*(?:gold|fine|au)?|fine\s+gold)\b/i'],
        '22ct' => ['fineness' => '916', 'fraction' => 0.91667, 'regex' => '/\b(?:22\s*(?:ct|k|kt|karat|carat)|916\s*(?:gold|hallmark|assay)?)\b/i'],
        '21ct' => ['fineness' => '875', 'fraction' => 0.87500, 'regex' => '/\b(?:21\s*(?:ct|k|kt|karat|carat)|875\s*(?:gold|hallmark)?)\b/i'],
        '18ct' => ['fineness' => '750', 'fraction' => 0.75000, 'regex' => '/\b(?:18\s*(?:ct|k|kt|karat|carat)|750\s*(?:gold|hallmark|assay)?)\b/i'],
        '14ct' => ['fineness' => '585', 'fraction' => 0.58500, 'regex' => '/\b(?:14\s*(?:ct|k|kt|karat|carat)|585\s*(?:gold|hallmark|assay)?)\b/i'],
        '9ct'  => ['fineness' => '375', 'fraction' => 0.37500, 'regex' => '/\b(?:9\s*(?:ct|k|kt|karat|carat)|375\s*(?:gold|hallmark|assay)?)\b/i'],
    ];

    private const PLATED_PATTERNS = [
        'gold plated' => '/\bgold[\s\-]*plated\b/i',
        'gold filled' => '/\bgold[\s\-]*filled\b/i',
        'rolled gold' => '/\brolled[\s\-]*gold\b/i',
        'vermeil'     => '/\bvermeil\b/i',
        'GP mark'     => '/\b(?:9|10|14|18|22|24)?\s*(?:ct|k)?\s*g\.?p\.?\b/i',
        'GF mark'     => '/\b(?:1\/(?:10|20)\s*)?(?:9|10|12|14|18)?\s*(?:ct|k)?\s*g\.?f\.?\b/i',
        'RG mark'     => '/\b(?:9|14|18)?\s*(?:ct|k)?\s*r\.?g\.?\b/i',
        'HGE/GEP'     => '/\b(?:h\.?g\.?e\.?|g\.?e\.?p\.?|heavy\s+gold\s+electroplate)\b/i',
        'gold tone'   => '/\bgold[\s\-]*(?:tone|colour|color|finish|wash|clad|overlay|layered|bonded)\b/i',
        'plated/base' => '/\b(?:plated|silver\s+gilt|brass\s+core|stainless\s+steel|base\s+metal|costume)\b/i',
    ];

    private const NON_GOLD_PATTERNS = [
        'gemstone' => '/\b(?:diamond(?!\s*-?\s*cut)s?|sapphire|ruby|emerald|opal|pearl|amethyst|topaz|garnet|aquamarine|tanzanite|peridot|tourmaline|cz|cubic\s+zirconia|turquoise|onyx|cameo|jade|coral)\b/i',
        'watch/mech' => '/\b(?:watch|movement|quartz|mechanical|calibre|battery|spring\s+ring\s+steel|steel\s+pin)\b/i',
    ];

    /**
     * @param array $rawListing Keys: title, description, explicit_carat, explicit_weight_g, explicit_net_weight_g, stone_deduction_g
     */
    public static function parse(array $rawListing): array
    {
        $title = trim((string)($rawListing['title'] ?? ''));
        $desc = trim((string)($rawListing['description'] ?? ''));
        $combined = $title . "\n" . $desc;

        $reviewReasons = [];
        $platedFlags = [];
        $nonGoldFlags = [];

        // 1. Check plated / filled / rolled-gold exclusion risks
        foreach (self::PLATED_PATTERNS as $label => $regex) {
            if (preg_match($regex, $combined, $m)) {
                $platedFlags[] = $label . ' ("' . trim($m[0]) . '")';
            }
        }
        $isPlatedSuspect = !empty($platedFlags);
        if ($isPlatedSuspect) {
            $reviewReasons[] = 'Plated/filled/non-solid gold terminology detected: ' . implode(', ', $platedFlags);
        }

        // 2. Check gemstone / watch / non-gold components
        foreach (self::NON_GOLD_PATTERNS as $label => $regex) {
            if (preg_match_all($regex, $combined, $matches)) {
                $unique = array_unique(array_map('strtolower', $matches[0]));
                $nonGoldFlags = array_merge($nonGoldFlags, $unique);
            }
        }
        $nonGoldFlags = array_values(array_unique($nonGoldFlags));
        $hasNonGold = !empty($nonGoldFlags);

        // 3. Extract Purity / Carat
        $statedCarat = null;
        $finenessMark = null;
        $purityFraction = null;
        $puritySource = null;
        $purityEvidence = null;

        if (!empty($rawListing['explicit_carat'])) {
            $norm = self::normalizeCarat((string)$rawListing['explicit_carat']);
            if ($norm !== null) {
                $statedCarat = $norm['carat'];
                $finenessMark = $norm['fineness'];
                $purityFraction = $norm['fraction'];
                $puritySource = 'explicit';
                $purityEvidence = 'Structured attribute: ' . $rawListing['explicit_carat'];
            }
        }

        $descMatches = self::findPurityMatches($desc);
        $titleMatches = self::findPurityMatches($title);

        if ($statedCarat === null) {
            if (count($descMatches) === 1) {
                $match = $descMatches[0];
                $statedCarat = $match['carat'];
                $finenessMark = $match['fineness'];
                $purityFraction = $match['fraction'];
                $puritySource = 'parsed';
                $purityEvidence = 'Description: "' . $match['snippet'] . '"';
            } elseif (count($descMatches) > 1) {
                $distinct = array_unique(array_column($descMatches, 'carat'));
                if (count($distinct) === 1) {
                    $match = $descMatches[0];
                    $statedCarat = $match['carat'];
                    $finenessMark = $match['fineness'];
                    $purityFraction = $match['fraction'];
                    $puritySource = 'parsed';
                    $purityEvidence = 'Description (consistent): "' . $match['snippet'] . '"';
                } else {
                    $reviewReasons[] = 'Conflicting purities mentioned in description (' . implode(' vs ', $distinct) . ')';
                    $purityEvidence = 'Conflict: ' . implode(', ', $distinct);
                }
            } elseif (count($titleMatches) >= 1) {
                // Proposal Rule 3.3: avoid treating a title keyword as proof of purity!
                $match = $titleMatches[0];
                $statedCarat = $match['carat'];
                $finenessMark = $match['fineness'];
                $purityFraction = $match['fraction'];
                $puritySource = 'title_only';
                $purityEvidence = 'Title only (unverified in description): "' . $match['snippet'] . '"';
                $reviewReasons[] = 'Purity found in title only; verify hallmark in description/photos';
            }
        }

        // Coin purity hints (only when solid coin indicated and not conflicting)
        if ($statedCarat === null && preg_match('/\b(?:sovereign|krugerrand)\b/i', $combined, $cm)) {
            $statedCarat = '22ct';
            $finenessMark = '916';
            $purityFraction = 0.91667;
            $puritySource = 'title_only';
            $purityEvidence = 'Coin keyword "' . $cm[0] . '" (22ct standard — verify authenticity)';
            $reviewReasons[] = 'Coin purity inferred from keyword "' . $cm[0] . '"; verify authentic coin vs mount/replica';
        }

        if ($statedCarat === null) {
            $reviewReasons[] = 'No verifiable carat or fineness hallmark found';
        }

        // 4. Extract Gross & Net Gold Weight (grams)
        $grossWeightG = null;
        $stoneDeductionG = isset($rawListing['stone_deduction_g']) ? max(0.0, (float)$rawListing['stone_deduction_g']) : 0.0;
        $netWeightG = null;
        $weightSource = null;
        $weightEvidence = null;

        if (!empty($rawListing['explicit_net_weight_g']) && (float)$rawListing['explicit_net_weight_g'] > 0) {
            $netWeightG = round((float)$rawListing['explicit_net_weight_g'], 3);
            $grossWeightG = !empty($rawListing['explicit_weight_g']) ? round((float)$rawListing['explicit_weight_g'], 3) : $netWeightG;
            $weightSource = 'explicit';
            $weightEvidence = 'Structured net gold weight: ' . $netWeightG . 'g';
        } elseif (!empty($rawListing['explicit_weight_g']) && (float)$rawListing['explicit_weight_g'] > 0) {
            $grossWeightG = round((float)$rawListing['explicit_weight_g'], 3);
            $weightSource = 'explicit';
            $weightEvidence = 'Structured gross weight: ' . $grossWeightG . 'g';
        } else {
            // Prefer weight from description first, then title
            $wDesc = self::extractWeightFromText($desc);
            $wTitle = self::extractWeightFromText($title);
            if ($wDesc !== null) {
                $grossWeightG = $wDesc['grams'];
                $weightSource = 'parsed';
                $weightEvidence = 'Description: "' . $wDesc['snippet'] . '"';
            } elseif ($wTitle !== null) {
                $grossWeightG = $wTitle['grams'];
                $weightSource = 'parsed';
                $weightEvidence = 'Title: "' . $wTitle['snippet'] . '"';
            }
        }

        // Check explicit net weight statement in text like "net gold weight 12.4g" or "excluding stones 8.2g"
        if ($netWeightG === null && preg_match('/(?:net\s+(?:gold\s+)?weight|excluding\s+stones|gold\s+only)\s*[:\-]?\s*(\d+(?:\.\d+)?)\s*(?:g|gr|grams?)\b/i', $combined, $nm)) {
            $netWeightG = round((float)$nm[1], 3);
            $weightEvidence = ($weightEvidence ? $weightEvidence . ' | ' : '') . 'Net statement: "' . trim($nm[0]) . '"';
        }

        if ($netWeightG === null && $grossWeightG !== null) {
            $netWeightG = max(0.0, round($grossWeightG - $stoneDeductionG, 3));
        }

        if ($grossWeightG === null && $netWeightG === null) {
            $reviewReasons[] = 'Gold weight in grams not found in listing';
        }

        if ($hasNonGold && $stoneDeductionG <= 0.0 && empty($rawListing['explicit_net_weight_g'])) {
            $reviewReasons[] = 'Non-gold components (' . implode(', ', array_slice($nonGoldFlags, 0, 4)) . ') detected; net gold weight requires manual verification';
        }

        // 5. Optional OpenAI enrichment if configured & missing/uncertain attributes
        $aiUsed = false;
        if (
            ($grossWeightG === null || $statedCarat === null)
            && Settings::get('openai_enrichment_enabled', false)
            && trim((string)Settings::get('openai_api_key', '')) !== ''
        ) {
            $ai = self::enrichWithOpenAI($title, $desc);
            if ($ai !== null) {
                $aiUsed = true;
                if ($statedCarat === null && !empty($ai['carat'])) {
                    $norm = self::normalizeCarat((string)$ai['carat']);
                    if ($norm) {
                        $statedCarat = $norm['carat'];
                        $finenessMark = $norm['fineness'];
                        $purityFraction = $norm['fraction'];
                        $puritySource = 'ai_inferred';
                        $purityEvidence = 'OpenAI inferred: ' . ($ai['reason'] ?? $norm['carat']);
                    }
                }
                if ($grossWeightG === null && !empty($ai['net_weight_g']) && (float)$ai['net_weight_g'] > 0) {
                    $grossWeightG = round((float)$ai['net_weight_g'], 3);
                    $netWeightG = $grossWeightG;
                    $weightSource = 'ai_inferred';
                    $weightEvidence = 'OpenAI inferred: ' . $netWeightG . 'g';
                }
                if (!empty($ai['is_plated'])) {
                    $isPlatedSuspect = true;
                    $platedFlags[] = 'OpenAI flagged plated/non-solid';
                    $reviewReasons[] = 'OpenAI flagged item as potentially plated or non-solid';
                }
            }
        }

        // 6. Assign Final Confidence Status & Score
        $confidenceStatus = 'manual_review';
        $confidenceScore = 25;

        if (!$isPlatedSuspect && $statedCarat !== null && $netWeightG !== null && $netWeightG > 0) {
            $hasSevereReviewBlock = !empty(array_filter($reviewReasons, static fn($r) =>
                str_contains($r, 'Conflicting')
                || str_contains($r, 'Non-gold components')
                || str_contains($r, 'title only')
                || str_contains($r, 'Coin purity inferred')
            ));

            if (!$hasSevereReviewBlock) {
                if ($puritySource === 'explicit' && $weightSource === 'explicit') {
                    $confidenceStatus = 'explicit';
                    $confidenceScore = 96;
                } elseif ($aiUsed || $puritySource === 'ai_inferred' || $weightSource === 'ai_inferred') {
                    $confidenceStatus = 'ai_inferred';
                    $confidenceScore = 72;
                } else {
                    $confidenceStatus = 'parsed';
                    $confidenceScore = 84;
                }
            } else {
                $confidenceStatus = 'manual_review';
                $confidenceScore = 48;
            }
        } elseif ($isPlatedSuspect) {
            $confidenceStatus = 'manual_review';
            $confidenceScore = 10;
        }

        return [
            'stated_carat' => $statedCarat,
            'fineness_mark' => $finenessMark,
            'purity_fraction' => $purityFraction,
            'gross_weight_g' => $grossWeightG,
            'stone_deduction_g' => $stoneDeductionG,
            'net_gold_weight_g' => $netWeightG,
            'purity_evidence' => $purityEvidence,
            'weight_evidence' => $weightEvidence,
            'confidence_status' => $confidenceStatus,
            'confidence_score' => $confidenceScore,
            'is_plated_suspect' => $isPlatedSuspect,
            'plated_flags' => $platedFlags,
            'has_non_gold_components' => $hasNonGold,
            'non_gold_flags' => $nonGoldFlags,
            'review_reasons' => array_values(array_unique($reviewReasons)),
        ];
    }

    public static function normalizeCarat(string $input): ?array
    {
        $clean = strtolower(trim($input));
        $map = [
            '9ct' => ['9ct', '375', 0.37500], '9k' => ['9ct', '375', 0.37500], '9kt' => ['9ct', '375', 0.37500], '375' => ['9ct', '375', 0.37500],
            '14ct' => ['14ct', '585', 0.58500], '14k' => ['14ct', '585', 0.58500], '14kt' => ['14ct', '585', 0.58500], '585' => ['14ct', '585', 0.58500],
            '18ct' => ['18ct', '750', 0.75000], '18k' => ['18ct', '750', 0.75000], '18kt' => ['18ct', '750', 0.75000], '750' => ['18ct', '750', 0.75000],
            '21ct' => ['21ct', '875', 0.87500], '21k' => ['21ct', '875', 0.87500], '21kt' => ['21ct', '875', 0.87500], '875' => ['21ct', '875', 0.87500],
            '22ct' => ['22ct', '916', 0.91667], '22k' => ['22ct', '916', 0.91667], '22kt' => ['22ct', '916', 0.91667], '916' => ['22ct', '916', 0.91667],
            '24ct' => ['24ct', '999', 1.00000], '24k' => ['24ct', '999', 1.00000], '24kt' => ['24ct', '999', 1.00000], '999' => ['24ct', '999', 1.00000],
        ];
        if (isset($map[$clean])) {
            return ['carat' => $map[$clean][0], 'fineness' => $map[$clean][1], 'fraction' => $map[$clean][2]];
        }
        foreach (self::PURITY_PATTERNS as $carat => $spec) {
            if (preg_match($spec['regex'], $input)) {
                return ['carat' => $carat, 'fineness' => $spec['fineness'], 'fraction' => $spec['fraction']];
            }
        }
        return null;
    }

    private static function findPurityMatches(string $text): array
    {
        $found = [];
        if ($text === '') {
            return $found;
        }
        foreach (self::PURITY_PATTERNS as $carat => $spec) {
            if (preg_match($spec['regex'], $text, $m, PREG_OFFSET_CAPTURE)) {
                $offset = (int)$m[0][1];
                $start = max(0, $offset - 20);
                $snippet = trim(preg_replace('/\s+/', ' ', substr($text, $start, 65)) ?? '');
                $found[] = [
                    'carat' => $carat,
                    'fineness' => $spec['fineness'],
                    'fraction' => $spec['fraction'],
                    'snippet' => $snippet,
                ];
            }
        }
        return $found;
    }

    private static function extractWeightFromText(string $text): ?array
    {
        if ($text === '') {
            return null;
        }

        // Priority 1: Grams (exclude obvious non-gold context like "2g shipping")
        if (preg_match_all('/(?:approx\.?\s*|weight[:\s]*)?(\d{1,4}(?:\.\d{1,3})?)\s*(?:g|gr|gram|grams|gm|gms)\b/i', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $idx => $full) {
                $val = (float)$matches[1][$idx][0];
                if ($val >= 0.3 && $val <= 2000.0) {
                    $offset = (int)$full[1];
                    $snippet = trim(preg_replace('/\s+/', ' ', substr($text, max(0, $offset - 18), 55)) ?? '');
                    return ['grams' => round($val, 3), 'snippet' => $snippet];
                }
            }
        }

        // Priority 2: Pennyweights (dwt)
        if (preg_match('/(\d{1,4}(?:\.\d{1,3})?)\s*dwt\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            $grams = round((float)$m[1][0] * 1.55517384, 3);
            if ($grams >= 0.3 && $grams <= 2000.0) {
                return ['grams' => $grams, 'snippet' => trim($m[0][0]) . ' (converted to ' . $grams . 'g)'];
            }
        }

        // Priority 3: Troy ounces
        if (preg_match('/(\d{1,3}(?:\.\d{1,3})?)\s*(?:ozt|oz\s*t|troy\s*oz)\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            $grams = round((float)$m[1][0] * MetalsPricingService::TROY_OZ_GRAMS, 3);
            if ($grams >= 0.3 && $grams <= 2000.0) {
                return ['grams' => $grams, 'snippet' => trim($m[0][0]) . ' (converted to ' . $grams . 'g)'];
            }
        }

        return null;
    }

    private static function enrichWithOpenAI(string $title, string $description): ?array
    {
        $apiKey = trim((string)Settings::get('openai_api_key', ''));
        if ($apiKey === '' || !function_exists('curl_init')) {
            return null;
        }

        $model = (string)Settings::get('openai_model', 'gpt-4o-mini');
        $prompt = "Extract gold bullion/jewellery metrics from this marketplace listing. Return strict JSON with keys: carat (9ct|14ct|18ct|21ct|22ct|24ct|null), net_weight_g (number|null), is_plated (boolean), reason (short string).\nTitle: {$title}\nDescription: " . substr($description, 0, 1200);

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => 'You are a precious metals assay parser. Never guess weight or purity if absent; return null.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.1,
            ]),
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false || $code >= 400) {
            return null;
        }
        $data = json_decode((string)$resp, true);
        $content = $data['choices'][0]['message']['content'] ?? '';
        $parsed = json_decode((string)$content, true);
        return is_array($parsed) ? $parsed : null;
    }
}
