<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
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

    /**
     * Daftar takson pencarian berurutan (termasuk resolusi kultivar/hybrid ke spesies asli).
     *
     * @return array<int, string>
     */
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

        // Jika nama ilmiah berupa "Genus hybrid" atau "Genus sp.", gunakan nama Genus
        $parts = array_values(array_filter(preg_split('/\s+/', $fullQuery)));
        if (!empty($parts[0]) && (count($parts) === 1 || preg_match('/^(hybrid|sp|spp)$/i', $parts[1] ?? ''))) {
            $queries[] = ucfirst(strtolower($parts[0]));
        }

        return array_values(array_unique(array_filter($queries)));
    }

    public function fetchReferencePhoto(string $scientificName, string $commonNameId = ''): ?string
    {
        $photos = $this->fetchReferencePhotos($scientificName, $commonNameId, 1);
        return $photos[0] ?? null;
    }

    /**
     * Ambil wajib hingga 3 foto referensi asli dari gabungan iNaturalist Taxa,
     * iNaturalist Research-Grade Observations, dan GBIF Media.
     *
     * @return array<int, string>
     */
    public function fetchReferencePhotos(string $scientificName, string $commonNameId = '', int $limit = 3): array
    {
        $limit = max(1, min(3, $limit));
        $photos = [];
        $queries = $this->buildCandidateQueries($scientificName, $commonNameId);

        if (empty($queries)) {
            return [];
        }

        // 1. Foto utama takson dari iNaturalist
        foreach ($queries as $q) {
            $isGenusOnly = !str_contains($q, ' ');
            $primary = $this->fetchFromINaturalist($q, str_word_count($q) >= 3, $isGenusOnly);
            if ($primary !== null && str_starts_with($primary, 'https://') && !in_array($primary, $photos, true)) {
                $photos[] = $primary;
                if (count($photos) >= $limit) {
                    return array_slice($photos, 0, $limit);
                }
            }
        }

        // 2. Foto observasi Research-Grade dari iNaturalist
        foreach ($queries as $q) {
            if (count($photos) >= $limit) {
                break;
            }
            $obsPhotos = $this->fetchObservationsFromINaturalist($q, $limit - count($photos));
            foreach ($obsPhotos as $url) {
                if (!in_array($url, $photos, true)) {
                    $photos[] = $url;
                    if (count($photos) >= $limit) {
                        break 2;
                    }
                }
            }
        }

        // 3. Fallback & pelengkap hingga 3 foto dari GBIF Global Biodiversity
        foreach ($queries as $q) {
            if (count($photos) >= $limit) {
                break;
            }
            $gbifPhotos = $this->fetchMultipleFromGbif($q, $limit - count($photos));
            foreach ($gbifPhotos as $url) {
                if (!in_array($url, $photos, true)) {
                    $photos[] = $url;
                    if (count($photos) >= $limit) {
                        break 2;
                    }
                }
            }
        }

        return array_slice(array_values(array_unique($photos)), 0, $limit);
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

    private function fetchFromINaturalist(string $taxonQuery, bool $preferInfraspecies, bool $allowGenus = false): ?string
    {
        try {
            $rank = $allowGenus
                ? 'genus,species'
                : ($preferInfraspecies ? 'subspecies,variety,form' : 'species,subspecies,variety');

            $response = Http::timeout(5)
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

    private function fetchObservationsFromINaturalist(string $taxonQuery, int $needed): array
    {
        $found = [];
        try {
            $response = Http::timeout(6)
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

            $targetLower = strtolower($taxonQuery);
            $isGenusOnly = !str_contains($targetLower, ' ');

            foreach ($response->json('results', []) as $obs) {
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
                if (str_starts_with($mediumUrl, 'https://') && !in_array($mediumUrl, $found, true)) {
                    $found[] = $mediumUrl;
                    if (count($found) >= $needed) {
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::info('Multi-foto observasi iNaturalist dilewati: ' . $e->getMessage());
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

            $hdUrl = (string) ($defaultPhoto['large_url'] ?? $defaultPhoto['medium_url'] ?? '');
            if ($hdUrl !== '' && str_starts_with($hdUrl, 'https://')) {
                return $hdUrl;
            }
        }

        return null;
    }

    private function fetchMultipleFromGbif(string $taxonName, int $needed): array
    {
        $found = [];
        try {
            $response = Http::timeout(6)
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
                    if (
                        ($media['type'] ?? '') === 'StillImage' &&
                        str_starts_with($url, 'https://') &&
                        !in_array($url, $found, true) &&
                        ($format === '' || str_contains($format, 'jpeg') || str_contains($format, 'jpg') || str_contains($format, 'png') || str_contains($format, 'webp'))
                    ) {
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
