<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class HerbalVisionService
{
    public function identifyPlant(string $imagePath, array $knownSpecies = [], array $extraImagePaths = []): array
    {
        if (!file_exists($imagePath)) {
            throw new RuntimeException('File gambar tidak ditemukan di server.');
        }

        $geminiKeys = $this->resolveGeminiKeys();
        if (empty($geminiKeys)) {
            throw new RuntimeException('GEMINI_API_KEYS atau GEMINI_API_KEY belum diisi pada environment.');
        }

        $optimized = $this->prepareOptimizedImage($imagePath);
        $base64Image = $optimized['data'];
        $mimeType = $optimized['mime_type'];
        $rawBytes = $optimized['bytes'];

        $extraOptimized = [];
        foreach (array_slice($extraImagePaths, 0, 2) as $extraPath) {
            if (is_string($extraPath) && file_exists($extraPath)) {
                try {
                    $extraOptimized[] = $this->prepareOptimizedImage($extraPath);
                } catch (\Throwable) {
                    // Lewati foto tambahan jika gagal dibaca
                }
            }
        }

        $plantNetKeys = $this->resolvePlantNetKeys();
        $engineTag = empty($plantNetKeys) ? 'gemini_only_s1s2' : 'hybrid_pn_gemini_s1s2';

        $hashSeed = $base64Image . '_' . $engineTag;
        if (!empty($extraOptimized)) {
            $extraHashPart = implode('_', array_map(fn ($e) => substr(hash('sha256', $e['data']), 0, 16), $extraOptimized));
            $hashSeed = $base64Image . '_' . $extraHashPart . '_' . $engineTag;
        }
        $normalizedHash = hash('sha256', $hashSeed);
        $cacheKey = "herbal_vision_pool_v66_{$normalizedHash}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['detected_plants'])) {
            return $cached;
        }

        // Penilai independen #1: Pl@ntNet pada foto utuh (+ sudut tambahan bila ada)
        $plantNetCandidates = [];
        if (!empty($plantNetKeys)) {
            $plantNetCandidates = $this->queryPlantNetCandidates($rawBytes, $mimeType, $plantNetKeys, $extraOptimized);
        }

        // Penilai independen #2: Gemini Stage-1 (visual murni, TANPA bias katalog & TANPA bocoran Pl@ntNet)
        $imageParts = [
            [
                'inline_data' => [
                    'mime_type' => $mimeType,
                    'data' => $base64Image,
                ],
            ],
        ];
        foreach ($extraOptimized as $item) {
            $imageParts[] = [
                'inline_data' => [
                    'mime_type' => $item['mime_type'],
                    'data' => $item['data'],
                ],
            ];
        }

        $stage1 = $this->runStage1VisualCandidates($imageParts, $geminiKeys);
        $parsedS1 = $stage1['parsed'];

        if ($parsedS1 === null) {
            if (!empty($plantNetCandidates)) {
                $pnFallback = $this->buildPlantNetFallbackResponse($plantNetCandidates);
                if ($pnFallback !== null) {
                    $pnFallback = $this->applyBotanicalGuardrails($pnFallback, $plantNetCandidates);
                    $top3Fb = [];
                    $hasToxicFb = false;
                    foreach (array_slice($plantNetCandidates, 0, 3) as $cand) {
                        $cSci = trim((string) ($cand['scientific_name'] ?? ''));
                        if ($cSci === '') {
                            continue;
                        }
                        $cTox = $this->isKnownToxicSpecies($cSci);
                        if ($cTox) {
                            $hasToxicFb = true;
                        }
                        $top3Fb[] = [
                            'name' => $this->formatCandidateDisplayName($cSci, $cand['common_names'] ?? []),
                            'scientific_name' => $cSci,
                            'confidence' => (int) round((float) ($cand['score_percent'] ?? 0)),
                            'is_toxic' => $cTox,
                            'source' => 'plantnet',
                            'reason' => 'Kandidat pencocokan sementara Pl@ntNet.',
                        ];
                    }
                    $pnFallback['top_3'] = $top3Fb;
                    $pnFallback['has_toxic_lookalike'] = $hasToxicFb;
                    if (!empty($top3Fb) && empty($pnFallback['detected_plants'])) {
                        $cList = array_map(
                            fn ($t) => strcasecmp($t['name'], $t['scientific_name']) === 0 ? "{$t['scientific_name']}, {$t['confidence']}%" : "{$t['name']} ({$t['scientific_name']}, {$t['confidence']}%)",
                            $top3Fb
                        );
                        $pnFallback['rejection_reason'] = 'Layanan analisis mendalam sedang sibuk. Kandidat sementara Pl@ntNet: '
                            . implode('; ', $cList) . '. '
                            . ($hasToxicFb ? 'PERINGATAN KEAMANAN: Salah satu kandidat berpotensi BERACUN, jangan dikonsumsi. ' : '')
                            . 'Silakan coba pindai ulang beberapa saat lagi atau sertakan foto batang, bunga, maupun buah.';
                    }
                    return $pnFallback;
                }
            }

            $lastStatus = (int) ($stage1['lastStatus'] ?? 0);
            $lastApiMessage = (string) ($stage1['lastApiMessage'] ?? 'Layanan analisis sedang sibuk.');
            if (in_array($lastStatus, [429, 503], true)) {
                throw new RuntimeException('Seluruh jalur analisis sedang padat sesaat. Silakan tekan Identifikasi Spesimen kembali.');
            }
            throw new RuntimeException("Gagal menganalisis spesimen ({$lastStatus}): {$lastApiMessage}");
        }

        $isPlant = (bool) ($parsedS1['is_plant'] ?? false);
        $isCooked = (bool) ($parsedS1['is_cooked_or_processed_food'] ?? false);
        $specimens = is_array($parsedS1['specimens'] ?? null) ? array_values(array_slice($parsedS1['specimens'], 0, 5)) : [];

        if (empty($specimens) && !empty($parsedS1['candidates']) && is_array($parsedS1['candidates'])) {
            $specimens = [[
                'box_2d' => [100, 100, 900, 900],
                'observed_traits' => trim((string) ($parsedS1['observed_traits'] ?? '')),
                'candidates' => $parsedS1['candidates'],
            ]];
        }

        if (!$isPlant || $isCooked || empty($specimens)) {
            $reasonEmpty = trim((string) ($parsedS1['rejection_reason'] ?? ''));
            $top3Empty = [];
            $hasToxEmpty = false;
            if ($isPlant && !$isCooked && empty($specimens) && !empty($plantNetCandidates)) {
                foreach (array_slice($plantNetCandidates, 0, 3) as $cand) {
                    $cSci = trim((string) ($cand['scientific_name'] ?? ''));
                    if ($cSci === '') continue;
                    $cTox = $this->isKnownToxicSpecies($cSci);
                    if ($cTox) $hasToxEmpty = true;
                    $top3Empty[] = [
                        'name' => $this->formatCandidateDisplayName($cSci, $cand['common_names'] ?? []),
                        'scientific_name' => $cSci,
                        'confidence' => (int) round((float) ($cand['score_percent'] ?? 0)),
                        'is_toxic' => $cTox,
                        'source' => 'plantnet',
                        'reason' => 'Kandidat pembanding Pl@ntNet.',
                    ];
                }
                if ($reasonEmpty === '' && !empty($top3Empty)) {
                    $cStr = array_map(fn ($t) => strcasecmp($t['name'], $t['scientific_name']) === 0 ? "{$t['scientific_name']}, {$t['confidence']}%" : "{$t['name']} ({$t['scientific_name']}, {$t['confidence']}%)", $top3Empty);
                    $reasonEmpty = 'Kandidat sementara Pl@ntNet: ' . implode('; ', $cStr) . '. ' . ($hasToxEmpty ? 'PERINGATAN KEAMANAN: Salah satu kandidat berpotensi BERACUN, jangan dikonsumsi. ' : '') . 'Sertakan foto tangkai, batang, bunga, atau buah agar lebih pasti.';
                }
            }
            if ($isPlant && !$isCooked && $reasonEmpty === '') {
                $reasonEmpty = 'Struktur tanaman belum terbaca jelas. Silakan foto ulang lebih dekat dengan cahaya terang menyertakan batang, tangkai, bunga, atau buah.';
            }
            return [
                'is_plant' => $isPlant,
                'is_cooked_or_processed_food' => $isCooked,
                'rejection_reason' => $reasonEmpty,
                'observed_traits' => null,
                'has_toxic_lookalike' => $hasToxEmpty,
                'top_3' => $top3Empty,
                'detected_plants' => [],
            ];
        }

        // Untuk multi-spesimen (>1), potong tiap box_2d dan verifikasi paralel ke Pl@ntNet
        if (!empty($plantNetKeys) && count($specimens) > 1) {
            $wrapped = $this->verifyMultiCropsWithPlantNet($rawBytes, ['detected_plants' => $specimens], $plantNetKeys);
            $specimens = $wrapped['detected_plants'] ?? $specimens;
        }

        // Gerbang Konsensus & Abstention Matematis per spesimen
        $totalSpecs = count($specimens);
        $accepted = [];
        $seenAcceptedBin = [];
        $rejectedReasons = [];
        $mergedTop3 = [];
        $traitsList = [];
        $anyToxicLookalike = false;

        $tieBreakerCalls = 0;
        foreach ($specimens as $idx => $spec) {
            $cropCands = is_array($spec['_pn_crop_candidates'] ?? null) ? $spec['_pn_crop_candidates'] : null;
            if ($cropCands !== null && !empty($cropCands)) {
                $plantPn = $cropCands;
            } elseif ($totalSpecs === 1) {
                $plantPn = $plantNetCandidates;
            } else {
                $box = $spec['box_2d'] ?? null;
                $coversFrame = is_array($box) && count($box) >= 4
                    && ((int) $box[2] - (int) $box[0]) > 850
                    && ((int) $box[3] - (int) $box[1]) > 850;
                $plantPn = ($idx === 0 && $coversFrame) ? $plantNetCandidates : [];
            }

            $decision = $this->evaluateSpecimenConsensus($spec, $plantPn);
            if (!empty($decision['needs_tiebreaker']) && $tieBreakerCalls < 2) {
                $tieBreakerCalls++;
                $decision = $this->runVisualTieBreaker(
                    $imageParts,
                    $rawBytes,
                    $totalSpecs,
                    $decision,
                    $stage1['rotatedKeys'],
                    $stage1['models'],
                    $stage1['workingModel']
                );
            }
            if ($decision['observed_traits'] !== '') {
                $traitsList[] = $decision['observed_traits'];
            }
            if ($decision['has_toxic_lookalike']) {
                $anyToxicLookalike = true;
            }

            if ($decision['accepted'] && is_array($decision['chosen'])) {
                $bin = $decision['chosen']['canonical_binomial'];
                if (!isset($seenAcceptedBin[$bin])) {
                    $seenAcceptedBin[$bin] = true;
                    $accepted[] = $decision['chosen'];
                } elseif (
                    isset($seenAcceptedBin[$bin])
                ) {
                    foreach ($accepted as $aIdx => $existing) {
                        if ($existing['canonical_binomial'] === $bin && $decision['chosen']['confidence'] > $existing['confidence']) {
                            $accepted[$aIdx] = $decision['chosen'];
                        }
                    }
                }
            } else {
                if ($decision['reason'] !== '') {
                    $rejectedReasons[] = $decision['reason'];
                }
                foreach ($decision['top_3'] as $candItem) {
                    $mergedTop3[] = $candItem;
                }
            }
        }

        // Deduplikasi & rapikan top_3 kandidat pembanding
        $dedupTop3 = [];
        $seenTop3 = [];
        foreach ($mergedTop3 as $item) {
            $k = $this->normalizeSpeciesSynonym($this->canonicalScientificName((string) ($item['scientific_name'] ?? '')));
            if ($k === '' || isset($seenTop3[$k])) {
                continue;
            }
            $seenTop3[$k] = true;
            $dedupTop3[] = $item;
        }
        usort($dedupTop3, fn ($a, $b) => ((int) ($b['confidence'] ?? 0)) <=> ((int) ($a['confidence'] ?? 0)));
        $dedupTop3 = array_slice($dedupTop3, 0, 3);

        // Jika tidak ada satupun spesimen lolos gerbang -> TAHAN / AMBIGU (jangan kotori TiDB!)
        if (empty($accepted)) {
            $toxicNames = [];
            foreach ($dedupTop3 as $item) {
                if (!empty($item['is_toxic'])) {
                    $toxicNames[] = strcasecmp($item['name'], $item['scientific_name']) === 0 ? $item['scientific_name'] : $item['name'] . ' (' . $item['scientific_name'] . ')';
                }
            }

            $partsMsg = [];
            if ($anyToxicLookalike && !empty($toxicNames)) {
                $partsMsg[] = 'PERINGATAN KEAMANAN: Salah satu spesies mirip yang terdeteksi berpotensi BERACUN (' . implode(', ', $toxicNames) . '). JANGAN dikonsumsi sebelum identitas dipastikan.';
            }
            if (!empty($rejectedReasons)) {
                $partsMsg[] = $rejectedReasons[0];
            }
            if (!empty($dedupTop3)) {
                $formattedList = array_map(
                    fn ($t) => strcasecmp($t['name'], $t['scientific_name']) === 0 ? "{$t['scientific_name']}" : "{$t['name']} ({$t['scientific_name']})",
                    $dedupTop3
                );
                $partsMsg[] = 'Kemungkinan yang paling mirip: ' . implode(', ', $formattedList) . '.';
            }
            $partsMsg[] = 'Tambahkan foto batang, tangkai, atau bunga agar lebih akurat.';

            return [
                'is_plant' => true,
                'is_cooked_or_processed_food' => false,
                'rejection_reason' => implode(' ', $partsMsg),
                'observed_traits' => !empty($traitsList) ? implode(' | ', array_slice($traitsList, 0, 3)) : null,
                'has_toxic_lookalike' => $anyToxicLookalike,
                'top_3' => $dedupTop3,
                'detected_plants' => [],
            ];
        }

        // Tahap 2 (teks saja): isi detail etnobotani & keamanan tanpa memengaruhi keputusan visual Stage-1
        $enriched = $this->enrichConfirmedPlantsWithStage2(
            $accepted,
            $stage1['rotatedKeys'],
            $stage1['models'],
            $stage1['workingModel']
        );

        $result = [
            'is_plant' => true,
            'is_cooked_or_processed_food' => false,
            'rejection_reason' => !empty($rejectedReasons) ? implode(' ', array_slice($rejectedReasons, 0, 2)) : null,
            'observed_traits' => !empty($traitsList) ? implode(' | ', array_slice($traitsList, 0, 3)) : null,
            'has_toxic_lookalike' => $anyToxicLookalike,
            'top_3' => $dedupTop3,
            'detected_plants' => $enriched,
        ];

        $result = $this->applyBotanicalGuardrails($result, $plantNetCandidates);
        if (!empty($result['detected_plants'])) {
            Cache::put($cacheKey, $result, now()->addDays(14));
        }
        return $result;
    }

    /**
     * Stage-1: identifikasi morfologi murni tanpa bias katalog dan tanpa bocoran Pl@ntNet.
     */
    private function runStage1VisualCandidates(array $imageParts, array $geminiKeys): array
    {
        $stage1Prompt = <<<PROMPT
Anda adalah ahli taksonomi botani. Identifikasi spesies tanaman pada foto secara netral, objektif, dan jujur tanpa menebak paksa. Kembalikan HANYA JSON valid.

Struktur wajib:
{
  "is_plant": true,
  "is_cooked_or_processed_food": false,
  "rejection_reason": null,
  "specimens": [
    {
      "box_2d": [100, 100, 900, 900],
      "observed_traits": "1 kalimat ringkas ciri fisik yang benar-benar terlihat (bentuk daun, lekukan/tepi, tangkai, batang, bulu, bunga/buah bila ada)",
      "candidates": [
        {
          "scientific_name": "Nama ilmiah binomial",
          "probability_percent": 40,
          "why": "Alasan morfologi singkat"
        }
      ]
    }
  ]
}

Aturan ketat:
- Jika foto bukan tumbuhan atau makanan matang/olahan, set "is_plant": false (atau "is_cooked_or_processed_food": true), isi "rejection_reason", dan kembalikan "specimens": [].
- Pindai seluruh bingkai (tengah dan keempat sudut). Jika ada 2 sampai 5 spesies berbeda yang terlihat jelas (dalam 1 foto maupun antar 2-3 foto unggahan), pisahkan masing-masing sebagai objek tersendiri di "specimens" lengkap dengan "box_2d" (skala 0-1000). Jika beberapa foto menampilkan bagian berbeda dari 1 tanaman yang sama, gabungkan menjadi 1 spesimen.
- Setiap spesimen wajib berisi tepat 3 kandidat binomial teratas dari peluang tertinggi.
- Jumlah seluruh "probability_percent" dalam satu spesimen maksimal 100.
- Jika foto hanya menampilkan daun umum/muda tanpa bunga, buah, atau ciri batang/tangkai khas, sebar peluang secara realistis antar spesies yang mirip (jangan memberi 75-95% bila masih ragu).
PROMPT;

        $rotatedKeys = $geminiKeys;
        shuffle($rotatedKeys);

        $discovered = $this->resolveActiveModels($rotatedKeys[0]);
        $models = !empty($discovered)
            ? array_slice(array_values(array_unique($discovered)), 0, 2)
            : ['gemini-3.5-flash-lite'];

        $lastStatus = 0;
        $lastApiMessage = 'Layanan analisis sedang sibuk.';
        $parts = array_merge($imageParts, [['text' => $stage1Prompt]]);

        foreach (array_slice($rotatedKeys, 0, 3) as $keyIdx => $currentKey) {
            foreach ($models as $model) {
                $genConfig = [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                ];
                if ($model === 'gemini-3.5-flash-lite') {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
                }

                $payload = [
                    'contents' => [['parts' => $parts]],
                    'generationConfig' => $genConfig,
                ];

                try {
                    $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$currentKey}";
                    $response = Http::withOptions([
                        'force_ip_resolve' => 'v4',
                        'version' => 1.1,
                    ])
                        ->connectTimeout(3)
                        ->timeout(12)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                            'Expect' => '',
                        ])
                        ->post($endpoint, $payload);

                    if ($response->successful()) {
                        $rawText = $this->extractGeminiText($response->json());
                        $parsed = $this->decodeRawJsonObject($rawText);
                        if (is_array($parsed)) {
                            return [
                                'parsed' => $parsed,
                                'rotatedKeys' => $rotatedKeys,
                                'models' => $models,
                                'workingModel' => $model,
                                'lastStatus' => 200,
                                'lastApiMessage' => '',
                            ];
                        }
                        $lastApiMessage = 'Format respons analisis Stage-1 tidak valid.';
                        continue;
                    }

                    $lastStatus = $response->status();
                    $lastApiMessage = (string) data_get($response->json(), 'error.message', "HTTP {$lastStatus}");
                    Log::warning("Stage-1 Gemini [Key#" . ($keyIdx + 1) . "][{$model}] gagal ({$lastStatus}): {$lastApiMessage}");
                    if (in_array($lastStatus, [401, 403, 429], true)) {
                        break;
                    }
                } catch (ConnectionException $e) {
                    $lastStatus = 0;
                    $lastApiMessage = 'Koneksi server ke layanan analisis terputus sesaat.';
                    Log::warning("Stage-1 koneksi [Key#" . ($keyIdx + 1) . "][{$model}]: " . $e->getMessage());
                    continue;
                } catch (\Throwable $e) {
                    $lastApiMessage = $e->getMessage();
                    Log::warning("Stage-1 error [Key#" . ($keyIdx + 1) . "][{$model}]: " . $e->getMessage());
                }
            }
        }

        return [
            'parsed' => null,
            'rotatedKeys' => $rotatedKeys,
            'models' => $models,
            'workingModel' => null,
            'lastStatus' => $lastStatus,
            'lastApiMessage' => $lastApiMessage,
        ];
    }

    /**
     * Gerbang konsensus matematis antara Gemini Stage-1 (netral) dan Pl@ntNet.
     */
    private function evaluateSpecimenConsensus(array $spec, array $plantPn): array
    {
        $traits = trim((string) ($spec['observed_traits'] ?? ''));
        $rawBox = $spec['box_2d'] ?? [100, 100, 900, 900];
        $box = (is_array($rawBox) && count($rawBox) >= 4)
            ? array_map(fn ($x) => max(0, min(1000, (int) $x)), array_slice($rawBox, 0, 4))
            : [100, 100, 900, 900];

        $getGenus = fn (string $bin): string => strtolower((string) (explode(' ', trim($bin))[0] ?? ''));

        $gCands = [];
        foreach (is_array($spec['candidates'] ?? null) ? $spec['candidates'] : [] as $c) {
            $sci = trim((string) ($c['scientific_name'] ?? ''));
            if ($sci === '') {
                continue;
            }
            $bin = $this->normalizeSpeciesSynonym($this->canonicalScientificName($sci));
            if ($bin === '') {
                continue;
            }
            $prob = max(0.0, min(100.0, (float) ($c['probability_percent'] ?? 0)));
            $gCands[] = [
                'scientific_name' => $sci,
                'bin' => $bin,
                'prob' => $prob,
                'why' => trim((string) ($c['why'] ?? '')),
            ];
        }
        usort($gCands, fn ($a, $b) => $b['prob'] <=> $a['prob']);

        $coldIgnore = [
            'polypodium cambricum',
            'cornus sericea',
            'cornus amomum',
            'ocotea foetens',
            'coussapoa ',
        ];
        $pnValid = [];
        foreach ($plantPn as $cand) {
            $pSci = trim((string) ($cand['scientific_name'] ?? ''));
            if ($pSci === '') {
                continue;
            }
            $pBin = $this->normalizeSpeciesSynonym($this->canonicalScientificName($pSci));
            $isCold = false;
            foreach ($coldIgnore as $ig) {
                if (str_starts_with($pBin, $ig)) {
                    $isCold = true;
                    break;
                }
            }
            if ($isCold) {
                continue;
            }
            $pnValid[] = [
                'scientific_name' => $pSci,
                'bin' => $pBin,
                'score' => max(0.0, min(100.0, (float) ($cand['score_percent'] ?? 0))),
                'common_names' => is_array($cand['common_names'] ?? null) ? $cand['common_names'] : [],
                'family' => trim((string) ($cand['family'] ?? '')),
            ];
        }

        // Susun top_3 gabungan & deteksi ancaman spesies beracun di semua kandidat
        $top3 = [];
        $seenBins = [];
        $hasToxic = false;

        $pushTop3 = function (string $sci, string $bin, float $score, array $commonNames, string $source, string $why) use (&$top3, &$seenBins, &$hasToxic): void {
            if ($bin === '' || isset($seenBins[$bin])) {
                return;
            }
            $seenBins[$bin] = true;
            $tox = $this->isKnownToxicSpecies($sci);
            if ($tox) {
                $hasToxic = true;
            }
            $top3[] = [
                'name' => $this->formatCandidateDisplayName($sci, $commonNames),
                'scientific_name' => $sci,
                'confidence' => (int) round($score),
                'is_toxic' => $tox,
                'source' => $source,
                'reason' => $why,
            ];
        };

        $g1 = $gCands[0] ?? null;
        $g2 = $gCands[1] ?? null;
        $p1 = $pnValid[0] ?? null;

        if ($g1 === null) {
            foreach (array_slice($pnValid, 0, 3) as $pc) {
                $pushTop3($pc['scientific_name'], $pc['bin'], $pc['score'], $pc['common_names'], 'plantnet', 'Kandidat Pl@ntNet.');
            }
            return [
                'accepted' => false,
                'needs_tiebreaker' => false,
                'chosen' => null,
                'top_3' => array_slice($top3, 0, 3),
                'reason' => 'Foto belum cukup jelas untuk mengunci kandidat spesies.',
                'has_toxic_lookalike' => $hasToxic,
                'observed_traits' => $traits,
            ];
        }

        foreach (array_slice($gCands, 0, 3) as $gc) {
            if ($this->isKnownToxicSpecies($gc['scientific_name'])) {
                $hasToxic = true;
            }
        }
        foreach (array_slice($pnValid, 0, 3) as $pc) {
            if ($this->isKnownToxicSpecies($pc['scientific_name'])) {
                $hasToxic = true;
            }
        }

        if ($p1 !== null && $p1['score'] >= 20.0 && $p1['bin'] !== $g1['bin']) {
            $pushTop3($g1['scientific_name'], $g1['bin'], $g1['prob'], [], 'visual', $g1['why']);
            $pushTop3($p1['scientific_name'], $p1['bin'], $p1['score'], $p1['common_names'], 'plantnet', 'Kandidat teratas Pl@ntNet.');
            if ($g2 !== null) {
                $pushTop3($g2['scientific_name'], $g2['bin'], $g2['prob'], [], 'visual', $g2['why']);
            }
        } else {
            foreach (array_slice($gCands, 0, 3) as $gc) {
                $pushTop3($gc['scientific_name'], $gc['bin'], $gc['prob'], [], 'visual', $gc['why']);
            }
        }
        foreach (array_slice($pnValid, 0, 3) as $pc) {
            if (count($top3) >= 3) {
                break;
            }
            $pushTop3($pc['scientific_name'], $pc['bin'], $pc['score'], $pc['common_names'], 'plantnet', 'Kandidat pembanding Pl@ntNet.');
        }

        $g1Prob = $g1['prob'];
        $g2Prob = $g2 !== null ? $g2['prob'] : 0.0;
        $margin = $g1Prob - $g2Prob;

        // Agregasi peluang per genus agar spesies se-genus (mis. Tagetes erecta/patula/minuta) tidak dianggap ragu
        $genusTotals = [];
        foreach (array_slice($gCands, 0, 3) as $gc) {
            $gn = $getGenus($gc['bin']);
            if ($gn !== '') {
                $genusTotals[$gn] = ($genusTotals[$gn] ?? 0.0) + $gc['prob'];
            }
        }
        $g1Genus = $getGenus($g1['bin']);
        $g1GenusTotal = $genusTotals[$g1Genus] ?? $g1Prob;
        $p1Genus = $p1 !== null ? $getGenus($p1['bin']) : '';
        $p1Score = $p1 !== null ? $p1['score'] : 0.0;

        $matchPnForG1 = null;
        $pnGenusTop = null;
        foreach (array_slice($pnValid, 0, 3) as $pc) {
            if ($matchPnForG1 === null && $pc['bin'] === $g1['bin']) {
                $matchPnForG1 = $pc['score'];
            }
            if ($pnGenusTop === null && $getGenus($pc['bin']) === $g1Genus) {
                $pnGenusTop = $pc;
            }
        }
        $matchGemForP1 = null;
        if ($p1 !== null) {
            foreach (array_slice($gCands, 0, 3) as $gc) {
                if ($gc['bin'] === $p1['bin']) {
                    $matchGemForP1 = $gc['prob'];
                    break;
                }
            }
        }

        $acceptedSci = null;
        $acceptedBin = null;
        $acceptedConf = 0;
        $matchSource = '';
        $commonFallback = [];
        $rejectReason = '';

        if ($p1 !== null && $p1['bin'] === $g1['bin'] && $p1Score >= 25.0 && $g1Prob >= 35.0) {
            // Kasus A: Sepakat top-1 spesies
            $acceptedSci = $g1['scientific_name'];
            $acceptedBin = $g1['bin'];
            $acceptedConf = min(96, max(70, (int) round(($p1Score * 0.55) + ($g1Prob * 0.45))));
            $commonFallback = $p1['common_names'];
            $matchSource = 'consensus_top1';
        } elseif ($matchPnForG1 !== null && $matchPnForG1 >= 18.0 && $g1Prob >= 45.0) {
            // Kasus B1: Pilihan #1 Gemini masuk top-3 Pl@ntNet
            $acceptedSci = $g1['scientific_name'];
            $acceptedBin = $g1['bin'];
            $acceptedConf = min(88, max(64, (int) round(($g1Prob * 0.65) + ($matchPnForG1 * 0.35))));
            $matchSource = 'consensus_top3_gemini';
        } elseif ($p1 !== null && $p1Score >= 45.0 && $matchGemForP1 !== null && $matchGemForP1 >= 20.0 && $g1Prob < 60.0) {
            // Kasus B2: Pl@ntNet kuat dan masuk top-3 Gemini
            $acceptedSci = $p1['scientific_name'];
            $acceptedBin = $p1['bin'];
            $acceptedConf = min(88, max(64, (int) round(($p1Score * 0.65) + ($matchGemForP1 * 0.35))));
            $commonFallback = $p1['common_names'];
            $matchSource = 'consensus_top3_plantnet';
        } elseif ($pnGenusTop !== null && $pnGenusTop['score'] >= 30.0 && $g1GenusTotal >= 65.0) {
            // Kasus B2b: Sepakat di level genus (mis. dua spesies dalam genus Tagetes/Piper/Citrus)
            if ($p1 !== null && $p1Genus === $g1Genus && $p1Score >= 50.0 && $p1Score > $g1Prob) {
                $acceptedSci = $p1['scientific_name'];
                $acceptedBin = $p1['bin'];
                $commonFallback = $p1['common_names'];
            } else {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $commonFallback = $pnGenusTop['common_names'];
            }
            $acceptedConf = min(82, max(62, (int) round(($g1GenusTotal * 0.40) + ($pnGenusTop['score'] * 0.60))));
            $matchSource = 'consensus_same_genus';
        } elseif ($p1 !== null && ($p1Score >= 40.0 || ($p1Score >= 25.0 && $this->isKnownToxicSpecies($p1['scientific_name']))) && $p1['bin'] !== $g1['bin'] && $matchPnForG1 === null) {
            // Kasus C (v63): Tidak lagi menimpa buta lintas genus -> picu Stage-1B Randomized Visual Tie-Breaker
            $pool = [
                [
                    'scientific_name' => $g1['scientific_name'],
                    'bin' => $g1['bin'],
                    'source' => 'visual',
                    'score' => $g1Prob,
                    'common_names' => [],
                    'why' => $g1['why'],
                ],
                [
                    'scientific_name' => $p1['scientific_name'],
                    'bin' => $p1['bin'],
                    'source' => 'plantnet',
                    'score' => $p1Score,
                    'common_names' => $p1['common_names'],
                    'why' => 'Kandidat teratas Pl@ntNet.',
                ],
            ];
            if (
                $g2 !== null
                && $g2['bin'] !== $p1['bin']
                && $getGenus($g2['bin']) !== $g1Genus
                && $getGenus($g2['bin']) !== $p1Genus
                && ($g2['prob'] >= 20.0 || $this->isKnownToxicSpecies($g2['scientific_name']))
            ) {
                $pool[] = [
                    'scientific_name' => $g2['scientific_name'],
                    'bin' => $g2['bin'],
                    'source' => 'visual',
                    'score' => $g2['prob'],
                    'common_names' => [],
                    'why' => $g2['why'],
                ];
            }

            return [
                'accepted' => false,
                'needs_tiebreaker' => true,
                'tiebreaker_pool' => $pool,
                'g1_bin' => $g1['bin'],
                'g1_prob' => $g1Prob,
                'g1_genus_total' => $g1GenusTotal,
                'p1_bin' => $p1['bin'],
                'p1_score' => $p1Score,
                'box_2d' => $box,
                'plant_pn' => $plantPn,
                'top_3' => array_slice($top3, 0, 3),
                'reason' => "Ciri daun pada foto ini belum cukup khas untuk memastikan satu jenis tanaman.",
                'has_toxic_lookalike' => $hasToxic,
                'observed_traits' => $traits,
            ];
        } elseif ($p1 !== null && $p1Score >= 20.0 && $p1Score < 40.0 && $p1['bin'] !== $g1['bin'] && $matchPnForG1 === null) {
            // Kasus D: Sinyal Pl@ntNet lemah/sedang dan berbeda spesies -> utamakan visual deterministik bila tidak ada risiko beracun
            if ($g1Prob >= 60.0 && $margin >= 20.0) {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $acceptedConf = min(72, max(56, (int) round($g1Prob)));
                $matchSource = 'gemini_high_margin_vs_weak_pn';
            } elseif (!$hasToxic && $g1Prob >= 35.0) {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $acceptedConf = min(62, max(54, (int) round($g1Prob)));
                $matchSource = 'best_effort_visual';
            } else {
                $rejectReason = "Ciri daun pada foto ini belum cukup khas untuk memastikan satu jenis tanaman.";
            }
        } else {
            // Kasus E: Tanpa sinyal Pl@ntNet kuat -> deterministik Stage-1 + tampilkan catatan verifikasi bila aman
            if ($g1Prob >= 65.0 && $margin >= 25.0) {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $acceptedConf = min(84, (int) round($g1Prob));
                $matchSource = 'gemini_stage1_clear';
            } elseif ($g1GenusTotal >= 85.0 && $g1Prob >= 55.0 && $g1Prob >= ($g2Prob * 1.8)) {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $acceptedConf = min(74, max(58, (int) round($g1Prob)));
                $matchSource = 'gemini_stage1_genus_dominant';
            } elseif (!$hasToxic && $g1Prob >= 30.0) {
                $acceptedSci = $g1['scientific_name'];
                $acceptedBin = $g1['bin'];
                $acceptedConf = min(62, max(54, (int) round($g1Prob)));
                $matchSource = 'best_effort_visual';
            } else {
                $rejectReason = "Ciri daun pada foto masih mirip dengan beberapa jenis tanaman lain.";
            }
        }

        if ($acceptedSci === null) {
            return [
                'accepted' => false,
                'needs_tiebreaker' => false,
                'chosen' => null,
                'top_3' => array_slice($top3, 0, 3),
                'reason' => $rejectReason,
                'has_toxic_lookalike' => $hasToxic,
                'observed_traits' => $traits,
            ];
        }

        return [
            'accepted' => true,
            'needs_tiebreaker' => false,
            'chosen' => [
                'scientific_name' => $acceptedSci,
                'canonical_binomial' => $acceptedBin,
                'confidence' => $acceptedConf,
                'box_2d' => $box,
                'observed_traits' => $traits,
                'common_fallback' => $commonFallback,
                'match_source' => $matchSource,
                'toxic_lookalikes' => array_values(array_map(
                    fn ($t) => strcasecmp($t['name'], $t['scientific_name']) === 0 ? $t['scientific_name'] : "{$t['name']} ({$t['scientific_name']})",
                    array_filter($top3, fn ($t) => !empty($t['is_toxic']))
                )),
                '_pn_crop_candidates' => $plantPn,
            ],
            'top_3' => [],
            'reason' => '',
            'has_toxic_lookalike' => $hasToxic,
            'observed_traits' => $traits,
        ];
    }

    /**
     * Stage-1B: Verifikasi visual pembeda secara netral & urutan kandidat diacak saat Gemini vs Pl@ntNet konflik.
     */
    private function runVisualTieBreaker(
        array $imageParts,
        string $rawBytes,
        int $totalSpecs,
        array $decision,
        array $rotatedKeys,
        array $models,
        ?string $preferredModel
    ): array {
        $pool = is_array($decision['tiebreaker_pool'] ?? null) ? $decision['tiebreaker_pool'] : [];
        if (count($pool) < 2) {
            $decision['needs_tiebreaker'] = false;
            return $decision;
        }

        $poolByBin = [];
        $shuffled = $pool;
        foreach ($pool as $item) {
            $poolByBin[$item['bin']] = $item;
        }
        // Urutkan deterministik berdasarkan binomial agar hasil selalu konsisten saat foto sama dipindai ulang
        usort($shuffled, fn ($a, $b) => strcmp((string) ($a['bin'] ?? ''), (string) ($b['bin'] ?? '')));

        $optionLines = [];
        foreach ($shuffled as $idx => $cand) {
            $num = $idx + 1;
            $optionLines[] = "{$num}. {$cand['scientific_name']}";
        }
        $optionsText = implode("
", $optionLines);

        $tbPrompt = <<<PROMPT
Anda adalah ahli taksonomi botani. Dua sistem tidak sepakat pada tanaman di foto. Bandingkan HANYA kandidat berikut secara netral berdasarkan ciri morfologi nyata yang tampak langsung pada foto (warna dan bentuk bunga, susunan/lekukan/tepi daun, tangkai/pangkal daun, batang, getah, bulu/duri):
{$optionsText}

Kembalikan HANYA JSON valid:
{
  "selected_scientific_name": "Salin persis nama ilmiah dari daftar di atas, atau UNCERTAIN",
  "confidence_level": "high",
  "visible_distinguishing_features": "1 kalimat ciri fisik pembeda yang benar-benar terlihat di foto",
  "eliminated_reason": "1 kalimat alasan mengapa kandidat lain tidak cocok"
}

Aturan ketat:
- Nilai "confidence_level" hanya boleh "high", "medium", atau "low".
- JANGAN menebak paksa! Jika ciri pembeda antar kandidat tidak terlihat jelas di foto (misalnya hanya daun muda/polos tanpa bunga/batang/pangkal khas), WAJIB jawab "UNCERTAIN".
PROMPT;

        $tbImages = $imageParts;
        if ($totalSpecs > 1) {
            $cropped = $this->cropSpecimenImagePart($rawBytes, $decision['box_2d'] ?? [0, 0, 1000, 1000]);
            if ($cropped !== null) {
                $tbImages = [$cropped];
            } else {
                $tbImages = [reset($imageParts)];
            }
        }

        $orderedModels = $models;
        if ($preferredModel !== null && in_array($preferredModel, $orderedModels, true)) {
            $orderedModels = array_values(array_unique([$preferredModel, ...$orderedModels]));
        }

        $decoded = null;
        $parts = array_merge($tbImages, [['text' => $tbPrompt]]);

        foreach (array_slice($rotatedKeys, 0, 2) as $keyIdx => $currentKey) {
            foreach ($orderedModels as $model) {
                $genConfig = [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                ];
                if ($model === 'gemini-3.5-flash-lite') {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
                }
                try {
                    $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$currentKey}";
                    $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                        ->connectTimeout(3)
                        ->timeout(10)
                        ->withHeaders(['Content-Type' => 'application/json', 'Expect' => ''])
                        ->post($endpoint, [
                            'contents' => [['parts' => $parts]],
                            'generationConfig' => $genConfig,
                        ]);

                    if ($response->successful()) {
                        $tryJson = $this->decodeRawJsonObject($this->extractGeminiText($response->json()));
                        if (is_array($tryJson) && isset($tryJson['selected_scientific_name'])) {
                            $decoded = $tryJson;
                            break 2;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning("Stage-1B TieBreaker [Key#" . ($keyIdx + 1) . "][{$model}]: " . $e->getMessage());
                }
            }
        }

        $decision['needs_tiebreaker'] = false;
        if (!is_array($decoded)) {
            return $decision;
        }

        $rawSelected = trim((string) ($decoded['selected_scientific_name'] ?? ''));
        $confLevel = strtolower(trim((string) ($decoded['confidence_level'] ?? 'low')));
        $visFeat = trim((string) ($decoded['visible_distinguishing_features'] ?? ''));

        if ($rawSelected === '' || strtoupper($rawSelected) === 'UNCERTAIN' || $confLevel === 'low') {
            if ($visFeat !== '') {
                $decision['reason'] = trim($decision['reason'] . " ({$visFeat})");
            }
            return $decision;
        }

        $selBin = $this->normalizeSpeciesSynonym($this->canonicalScientificName($rawSelected));
        if (!isset($poolByBin[$selBin])) {
            return $decision;
        }

        $winner = $poolByBin[$selBin];
        $winnerToxic = $this->isKnownToxicSpecies($winner['scientific_name']);
        $hasToxicRisk = !empty($decision['has_toxic_lookalike']);

        // Pengaman ketat: bila ada kandidat beracun di daftar konflik dan pemenangnya aman, wajib high confidence
        if ($hasToxicRisk && !$winnerToxic && $confLevel !== 'high') {
            $decision['reason'] = trim($decision['reason'] . ' Verifikasi pembeda belum cukup tegas di tengah adanya spesies mirip beracun.');
            return $decision;
        }

        $g1Prob = (float) ($decision['g1_prob'] ?? 50.0);
        $g1GenusTotal = (float) ($decision['g1_genus_total'] ?? $g1Prob);
        $p1Score = (float) ($decision['p1_score'] ?? 50.0);

        if ($selBin === ($decision['p1_bin'] ?? '')) {
            $acceptedConf = $confLevel === 'high'
                ? min(84, max(66, (int) round($p1Score)))
                : min(74, max(60, (int) round($p1Score * 0.92)));
            $matchSource = 'visual_tiebreaker_plantnet';
        } elseif ($selBin === ($decision['g1_bin'] ?? '')) {
            $baseScore = max($g1Prob, $g1GenusTotal * 0.78);
            $acceptedConf = $confLevel === 'high'
                ? min(84, max(66, (int) round($baseScore)))
                : min(74, max(60, (int) round($g1Prob)));
            $matchSource = 'visual_tiebreaker_gemini';
        } else {
            $acceptedConf = $confLevel === 'high' ? 70 : 62;
            $matchSource = 'visual_tiebreaker_alt';
        }

        $toxicLookalikes = array_values(array_map(
            fn ($t) => strcasecmp($t['name'], $t['scientific_name']) === 0 ? $t['scientific_name'] : "{$t['name']} ({$t['scientific_name']})",
            array_filter($decision['top_3'] ?? [], fn ($t) => !empty($t['is_toxic']))
        ));

        return [
            'accepted' => true,
            'needs_tiebreaker' => false,
            'chosen' => [
                'scientific_name' => $winner['scientific_name'],
                'canonical_binomial' => $winner['bin'],
                'confidence' => $acceptedConf,
                'box_2d' => $decision['box_2d'] ?? [100, 100, 900, 900],
                'observed_traits' => $visFeat !== '' ? $visFeat : (string) ($decision['observed_traits'] ?? ''),
                'common_fallback' => is_array($winner['common_names'] ?? null) ? $winner['common_names'] : [],
                'match_source' => $matchSource,
                'toxic_lookalikes' => $toxicLookalikes,
                '_pn_crop_candidates' => is_array($decision['plant_pn'] ?? null) ? $decision['plant_pn'] : [],
            ],
            'top_3' => [],
            'reason' => '',
            'has_toxic_lookalike' => $hasToxicRisk,
            'observed_traits' => $visFeat !== '' ? $visFeat : (string) ($decision['observed_traits'] ?? ''),
        ];
    }

    private function cropSpecimenImagePart(string $rawBytes, array $box): ?array
    {
        if (!function_exists('imagecreatefromstring') || count($box) < 4) {
            return null;
        }
        $y1 = (int) $box[0];
        $x1 = (int) $box[1];
        $y2 = (int) $box[2];
        $x2 = (int) $box[3];
        if (($y2 - $y1) >= 850 && ($x2 - $x1) >= 850) {
            return null;
        }
        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $padX = (int) round((($x2 - $x1) / 1000.0) * $w * 0.06);
        $padY = (int) round((($y2 - $y1) / 1000.0) * $h * 0.06);
        $rx = max(0, (int) floor(($x1 / 1000.0) * $w) - $padX);
        $ry = max(0, (int) floor(($y1 / 1000.0) * $h) - $padY);
        $rw = min($w - $rx, max(32, (int) ceil((($x2 - $x1) / 1000.0) * $w) + ($padX * 2)));
        $rh = min($h - $ry, max(32, (int) ceil((($y2 - $y1) / 1000.0) * $h) + ($padY * 2)));
        $crop = @imagecrop($src, ['x' => $rx, 'y' => $ry, 'width' => $rw, 'height' => $rh]);
        $src = null;
        if ($crop === false) {
            return null;
        }
        ob_start();
        imagejpeg($crop, null, 88);
        $bytes = ob_get_clean();
        $crop = null;
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        return [
            'inline_data' => [
                'mime_type' => 'image/jpeg',
                'data' => base64_encode($bytes),
            ],
        ];
    }

    private function enrichConfirmedPlantsWithStage2(array $accepted, array $rotatedKeys, array $models, ?string $preferredModel): array
    {
        $itemsForPrompt = [];
        foreach ($accepted as $i => $a) {
            $itemsForPrompt[] = [
                'index' => $i,
                'scientific_name' => $a['scientific_name'],
                'observed_traits' => $a['observed_traits'],
                'confidence' => $a['confidence'],
            ];
        }
        $inputJson = json_encode($itemsForPrompt, JSON_UNESCAPED_UNICODE);

        $stage2Prompt = <<<PROMPT
Anda adalah ahli etnofarmakologi dan botani Indonesia. Spesies tumbuhan di bawah ini SUDAH terkonfirmasi pada tahap identifikasi visual. Jangan mengubah scientific_name! Susun informasi akurat dalam Bahasa Indonesia untuk setiap item. Kembalikan HANYA JSON valid.

Input spesies:
{$inputJson}

Kembalikan persis struktur JSON:
{
  "items": [
    {
      "scientific_name": "Harus sama persis dengan input",
      "common_name_id": "Nama populer Bahasa Indonesia (jangan nama Latin mentah; tambahkan akhiran ' (Beracun)' jika beracun)",
      "local_name": "Daftar nama daerah/alias populer dipisahkan koma",
      "description": "Deskripsi morfologi singkat yang akurat (2 kalimat)",
      "plant_parts_used": "Bagian tanaman yang umum dimanfaatkan atau tulis 'Tidak dimanfaatkan (beracun)'",
      "traditional_usage": "Pemanfaatan tradisional yang terukur atau peringatan bahaya bila beracun",
      "preparation_method": "Langkah pengolahan aman (tulis wajib rebus bila mengandung senyawa sianogenik mentah seperti singkong/pepaya jepang; tulis 'TIDAK UNTUK DIKONSUMSI' bila beracun)",
      "dosage_notes": "Takaran wajar dewasa atau 'Tidak untuk dikonsumsi'",
      "contraindications": "Kelompok rentan yang dilarang menggunakan",
      "scientific_reference": "Rujukan etnofarmakologi / BPOM / Kemenkes / literatur botani",
      "lab_evidence": "Ringkasan bukti praklinis/fitokimia singkat",
      "clinical_evidence": "Status bukti klinis secara jujur (tulis bila belum ada uji klinis manusia yang kuat)",
      "safety_warning": "Peringatan keamanan spesifik; ingatkan tidak mengonsumsi tumbuhan liar hanya dari foto daun",
      "is_toxic": false
    }
  ]
}
PROMPT;

        $orderedModels = $models;
        if ($preferredModel !== null && in_array($preferredModel, $orderedModels, true)) {
            $orderedModels = array_values(array_unique([$preferredModel, ...$orderedModels]));
        }

        $s2Items = null;
        foreach (array_slice($rotatedKeys, 0, 2) as $keyIdx => $currentKey) {
            foreach ($orderedModels as $model) {
                $genConfig = [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                ];
                if ($model === 'gemini-3.5-flash-lite') {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
                }
                try {
                    $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$currentKey}";
                    $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                        ->connectTimeout(3)
                        ->timeout(10)
                        ->withHeaders(['Content-Type' => 'application/json', 'Expect' => ''])
                        ->post($endpoint, [
                            'contents' => [['parts' => [['text' => $stage2Prompt]]]],
                            'generationConfig' => $genConfig,
                        ]);

                    if ($response->successful()) {
                        $decoded = $this->decodeRawJsonObject($this->extractGeminiText($response->json()));
                        if (is_array($decoded) && is_array($decoded['items'] ?? null) && !empty($decoded['items'])) {
                            $s2Items = $decoded['items'];
                            break 2;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning("Stage-2 Gemini [Key#" . ($keyIdx + 1) . "][{$model}]: " . $e->getMessage());
                }
            }
        }

        $byBin = [];
        if (is_array($s2Items)) {
            foreach ($s2Items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $k = $this->normalizeSpeciesSynonym($this->canonicalScientificName((string) ($item['scientific_name'] ?? '')));
                if ($k !== '') {
                    $byBin[$k] = $item;
                }
            }
        }

        $merged = [];
        foreach ($accepted as $idx => $a) {
            $bin = $a['canonical_binomial'];
            $meta = $byBin[$bin] ?? (is_array($s2Items[$idx] ?? null) ? $s2Items[$idx] : null);
            $item = is_array($meta) ? $meta : $this->buildStage2FallbackItem($a);

            // Kunci hasil visual Stage-1 + konsensus Pl@ntNet agar Stage-2 tidak bisa mengubah identitas/skor
            $item['scientific_name'] = $a['scientific_name'];
            if (empty(trim((string) ($item['common_name_id'] ?? '')))) {
                $item['common_name_id'] = $this->formatCandidateDisplayName($a['scientific_name'], $a['common_fallback']);
            }
            $item['confidence'] = (int) $a['confidence'];
            $item['is_confident_species'] = true;
            $item['box_2d'] = $a['box_2d'];
            $item['_pn_crop_candidates'] = $a['_pn_crop_candidates'];
            $item['_stage1_locked'] = true;
            if (!empty($a['toxic_lookalikes'])) {
                $tNames = implode(', ', $a['toxic_lookalikes']);
                $item['safety_warning'] = trim("WASPADA SPESIES MIRIP BERACUN ({$tNames}): Jangan dikonsumsi sebelum memastikan ciri batang, getah, dan bunga. " . (string) ($item['safety_warning'] ?? ''));
            }
            $item['_match_source'] = $a['match_source'];

            $merged[] = $item;
        }

        return $merged;
    }

    private function buildStage2FallbackItem(array $a): array
    {
        $sci = (string) $a['scientific_name'];
        $name = $this->formatCandidateDisplayName($sci, $a['common_fallback'] ?? []);
        $isTox = $this->isKnownToxicSpecies($sci);
        return [
            'common_name_id' => $isTox && !str_contains(strtolower($name), 'beracun') ? "{$name} (Beracun)" : $name,
            'scientific_name' => $sci,
            'local_name' => $name,
            'description' => "Spesimen teridentifikasi sebagai {$name} ({$sci}). " . trim((string) ($a['observed_traits'] ?? '')),
            'plant_parts_used' => $isTox ? 'Tidak dimanfaatkan (beracun)' : 'Belum terverifikasi penuh',
            'traditional_usage' => $isTox ? 'Berpotensi beracun; tidak untuk dikonsumsi.' : 'Rujuk monograf etnobotani resmi sebelum pemanfaatan.',
            'preparation_method' => $isTox ? 'TIDAK UNTUK DIKONSUMSI' : 'Pastikan identitas spesies sebelum pengolahan; rujuk pedoman BPOM/Kemenkes.',
            'dosage_notes' => $isTox ? 'Tidak untuk dikonsumsi' : 'Belum tersedia (perlu verifikasi literatur).',
            'contraindications' => 'Ibu hamil, menyusui, anak-anak, atau riwayat alergi.',
            'scientific_reference' => 'Verifikasi Visual Stage-1 & Pl@ntNet',
            'lab_evidence' => 'Ringkasan fitokimia belum dimuat.',
            'clinical_evidence' => 'Perlu verifikasi literatur klinis.',
            'safety_warning' => 'Detail etnobotani otomatis sedang sibuk. Jangan mengonsumsi tumbuhan liar hanya berdasarkan foto daun.',
            'is_toxic' => $isTox,
        ];
    }

    private function isKnownToxicSpecies(string $scientificName): bool
    {
        $norm = $this->normalizeSpeciesSynonym($this->canonicalScientificName($scientificName));
        if ($norm === '') {
            return false;
        }
        $safe = [
            'abelmoschus manihot', 'cnidoscolus ', 'manihot esculenta', 'carica papaya', 'syzygium polyanthum',
            'vitis ', 'amaranthus ', 'moringa ', 'curcuma ', 'zingiber ', 'boesenbergia ',
            'piper betle', 'piper ornatum', 'peperomia ', 'pandanus amaryllifolius',
            'anredera cordifolia', 'melastoma ', 'asystasia ', 'erigeron ',
            'hibiscus sabdariffa', 'clitoria ternatea', 'tithonia diversifolia', 'vernonia amygdalina',
        ];
        foreach ($safe as $sf) {
            if (str_starts_with($norm, $sf)) {
                return false;
            }
        }
        $toxic = [
            'cycas ', 'solanum diphyllum', 'solanum pseudocapsicum', 'solanum dulcamara', 'solanum mammosum',
            'datura ', 'brugmansia ', 'atropa ', 'nerium ', 'cascabela ', 'thevetia ', 'cerbera ',
            'ricinus ', 'jatropha ', 'abrus ', 'dieffenbachia ', 'aglaonema ', 'alocasia ', 'caladium ',
            'philodendron ', 'monstera ', 'epipremnum ', 'spathiphyllum ', 'anthurium ', 'adenium ',
            'allamanda ', 'catharanthus ', 'lantana ', 'gloriosa ', 'digitalis ', 'aconitum ', 'conium ',
            'phytolacca ', 'nicotiana ', 'strychnos ', 'antiaris ', 'excoecaria ', 'urtica ', 'laportea ',
            'dendrocnide ', 'dioscorea hispida', 'crinum ', 'hippeastrum ',
            'euphorbia tirucalli', 'euphorbia pulcherrima', 'euphorbia milii',
            'cayratia ', 'ampelopsis ', 'parthenocissus ', 'menispermum ',
        ];
        foreach ($toxic as $tx) {
            if (str_starts_with($norm, $tx)) {
                return true;
            }
        }
        return false;
    }

    private function formatCandidateDisplayName(string $sci, array $commonNames = []): string
    {
        $mapped = $this->mapGenusToIndonesianName($sci);
        if ($mapped !== '') {
            return trim(preg_replace('/\s*\(\s*beracun\s*\)/i', '', $mapped));
        }
        foreach ($commonNames as $cn) {
            $clean = trim((string) $cn);
            if ($clean !== '' && strcasecmp($clean, $sci) !== 0 && !preg_match('/^[A-Z][a-z]+ [a-z-]+$/', $clean)) {
                return $clean;
            }
        }
        return $sci;
    }

    private function extractGeminiText($json): string
    {
        $parts = data_get($json, 'candidates.0.content.parts', []);
        $rawText = '';
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (!empty($part['thought'])) {
                    continue;
                }
                if (isset($part['text']) && is_string($part['text'])) {
                    $rawText .= $part['text'];
                }
            }
        }
        return $rawText;
    }

    private function decodeRawJsonObject(string $rawText): ?array
    {
        $trimmed = trim($rawText);
        if ($trimmed === '') {
            return null;
        }
        $clean = preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i', '', $trimmed);
        $clean = trim((string) $clean);
        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $first = strpos($clean, '{');
        $last = strrpos($clean, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $slice = substr($clean, $first, $last - $first + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
    private function buildPlantNetFallbackResponse(array $pnCandidates): ?array
    {
        $top = $pnCandidates[0] ?? null;
        if (!is_array($top) || empty($top['scientific_name'])) {
            return null;
        }

        $sci = trim((string) $top['scientific_name']);
        $score = (int) round((float) ($top['score_percent'] ?? 0));
        if ($score < 60) {
            return null;
        }

        $commonList = is_array($top['common_names'] ?? null) ? $top['common_names'] : [];
        $pickedCommon = $this->mapGenusToIndonesianName($sci);

        if ($pickedCommon === '') {
            foreach ($commonList as $candName) {
                $cleanCand = trim((string) $candName);
                if ($cleanCand !== '' && strcasecmp($cleanCand, $sci) !== 0 && !preg_match('/^[A-Z][a-z]+ [a-z-]+$/', $cleanCand)) {
                    $pickedCommon = $cleanCand;
                    break;
                }
            }
        }

        if ($pickedCommon === '') {
            return null;
        }

        $family = trim((string) ($top['family'] ?? 'Tidak tercatat'));
        $localNames = !empty($commonList) ? implode(', ', array_slice($commonList, 0, 4)) : $pickedCommon;

        return [
            'is_plant' => true,
            'is_cooked_or_processed_food' => false,
            'rejection_reason' => null,
            'detected_plants' => [
                [
                    'botanical_key_check' => [
                        'leaf_lobes_and_margin' => 'Pencocokan awal berdasarkan bentuk umum (detail lanjutan sedang sibuk).',
                        'venation_and_surface' => "Famili botani: {$family}.",
                        'lookalike_differentiation' => 'Perlu verifikasi ulang bersama ciri batang, bunga, atau buah.',
                    ],
                    'common_name_id' => $pickedCommon,
                    'scientific_name' => $sci,
                    'local_name' => $localNames,
                    'description' => "Kecocokan awal dari basis data Pl@ntNet mengarah ke {$pickedCommon} ({$sci}, famili {$family}) dengan skor {$score}%. Layanan analisis mendalam sedang sibuk sehingga hasil ini masih perlu verifikasi tambahan.",
                    'plant_parts_used' => 'Belum terverifikasi penuh',
                    'traditional_usage' => 'Pastikan identitas spesies terkonfirmasi sebelum merujuk pemanfaatan tradisional.',
                    'preparation_method' => 'Belum disarankan untuk diolah sebelum identitas spesies terkonfirmasi.',
                    'dosage_notes' => 'Tidak ada anjuran dosis untuk hasil sementara.',
                    'contraindications' => 'Hindari penggunaan sebelum spesies dan keamanannya dipastikan.',
                    'scientific_reference' => 'Pl@ntNet Global Botanical Database',
                    'lab_evidence' => "Klasifikasi taksonomi awal pada famili {$family} ({$sci}).",
                    'clinical_evidence' => 'Perlu verifikasi monograf klinis setelah spesies terkonfirmasi.',
                    'safety_warning' => 'Hasil ini hanya pencocokan sementara (layanan analisis mendalam sedang sibuk). Status keamanan konsumsi belum terverifikasi otomatis—cocokkan ciri daun, batang, bunga, dan buah sebelum dimanfaatkan.',
                    'is_toxic' => false,
                    'is_confident_species' => false,
                    'confidence' => min(75, $score),
                    'box_2d' => [120, 120, 880, 880],
                    '_is_pn_fallback' => true,
                ],
            ],
        ];
    }

    /**
     * Pemetaan nama Indonesia hanya untuk spesies eksak (binomial penuh) —
     * tidak lagi memaksa satu marga penuh menjadi satu nama spesies.
     */
    private function mapGenusToIndonesianName(string $scientificName): string
    {
        $lower = strtolower(trim($scientificName));
        $parts = array_values(array_filter(preg_split('/\s+/', $lower)));
        $binomial = count($parts) >= 2 ? ($parts[0] . ' ' . $parts[1]) : $lower;

        $exactSpeciesMap = [
            'ocimum basilicum' => 'Selasih',
            'ocimum americanum' => 'Kemangi',
            'ocimum africanum' => 'Kemangi',
            'ocimum citriodorum' => 'Kemangi',
            'ocimum tenuiflorum' => 'Ruku-Ruku',
            'ocimum sanctum' => 'Ruku-Ruku',
            'erigeron sumatrensis' => 'Jelantir',
            'erigeron bonariensis' => 'Jelantir',
            'conyza sumatrensis' => 'Jelantir',
            'amaranthus spinosus' => 'Bayam Duri',
            'amaranthus viridis' => 'Bayam Liar',
            'amaranthus tricolor' => 'Bayam Hijau',
            'amaranthus dubius' => 'Bayam Merah',
            'davallia solida' => 'Pakis Kaki Kelinci',
            'davallia fejeensis' => 'Pakis Kaki Kelinci',
            'phymatosorus scolopendria' => 'Paku Wangi',
            'microsorum scolopendria' => 'Paku Wangi',
            'solanum diphyllum' => 'Terong-terongan Semak (Beracun)',
            'solanum americanum' => 'Leunca',
            'cycas revoluta' => 'Pakis Haji / Penawar Jambe (Beracun)',
            'cycas rumphii' => 'Pakis Haji / Penawar Jambe (Beracun)',
            'melastoma malabathricum' => 'Senduduk',
            'asystasia gangetica' => 'Rumput Israel',
            'piper betle' => 'Sirih Hijau',
            'piper ornatum' => 'Sirih Merah',
            'peperomia pellucida' => 'Sirih Bumi',
            'ficus racemosa' => 'Loa',
            'ficus carica' => 'Tin',
            'premna serratifolia' => 'Sancang',
            'wrightia religiosa' => 'Anting Putri',
            'orthosiphon aristatus' => 'Kumis Kucing',
            'andrographis paniculata' => 'Sambiloto',
            'centella asiatica' => 'Pegagan',
            'phyllanthus niruri' => 'Meniran Hijau',
            'manihot esculenta' => 'Singkong',
            'cnidoscolus aconitifolius' => 'Pepaya Jepang',
            'carica papaya' => 'Pepaya',
            'laportea aestuans' => 'Daun Gatal (Beracun)',
            'coleus amboinicus' => 'Daun Bangun-Bangun',
            'coleus scutellarioides' => 'Miana Merah',
            'hibiscus sabdariffa' => 'Rosella Merah',
            'hibiscus rosa-sinensis' => 'Kembang Sepatu',
            'ipomoea aquatica' => 'Kangkung',
            'ipomoea batatas' => 'Ubi Jalar',
            'ipomoea mauritiana' => 'Ubi Hutan',
            'tithonia diversifolia' => 'Kipahit (Paitan)',
            'vernonia amygdalina' => 'Daun Afrika',
            'syzygium polyanthum' => 'Daun Salam',
            'euphorbia tirucalli' => 'Patah Tulang (Beracun)',
            'euphorbia pulcherrima' => 'Kastuba (Beracun)',
            'euphorbia milii' => 'Mahkota Duri (Beracun)',
            'datura metel' => 'Kecubung (Beracun)',
            'abelmoschus manihot' => 'Daun Gedi',
            'jatropha multifida' => 'Jarak Tintir (Beracun)',
            'jatropha curcas' => 'Jarak Pagar (Beracun)',
            'ricinus communis' => 'Jarak Kepyar (Beracun)',
            'datura stramonium' => 'Kecubung Putih (Beracun)',
            'datura innoxia' => 'Kecubung Pendek (Beracun)',
            'brugmansia suaveolens' => 'Terompet Malaikat (Beracun)',
        ];

        return $exactSpeciesMap[$binomial] ?? '';
    }

    private function queryPlantNetCandidates(string $rawBytes, string $mimeType, array $plantNetKeys, array $extraOptimized = []): array
    {
        $totalKeys = count($plantNetKeys);
        $startIndex = ((int) Cache::increment('herbal_plantnet_key_rr')) % $totalKeys;
        $rotatedKeys = array_merge(
            array_slice($plantNetKeys, $startIndex),
            array_slice($plantNetKeys, 0, $startIndex)
        );

        $ext = str_contains($mimeType, 'png') ? 'png' : 'jpg';
        $imagesToQuery = [['bytes' => $rawBytes, 'ext' => $ext]];
        foreach (array_slice($extraOptimized, 0, 2) as $extraItem) {
            $eExt = str_contains($extraItem['mime_type'], 'png') ? 'png' : 'jpg';
            $imagesToQuery[] = ['bytes' => $extraItem['bytes'], 'ext' => $eExt];
        }

        foreach ($rotatedKeys as $keyIdx => $pnKey) {
            try {
                $url = 'https://my-api.plantnet.org/v2/identify/all?api-key=' . urlencode($pnKey)
                    . '&lang=id';

                // Kirim semua sudut foto tanaman yang sama dalam 1 permintaan multipart agar bunga+daun dinilai bersama
                $buildPost = function (array $batch) use ($url) {
                    $req = Http::withOptions(['force_ip_resolve' => 'v4'])
                        ->connectTimeout(3)
                        ->timeout(count($batch) > 1 ? 8 : 5);
                    foreach ($batch as $idx => $img) {
                        $req = $req->attach('images', $img['bytes'], "specimen_{$idx}.{$img['ext']}")
                            ->attach('organs', 'auto');
                    }
                    return $req->post($url);
                };

                $response = $buildPost($imagesToQuery);
                if (count($imagesToQuery) > 1 && in_array($response->status(), [400, 413, 422], true)) {
                    Log::info('PlantNet multi-image fallback ke Foto 1 (' . $response->status() . ')');
                    $response = $buildPost([$imagesToQuery[0]]);
                }
                if ($response->status() === 404) {
                    Log::info('PlantNet tidak menemukan kecocokan meyakinkan (404), lanjut ke Stage-1 visual.');
                    return [];
                }

                if ($response->successful()) {
                    $results = $response->json('results');
                    if (!is_array($results) || empty($results)) {
                        return [];
                    }

                    $candidates = [];
                    $seenPnSci = [];
                    foreach (array_slice($results, 0, 6) as $row) {
                        $sci = trim((string) data_get($row, 'species.scientificNameWithoutAuthor', ''));
                        if ($sci === '') {
                            $sci = trim((string) data_get($row, 'species.scientificName', ''));
                        }
                        if ($sci === '' || isset($seenPnSci[strtolower($sci)])) {
                            continue;
                        }
                        $seenPnSci[strtolower($sci)] = true;

                        $score = (float) ($row['score'] ?? 0);
                        $commonNames = data_get($row, 'species.commonNames', []);
                        $family = trim((string) data_get($row, 'species.family.scientificNameWithoutAuthor', ''));

                        $candidates[] = [
                            'scientific_name' => $sci,
                            'score_percent' => round($score * 100, 1),
                            'common_names' => is_array($commonNames) ? $commonNames : [],
                            'family' => $family,
                        ];
                    }

                    $candidates = array_values(array_filter($candidates, function ($c) {
                        $s = strtolower((string) ($c['scientific_name'] ?? ''));
                        $sc = (float) ($c['score_percent'] ?? 0);
                        if ((str_contains($s, 'ocotea foetens') || str_contains($s, 'coussapoa') || str_contains($s, 'cornus sericea') || str_contains($s, 'cornus amomum') || str_contains($s, 'polypodium cambricum')) && $sc < 85) {
                            return false;
                        }
                        return true;
                    }));
                    return $candidates;
                }

                $status = $response->status();
                Log::warning("PlantNet Pool [Key#" . ($keyIdx + 1) . "] gagal ({$status}): " . $response->body());

                if (!in_array($status, [401, 403, 429, 500, 502, 503], true)) {
                    break;
                }
            } catch (\Throwable $e) {
                Log::warning("PlantNet Pool [Key#" . ($keyIdx + 1) . "] exception: " . $e->getMessage());
            }
        }

        return [];
    }

    private function resolvePlantNetKeys(): array
    {
        $sources = [
            config('services.plantnet.keys'),
            config('services.plantnet.key'),
            env('PLANTNET_API_KEYS'),
            env('PLANTNET_API_KEY'),
            $_ENV['PLANTNET_API_KEYS'] ?? null,
            $_ENV['PLANTNET_API_KEY'] ?? null,
            getenv('PLANTNET_API_KEYS') ?: null,
            getenv('PLANTNET_API_KEY') ?: null,
        ];
        $keys = [];
        foreach ($sources as $src) {
            if (!is_string($src) || trim($src) === '') {
                continue;
            }
            foreach (explode(',', $src) as $part) {
                $clean = trim($part);
                if ($clean !== '' && !in_array($clean, $keys, true)) {
                    $keys[] = $clean;
                }
            }
        }
        return $keys;
    }

    private function resolveGeminiKeys(): array
    {
        $sources = [
            config('services.gemini.keys'),
            config('services.gemini.key'),
            env('GEMINI_API_KEYS'),
            env('GEMINI_API_KEY'),
            env('GOOGLE_API_KEY'),
            $_ENV['GEMINI_API_KEYS'] ?? null,
            $_ENV['GEMINI_API_KEY'] ?? null,
            $_ENV['GOOGLE_API_KEY'] ?? null,
            getenv('GEMINI_API_KEYS') ?: null,
            getenv('GEMINI_API_KEY') ?: null,
            getenv('GOOGLE_API_KEY') ?: null,
        ];
        $keys = [];
        foreach ($sources as $src) {
            if (!is_string($src) || trim($src) === '') {
                continue;
            }
            foreach (explode(',', $src) as $part) {
                $clean = trim($part);
                if ($clean !== '' && !in_array($clean, $keys, true)) {
                    $keys[] = $clean;
                }
            }
        }
        return $keys;
    }

    private function resolveActiveModels(string $sampleKey): array
    {
        $configuredModel = trim((string) (env('GEMINI_MODEL') ?: config('services.gemini.model', '')));

        $listCacheKey = 'gemini_pool_models_v7_' . substr(md5($sampleKey), 0, 10);
        $discovered = Cache::remember($listCacheKey, now()->addHours(12), function () use ($sampleKey) {
            try {
                $res = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                    ->connectTimeout(3)
                    ->timeout(6)
                    ->get("https://generativelanguage.googleapis.com/v1beta/models?key={$sampleKey}");

                if (!$res->successful()) {
                    return [];
                }

                $fullFlash = [];
                $liteFlash = [];
                foreach (($res->json('models') ?? []) as $m) {
                    $methods = $m['supportedGenerationMethods'] ?? [];
                    $rawName = (string) ($m['name'] ?? '');
                    if (!in_array('generateContent', $methods, true) || !str_starts_with($rawName, 'models/')) {
                        continue;
                    }

                    $short = substr($rawName, 7);
                    $lower = strtolower($short);
                    if (
                        str_contains($lower, 'gemini') &&
                        str_contains($lower, 'flash') &&
                        !str_contains($lower, '2.0') &&
                        !str_contains($lower, 'tts') &&
                        !str_contains($lower, 'image') &&
                        !str_contains($lower, 'preview') &&
                        !str_contains($lower, 'exp') &&
                        !str_contains($lower, '2.5') &&
                        !str_contains($lower, 'omni') &&
                        !str_contains($lower, 'latest') &&
                        !str_contains($lower, 'transcribe') &&
                        !str_contains($lower, 'nano') &&
                        !str_contains($lower, 'banana') &&
                        !str_contains($lower, 'audio') &&
                        !str_contains($lower, 'live') &&
                        !str_contains($lower, 'embedding')
                    ) {
                        if (str_contains($lower, 'lite')) {
                            $liteFlash[] = $short;
                        } else {
                            $fullFlash[] = $short;
                        }
                    }
                }

                rsort($fullFlash, SORT_NATURAL);
                rsort($liteFlash, SORT_NATURAL);
                return [...$liteFlash, ...$fullFlash];
            } catch (\Throwable) {
                return [];
            }
        });

        $validConfigured = (
            $configuredModel !== '' &&
            !str_contains($configuredModel, '2.0') &&
            $configuredModel !== 'gemini-2.5-flash'
        ) ? $configuredModel : null;

        $merged = array_values(array_unique(array_filter([
            $validConfigured,
            'gemini-3.5-flash-lite',
            ...$discovered,
        ])));

        return array_slice($merged, 0, 2);
    }

    private function prepareOptimizedImage(string $imagePath): array
    {
        $rawBinary = file_get_contents($imagePath);
        if ($rawBinary === false) {
            throw new RuntimeException('Gagal membaca file gambar untuk analisis.');
        }

        if (function_exists('imagecreatefromstring')) {
            $src = @imagecreatefromstring($rawBinary);
            if ($src !== false) {
                // Koreksi orientasi EXIF foto kamera HP sebelum di-resize agar daun tidak miring/terbalik
                if (function_exists('exif_read_data')) {
                    try {
                        $exif = @exif_read_data($imagePath);
                        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
                        $rotated = false;
                        if ($orientation === 2 && function_exists('imageflip')) {
                            imageflip($src, IMG_FLIP_HORIZONTAL);
                        } elseif ($orientation === 3) {
                            $rotated = @imagerotate($src, 180, 0);
                        } elseif ($orientation === 4 && function_exists('imageflip')) {
                            imageflip($src, IMG_FLIP_VERTICAL);
                        } elseif ($orientation === 5) {
                            $rotated = @imagerotate($src, -90, 0);
                            if ($rotated !== false && function_exists('imageflip')) {
                                imageflip($rotated, IMG_FLIP_HORIZONTAL);
                            }
                        } elseif ($orientation === 6) {
                            $rotated = @imagerotate($src, -90, 0);
                        } elseif ($orientation === 7) {
                            $rotated = @imagerotate($src, 90, 0);
                            if ($rotated !== false && function_exists('imageflip')) {
                                imageflip($rotated, IMG_FLIP_HORIZONTAL);
                            }
                        } elseif ($orientation === 8) {
                            $rotated = @imagerotate($src, 90, 0);
                        }
                        if ($rotated !== false) {
                            $src = $rotated;
                        }
                    } catch (\Throwable) {
                        // Abaikan bila file tidak memiliki metadata EXIF (PNG/WebP)
                    }
                }

                $w = imagesx($src);
                $h = imagesy($src);
                $maxDim = 1280;

                if ($w > $maxDim || $h > $maxDim) {
                    $ratio = $maxDim / max($w, $h);
                    $newW = max(1, (int) round($w * $ratio));
                    $newH = max(1, (int) round($h * $ratio));
                    $scaled = imagescale($src, $newW, $newH, IMG_BICUBIC);
                    if ($scaled !== false) {
                        $src = $scaled;
                    }
                }

                ob_start();
                imagejpeg($src, null, 88);
                $jpegBytes = ob_get_clean();
                $src = null;

                if (is_string($jpegBytes) && strlen($jpegBytes) > 0) {
                    return [
                        'data' => base64_encode($jpegBytes),
                        'mime_type' => 'image/jpeg',
                        'bytes' => $jpegBytes,
                    ];
                }
            }
        }

        return [
            'data' => base64_encode($rawBinary),
            'mime_type' => mime_content_type($imagePath) ?: 'image/jpeg',
            'bytes' => $rawBinary,
        ];
    }

    /**
     * Pemeriksaan kualitas foto berbasis GD (area tengah 70%, tahan bokeh latar).
     * Mengembalikan status ok/reason serta metrik untuk kalibrasi.
     */
    public function inspectImageQuality(string $imagePath): array
    {
        if (!file_exists($imagePath)) {
            return [
                'ok' => false,
                'reason' => 'File foto tidak ditemukan. Silakan ambil foto ulang.',
                'metrics' => [],
            ];
        }

        $info = @getimagesize($imagePath);
        if ($info === false) {
            return [
                'ok' => false,
                'reason' => 'Format file foto tidak didukung atau rusak. Gunakan foto kamera JPG/PNG.',
                'metrics' => [],
            ];
        }

        $origW = (int) ($info[0] ?? 0);
        $origH = (int) ($info[1] ?? 0);
        if ($origW < 220 || $origH < 220) {
            return [
                'ok' => false,
                'reason' => "Resolusi foto terlalu kecil ({$origW}×{$origH} px). Ambil foto ulang langsung dari kamera agar detail daun terbaca.",
                'metrics' => ['w' => $origW, 'h' => $origH],
            ];
        }

        if (!function_exists('imagecreatefromstring')) {
            return ['ok' => true, 'reason' => null, 'metrics' => ['w' => $origW, 'h' => $origH]];
        }

        $raw = @file_get_contents($imagePath);
        if ($raw === false || $raw === '') {
            return [
                'ok' => false,
                'reason' => 'File foto kosong atau rusak. Silakan ambil foto ulang.',
                'metrics' => [],
            ];
        }

        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            return [
                'ok' => false,
                'reason' => 'File foto rusak atau tidak bisa dibaca. Silakan ambil foto ulang.',
                'metrics' => [],
            ];
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $maxDim = 320;
        if ($w > $maxDim || $h > $maxDim) {
            $ratio = $maxDim / max($w, $h);
            $newW = max(16, (int) round($w * $ratio));
            $newH = max(16, (int) round($h * $ratio));
            $scaled = @imagescale($src, $newW, $newH, IMG_BICUBIC);
            if ($scaled !== false) {
                $src = $scaled;
                $w = $newW;
                $h = $newH;
            }
        }

        // Fokus pada area tengah 70% supaya bokeh latar atau sudut gelap tidak memicu penolakan palsu
        $x0 = max(0, (int) floor($w * 0.15));
        $x1 = min($w - 1, (int) ceil($w * 0.85));
        $y0 = max(0, (int) floor($h * 0.15));
        $y1 = min($h - 1, (int) ceil($h * 0.85));

        $gray = [];
        $opaque = [];
        $sum = 0.0;
        $sumSq = 0.0;
        $count = 0;
        $brightCount = 0;

        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                $rgb = imagecolorat($src, $x, $y);
                $alpha = ($rgb >> 24) & 0x7F;
                if ($alpha > 64) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $lum = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                $gray[$y][$x] = $lum;
                $opaque[$y][$x] = true;
                $sum += $lum;
                $sumSq += ($lum * $lum);
                if ($lum >= 246.0) {
                    $brightCount++;
                }
                $count++;
            }
        }
        $src = null;

        if ($count < 100) {
            return [
                'ok' => false,
                'reason' => 'Area tengah foto kosong atau transparan. Arahkan kamera langsung ke tanaman.',
                'metrics' => ['w' => $origW, 'h' => $origH, 'count' => $count],
            ];
        }

        $mean = $sum / $count;
        $stdDev = sqrt(max(0.0, ($sumSq / $count) - ($mean * $mean)));
        $brightRatio = $brightCount / $count;

        // Varians Laplacian 4-tetangga pada salinan 320px untuk mendeteksi blur/goyang berat
        $lapSum = 0.0;
        $lapSqSum = 0.0;
        $lapCount = 0;
        for ($y = $y0 + 1; $y < $y1; $y++) {
            for ($x = $x0 + 1; $x < $x1; $x++) {
                if (
                    empty($opaque[$y][$x]) ||
                    empty($opaque[$y - 1][$x]) ||
                    empty($opaque[$y + 1][$x]) ||
                    empty($opaque[$y][$x - 1]) ||
                    empty($opaque[$y][$x + 1])
                ) {
                    continue;
                }
                $lap = (4.0 * $gray[$y][$x])
                    - $gray[$y - 1][$x]
                    - $gray[$y + 1][$x]
                    - $gray[$y][$x - 1]
                    - $gray[$y][$x + 1];
                $lapSum += $lap;
                $lapSqSum += ($lap * $lap);
                $lapCount++;
            }
        }

        $lapVar = 0.0;
        if ($lapCount > 0) {
            $lapMean = $lapSum / $lapCount;
            $lapVar = max(0.0, ($lapSqSum / $lapCount) - ($lapMean * $lapMean));
        }

        $sharpRatio = $lapVar / max(100.0, $stdDev * $stdDev);

        $metrics = [
            'w' => $origW,
            'h' => $origH,
            'mean' => round($mean, 1),
            'std_dev' => round($stdDev, 1),
            'bright_ratio' => round($brightRatio, 3),
            'lap_var' => round($lapVar, 1),
            'sharp_ratio' => round($sharpRatio, 4),
        ];

        // 1. Terlalu gelap (mis. malam tanpa flash / tertutup jari)
        if ($mean < 8.0 || ($mean < 12.0 && $stdDev < 8.0)) {
            Log::info('Image quality rejected (dark)', $metrics);
            return [
                'ok' => false,
                'reason' => 'Foto terlalu gelap sehingga bentuk dan tulang daun tidak terbaca. Nyalakan lampu kilat atau pindah ke tempat terang lalu foto ulang.',
                'metrics' => $metrics,
            ];
        }

        // 2. Terlalu silau / overexposed putih
        if (($mean > 250.0 && $stdDev < 8.0) || $brightRatio > 0.97) {
            Log::info('Image quality rejected (glare)', $metrics);
            return [
                'ok' => false,
                'reason' => 'Foto terlalu silau atau terlalu terang (overexposed). Hindari sorotan cahaya langsung dan foto ulang dari sudut sedikit miring.',
                'metrics' => $metrics,
            ];
        }

        // 3. Buram / goyang berat atau bidang polos tanpa tekstur
        if ($stdDev < 6.0 || $lapVar < 3.0) {
            Log::info('Image quality rejected (extreme_blur_or_flat)', $metrics);
            return [
                'ok' => false,
                'reason' => 'Foto tampak sangat buram atau polos tanpa detail daun. Ketuk layar untuk mengunci fokus lalu foto ulang.',
                'metrics' => $metrics,
            ];
        }

        return ['ok' => true, 'reason' => null, 'metrics' => $metrics];
    }

    public function checkImageQuality(string $imagePath): ?string
    {
        $res = $this->inspectImageQuality($imagePath);
        return $res['ok'] ? null : (string) ($res['reason'] ?? 'Kualitas foto belum memenuhi syarat.');
    }

    public function canonicalScientificName(string $rawName): string
    {
        $clean = str_replace(['×', '✕'], ' ', trim($rawName));
        $clean = preg_replace('/\s*\([^)]*\)/', '', $clean);
        $clean = preg_replace('/\s+/', ' ', trim((string) $clean));

        if ($clean === '') {
            return '';
        }

        $parts = explode(' ', $clean);
        $parts[0] = ucfirst(strtolower($parts[0]));

        for ($i = 1; $i < count($parts); $i++) {
            $parts[$i] = strtolower($parts[$i]);
        }

        return implode(' ', $parts);
    }

    private function normalizeSpeciesSynonym(string $sci): string
    {
        $clean = strtolower(trim($sci));
        $parts = array_values(array_filter(preg_split('/\s+/', $clean)));
        $bin = count($parts) >= 2 ? ($parts[0] . ' ' . $parts[1]) : $clean;
        $synonyms = [
            'erigeron bonariensis' => 'erigeron sumatrensis',
            'conyza sumatrensis' => 'erigeron sumatrensis',
            'conyza bonariensis' => 'erigeron sumatrensis',
            'microsorum scolopendria' => 'phymatosorus scolopendria',
            'piper crocatum' => 'piper ornatum',
            'cycas rumphii' => 'cycas revoluta',
            'phyllanthus urinaria' => 'phyllanthus niruri',
            'phyllanthus amarus' => 'phyllanthus niruri',
            'manihot utilissima' => 'manihot esculenta',
            'serissa foetida' => 'serissa japonica',
            'premna microphylla' => 'premna serratifolia',
            'premna obtusifolia' => 'premna serratifolia',
            'laportea interrupta' => 'laportea aestuans',
            'cnidoscolus chayamansa' => 'cnidoscolus aconitifolius',
        ];
        return $synonyms[$bin] ?? $bin;
    }

    /**
     * Potong setiap bounding box (maksimal 5 spesimen) pada multi-scan
     * lalu verifikasi paralel ke Pl@ntNet dengan rotasi API key.
     */
    private function verifyMultiCropsWithPlantNet(string $rawBytes, array $parsed, array $plantNetKeys): array
    {
        if (empty($plantNetKeys) || !function_exists('imagecreatefromstring') || !function_exists('imagecrop')) {
            return $parsed;
        }

        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return $parsed;
        }

        $imgW = imagesx($src);
        $imgH = imagesy($src);
        if ($imgW < 100 || $imgH < 100) {
            $src = null;
            return $parsed;
        }

        $crops = [];
        foreach (array_slice($parsed['detected_plants'], 0, 5, true) as $idx => $plant) {
            $box = $plant['box_2d'] ?? null;
            if (!is_array($box) || count($box) < 4) {
                continue;
            }
            [$ymin, $xmin, $ymax, $xmax] = array_map('intval', array_slice($box, 0, 4));
            $ymin = max(0, min(999, $ymin));
            $xmin = max(0, min(999, $xmin));
            $ymax = max($ymin + 1, min(1000, $ymax));
            $xmax = max($xmin + 1, min(1000, $xmax));

            $boxW = $xmax - $xmin;
            $boxH = $ymax - $ymin;
            if ($idx === 0 && $boxW > 850 && $boxH > 850) {
                continue;
            }

            $padX = (int) round($boxW * 0.08);
            $padY = (int) round($boxH * 0.08);
            $cX1 = max(0, (int) floor((($xmin - $padX) / 1000) * $imgW));
            $cY1 = max(0, (int) floor((($ymin - $padY) / 1000) * $imgH));
            $cX2 = min($imgW, (int) ceil((($xmax + $padX) / 1000) * $imgW));
            $cY2 = min($imgH, (int) ceil((($ymax + $padY) / 1000) * $imgH));

            $cropW = $cX2 - $cX1;
            $cropH = $cY2 - $cY1;
            if ($cropW < 60 || $cropH < 60) {
                continue;
            }

            $cropped = @imagecrop($src, [
                'x' => $cX1,
                'y' => $cY1,
                'width' => $cropW,
                'height' => $cropH,
            ]);
            if ($cropped === false) {
                continue;
            }

            ob_start();
            imagejpeg($cropped, null, 85);
            $cropBytes = ob_get_clean();
            $cropped = null;

            if (is_string($cropBytes) && $cropBytes !== '') {
                $crops[$idx] = $cropBytes;
            }
        }
        $src = null;

        if (empty($crops)) {
            return $parsed;
        }

        try {
            $keyCount = count($plantNetKeys);
            $responses = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($crops, $plantNetKeys, $keyCount) {
                $i = 0;
                foreach ($crops as $idx => $bytes) {
                    $key = $plantNetKeys[$i % $keyCount];
                    $i++;
                    $pool->as((string) $idx)
                        ->connectTimeout(3)
                        ->timeout(6)
                        ->attach('images', $bytes, "crop_{$idx}.jpg")
                        ->post('https://my-api.plantnet.org/v2/identify/all?api-key=' . urlencode($key), [
                            'organs' => 'auto',
                        ]);
                }
            });

            foreach ($crops as $idx => $_bytes) {
                $resp = $responses[(string) $idx] ?? null;
                if (!$resp || !method_exists($resp, 'successful') || !$resp->successful()) {
                    continue;
                }

                $cands = [];
                foreach (array_slice($resp->json('results', []), 0, 5) as $r) {
                    $sci = trim((string) data_get($r, 'species.scientificNameWithoutAuthor', ''));
                    if ($sci === '') {
                        continue;
                    }
                    $commonNames = data_get($r, 'species.commonNames', []);
                    $cands[] = [
                        'scientific_name' => $sci,
                        'score_percent' => round(((float) ($r['score'] ?? 0)) * 100, 1),
                        'family' => trim((string) data_get($r, 'species.family.scientificNameWithoutAuthor', '')),
                        'common_names' => is_array($commonNames) ? array_values(array_filter(array_map('strval', $commonNames))) : [],
                    ];
                }
                if (!empty($cands)) {
                    $parsed['detected_plants'][$idx]['_pn_crop_candidates'] = $cands;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Verifikasi paralel multi-crop Pl@ntNet dilewati: ' . $e->getMessage());
        }

        return $parsed;
    }

    private function applyBotanicalGuardrails(array $parsed, array $pnCandidates): array
    {
        if (empty($parsed['detected_plants']) || !is_array($parsed['detected_plants'])) {
            $parsed['detected_plants'] = [];
            return $parsed;
        }

        $totalPlants = count($parsed['detected_plants']);
        $coldClimateIgnore = [
            'polypodium cambricum',
            'cornus sericea',
            'cornus amomum',
            'ocotea foetens',
            'coussapoa ',
        ];

        foreach ($parsed['detected_plants'] as $idx => &$plant) {
            $isStage1Locked = !empty($plant['_stage1_locked']);
            unset($plant['_stage1_locked']);
            unset($plant['_match_source']);
            $isFallbackOnly = !empty($plant['_is_pn_fallback']);
            unset($plant['_is_pn_fallback']);

            $cropCands = $plant['_pn_crop_candidates'] ?? null;
            unset($plant['_pn_crop_candidates']);

            // Tentukan kandidat Pl@ntNet yang berlaku untuk spesimen ini
            if (is_array($cropCands) && !empty($cropCands)) {
                $plantPn = $cropCands;
            } elseif ($totalPlants === 1) {
                $plantPn = $pnCandidates;
            } else {
                $box = $plant['box_2d'] ?? null;
                $coversFrame = is_array($box) && count($box) >= 4
                    && ((int) $box[2] - (int) $box[0]) > 850
                    && ((int) $box[3] - (int) $box[1]) > 850;
                $plantPn = ($idx === 0 && $coversFrame) ? $pnCandidates : [];
            }

            $topPn = $plantPn[0] ?? null;
            $topPnRawSci = is_array($topPn) ? trim((string) ($topPn['scientific_name'] ?? '')) : '';
            $topPnScore = is_array($topPn) ? (float) ($topPn['score_percent'] ?? 0) : 0.0;
            $topPnBin = $topPnRawSci !== '' ? $this->normalizeSpeciesSynonym($this->canonicalScientificName($topPnRawSci)) : '';

            $isIgnoredCold = false;
            foreach ($coldClimateIgnore as $ig) {
                if ($topPnBin !== '' && str_starts_with($topPnBin, $ig)) {
                    $isIgnoredCold = true;
                    break;
                }
            }

            $runnerUps = [];
            foreach (array_slice($plantPn, 0, 3) as $cand) {
                $cName = trim((string) ($cand['scientific_name'] ?? ''));
                $cSc = round((float) ($cand['score_percent'] ?? 0), 1);
                if ($cName !== '') {
                    $runnerUps[] = "{$cName} ({$cSc}%)";
                }
            }

            $gemSciRaw = trim((string) ($plant['scientific_name'] ?? ''));
            $gemBin = $gemSciRaw !== '' ? $this->normalizeSpeciesSynonym($this->canonicalScientificName($gemSciRaw)) : '';
            $gemNameRaw = trim((string) ($plant['common_name_id'] ?? $gemSciRaw));
            $geminiConf = (int) ($plant['confidence'] ?? 0);
            $isConf = (bool) ($plant['is_confident_species'] ?? false);

            $matchingPnScore = null;
            if ($gemBin !== '') {
                foreach (array_slice($plantPn, 0, 3) as $cand) {
                    $cBin = $this->normalizeSpeciesSynonym($this->canonicalScientificName((string) ($cand['scientific_name'] ?? '')));
                    if ($cBin !== '' && $cBin === $gemBin) {
                        $matchingPnScore = (float) ($cand['score_percent'] ?? 0);
                        break;
                    }
                }
            }

            if ($isStage1Locked) {
                $plant['confidence'] = max(52, min(96, $geminiConf));
                $plant['is_confident_species'] = true;
            } elseif ($isFallbackOnly) {
                $plant['confidence'] = min(75, $geminiConf);
                $plant['is_confident_species'] = false;
                $plant['_reject_note'] = "Layanan analisis mendalam sedang sibuk; kecocokan sementara Pl@ntNet mengarah ke {$gemNameRaw} ({$gemSciRaw}, {$topPnScore}%).";
            } elseif ($topPnBin !== '' && $gemBin !== '' && $gemBin === $topPnBin && $topPnScore >= 25.0) {
                // Sepakat top-1 Pl@ntNet + Gemini
                $blended = (int) round(($topPnScore * 0.55) + ($geminiConf * 0.45));
                $plant['confidence'] = max(70, min(96, $blended));
                $plant['is_confident_species'] = true;
            } elseif ($matchingPnScore !== null && $matchingPnScore >= 18.0) {
                // Sepakat dalam top-3 Pl@ntNet
                $blended = (int) round(($geminiConf * 0.65) + ($matchingPnScore * 0.35));
                $plant['confidence'] = max(62, min(86, $blended));
                $plant['is_confident_species'] = true;
            } elseif ($topPnScore >= 55.0 && $topPnBin !== '' && !$isIgnoredCold) {
                // Konflik kuat Pl@ntNet vs Gemini -> jangan menebak dan jangan kotori katalog global
                $plant['confidence'] = min($geminiConf, 45);
                $plant['is_confident_species'] = false;
                $plant['_reject_note'] = "Ciri daun masih mirip dengan beberapa jenis lain ({$gemNameRaw} dan {$topPnRawSci}). Tambahkan foto batang, bunga, atau buah agar lebih pasti.";
            } elseif ($topPnScore >= 35.0 && $topPnScore < 55.0 && $topPnBin !== '' && !$isIgnoredCold) {
                // Konflik sedang Pl@ntNet vs Gemini -> tahan dari tebakan yakin & jangan simpan ke global
                $plant['confidence'] = min($geminiConf, 48);
                $plant['is_confident_species'] = false;
                $plant['_reject_note'] = "Ciri daun masih mirip dengan beberapa jenis lain ({$gemNameRaw}, " . implode(', ', array_slice($runnerUps, 0, 2)) . "). Tambahkan foto batang, bunga, atau buah agar lebih pasti.";
            } elseif ($topPnScore >= 20.0 && $topPnScore < 35.0 && $topPnBin !== '' && !$isIgnoredCold) {
                // Ketidaksepakatan ringan -> lolos hanya bila visual sangat tegas (>=85%), tetap bertanda perlu verifikasi
                if ($isConf && $geminiConf >= 85) {
                    $plant['confidence'] = min($geminiConf, 68);
                    $plant['is_confident_species'] = true;
                } else {
                    $plant['confidence'] = min($geminiConf, 48);
                    $plant['is_confident_species'] = false;
                    $plant['_reject_note'] = "Ciri daun masih mirip dengan beberapa jenis lain (" . implode(', ', array_slice($runnerUps, 0, 2)) . "). Tambahkan foto batang, bunga, atau buah agar lebih pasti.";
                }
            } else {
                // Pl@ntNet tidak aktif / skor < 20% / spesies asing -> hormati kejujuran skor Gemini tanpa inflasi
                if ($isConf && $geminiConf >= 66 && $gemSciRaw !== '') {
                    $plant['confidence'] = min(84, $geminiConf);
                    $plant['is_confident_species'] = true;
                } else {
                    $plant['confidence'] = min($geminiConf, 48);
                    $plant['is_confident_species'] = false;
                    $plant['_reject_note'] = "Ciri daun pada foto masih mirip dengan beberapa jenis lain (dugaan sementara: {$gemNameRaw}). Tambahkan foto batang, bunga, atau buah agar lebih pasti.";
                }
            }

            $sci = strtolower(trim((string) ($plant['scientific_name'] ?? '')));
            $common = strtolower(trim((string) ($plant['common_name_id'] ?? '')));

            $localLower = strtolower(trim((string) ($plant['local_name'] ?? '')));
            $isPinkOrRedAglaonema = (
                (str_contains($sci, 'aglaonema') || str_contains($common, 'aglonema') || str_contains($common, 'aglaonema') || str_contains($localLower, 'aglonema'))
                && (
                    str_contains($sci, 'rotundum')
                    || str_contains($sci, 'costatum')
                    || str_contains($common, 'pink')
                    || str_contains($common, 'merah')
                    || str_contains($common, 'red')
                    || str_contains($common, 'anjamani')
                    || str_contains($common, 'valentine')
                    || str_contains($common, 'sumatra')
                    || str_contains($localLower, 'pink')
                    || str_contains($localLower, 'merah')
                )
            );

            if ($isPinkOrRedAglaonema) {
                $plant['is_toxic'] = true;
                $plant['common_name_id'] = 'Aglonema Merah / Pink (Beracun)';
                if ($sci === '' || $sci === 'aglaonema' || str_contains($sci, 'dieffenbachia')) {
                    $plant['scientific_name'] = 'Aglaonema rotundum';
                }
                $plant['local_name'] = 'Aglonema Pink, Aglonema Merah, Sri Rejeki Merah, Chinese Evergreen';
                if (trim((string) ($plant['safety_warning'] ?? '')) === '') {
                    $plant['safety_warning'] = 'Seluruh bagian tanaman mengandung kristal kalsium oksalat (raphides) yang dapat menyebabkan iritasi mulut, tenggorokan, dan saluran cerna jika tertelan. Jauhkan dari anak-anak dan hewan peliharaan.';
                }
            } elseif (str_contains($sci, 'dieffenbachia')) {
                $plant['is_toxic'] = true;
                $plant['common_name_id'] = 'Sri Rejeki (Beracun)';
                if (trim((string) ($plant['local_name'] ?? '')) === '') {
                    $plant['local_name'] = 'Sri Rejeki, Daun Bahagia, Dieffenbachia';
                }
            } elseif (str_contains($sci, 'aglaonema')) {
                $plant['is_toxic'] = true;
                $plant['common_name_id'] = 'Aglonema Hijau / Perak (Beracun)';
                if ($sci === '' || $sci === 'aglaonema' || str_contains($sci, 'hybrid')) {
                    $plant['scientific_name'] = 'Aglaonema commutatum';
                }
                $plant['local_name'] = 'Aglonema Hijau, Aglonema Perak, Sri Rejeki Perak, Chinese Evergreen';
            }

            if (
                str_contains($sci, 'cayratia')
                || str_contains($sci, 'ampelopsis')
                || str_contains($sci, 'parthenocissus')
                || str_contains($sci, 'menispermum')
            ) {
                $plant['is_toxic'] = true;
                $plant['common_name_id'] = 'Anggur Liar / Galing (Beracun)';
                $plant['local_name'] = 'Anggur Liar, Galing, Lakum, Moonseed';
                $plant['safety_warning'] = 'Tumbuhan rambat kerabat anggur liar ini mengandung senyawa/kristal iritan yang beracun jika dikonsumsi. Jangan disamakan dengan anggur budidaya (Vitis vinifera).';
            }

            if (
                str_starts_with($sci, 'ficus racemosa')
                || str_contains($common, 'crattock')
                || str_contains($common, 'cluster fig')
                || $common === 'loa'
                || $common === 'pohon loa'
            ) {
                $plant['common_name_id'] = 'Loa';
                $plant['scientific_name'] = 'Ficus racemosa';
                $plant['local_name'] = 'Loa, Pohon Loa, Ara, Elo';
            }

            if (
                (str_starts_with($sci, 'vitis ') || str_contains($common, 'anggur') || str_contains($common, 'grape'))
                && !str_contains($sci, 'ampelopsis')
                && !str_contains($sci, 'parthenocissus')
                && !str_contains($sci, 'menispermum')
            ) {
                $plant['is_toxic'] = false;
                $plant['common_name_id'] = 'Anggur';
                if (trim((string) ($plant['local_name'] ?? '')) === '') {
                    $plant['local_name'] = 'Anggur, Daun Anggur';
                }
                $plant['safety_warning'] = 'Daun anggur budidaya aman diolah dalam takaran wajar. Namun bentuk daunnya menyerupai tanaman rambat liar yang tidak aman dikonsumsi (seperti Menispermum/moonseed), pastikan daun berasal dari tanaman anggur budidaya yang jelas.';
            }

            $conf = (int) ($plant['confidence'] ?? 0);
            if ($conf < 78 && !empty($runnerUps)) {
                $altText = ' Kandidat botani pembanding Pl@ntNet: ' . implode(', ', $runnerUps) . '.';
                $desc = trim((string) ($plant['description'] ?? ''));
                if (!str_contains($desc, 'Kandidat botani pembanding')) {
                    $plant['description'] = $desc . $altText;
                }
            }
            if ($conf < 78 && !($plant['is_toxic'] ?? false)) {
                $warn = trim((string) ($plant['safety_warning'] ?? ''));
                if (!str_contains(strtolower($warn), 'perlu verifikasi')) {
                    $plant['safety_warning'] = trim("Perlu verifikasi ({$conf}%): bentuk daun mirip spesies lain. Cocokkan ciri batang, getah, aroma, bunga, atau buah dengan foto referensi sebelum dimanfaatkan. " . $warn);
                }
            }

            // GERBANG KONSISTENSI TOKSISITAS UNIVERSAL (Mencegah kontradiksi teks vs lencana)
            $toxicGenera = [
                'cycas ', 'solanum diphyllum', 'solanum pseudocapsicum', 'solanum dulcamara', 'solanum mammosum',
                'datura ', 'brugmansia ', 'atropa ', 'nerium ', 'cascabela ', 'thevetia ', 'cerbera ',
                'ricinus ', 'jatropha ', 'abrus ', 'dieffenbachia ', 'aglaonema ', 'alocasia ', 'caladium ',
                'philodendron ', 'monstera ', 'epipremnum ', 'spathiphyllum ', 'anthurium ', 'adenium ',
                'allamanda ', 'catharanthus ', 'lantana ', 'gloriosa ', 'digitalis ', 'aconitum ', 'conium ',
                'phytolacca ', 'nicotiana ', 'strychnos ', 'antiaris ', 'excoecaria ', 'urtica ', 'laportea ',
                'dioscorea hispida', 'crinum ', 'hippeastrum ', 'euphorbia tirucalli', 'euphorbia pulcherrima', 'euphorbia milii',
            ];
            $safeExclusions = [
                'syzygium polyanthum', 'cnidoscolus ', 'vitis ', 'amaranthus ', 'moringa ', 'tamarindus ', 'curcuma ',
                'zingiber ', 'boesenbergia ', 'alpinia ', 'piper betle', 'piper ornatum', 'peperomia ',
                'pandanus amaryllifolius', 'carica papaya', 'anredera cordifolia', 'davallia ', 'phymatosorus ',
                'microsorum ', 'melastoma ', 'asystasia ', 'erigeron ', 'hibiscus sabdariffa', 'clitoria ternatea',
            ];
            $isSafeExcluded = false;
            foreach ($safeExclusions as $safePfx) {
                if (str_starts_with($sci, $safePfx)) {
                    $isSafeExcluded = true;
                    break;
                }
            }

            $forceToxic = false;
            if (!$isSafeExcluded) {
                foreach ($toxicGenera as $toxPfx) {
                    if (str_starts_with($sci, $toxPfx)) {
                        $forceToxic = true;
                        break;
                    }
                }
                if (!$forceToxic) {
                    $textBlob = strtolower(
                        ($plant['description'] ?? '') . ' ' .
                        ($plant['traditional_usage'] ?? '') . ' ' .
                        ($plant['preparation_method'] ?? '') . ' ' .
                        ($plant['safety_warning'] ?? '')
                    );
                    $explicitlySafe = preg_match('/(tidak beracun|aman dikonsumsi|aman diolah|sayuran aman|bumbu dapur)/i', $textBlob);
                    $explicitlyToxic = preg_match('/(tanaman beracun|bersifat beracun|sangat beracun|toksik|mematikan|tidak untuk dikonsumsi|mengandung racun|alkaloid beracun|alkaloid toksik|berbahaya jika tertelan)/i', $textBlob);
                    if ($explicitlyToxic && !$explicitlySafe) {
                        $forceToxic = true;
                    }
                }
            }

            if ($forceToxic) {
                $plant['is_toxic'] = true;
                $plant['common_name_id'] = $this->sanitizeCommonName((string) ($plant['common_name_id'] ?? ''), true);
            }

            // Cegah nama Latin mentah lolos ke common_name_id (hanya ganti bila benar-benar kosong / sama dengan scientific_name)
            $curCommon = trim((string) ($plant['common_name_id'] ?? ''));
            $curSci = trim((string) ($plant['scientific_name'] ?? ''));
            $sciParts = array_values(array_filter(preg_split('/\s+/', $curSci)));
            $sciBin = count($sciParts) >= 2 ? ($sciParts[0] . ' ' . $sciParts[1]) : $curSci;
            if ($curCommon === '' || strcasecmp($curCommon, $curSci) === 0 || ($sciBin !== '' && strcasecmp($curCommon, $sciBin) === 0)) {
                $mapped = $this->mapGenusToIndonesianName($curSci);
                if ($mapped !== '') {
                    $plant['common_name_id'] = $this->sanitizeCommonName($mapped, (bool) ($plant['is_toxic'] ?? false));
                }
            }

        }
        unset($plant);

        $keptPlants = [];
        $rejectNotes = [];
        foreach ($parsed['detected_plants'] as $checked) {
            $cScore = (int) ($checked['confidence'] ?? 0);
            $cOk = (bool) ($checked['is_confident_species'] ?? false);
            $cSci = trim((string) ($checked['scientific_name'] ?? ''));
            $note = trim((string) ($checked['_reject_note'] ?? ''));
            unset($checked['_reject_note']);
            if ($cSci === '') {
                continue;
            }
            if ($cOk && $cScore >= 52) {
                $keptPlants[] = $checked;
            } elseif ($note !== '') {
                $rejectNotes[] = $note;
            } else {
                $cName = trim((string) ($checked['common_name_id'] ?? $cSci));
                $rejectNotes[] = "Ciri daun terlalu mirip beberapa spesies (kandidat sementara: {$cName} / {$cSci}, keyakinan {$cScore}%).";
            }
        }

        $parsed['detected_plants'] = $keptPlants;
        if (empty($keptPlants)) {
            $baseReason = trim((string) ($parsed['rejection_reason'] ?? ''));
            $joined = !empty($rejectNotes) ? implode(' ', array_slice($rejectNotes, 0, 2)) : $baseReason;
            $parsed['rejection_reason'] = trim($joined . ' Silakan ambil foto lebih dekat dengan cahaya terang yang menyertakan tangkai, batang, bunga, atau buah agar identifikasi akurat.');
        }

        return $parsed;
    }
    private function decodeVisionJson(string $rawText): ?array
    {
        $trimmed = trim($rawText);
        if ($trimmed === '') {
            return null;
        }

        $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed);$trimmed = preg_replace('/\s*```$/', '', (string) $trimmed);

        $decoded = json_decode(trim((string) $trimmed), true);
        if (!is_array($decoded)) {
            return null;
        }

        $plants = [];
        foreach (($decoded['detected_plants'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $box = null;
            if (is_array($item['box_2d'] ?? null) && count($item['box_2d']) >= 4) {
                $box = array_map(
                    fn ($v) => max(0, min(1000, (int) $v)),
                    array_slice($item['box_2d'], 0, 4)
                );
            }

            $plant = [
                'common_name_id' => $this->sanitizeCommonName((string) ($item['common_name_id'] ?? ''), (bool) ($item['is_toxic'] ?? false)),
                'scientific_name' => trim((string) ($item['scientific_name'] ?? '')),
                'local_name' => trim((string) ($item['local_name'] ?? '')),
                'description' => trim((string) ($item['description'] ?? '')),
                'plant_parts_used' => trim((string) ($item['plant_parts_used'] ?? 'Daun')),
                'traditional_usage' => trim((string) ($item['traditional_usage'] ?? '')),
                'preparation_method' => trim((string) ($item['preparation_method'] ?? '')),
                'dosage_notes' => trim((string) ($item['dosage_notes'] ?? '')),
                'contraindications' => trim((string) ($item['contraindications'] ?? '')),
                'scientific_reference' => trim((string) ($item['scientific_reference'] ?? 'Rujukan Botani & Etnofarmakologi')),
                'lab_evidence' => isset($item['lab_evidence']) ? trim((string) $item['lab_evidence']) : null,
                'clinical_evidence' => isset($item['clinical_evidence']) ? trim((string) $item['clinical_evidence']) : null,
                'safety_warning' => trim((string) ($item['safety_warning'] ?? 'Gunakan sesuai takaran wajar dan konsultasikan dengan tenaga kesehatan bila memiliki kondisi medis tertentu.')),
                'is_toxic' => (bool) ($item['is_toxic'] ?? false),
                'is_confident_species' => (bool) ($item['is_confident_species'] ?? true),
                'confidence' => (int) ($item['confidence'] ?? 72),
                'box_2d' => $box,
            ];

            $this->normalizeSpeciesIdentity($plant);
            $plants[] = $plant;
        }

        return [
            'is_plant' => (bool) ($decoded['is_plant'] ?? false),
            'is_cooked_or_processed_food' => (bool) ($decoded['is_cooked_or_processed_food'] ?? false),
            'rejection_reason' => isset($decoded['rejection_reason']) ? trim((string) $decoded['rejection_reason']) : null,
            'detected_plants' => $plants,
        ];
    }

    private function normalizeSpeciesIdentity(array &$plant): void
    {
        $sciLower = strtolower($plant['scientific_name']);

        $commonLower = strtolower($plant['common_name_id']);
        $localLower = strtolower($plant['local_name']);
        if (
            (str_contains($sciLower, 'aglaonema') || str_contains($commonLower, 'aglonema') || str_contains($commonLower, 'aglaonema'))
            && (
                str_contains($sciLower, 'rotundum')
                || str_contains($sciLower, 'costatum')
                || str_contains($commonLower, 'pink')
                || str_contains($commonLower, 'merah')
                || str_contains($commonLower, 'anjamani')
                || str_contains($commonLower, 'valentine')
                || str_contains($localLower, 'pink')
                || str_contains($localLower, 'merah')
            )
        ) {
            $plant['is_toxic'] = true;
            $plant['common_name_id'] = 'Aglonema Merah / Pink (Beracun)';
            $plant['local_name'] = 'Aglonema Pink, Aglonema Merah, Sri Rejeki Merah, Chinese Evergreen';
            return;
        }

        if (str_contains($sciLower, 'anredera cordifolia')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Binahong';
            $plant['scientific_name'] = 'Anredera cordifolia';
            if ($plant['local_name'] === '' || stripos($plant['local_name'], 'binahong') === false) {
                $plant['local_name'] = 'Binahong, Gondola';
            }
            return;
        }

        if (str_starts_with($sciLower, 'piper betle')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Sirih Hijau';
            $plant['scientific_name'] = 'Piper betle';
            if ($plant['local_name'] === '' || stripos($plant['local_name'], 'sirih') === false) {
                $plant['local_name'] = 'Sirih, Sirih Hijau, Suruh, Daun Sirih';
            }
            return;
        }

        if (str_starts_with($sciLower, 'melastoma malabathricum') || str_starts_with($sciLower, 'melastoma affine')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Senduduk (Harendong)';
            $plant['scientific_name'] = 'Melastoma malabathricum';
            $plant['local_name'] = 'Senduduk, Harendong, Senggani, Kluruk';
            return;
        }

        if (str_starts_with($sciLower, 'asystasia gangetica')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Rumput Israel (Ara Sungsang)';
            $plant['scientific_name'] = 'Asystasia gangetica';
            $plant['local_name'] = 'Rumput Israel, Ara Sungsang, Bayam Keremi';
            return;
        }

        if (str_starts_with($sciLower, 'cnidoscolus aconitifolius') || str_starts_with($sciLower, 'cnidoscolus chayamansa')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Pepaya Jepang';
            $plant['scientific_name'] = 'Cnidoscolus aconitifolius';
            $plant['local_name'] = 'Pepaya Jepang, Chaya, Daun Pepaya Jepang';
            return;
        }

        if (str_starts_with($sciLower, 'manihot esculenta') || str_starts_with($sciLower, 'manihot utilissima')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Singkong';
            $plant['scientific_name'] = 'Manihot esculenta';
            $plant['local_name'] = 'Singkong, Daun Singkong, Ubi Kayu, Ketela Pohon';
            return;
        }

        if (str_starts_with($sciLower, 'phyllanthus niruri') || str_starts_with($sciLower, 'phyllanthus urinaria') || str_starts_with($sciLower, 'phyllanthus amarus')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Meniran Hijau';
            $plant['scientific_name'] = 'Phyllanthus niruri';
            $plant['local_name'] = 'Meniran, Meniran Hijau, Meniran Merah, Dukung Anak';
            return;
        }

        if (str_starts_with($sciLower, 'laportea ') || str_starts_with($sciLower, 'dendrocnide ')) {
            $plant['is_toxic'] = true;
            $plant['common_name_id'] = 'Daun Gatal (Beracun)';
            if (trim((string) ($plant['local_name'] ?? '')) === '') {
                $plant['local_name'] = 'Daun Gatal, Lateng, Jelatang Gajah';
            }
            return;
        }

        if (str_starts_with($sciLower, 'cycas ')) {
            $plant['is_toxic'] = true;
            $plant['common_name_id'] = 'Pakis Haji / Penawar Jambe (Beracun)';
            $plant['local_name'] = 'Pakis Haji, Penawar Jambe, Sikas';
            if (trim((string) ($plant['safety_warning'] ?? '')) === '') {
                $plant['safety_warning'] = 'Seluruh bagian tanaman (terutama biji dan daun muda) mengandung toksin cycasin dan BMAA yang bersifat neurotoksik dan merusak hati. Dilarang dikonsumsi mentah.';
            }
            return;
        }

        if (str_starts_with($sciLower, 'solanum diphyllum') || str_starts_with($sciLower, 'solanum pseudocapsicum')) {
            $plant['is_toxic'] = true;
            $plant['common_name_id'] = 'Terong-terongan Semak (Beracun)';
            $plant['local_name'] = 'Terong-terongan Semak, Jeruk-jerukan Hias';
            $plant['safety_warning'] = 'Mengandung senyawa glikoalkaloid (solanin/etioline) yang beracun dan dapat menyebabkan mual, muntah, diare, hingga gangguan saraf jika buah atau daunnya tertelan.';
            return;
        }

        if (str_starts_with($sciLower, 'erigeron ') || str_starts_with($sciLower, 'conyza ')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Jelantir';
            $plant['local_name'] = 'Jelantir, Sintrong, Moncor-moncor';
            return;
        }

        if (str_starts_with($sciLower, 'davallia ')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Pakis Kaki Kelinci';
            $plant['local_name'] = 'Pakis Kaki Kelinci, Paku Tertutup';
            return;
        }

        if (str_starts_with($sciLower, 'phymatosorus scolopendria') || str_starts_with($sciLower, 'microsorum scolopendria')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Paku Wangi';
            $plant['local_name'] = 'Paku Wangi, Paku Cecerenean';
            return;
        }

        if (str_contains($sciLower, 'cycas revoluta')) {
            $plant['is_toxic'] = true;
            $plant['common_name_id'] = 'Pakis Haji (Beracun)';
            if ($plant['local_name'] === '' || stripos($plant['local_name'], 'pakis haji') === false) {
                $plant['local_name'] = 'Pakis Haji, Sikas';
            }
            return;
        }

        if (
            str_contains($sciLower, 'premna microphylla') ||
            str_contains($sciLower, 'premna serratifolia') ||
            str_contains($sciLower, 'premna obtusifolia')
        ) {
            $plant['common_name_id'] = 'Sancang (Buas-buas)';
            $plant['local_name'] = 'Sancang, Buas-buas, Singkil';
            return;
        }

        if (
            str_contains($sciLower, 'serissa japonica') ||
            str_contains($sciLower, 'serissa foetida')
        ) {
            $plant['common_name_id'] = 'Saeng Simbar (Seng Simbur)';
            $plant['local_name'] = 'Saeng Simbar, Seng Simbur, Serissa';
            return;
        }

        if (str_contains($sciLower, 'ficus racemosa')) {
            $plant['common_name_id'] = 'Loa';
            if ($plant['local_name'] === '' || stripos($plant['local_name'], 'loa') === false) {
                $plant['local_name'] = 'Loa, Elo';
            }
            return;
        }

        if (str_contains($sciLower, 'vitis vinifera') || str_contains($sciLower, 'vitis labrusca') || str_starts_with($sciLower, 'vitis ')) {
            $plant['is_toxic'] = false;
            $plant['common_name_id'] = 'Anggur';
            if ($plant['local_name'] === '' || stripos($plant['local_name'], 'anggur') === false) {
                $plant['local_name'] = 'Anggur, Daun Anggur';
            }
            $plant['safety_warning'] = 'Daun anggur budidaya aman diolah dalam takaran wajar, namun bentuk daunnya mirip dengan tanaman rambat liar yang tidak aman dikonsumsi (seperti Menispermum/moonseed). Pastikan daun berasal dari pohon anggur budidaya yang jelas sebelum dikonsumsi.';
        }
        $exactMap = [
            'alternanthera sissoo' => ['Bayam Brazil', 'Alternanthera sissoo', 'Bayam Brazil, Sissoo Spinach'],
            'tagetes erecta' => ['Tahi Kotok', 'Tagetes erecta', 'Tahi Kotok, Gumitir, Marigold'],
            'cosmos caudatus' => ['Kenikir', 'Cosmos caudatus', 'Kenikir, Ulam Raja'],
        ];
        foreach ($exactMap as $pfx => $meta) {
            if (str_starts_with($sciLower, $pfx)) {
                [$plant['common_name_id'], $plant['scientific_name'], $plant['local_name']] = $meta;
                $plant['is_toxic'] = false;
            }
        }
        foreach (['amaranthus tricolor', 'amaranthus dubius', 'moringa oleifera', 'tamarindus indica', 'curcuma mangga', 'zingiber officinale', 'boesenbergia rotunda', 'alpinia purpurata', 'piper betle', 'peperomia pellucida'] as $sp) {
            if (str_starts_with($sciLower, $sp)) {
                $plant['is_toxic'] = false;
            }
        }
    }

    private function sanitizeCommonName(string $rawName, bool $isToxic): string
    {
        $hasToxicTag = $isToxic || (bool) preg_match('/\(\s*beracun\s*\)/i', $rawName);
        $clean = preg_replace('/\s*\([^)]*\)/', '', $rawName);
        $clean = preg_replace('/\s+/', ' ', trim((string) $clean));
        if ($clean === '') {
            return '';
        }
        return $hasToxicTag ? "{$clean} (Beracun)" : $clean;
    }
}
