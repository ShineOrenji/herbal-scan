<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BotanicalImageService
{
    public function normalizeTaxonQuery(string $scientificName): string
    {
        $clean = str_replace(['×', '✕'], ' ', trim($scientificName));
        $clean = preg_replace('/\s*\([^)]*\)/', '', $clean);
        $clean = preg_replace('/\b(subsp\.|ssp\.|var\.|f\.|cv\.)\s*/i', '', $clean);
        $clean = preg_replace('/[^a-zA-Z\s-]/', ' ', $clean);
        $parts = array_values(array_filter(preg_split('/\s+/', trim($clean))));

        if (count($parts) >= 3) {
            return ucfirst(strtolower($parts[0])) . ' ' . strtolower($parts[1]) . ' ' . strtolower($parts[2]);
        }

        if (count($parts) === 2) {
            return ucfirst(strtolower($parts[0])) . ' ' . strtolower($parts[1]);
        }

        return ucfirst(strtolower($parts[0] ?? ''));
    }

    public function extractBinomialOnly(string $scientificName): string
    {
        $full = $this->normalizeTaxonQuery($scientificName);
        $parts = array_values(array_filter(preg_split('/\s+/', $full)));

        if (count($parts) >= 2) {
            return $parts[0] . ' ' . $parts[1];
        }

        return $parts[0] ?? '';
    }

    private function buildCandidateQueries(string $scientificName, string $commonNameId = ''): array
    {
        $fullQuery = $this->normalizeTaxonQuery($scientificName);
        $binomial = $this->extractBinomialOnly($scientificName);
        $lowerSci = strtolower(trim($scientificName));
        $lowerCommon = strtolower(trim($commonNameId));

        $queries = [];

        if (str_contains($lowerSci, 'aglaonema') && (str_contains($lowerCommon, 'merah') || str_contains($lowerCommon, 'pink') || str_contains($lowerSci, 'hybrid'))) {
            $queries[] = 'Aglaonema rotundum';
            $queries[] = 'Aglaonema costatum';
            $queries[] = 'Aglaonema commutatum';
        }

        if ($fullQuery !== '' && !preg_match('/\b(hybrid|sp|spp)\b/i', $fullQuery)) {
            $queries[] = $fullQuery;
        }
        if ($binomial !== '' && !preg_match('/\b(hybrid|sp|spp)\b/i', $binomial)) {
            $queries[] = $binomial;
        }

        $parts = array_values(array_filter(preg_split('/\s+/', $fullQuery)));
        if (!empty($parts[0]) && (count($parts) === 1 || preg_match('/^(hybrid|sp|spp)$/i', $parts[1] ?? ''))) {
            $queries[] = ucfirst(strtolower($parts[0]));
        }

        return array_values(array_unique(array_filter($queries)));
    }

    /**
     * Ambil ID fenologi resmi langsung dari API controlled_terms iNaturalist (cache 30 hari).
     *
     * @return array<string, array{term_id: int, value_id: int}>
     */
    private function getINatPhenologyTerms(): array
    {
        return Cache::remember('inat_plant_phenology_terms_v1', 2592000, function () {
            try {
                $response = Http::timeout(4)
                    ->withHeaders([
                        'Accept' => 'application/json',
                        'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                    ])
                    ->get('https://api.inaturalist.org/v1/controlled_terms');

                if (!$response->successful()) {
                    return [];
                }

                $map = [];
                foreach ($response->json('results', []) as $term) {
                    if (strtolower((string) ($term['label'] ?? '')) !== 'plant phenology') {
                        continue;
                    }
                    $termId = (int) ($term['id'] ?? 0);
                    if ($termId <= 0) {
                        continue;
                    }
                    foreach ($term['values'] ?? [] as $val) {
                        $label = strtolower(trim((string) ($val['label'] ?? '')));
                        $valId = (int) ($val['id'] ?? 0);
                        if ($valId <= 0) {
                            continue;
                        }
                        if ($label === 'no evidence of flowering') {
                            $map['leaf'] = ['term_id' => $termId, 'value_id' => $valId];
                        } elseif ($label === 'flowering') {
                            $map['flower'] = ['term_id' => $termId, 'value_id' => $valId];
                        } elseif ($label === 'fruiting') {
                            $map['fruit'] = ['term_id' => $termId, 'value_id' => $valId];
                        }
                    }
                }

                return $map;
            } catch (\Throwable $e) {
                Log::info('Lookup controlled_terms iNaturalist dilewati: ' . $e->getMessage());
                return [];
            }
        });
    }

    private function preferredOrganOrder(string $commonNameId, string $plantPartsUsed): array
    {
        $nameLower = strtolower($commonNameId);
        $partsLower = strtolower($plantPartsUsed);

        if (preg_match('/\b(bunga|kembang|rosella|telang|amarilis|lili|mawar|melati)\b/i', $nameLower)
            || ($partsLower !== '' && str_contains($partsLower, 'bunga') && !str_contains($partsLower, 'daun'))) {
            return ['flower', 'leaf', 'fruit'];
        }

        if (preg_match('/\b(buah|jeruk|jambu|cabai|belimbing|asam|sirsak|nangka|namnam|ketapang)\b/i', $nameLower)) {
            return ['fruit', 'leaf', 'flower'];
        }

        return ['leaf', 'flower', 'fruit'];
    }

    public function fetchReferencePhoto(string $scientificName, string $commonNameId = ''): ?string
    {
        $photos = $this->fetchReferencePhotos($scientificName, $commonNameId, 1);
        return $photos[0] ?? null;
    }

    /**
     * Ambil hingga 5 foto referensi asli dengan target 1 Daun + 1 Bunga + 1 Buah secara paralel.
     * Slot yang belum terpenuhi otomatis dilengkapi dari foto takson, observasi umum, dan GBIF.
     *
     * @return array<int, string>
     */
    public function fetchReferencePhotos(string $scientificName, string $commonNameId = '', int $limit = 3, string $plantPartsUsed = ''): array
    {
        $limit = max(1, min(5, $limit));
        $photos = [];
        $seenPhotoKeys = [];
        $queries = $this->buildCandidateQueries($scientificName, $commonNameId);

        if (empty($queries)) {
            return [];
        }

        $addUnique = function (?string $url) use (&$photos, &$seenPhotoKeys, $limit): void {
            if (!$url || !str_starts_with($url, 'https://') || count($photos) >= $limit) {
                return;
            }
            $key = $this->photoDedupKey($url);
            if (isset($seenPhotoKeys[$key])) {
                return;
            }
            $seenPhotoKeys[$key] = true;
            $photos[] = $url;
        };

        // 1. Ambil 3 organ berbeda (Daun, Bunga, Buah) secara paralel untuk takson utama
        $primaryQuery = $queries[0];
        $phenology = $this->getINatPhenologyTerms();
        if (!empty($phenology) && $limit >= 2) {
            $order = $this->preferredOrganOrder($commonNameId, $plantPartsUsed);
            $activeSlots = [];
            foreach ($order as $slot) {
                if (isset($phenology[$slot])) {
                    $activeSlots[$slot] = $phenology[$slot];
                }
            }

            if (!empty($activeSlots)) {
                try {
                    $responses = Http::pool(function (Pool $pool) use ($primaryQuery, $activeSlots) {
                        foreach ($activeSlots as $slot => $meta) {
                            $pool->as($slot)
                                ->timeout(4)
                                ->withHeaders([
                                    'Accept' => 'application/json',
                                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                                ])
                                ->get('https://api.inaturalist.org/v1/observations', [
                                    'taxon_name' => $primaryQuery,
                                    'quality_grade' => 'research',
                                    'photos' => 'true',
                                    'term_id' => $meta['term_id'],
                                    'term_value_id' => $meta['value_id'],
                                    'per_page' => 6,
                                    'order_by' => 'votes',
                                ]);
                        }
                    });

                    foreach (array_keys($activeSlots) as $slot) {
                        $resp = $responses[$slot] ?? null;
                        if ($resp && method_exists($resp, 'successful') && $resp->successful()) {
                            $picked = $this->extractObservationPhotos($resp->json('results', []), $primaryQuery, 1, $seenPhotoKeys);
                            foreach ($picked as $u) {
                                $addUnique($u);
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::info('Pool fenologi iNaturalist dilewati: ' . $e->getMessage());
                }
            }
        }

        // 2. Pelengkap dari foto utama takson iNaturalist
        foreach ($queries as $q) {
            if (count($photos) >= $limit) {
                break;
            }
            $isGenusOnly = !str_contains($q, ' ');
            $addUnique($this->fetchFromINaturalist($q, str_word_count($q) >= 3, $isGenusOnly));
        }

        // 3. Pelengkap dari observasi Research-Grade umum iNaturalist
        foreach ($queries as $q) {
            if (count($photos) >= $limit) {
                break;
            }
            $obsUrls = $this->fetchObservationsFromINaturalist($q, $limit - count($photos), $seenPhotoKeys);
            foreach ($obsUrls as $u) {
                $addUnique($u);
            }
        }

        // 4. Pelengkap dari GBIF Global Biodiversity
        foreach ($queries as $q) {
            if (count($photos) >= $limit) {
                break;
            }
            $gbifUrls = $this->fetchMultipleFromGbif($q, $limit - count($photos), $seenPhotoKeys);
            foreach ($gbifUrls as $u) {
                $addUnique($u);
            }
        }

        return array_slice($photos, 0, $limit);
    }

    public function fetchBatchReferencePhotos(array $itemsMap): array
    {
        if (empty($itemsMap)) {
            return [];
        }

        $slice = array_slice($itemsMap, 0, 12, true);
        $queryMap = [];
        foreach ($slice as $id => $meta) {
            $cands = $this->buildCandidateQueries(
                (string) ($meta['scientific_name'] ?? ''),
                (string) ($meta['name'] ?? '')
            );
            if (!empty($cands[0])) {
                $queryMap[$id] = $cands[0];
            }
        }

        if (empty($queryMap)) {
            return [];
        }

        $resolved = [];

        try {
            $responses = Http::pool(function (Pool $pool) use ($queryMap) {
                foreach ($queryMap as $id => $taxonQuery) {
                    $pool->as((string) $id)
                        ->timeout(4)
                        ->withHeaders([
                            'Accept' => 'application/json',
                            'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                        ])
                        ->get('https://api.inaturalist.org/v1/taxa', [
                            'q' => $taxonQuery,
                            'rank' => 'genus,subspecies,variety,form,species',
                            'per_page' => 8,
                        ]);
                }
            });

            foreach ($queryMap as $id => $taxonQuery) {
                $resp = $responses[(string) $id] ?? null;
                if ($resp && method_exists($resp, 'successful') && $resp->successful()) {
                    $photo = $this->extractExactINatPhoto($resp->json('results', []), $taxonQuery, !str_contains($taxonQuery, ' '));
                    if ($photo !== null) {
                        $resolved[$id] = $photo;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::info('Batch iNaturalist lookup dilewati: ' . $e->getMessage());
        }

        return $resolved;
    }

    private function photoDedupKey(string $url): string
    {
        if (preg_match('/\/photos\/(\d+)\//', $url, $m)) {
            return 'inat_' . $m[1];
        }
        return strtolower(trim($url));
    }

    private function fetchFromINaturalist(string $taxonQuery, bool $preferInfraspecies, bool $allowGenus = false): ?string
    {
        try {
            $rank = $allowGenus
                ? 'genus,species'
                : ($preferInfraspecies ? 'subspecies,variety,form' : 'species,subspecies,variety');

            $response = Http::timeout(4)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                ])
                ->get('https://api.inaturalist.org/v1/taxa', [
                    'q' => $taxonQuery,
                    'rank' => $rank,
                    'per_page' => 8,
                ]);

            if (!$response->successful()) {
                return null;
            }

            return $this->extractExactINatPhoto($response->json('results', []), $taxonQuery, $allowGenus);
        } catch (\Throwable) {
            return null;
        }
    }

    private function fetchObservationsFromINaturalist(string $taxonQuery, int $needed, array $seenPhotoKeys = []): array
    {
        try {
            $response = Http::timeout(4)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                ])
                ->get('https://api.inaturalist.org/v1/observations', [
                    'taxon_name' => $taxonQuery,
                    'quality_grade' => 'research',
                    'photos' => 'true',
                    'per_page' => 12,
                    'order_by' => 'votes',
                ]);

            if (!$response->successful()) {
                return [];
            }

            return $this->extractObservationPhotos($response->json('results', []), $taxonQuery, $needed, $seenPhotoKeys);
        } catch (\Throwable $e) {
            Log::info('Multi-foto observasi iNaturalist dilewati: ' . $e->getMessage());
            return [];
        }
    }

    private function extractObservationPhotos(array $results, string $taxonQuery, int $needed, array $seenPhotoKeys = []): array
    {
        $found = [];
        $localSeen = $seenPhotoKeys;
        $targetLower = strtolower($taxonQuery);
        $isGenusOnly = !str_contains($targetLower, ' ');

        foreach ($results as $obs) {
            $obsName = strtolower($this->normalizeTaxonQuery((string) ($obs['taxon']['name'] ?? '')));
            if ($obsName !== '') {
                if ($isGenusOnly) {
                    if (!str_starts_with($obsName, $targetLower)) {
                        continue;
                    }
                } else {
                    $obsBin = strtolower($this->extractBinomialOnly($obsName));
                    $targetBin = strtolower($this->extractBinomialOnly($targetLower));
                    if ($obsBin !== $targetBin) {
                        continue;
                    }
                }
            }

            $rawUrl = (string) ($obs['photos'][0]['url'] ?? '');
            if ($rawUrl === '') {
                continue;
            }

            $mediumUrl = preg_replace('/\/(square|thumb|small|large|original)\.(jpe?g|png|webp)(\?.*)?$/i', '/medium.$2$3', $rawUrl);
            if (!str_starts_with($mediumUrl, 'https://')) {
                continue;
            }
            $key = $this->photoDedupKey($mediumUrl);
            if (isset($localSeen[$key])) {
                continue;
            }
            $localSeen[$key] = true;
            $found[] = $mediumUrl;
            if (count($found) >= $needed) {
                break;
            }
        }

        return $found;
    }

    private function extractExactINatPhoto(array $results, string $targetQuery, bool $allowGenus = false): ?string
    {
        $targetCanonical = strtolower($this->normalizeTaxonQuery($targetQuery));

        foreach ($results as $taxon) {
            $rawName = (string) ($taxon['name'] ?? '');
            $taxonCanonical = strtolower($this->normalizeTaxonQuery($rawName));

            $matched = ($taxonCanonical === $targetCanonical)
                || ($allowGenus && str_starts_with($taxonCanonical, $targetCanonical));

            if (!$matched) {
                continue;
            }

            $defaultPhoto = $taxon['default_photo'] ?? null;
            if (!is_array($defaultPhoto)) {
                continue;
            }

            $hdUrl = (string) ($defaultPhoto['medium_url'] ?? $defaultPhoto['large_url'] ?? '');
            if ($hdUrl !== '' && str_starts_with($hdUrl, 'https://')) {
                return $hdUrl;
            }
        }

        return null;
    }

    private function fetchMultipleFromGbif(string $taxonName, int $needed, array $seenPhotoKeys = []): array
    {
        $found = [];
        $localSeen = $seenPhotoKeys;
        try {
            $response = Http::timeout(4)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                ])
                ->get('https://api.gbif.org/v1/occurrence/search', [
                    'scientificName' => $taxonName,
                    'mediaType' => 'StillImage',
                    'basisOfRecord' => 'HUMAN_OBSERVATION',
                    'limit' => 12,
                ]);

            if (!$response->successful()) {
                return [];
            }

            foreach ($response->json('results', []) as $occurrence) {
                foreach ($occurrence['media'] ?? [] as $media) {
                    $url = trim((string) ($media['identifier'] ?? ''));
                    $format = strtolower((string) ($media['format'] ?? ''));
                    $key = $this->photoDedupKey($url);
                    if (
                        ($media['type'] ?? '') === 'StillImage' &&
                        str_starts_with($url, 'https://') &&
                        !isset($localSeen[$key]) &&
                        ($format === '' || str_contains($format, 'jpeg') || str_contains($format, 'jpg') || str_contains($format, 'png') || str_contains($format, 'webp'))
                    ) {
                        $localSeen[$key] = true;
                        $found[] = $url;
                        if (count($found) >= $needed) {
                            return $found;
                        }
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            return $found;
        }

        return $found;
    }
}
