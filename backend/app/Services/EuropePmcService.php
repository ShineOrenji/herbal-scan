<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EuropePmcService
{
    private const MIN_YEAR = 2020;

    public function fetchReferences(string $scientificName, int $limit = 3): array
    {
        $cleanName = $this->extractBinomialName($scientificName);
        if ($cleanName === '') {
            return [];
        }

        $maxYear = (int) date('Y') + 1;

        // 1. EMBL-EBI Europe PMC (2020 - Terbaru)
        $strictQuery = sprintf(
            'TITLE_ABS:"%s" AND HAS_DOI:Y AND PUB_YEAR:[%d TO %d] AND (phytochemical OR pharmacological OR medicinal OR extract OR clinical)',
            $cleanName,
            self::MIN_YEAR,
            $maxYear
        );
        $refs = $this->queryEuropePmc($strictQuery, $limit);

        if (count($refs) < $limit) {
            $broadQuery = sprintf(
                'TITLE_ABS:"%s" AND HAS_DOI:Y AND PUB_YEAR:[%d TO %d]',
                $cleanName,
                self::MIN_YEAR,
                $maxYear
            );
            $moreRefs = $this->queryEuropePmc($broadQuery, $limit - count($refs));
            $refs = $this->mergeUniqueRefs($refs, $moreRefs, $limit);
        }

        // 2. Crossref Official DOI Registry (2020 - Terbaru)
        if (count($refs) < $limit) {
            $crossrefRefs = $this->queryCrossref($cleanName, $limit - count($refs));
            $refs = $this->mergeUniqueRefs($refs, $crossrefRefs, $limit);
        }

        // 3. OpenAlex Academic Graph (2020 - Terbaru)
        if (count($refs) < $limit) {
            $openAlexRefs = $this->queryOpenAlex($cleanName, $limit - count($refs));
            $refs = $this->mergeUniqueRefs($refs, $openAlexRefs, $limit);
        }

        return $refs;
    }

    private function extractBinomialName(string $rawName): string
    {
        $clean = str_replace(['×', '✕'], ' ', trim($rawName));
        $clean = preg_replace('/\b(subsp\.|ssp\.|var\.|f\.|cv\.).*$/i', '', $clean);
        $clean = preg_replace('/\([^)]*\)/', ' ', (string) $clean);
        $clean = preg_replace('/[^a-zA-Z\s-]/', ' ', (string) $clean);
        $clean = preg_replace('/\s+/', ' ', trim((string) $clean));

        if ($clean === '') {
            return '';
        }

        $parts = explode(' ', $clean);
        $genus = ucfirst(strtolower($parts[0]));

        if (!isset($parts[1]) || in_array(strtolower($parts[1]), ['sp', 'spp'], true)) {
            return $genus;
        }

        $species = strtolower($parts[1]);
        return "{$genus} {$species}";
    }

    private function queryEuropePmc(string $query, int $limit): array
    {
        try {
            $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                ->connectTimeout(3)
                ->timeout(5)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                ])
                ->get('https://www.ebi.ac.uk/europepmc/webservices/rest/search', [
                    'query' => $query,
                    'format' => 'json',
                    'resultType' => 'lite',
                    'pageSize' => $limit + 4,
                    'sort' => 'CITED desc',
                ]);

            if (!$response->successful()) {
                return [];
            }

            $results = $response->json('resultList.result', []);
            $references = [];

            foreach ($results as $article) {
                $doi = trim((string) ($article['doi'] ?? ''));
                $title = trim(strip_tags((string) ($article['title'] ?? '')));
                $year = (int) ($article['pubYear'] ?? 0);

                if ($doi === '' || $title === '' || $year < self::MIN_YEAR || !$this->isRelevantBotanicalPaper($title, $doi, $scientificName)) {
                    continue;
                }

                $author = trim((string) ($article['authorString'] ?? 'Peneliti Botani'));
                $journal = trim((string) ($article['journalTitle'] ?? 'Europe PMC Indexed Journal'));
                $authorYear = "{$author} ({$year})";

                $references[] = [
                    'title' => rtrim($title, '.'),
                    'authors' => mb_substr($author, 0, 240),
                    'year' => $year,
                    'journal' => mb_substr($journal, 0, 240),
                    'author_year' => mb_substr($authorYear, 0, 240),
                    'evidence_level' => $this->classifyEvidenceLevel($title),
                    'doi' => ltrim($doi, '/'),
                    'doi_or_url' => 'https://doi.org/' . ltrim($doi, '/'),
                ];

                if (count($references) >= $limit) {
                    break;
                }
            }

            return $references;
        } catch (\Throwable $e) {
            Log::info('Europe PMC lookup dilewati: ' . $e->getMessage());
            return [];
        }
    }

    private function isRelevantBotanicalPaper(string $title, string $doi, string $scientificName): bool
    {
        $lowerDoi = strtolower(trim($doi));
        if (preg_match('/^\s*correction\s*[:\-]/i', $title) || preg_match('/\b(retraction note|retracted|erratum|corrigendum|expression of concern|author correction|publisher correction|withdrawn)\b/i', $title)) {
            return false;
        }
        $badPrefixes = [
            '10.1109/', '10.1145/', '10.1063/', '10.1103/', '10.3847/',
            '10.1088/1748-', '10.1088/0004-', '10.1088/1538-',
            '10.1088/1361-', '10.1088/1475-',
            '10.21203/rs.', '10.1101/', '10.20944/preprints', '10.31219/', '10.22541/', '10.2139/ssrn.',
        ];
        foreach ($badPrefixes as $pfx) {
            if (str_contains($lowerDoi, $pfx)) {
                return false;
            }
        }

        $badPattern = '/\b(telescope|beam|collider|hadron|galaxy|galaxies|cosmolog\w*|astrophys\w*|quantum|semiconductor|transistor|blockchain|kubernetes|compiler|speech recognition|autonomous vehicle|radar|antenna|turbine|aircraft|aerospace|cryptocurrency|software architecture|rolling element bearings?)\b/i';
        if (preg_match($badPattern, $title)) {
            return false;
        }

        $parts = array_values(array_filter(preg_split('/\s+/', strtolower(trim($scientificName)))));
        if (count($parts) >= 2) {
            $genus = preg_quote($parts[0], '/');
            $epithet = preg_quote($parts[1], '/');
            if (!preg_match('/\b' . $genus . '\b/i', $title) || !preg_match('/\b' . $epithet . '\b/i', $title)) {
                return false;
            }
        }

        return true;
    }

    private function queryCrossref(string $scientificName, int $limit): array
    {
        try {
            $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                ->connectTimeout(3)
                ->timeout(5)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0 (mailto:research@herbalscan.local)',
                ])
                ->get('https://api.crossref.org/works', [
                    'query.title' => $scientificName,
                    'filter' => 'type:journal-article,from-pub-date:' . self::MIN_YEAR . '-01-01',
                    'rows' => $limit + 12,
                    'sort' => 'is-referenced-by-count',
                    'order' => 'desc',
                ]);

            if (!$response->successful()) {
                return [];
            }

            $items = $response->json('message.items', []);
            $references = [];

            foreach ($items as $work) {
                $doi = trim((string) ($work['DOI'] ?? ''));
                $titleArr = $work['title'] ?? [];
                $title = trim((string) preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) (is_array($titleArr) ? ($titleArr[0] ?? '') : $titleArr), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
                $year = (int) ($work['published']['date-parts'][0][0] ?? 0);

                if ($doi === '' || $title === '' || $year < self::MIN_YEAR) {
                    continue;
                }

                $authorNames = [];
                foreach (array_slice($work['author'] ?? [], 0, 3) as $a) {
                    $family = trim((string) ($a['family'] ?? ''));
                    if ($family !== '') {
                        $authorNames[] = $family;
                    }
                }
                $authorStr = !empty($authorNames) ? implode(', ', $authorNames) . ' et al.' : 'Peer-Reviewed Authors';
                $container = $work['container-title'][0] ?? 'Peer-Reviewed Academic Journal';

                $references[] = [
                    'title' => rtrim($title, '.'),
                    'authors' => mb_substr($authorStr, 0, 240),
                    'year' => $year,
                    'journal' => mb_substr((string) $container, 0, 240),
                    'author_year' => mb_substr("{$authorStr} ({$year})", 0, 240),
                    'evidence_level' => $this->classifyEvidenceLevel($title),
                    'doi' => ltrim($doi, '/'),
                    'doi_or_url' => 'https://doi.org/' . ltrim($doi, '/'),
                ];

                if (count($references) >= $limit) {
                    break;
                }
            }

            return $references;
        } catch (\Throwable $e) {
            Log::info('Crossref lookup dilewati: ' . $e->getMessage());
            return [];
        }
    }

    private function queryOpenAlex(string $scientificName, int $limit): array
    {
        try {
            $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                ->connectTimeout(3)
                ->timeout(5)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'HerbalScan-BotanicalApp/1.0',
                ])
                ->get('https://api.openalex.org/works', [
                    'search' => '"' . $scientificName . '"',
                    'filter' => 'has_doi:true,type:article,from_publication_date:' . self::MIN_YEAR . '-01-01',
                    'per-page' => $limit + 12,
                    'sort' => 'cited_by_count:desc',
                ]);

            if (!$response->successful()) {
                return [];
            }

            $results = $response->json('results', []);
            $references = [];

            foreach ($results as $work) {
                $rawDoi = trim((string) ($work['doi'] ?? ''));
                $title = trim((string) preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) ($work['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
                $year = (int) ($work['publication_year'] ?? 0);

                if ($rawDoi === '' || $title === '' || $year < self::MIN_YEAR || !$this->isRelevantBotanicalPaper($title, $rawDoi, $scientificName)) {
                    continue;
                }

                $doiUrl = str_starts_with($rawDoi, 'http') ? $rawDoi : 'https://doi.org/' . ltrim($rawDoi, '/');
                $cleanDoi = preg_replace('#^https?://doi\.org/#i', '', $doiUrl);

                $authorNames = [];
                foreach (array_slice($work['authorships'] ?? [], 0, 3) as $auth) {
                    $name = trim((string) ($auth['author']['display_name'] ?? ''));
                    if ($name !== '') {
                        $authorNames[] = $name;
                    }
                }
                $authorStr = !empty($authorNames) ? implode(', ', $authorNames) : 'Peer-Reviewed Authors';
                $journal = trim((string) ($work['primary_location']['source']['display_name'] ?? 'Academic Journal'));

                $references[] = [
                    'title' => rtrim($title, '.'),
                    'authors' => mb_substr($authorStr, 0, 240),
                    'year' => $year,
                    'journal' => mb_substr($journal, 0, 240),
                    'author_year' => mb_substr("{$authorStr} ({$year})", 0, 240),
                    'evidence_level' => $this->classifyEvidenceLevel($title),
                    'doi' => $cleanDoi,
                    'doi_or_url' => $doiUrl,
                ];

                if (count($references) >= $limit) {
                    break;
                }
            }

            return $references;
        } catch (\Throwable $e) {
            Log::info('OpenAlex lookup dilewati: ' . $e->getMessage());
            return [];
        }
    }

    private function classifyEvidenceLevel(string $title): string
    {
        $lowerTitle = strtolower($title);
        if (
            str_contains($lowerTitle, 'randomized') ||
            str_contains($lowerTitle, 'clinical trial') ||
            str_contains($lowerTitle, 'clinical study') ||
            str_contains($lowerTitle, 'human') ||
            str_contains($lowerTitle, 'patients')
        ) {
            return 'Uji Klinis';
        }
        if (
            str_contains($lowerTitle, 'in vivo') ||
            str_contains($lowerTitle, 'in vitro') ||
            str_contains($lowerTitle, 'mice') ||
            str_contains($lowerTitle, 'rats') ||
            str_contains($lowerTitle, 'antioxidant') ||
            str_contains($lowerTitle, 'antibacterial') ||
            str_contains($lowerTitle, 'antimicrobial') ||
            str_contains($lowerTitle, 'anti-inflammatory') ||
            str_contains($lowerTitle, 'phytochemical') ||
            str_contains($lowerTitle, 'pharmacological') ||
            str_contains($lowerTitle, 'extract')
        ) {
            return 'Laboratorium';
        }

        return 'Tradisional';
    }

    private function mergeUniqueRefs(array $primary, array $secondary, int $limit): array
    {
        $seen = [];
        $merged = [];

        foreach (array_merge($primary, $secondary) as $ref) {
            $key = strtolower($ref['doi_or_url'] ?? $ref['title']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $ref;
            if (count($merged) >= $limit) {
                break;
            }
        }

        return $merged;
    }
}
