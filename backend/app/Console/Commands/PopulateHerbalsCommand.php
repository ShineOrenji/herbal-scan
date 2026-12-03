<?php

namespace App\Console\Commands;

use App\Models\Herbal;
use App\Models\ScientificReference;
use App\Services\BotanicalImageService;
use App\Services\EuropePmcService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PopulateHerbalsCommand extends Command
{
    protected $signature = 'herbal:populate
                            {--target=500 : Total target tanaman di database (misal 500 atau 1000)}
                            {--curated=1 : Tandai is_curated=1 agar tampil di katalog utama (1 atau 0)}
                            {--delay=0 : Jeda detik tambahan antar tanaman (default 0)}
                            {--allow-no-photo : Izinkan simpan meski foto kosong (default: wajib foto iNaturalist)}
                            {--dry-run : Simulasi tanpa menyimpan ke database}';

    protected $description = 'Isi katalog HerbalScan dengan 500-1000 spesies/varietas berfoto iNaturalist valid, jurnal DOI asli, dan ciri morfologi detail.';

    private ?array $cachedModels = null;

    public function handle(EuropePmcService $pmcService, BotanicalImageService $imageService): int
    {
        $target = max(1, (int) $this->option('target'));
        $isCurated = ((int) $this->option('curated')) === 1;
        $delay = max(0, (int) $this->option('delay'));
        $allowNoPhoto = (bool) $this->option('allow-no-photo');
        $dryRun = (bool) $this->option('dry-run');

        $keys = $this->resolveGeminiKeys();
        if (empty($keys)) {
            $this->error('GEMINI_API_KEYS atau GEMINI_API_KEY belum terisi di file .env aktif.');
            return self::FAILURE;
        }

        $currentTotal = Herbal::count();
        $this->info("Jumlah tanaman saat ini di database: {$currentTotal} | Target: {$target}");

        if ($currentTotal >= $target) {
            $this->info('Target jumlah tanaman sudah tercapai.');
            return self::SUCCESS;
        }

        $candidates = $this->getSeedSpeciesBank();

        $seenTaxa = Herbal::pluck('scientific_name')
            ->map(fn ($s) => $this->normalizeTaxonKey((string) $s))
            ->flip()
            ->all();

        $seenBinomials = Herbal::pluck('scientific_name')
            ->map(fn ($s) => strtolower($this->extractBinomial((string) $s)))
            ->filter()
            ->flip()
            ->all();

        $seenImageUrls = Herbal::whereNotNull('image_url')
            ->pluck('image_url')
            ->map(fn ($u) => trim((string) $u))
            ->filter()
            ->flip()
            ->all();

        $seenSlugs = Herbal::pluck('slug')
            ->map(fn ($s) => strtolower(trim((string) $s)))
            ->flip()
            ->all();

        $seenNames = Herbal::pluck('name')
            ->map(fn ($n) => $this->normalizeNameKey((string) $n))
            ->flip()
            ->all();

        $keyIndex = 0;
        $savedCount = 0;

        while ($currentTotal < $target) {
            if (empty($candidates)) {
                $needToxic = ($currentTotal % 4 === 0);
                $this->line($needToxic
                    ? 'Mencari batch spesies/varietas beracun & tanaman mirip tambahan...'
                    : 'Mencari batch spesies/varietas herbal & kultivar warna tambahan...');

                $batch = $this->discoverVerifiedSpeciesBatch($keys, $keyIndex, $seenTaxa, $seenSlugs, $seenNames, $needToxic);
                if (empty($batch)) {
                    $this->warn('Gagal mendapatkan batch spesies baru setelah percobaan ulang. Menghentikan sementara.');
                    break;
                }
                $candidates = $batch;
            }

            $item = array_shift($candidates);
            $taxonKey = $this->normalizeTaxonKey($item['scientific_name']);
            $slug = Str::limit(Str::slug($item['name'], '_'), 180, '');
            $nameKey = $this->normalizeNameKey($item['name']);

            $safeList = ['amaranthus tricolor','amaranthus dubius','moringa oleifera','tamarindus indica','curcuma mangga','zingiber officinale','boesenbergia rotunda','alpinia purpurata','piper betle','peperomia pellucida','alternanthera sissoo','tagetes erecta','cosmos caudatus'];
            if (!empty($item['is_toxic']) && in_array(strtolower($this->extractBinomial($item['scientific_name'])), $safeList, true)) { continue; }
            $binKey = strtolower($this->extractBinomial($item['scientific_name']));
            if (isset($seenTaxa[$taxonKey]) || ($binKey !== '' && isset($seenBinomials[$binKey])) || isset($seenSlugs[$slug]) || isset($seenNames[$nameKey])) {
                $seenTaxa[$taxonKey] = true;
                if ($binKey !== '') {
                    $seenBinomials[$binKey] = true;
                }
                $seenSlugs[$slug] = true;
                $seenNames[$nameKey] = true;
                continue;
            }

            $seenTaxa[$taxonKey] = true;
            if ($binKey !== '') {
                $seenBinomials[$binKey] = true;
            }
            $seenSlugs[$slug] = true;
            $seenNames[$nameKey] = true;

            $labelType = $item['is_toxic'] ? 'BERACUN' : 'HERBAL';
            $lookalikeNote = $item['lookalike'] ?? '';
            $this->line(sprintf('[%d/%d] (%s) %s — %s', $currentTotal + 1, $target, $labelType, $item['name'], $item['scientific_name']));

            $baseBinomial = $this->extractBinomial($item['scientific_name']);
            $refPhotos = $imageService->fetchReferencePhotos($item['scientific_name'], $item['name'], 3);
            $photoUrl = $refPhotos[0] ?? $this->resolveINaturalistPhotoUrl($imageService, $item['scientific_name'], $baseBinomial, $item['name']);
            if ($photoUrl !== null && !in_array($photoUrl, $refPhotos, true)) {
                array_unshift($refPhotos, $photoUrl);
                $refPhotos = array_slice(array_values(array_unique($refPhotos)), 0, 3);
            }

            if ($photoUrl === null && !$allowNoPhoto) {
                $this->warn("  -> Dilewati (foto belum tersedia di iNaturalist untuk {$item['name']}).");
                continue;
            }
            if ($photoUrl !== null && isset($seenImageUrls[$photoUrl])) {
                $this->warn("  -> Dilewati (foto iNaturalist duplikat untuk {$item['name']}).");
                continue;
            }
            if ($photoUrl !== null) {
                $seenImageUrls[$photoUrl] = true;
            }

            $profile = $this->generateBotanicalProfile(
                $keys,
                $keyIndex,
                $item['name'],
                $item['scientific_name'],
                $item['is_toxic'],
                $lookalikeNote
            );

            if (!$profile) {
                $this->warn("  -> Dilewati (gagal menyusun profil AI untuk {$item['name']}).");
                continue;
            }

            $references = $pmcService->fetchReferences($item['scientific_name'], 3);
            if (empty($references) && strcasecmp($baseBinomial, $item['scientific_name']) !== 0) {
                $references = $pmcService->fetchReferences($baseBinomial, 3);
            }

            $rawFinalName = trim((string) ($profile['name'] ?? $item['name']));
            $extraAlias = '';
            if (str_contains($rawFinalName, '/')) {
                $nameParts = array_map('trim', explode('/', $rawFinalName, 2));
                $rawFinalName = $nameParts[0];
                $extraAlias = trim(str_replace('(Beracun)', '', $nameParts[1] ?? ''));
            }
            $finalName = $rawFinalName;
            if ($item['is_toxic'] && !str_contains(strtolower($finalName), 'beracun')) {
                $finalName .= ' (Beracun)';
            }
            if ($extraAlias !== '') {
                $profile['local_name'] = trim($extraAlias . ', ' . ($profile['local_name'] ?? ''), ', ');
            }

            $rawWarning = trim((string) ($profile['safety_warning'] ?? 'Pastikan identifikasi morfologi daun, batang, dan warna sebelum penggunaan.'));
            $rawWarning = preg_replace('/^⚠️\s*PERINGATAN TANAMAN BERACUN:\s*/iu', '', $rawWarning);
            $formattedWarning = $item['is_toxic']
                ? "⚠️ PERINGATAN TANAMAN BERACUN: {$rawWarning}"
                : $rawWarning;

            $firstRefSummary = !empty($references)
                ? Str::limit(($references[0]['author_year'] ?? '') . ' - ' . ($references[0]['title'] ?? ''), 245, '')
                : null;

            if ($dryRun) {
                $savedCount++;
                $currentTotal++;
                $this->info(sprintf('  -> [DRY-RUN] OK | Ref: %d DOI | Foto iNaturalist: %s', count($references), $photoUrl ? 'Ada' : 'Kosong'));
                continue;
            }

            $hasRefCols = \Illuminate\Support\Facades\Schema::hasColumn('herbals', 'reference_images');
            Model::unguarded(function () use ($slug, $finalName, $item, $profile, $formattedWarning, $firstRefSummary, $photoUrl, $refPhotos, $hasRefCols, $isCurated, $references) {
                $herbal = Herbal::create([
                    'slug' => $slug,
                    'name' => Str::limit($finalName, 245, ''),
                    'scientific_name' => Str::limit($item['scientific_name'], 245, ''),
                    'local_name' => Str::limit(trim((string) ($profile['local_name'] ?? $item['name'])), 245, ''),
                    'description' => trim((string) ($profile['description'] ?? '')),
                    'plant_parts_used' => Str::limit(trim((string) ($profile['plant_parts_used'] ?? ($item['is_toxic'] ? 'Seluruh bagian tanaman (berbahaya)' : 'Daun'))), 245, ''),
                    'traditional_usage' => trim((string) ($profile['traditional_usage'] ?? '')),
                    'preparation_method' => trim((string) ($profile['preparation_method'] ?? '')) ?: null,
                    'dosage_notes' => trim((string) ($profile['dosage_notes'] ?? '')) ?: null,
                    'contraindications' => trim((string) ($profile['contraindications'] ?? '')) ?: null,
                    'scientific_reference' => $firstRefSummary,
                    'lab_evidence' => trim((string) ($profile['lab_evidence'] ?? '')) ?: null,
                    'clinical_evidence' => trim((string) ($profile['clinical_evidence'] ?? '')) ?: null,
                    'safety_warning' => $formattedWarning,
                    'image_url' => $photoUrl,
                    ...($hasRefCols ? ['reference_images' => $refPhotos] : []),
                    'is_curated' => $isCurated,
                ]);

                foreach ($references as $ref) {
                    $evidence = in_array($ref['evidence_level'] ?? '', ['Tradisional', 'Laboratorium', 'Uji Klinis'], true)
                        ? $ref['evidence_level']
                        : 'Laboratorium';

                    ScientificReference::create([
                        'herbal_id' => $herbal->id,
                        'title' => Str::limit(trim((string) ($ref['title'] ?? 'Studi Fitokimia')), 245, ''),
                        'author_year' => Str::limit(trim((string) ($ref['author_year'] ?? 'Peneliti Botani')), 245, ''),
                        'evidence_level' => $evidence,
                        'doi_or_url' => Str::limit(trim((string) ($ref['doi_or_url'] ?? '')), 245, '') ?: null,
                    ]);
                }
            });

            $savedCount++;
            $currentTotal++;
            $this->info(sprintf('  -> Tersimpan! Jurnal DOI: %d | Foto iNaturalist: %s', count($references), $photoUrl ? 'Ada' : 'Kosong'));

            if ($delay > 0) {
                sleep($delay);
            }
        }

        $this->newLine();
        $this->info("Selesai! Baru ditambahkan: {$savedCount} | Total katalog sekarang: {$currentTotal}");
        return self::SUCCESS;
    }

    private function resolveINaturalistPhotoUrl(
        BotanicalImageService $imageService,
        string $scientificName,
        string $baseBinomial,
        string $commonName
    ): ?string {
        // 1. Layanan gambar iNaturalist utama
        $photoUrl = $imageService->fetchReferencePhoto($scientificName, $commonName);
        if ($photoUrl === null && strcasecmp($baseBinomial, $scientificName) !== 0) {
            $photoUrl = $imageService->fetchReferencePhoto($baseBinomial, $commonName);
        }
        if ($photoUrl !== null && str_contains($photoUrl, 'inaturalist') && strlen($photoUrl) <= 250) {
            return $photoUrl;
        }

        $ua = ['User-Agent' => 'HerbalScanBotanical/1.5 (https://herbal-scan-api.vercel.app)'];

        // 2. iNaturalist Taxa default_photo
        try {
            $taxa = Http::withHeaders($ua)->timeout(6)->get('https://api.inaturalist.org/v1/taxa', [
                'q' => $baseBinomial,
                'rank' => 'species',
                'per_page' => 5,
            ]);
            if ($taxa->successful()) {
                foreach ($taxa->json('results', []) as $t) {
                    if (strcasecmp((string) ($t['name'] ?? ''), $baseBinomial) === 0) {
                        $raw = (string) ($t['default_photo']['medium_url'] ?? $t['default_photo']['url'] ?? '');
                        if ($raw !== '' && strlen($raw) <= 250) {
                            return $raw;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        // 3. iNaturalist Observations (foto lapangan terverifikasi)
        try {
            $inat = Http::withHeaders($ua)->timeout(6)->get('https://api.inaturalist.org/v1/observations', [
                'taxon_name' => $baseBinomial,
                'photos' => 'true',
                'per_page' => 5,
            ]);
            if ($inat->successful()) {
                foreach ($inat->json('results', []) as $obs) {
                    $raw = (string) ($obs['photos'][0]['url'] ?? '');
                    if ($raw !== '') {
                        $url = str_replace('square', 'medium', $raw);
                        if (strlen($url) <= 250) {
                            return $url;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function normalizeTaxonKey(string $scientificName): string
    {
        return preg_replace('/\s+/', ' ', strtolower(trim($scientificName)));
    }

    private function normalizeNameKey(string $name): string
    {
        $clean = mb_strtolower(trim($name));
        $clean = str_replace(['(beracun)', '(iritan)', 'aglonema merah', 'aglonema pink', 'aglaonema merah', 'aglaonema pink', 'aglonema'], ['', '', 'aglaonema', 'aglaonema', 'aglaonema', 'aglaonema', 'aglaonema'], $clean);
        return (string) preg_replace('/[^a-z0-9]/', '', $clean);
    }

    private function extractBinomial(string $scientificName): string
    {
        $parts = preg_split('/\s+/', preg_replace('/[^a-zA-Z\s-]/', ' ', trim($scientificName)));
        if (count($parts) < 2) {
            return trim($scientificName);
        }
        return ucfirst(strtolower($parts[0])) . ' ' . strtolower($parts[1]);
    }

    private function resolveGeminiKeys(): array
    {
        $raw = implode(',', array_filter([
            (string) config('services.gemini.keys', ''),
            (string) config('services.gemini.key', ''),
            (string) env('GEMINI_API_KEYS', ''),
            (string) env('GEMINI_API_KEY', ''),
        ]));

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));
    }

    private function resolveActiveFlashModels(string $key): array
    {
        if ($this->cachedModels !== null) {
            return $this->cachedModels;
        }

        $discovered = [];
        try {
            $res = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                ->connectTimeout(5)
                ->timeout(10)
                ->get("https://generativelanguage.googleapis.com/v1beta/models?key={$key}");

            if ($res->successful()) {
                foreach ($res->json('models', []) as $m) {
                    $methods = $m['supportedGenerationMethods'] ?? [];
                    $short = str_replace('models/', '', (string) ($m['name'] ?? ''));
                    if (
                        in_array('generateContent', $methods, true) &&
                        str_contains($short, 'gemini') &&
                        str_contains($short, 'flash') &&
                        !preg_match('/(audio|live|tts|image|thinking|lite)/i', $short)
                    ) {
                        $discovered[] = $short;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $this->cachedModels = array_values(array_unique(array_merge(
            ['gemini-3.8-flash'],
            array_reverse($discovered),
            ['gemini-2.5-flash']
        )));

        return $this->cachedModels;
    }

    private function callGeminiJson(array $keys, int &$keyIndex, string $prompt): ?array
    {
        $models = $this->resolveActiveFlashModels($keys[0]);
        $totalKeys = count($keys);
        $attempts = max(4, $totalKeys * 2);
        $lastErr = '';

        for ($i = 0; $i < $attempts; $i++) {
            $key = $keys[$keyIndex % $totalKeys];
            $keyIndex++;

            foreach ($models as $model) {
                $genConfig = [
                    'temperature' => 0.2,
                    'responseMimeType' => 'application/json',
                ];
                if (str_starts_with($model, 'gemini-3')) {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
                }

                try {
                    $response = Http::withOptions(['force_ip_resolve' => 'v4', 'version' => 1.1])
                        ->connectTimeout(8)
                        ->timeout(35)
                        ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$key}", [
                            'contents' => [
                                ['parts' => [['text' => $prompt]]],
                            ],
                            'generationConfig' => $genConfig,
                        ]);

                    if ($response->status() === 404) {
                        continue;
                    }

                    if ($response->status() === 429 || $response->serverError()) {
                        $lastErr = "HTTP {$response->status()} ({$model})";
                        sleep(15);
                        continue;
                    }

                    if (!$response->successful()) {
                        $lastErr = "HTTP {$response->status()}: " . substr($response->body(), 0, 120);
                        continue;
                    }

                    $parts = $response->json('candidates.0.content.parts', []);
                    $text = '';
                    if (is_array($parts)) {
                        foreach ($parts as $p) {
                            if (empty($p['thought']) && isset($p['text'])) {
                                $text .= $p['text'];
                            }
                        }
                    }

                    $text = preg_replace('/^```json\s*|\s*```$/i', '', trim($text));
                    $decoded = json_decode($text, true);

                    if (is_array($decoded)) {
                        return $decoded;
                    }
                } catch (\Throwable $e) {
                    $lastErr = $e->getMessage();
                    sleep(1);
                }
            }
        }

        if ($lastErr !== '') {
            $this->warn("  [Gemini Info] {$lastErr}");
        }

        return null;
    }

    private function generateBotanicalProfile(
        array $keys,
        int &$keyIndex,
        string $name,
        string $scientificName,
        bool $isToxic,
        string $lookalikeHint = ''
    ): ?array {
        $hintLine = $lookalikeHint !== ''
            ? "Catatan Konteks Pembeda: {$lookalikeHint}"
            : "Catatan Konteks Pembeda: Jelaskan ciri warna daun/batang/rimpang/bunga dan tanaman mirip yang sering tertukar dengan spesies/varietas ini.";

        if ($isToxic) {
            $prompt = <<<PROMPT
Anda adalah ahli taksonomi botani dan toksikologi tumbuhan untuk aplikasi identifikasi tanaman HerbalScan.
Susun profil ilmiah yang SANGAT DETAIL dalam Bahasa Indonesia untuk TANAMAN BERACUN berikut:
Nama Umum / Varietas: {$name}
Nama Ilmiah: {$scientificName}
{$hintLine}

ATURAN KETAT:
- Fokus pada ciri morfologi visual (warna daun/batang/bunga, corak tulang daun, getah) agar pengguna tidak salah mengira tanaman ini sebagai tanaman konsumsi yang mirip.
- Sebutkan secara spesifik nama tanaman mirip/kembar yang sering tertukar dan cara membedakannya di lapangan.
- Jelaskan senyawa toksik alami, gejala keracunan/iritasi, dan pertolongan pertama medis.
- DILARANG keras memberikan cara ekstraksi atau dosis penggunaan racun.

Kembalikan HANYA objek JSON dengan kunci persis berikut:
{
  "name": "{$name} (Beracun)",
  "local_name": "nama daerah/lokal dan nama alias di Indonesia dipisahkan koma",
  "description": "3-4 kalimat deskripsi botani spesifik: bentuk daun, warna khas daun/batang/bunga, karakter getah, serta cara membedakannya dari tanaman mirip yang sering tertukar",
  "plant_parts_used": "bagian tanaman yang mengandung toksin (misal: Getah, biji merah-hitam, umbi, seluruh bagian)",
  "traditional_usage": "Peringatan tegas bahwa tanaman ini beracun dan TIDAK BOLEH dikonsumsi sebagai herbal maupun sayuran",
  "preparation_method": "Tidak untuk diolah atau dikonsumsi secara internal.",
  "dosage_notes": "Tidak ada dosis aman untuk konsumsi.",
  "contraindications": "Berbahaya bagi manusia, anak-anak, dan hewan peliharaan.",
  "lab_evidence": "1-2 kalimat temuan senyawa toksik utama berdasarkan literatur fitokimia/toksikologi",
  "clinical_evidence": "1-2 kalimat laporan kasus klinis keracunan atau dermatitis kontak",
  "safety_warning": "2-3 kalimat peringatan racun, perbandingan dengan tanaman mirip yang sering tertukar, dan tindakan darurat medis"
}
PROMPT;
        } else {
            $prompt = <<<PROMPT
Anda adalah ahli taksonomi botani, etnobotani, dan farmakognosi untuk aplikasi identifikasi tanaman HerbalScan.
Susun profil ilmiah yang SANGAT DETAIL dan objektif dalam Bahasa Indonesia untuk tanaman/varietas herbal berikut:
Nama Umum / Varietas: {$name}
Nama Ilmiah: {$scientificName}
{$hintLine}

ATURAN KETAT:
- Bedakan secara spesifik karakter warna, ukuran, aroma, atau morfologi varietas ini dibanding varietas lain atau tanaman mirip yang sering tertukar.
- Tulis secara jujur status uji laboratorium dan uji klinis pada manusia tanpa melebih-lebihkan klaim medis.

Kembalikan HANYA objek JSON dengan kunci persis berikut:
{
  "name": "{$name}",
  "local_name": "nama daerah/lokal dan nama alias di Indonesia dipisahkan koma",
  "description": "3-4 kalimat deskripsi botani detail: ciri fisik daun/batang/rimpang/bunga, warna spesifik varietas ini, senyawa aktif utama, dan pembedanya dari varietas lain atau tanaman mirip",
  "plant_parts_used": "bagian yang umum dimanfaatkan (misal: Rimpang merah, daun muda, bunga biru)",
  "traditional_usage": "1-2 kalimat pemanfaatan tradisional yang lazim di masyarakat",
  "preparation_method": "1-2 kalimat cara pengolahan tradisional yang aman dan higienis",
  "dosage_notes": "1 kalimat batas kewajaran konsumsi harian",
  "contraindications": "1 kalimat kelompok yang perlu menghindari atau berkonsultasi ke dokter",
  "lab_evidence": "1-2 kalimat ringkasan bukti uji laboratorium (in-vitro/in-vivo) sesuai literatur ilmiah spesies/varietas ini",
  "clinical_evidence": "1-2 kalimat ringkasan status uji klinis pada manusia (sebutkan jujur jika bukti klinis masih terbatas)",
  "safety_warning": "2 kalimat peringatan keamanan serta catatan pembeda agar tidak tertukar dengan varietas lain atau tanaman beracun yang mirip"
}
PROMPT;
        }

        $data = $this->callGeminiJson($keys, $keyIndex, $prompt);
        if (!is_array($data) || empty($data['description']) || empty($data['safety_warning'])) {
            return null;
        }

        return $data;
    }

    private function discoverVerifiedSpeciesBatch(
        array $keys,
        int &$keyIndex,
        array $seenTaxa,
        array $seenSlugs,
        array $seenNames,
        bool $toxicBatch
    ): array {
        $excludeSample = implode(', ', array_slice(array_keys($seenSlugs), -45));
        $categoryPrompt = $toxicBatch
            ? '30 spesies atau varietas TANAMAN BERACUN / TOKSIK nyata (utamakan yang daun/bunga/buahnya sering tertukar dengan tanaman obat atau sayuran)'
            : '30 spesies atau varietas TANAMAN HERBAL / REMPAH / OBAT nyata (sertakan juga varietas warna atau subspesies berbeda seperti varietas merah/putih/hitam jika ada)';

        $prompt = <<<PROMPT
Berikan daftar {$categoryPrompt} dalam format JSON array berisi 30 objek:
[{"name": "Nama Umum / Varietas Indonesia", "scientific_name": "Genus species atau Genus species var. varietas", "lookalike": "Tanaman mirip yang sering tertukar & pembeda singkat"}]

Syarat wajib:
1. Gunakan nama ilmiah Latin yang valid secara taksonomi (boleh menyertakan var. atau subsp. bila merujuk varietas spesifik).
2. Jangan ulangi slug/nama berikut: {$excludeSample}
3. Nama umum wajib 1 nama tunggal paling akrab di Indonesia TANPA tanda garis miring (/).
4. JANGAN pisahkan kultivar warna bunga/daun hias dari spesies yang sama (misal Aglaonema merah/pink cukup 1 entri induk); hanya pisahkan varietas jika berbeda senyawa aktif, manfaat obat, atau tingkat racun.

Kembalikan HANYA JSON array murni.
PROMPT;

        $list = $this->callGeminiJson($keys, $keyIndex, $prompt);
        if (!is_array($list)) {
            return [];
        }

        $verified = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $sci = trim((string) ($entry['scientific_name'] ?? ''));
            $lookalike = trim((string) ($entry['lookalike'] ?? ''));
            if ($name === '' || $sci === '' || !str_contains($sci, ' ')) {
                continue;
            }

            $canonicalBinomial = $this->verifyTaxonOnINaturalist($sci);
            if ($canonicalBinomial === null) {
                continue;
            }

            $suffix = '';
            if (preg_match('/\b(var\.|subsp\.|f\.)\s+[a-z-]+/i', $sci, $m)) {
                $suffix = ' ' . strtolower(preg_replace('/\s+/', ' ', $m[0]));
            }
            $finalScientific = $canonicalBinomial . $suffix;

            $taxonKey = $this->normalizeTaxonKey($finalScientific);
            $slug = Str::limit(Str::slug($name, '_'), 180, '');
            $nameKey = $this->normalizeNameKey($name);

            $safeList = ['amaranthus tricolor','amaranthus dubius','moringa oleifera','tamarindus indica','curcuma mangga','zingiber officinale','boesenbergia rotunda','alpinia purpurata','piper betle','peperomia pellucida','alternanthera sissoo','tagetes erecta','cosmos caudatus'];
            if (!empty($item['is_toxic']) && in_array(strtolower($this->extractBinomial($item['scientific_name'])), $safeList, true)) { continue; }
            if (isset($seenTaxa[$taxonKey]) || isset($seenSlugs[$slug]) || isset($seenNames[$nameKey])) {
                continue;
            }

            $verified[] = [
                'name' => $name,
                'scientific_name' => $finalScientific,
                'is_toxic' => $toxicBatch,
                'lookalike' => $lookalike,
            ];
        }

        return $verified;
    }

    private function verifyTaxonOnINaturalist(string $scientificName): ?string
    {
        $binomial = $this->extractBinomial($scientificName);
        if (!str_contains($binomial, ' ')) {
            return null;
        }

        try {
            $resp = Http::timeout(5)
                ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'HerbalScan-BotanicalApp/1.0'])
                ->get('https://api.inaturalist.org/v1/taxa', [
                    'q' => $binomial,
                    'rank' => 'species',
                    'per_page' => 5,
                ]);

            if (!$resp->successful()) {
                return null;
            }

            foreach ($resp->json('results', []) as $taxon) {
                $taxonName = trim((string) ($taxon['name'] ?? ''));
                if (strcasecmp($taxonName, $binomial) === 0 && ($taxon['is_active'] ?? true)) {
                    return $taxonName;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function getSeedSpeciesBank(): array
    {
        $herbals = [
            ['Jahe Merah', 'Zingiber officinale var. rubrum', 'Rimpang kecil berkulit merah-jingga dengan rasa sangat pedas & aroma tajam; berbeda dari Jahe Emprit (kuning pucat kecil) dan Jahe Gajah (besar pucat).'],
            ['Jahe Emprit', 'Zingiber officinale var. amarum', 'Rimpang beruas kecil pipih berwarna putih kekuningan dengan serat tinggi dan rasa pedas tajam; berbeda dari Jahe Merah (kulit merah) dan Jahe Gajah (rimpang gemuk).'],
            ['Jahe Gajah', 'Zingiber officinale var. officinale', 'Rimpang berukuran besar, gemuk, berwarna kuning muda pucat dengan rasa lebih ringan dan sedikit serat dibanding Jahe Merah maupun Jahe Emprit.'],
            ['Kunyit Kuning', 'Curcuma longa', 'Daging rimpang berwarna jingga terang pekat dengan aroma khas kurkumin; sering tertukar dengan Temulawak (rimpang lebih besar dan bau lebih menyengat) serta Kunyit Putih.'],
            ['Kunyit Putih', 'Curcuma mangga', 'Daging rimpang berwarna putih kekuningan dengan aroma segar mirip mangga muda; berbeda dari Temu Putih (Curcuma zedoaria) yang berasa pahit dan bergetah keputihan.'],
            ['Temu Putih', 'Curcuma zedoaria', 'Rimpang berwarna putih keabu-abuan dengan rasa pahit getir dan aroma kamper; sering tertukar dengan Kunyit Putih (Curcuma mangga) dan Temu Kunci.'],
            ['Temulawak', 'Curcuma zanthorrhiza', 'Rimpang induk besar bulat berwarna kuning tua kecokelatan dengan tulang daun utama sering bergaris ungu kemerahan; berbeda dari Kunyit Kuning yang rimpangnya lebih ramping.'],
            ['Temu Ireng', 'Curcuma aeruginosa', 'Daging rimpang memiliki cincin melingkar berwarna biru kehitaman/kelabu dengan rasa sangat pahit; pembeda utama dari Temulawak dan Kunyit.'],
            ['Temu Kunci', 'Boesenbergia rotunda', 'Rimpang ramping memanjang seperti jari-jari kecil berwarna kuning muda dengan aroma segar khas sayur bening; berbeda dari Kencur dan Lempuyang.'],
            ['Temu Giring', 'Curcuma heyneana', 'Rimpang bercabang berwarna kuning pucat berbau khas agak tajam dan rasa pahit; sering digunakan untuk lulur tradisional, berbeda dari Kunyit Kuning.'],
            ['Kencur', 'Kaempferia galanga', 'Daun lebar tumbuh mendatar menempel permukaan tanah dengan rimpang berdaging putih beraroma kamper segar; berbeda dari Kunci Pepet dan Jahe.'],
            ['Lengkuas Merah', 'Alpinia purpurata', 'Rimpang bertekstur keras berserat kasar dengan kulit kemerahan dan aroma pedas segar; berbeda dari Lengkuas Putih dan Jahe yang rimpangnya lebih lunak.'],
            ['Lengkuas Putih', 'Alpinia galanga', 'Rimpang besar berserat kasar berwarna putih kekuningan dengan sisik cokelat muda; sering tertukar dengan Jahe Gajah saat masih muda.'],
            ['Bangle', 'Zingiber montanum', 'Rimpang beruas berwarna kuning kecokelatan dengan bau menyengat khas dan rasa pahit pedas; mirip Jahe Gajah tetapi daging rimpang lebih kuning tua.'],
            ['Lempuyang Wangi', 'Zingiber zerumbet', 'Rimpang beraroma harum lembut dengan bunga majemuk berbentuk kerucut merah saat tua; berbeda dari Lempuyang Gajah yang sangat pahit.'],
            ['Daun Sirih Hijau', 'Piper betle', 'Daun berbentuk jantung berwarna hijau merata dengan tulang daun melengkung dan bau aromatik pedas; berbeda dari Sirih Merah (bercorak perak kemerahan) dan Sirih Hutan.'],
            ['Sirih Merah', 'Piper ornatum', 'Permukaan atas daun hijau tua dengan corak urat keperakan mengilap dan bagian bawah berwarna merah keunguan; berbeda dari Sirih Hijau dan Daun Miana hias.'],
            ['Sirih Hitam', 'Piper betle var. nigra', 'Daun sirih berwarna hijau sangat gelap kehitaman dengan aroma minyak atsiri lebih pekat; kultivar langka yang berbeda dari Sirih Hijau biasa.'],
            ['Sirih Bumi', 'Peperomia pellucida', 'Terna kecil berbatang sukulen bening berair dengan daun hijau mengilap berbentuk hati kecil; sering tumbuh liar di pot dan berbeda dari Sirih rambat berkayu.'],
            ['Bayam Hijau', 'Amaranthus tricolor', 'Daun lunak berbentuk oval-lancip berwarna hijau segar merata tanpa duri pada ketiak batang; berbeda dari Bayam Merah dan Bayam Duri.'],
            ['Bayam Merah', 'Amaranthus dubius', 'Daun dan batang berwarna merah keunguan pekat kaya antosianin; berbeda dari Bayam Hijau maupun daun Miana (Coleus) yang tepinya bergerigi dan beraroma langu.'],
            ['Bayam Duri', 'Amaranthus spinosus', 'Mirip Bayam Hijau liar namun memiliki sepasang duri tajam pada setiap pangkal tangkai daun; harus hati-hati saat memetik daunnya.'],
            ['Pegagan', 'Centella asiatica', 'Daun berbentuk kipas/ginjal dengan tepi beringgit tumpul dan tangkai tumbuh dari ruas batang menjalar; sering tertukar dengan Antanan Air dan Semanggi.'],
            ['Antanan Air', 'Hydrocotyle verticillata', 'Daun bulat penuh seperti payung kecil dengan tangkai menempel tepat di tengah helaian daun (peltate); berbeda dari Pegagan asli (Centella asiatica) yang pangkal daunnya berlekuk.'],
            ['Semanggi Air', 'Marsilea crenata', 'Setiap tangkai membawa 4 helai anak daun mirip semanggi simetris di lahan berair; sering keliru disebut Pegagan oleh orang awam.'],
            ['Kumis Kucing', 'Orthosiphon aristatus', 'Bunga bertangkai panjang dengan benang sari menjulur panjang menyerupai kumis kucing (varietas bunga putih dan ungu pucat), daun bertepi bergerigi kasar.'],
            ['Sambiloto', 'Andrographis paniculata', 'Batang muda bersegi empat tegas dengan daun lancip hijau tua dan rasa pahit ekstrem di seluruh bagian; berbeda dari Daun Dandang Gendis yang tidak pahit.'],
            ['Meniran Hijau', 'Phyllanthus niruri', 'Terna tegak dengan deretan daun majemuk kecil tersusun berseling dan deretan buah bulat kecil menggantung di bawah tangkai daun; mirip Putri Malu namun tidak mengatup saat disentuh.'],
            ['Daun Kelor', 'Moringa oleifera', 'Daun majemuk menyirip ganda dengan anak daun bulat telur kecil hijau lembut; sering tertukar dengan daun Asam Jawa dan Saga Rambat (Abrus precatorius) yang bijinya beracun.'],
            ['Asam Jawa', 'Tamarindus indica', 'Pohon berkayu keras dengan anak daun lonjong kecil berasa masam segar dan buah polong cokelat; daunnya mirip Kelor dan Saga Rambat.'],
            ['Lidah Buaya', 'Aloe vera', 'Daun sukulen tebal berdaging bening berlendir dengan tepi bergerigi duri lunak; berbeda dari Lidah Mertua (Sansevieria) yang daunnya tipis keras berserat tanpa gel.'],
            ['Binahong Hijau', 'Anredera cordifolia', 'Tanaman merambat berdaun tebal berdaging berbentuk jantung hijau mengilap dengan umbi udara (bulbils) di ketiak batang; berbeda dari Basella/Gendola.'],
            ['Gendola Merah', 'Basella rubra', 'Tanaman merambat berbatang merah keunguan dengan daun tebal berlendir dan buah buni ungu gelap; sering tertukar dengan Binahong (Anredera cordifolia).'],
            ['Daun Salam', 'Syzygium polyanthum', 'Daun lonjong aromatik dengan permukaan atas hijau mengilap dan bawah lebih pucat; berbeda dari Daun Kari (Murraya koenigii) yang berdaun majemuk kecil.'],
            ['Daun Kari', 'Murraya koenigii', 'Daun majemuk dengan banyak anak daun kecil beraroma gurih tajam khas kari; berbeda dari Daun Salam (daun tunggal besar) dan Kemuning.'],
            ['Serai Dapur', 'Cymbopogon citratus', 'Pangkal batang gemuk putih kehijauan beraroma lemon segar untuk bumbu masak; berbeda dari Serai Wangi yang pangkal batangnya kemerahan dan berbau sitronela tajam.'],
            ['Serai Wangi', 'Cymbopogon nardus', 'Rumpun lebih tinggi dengan pangkal pelepah berwarna merah keunguan dan aroma minyak atsiri pengusir nyamuk yang kuat; berbeda dari Serai Dapur.'],
            ['Kemangi', 'Ocimum basilicum', 'Daun hijau muda lembut beraroma sitrus segar dengan bunga putih; berbeda dari Ruku-Ruku (daun berbulu halus keunguan) dan Daun Mint.'],
            ['Ruku-Ruku', 'Ocimum tenuiflorum', 'Batang dan tangkai daun berbulu halus dengan semburat ungu dan aroma cengkeh-pedas khas; berbeda dari Kemangi sayur biasa.'],
            ['Daun Mint', 'Mentha piperita', 'Batang persegi kemerahan dengan daun berurat tegas bertepi bergerigi dan sensasi dingin mentol kuat; sering tertukar dengan Daun Bangun-Bangun yang daunnya tebal berbulu.'],
            ['Daun Bangun-Bangun', 'Coleus amboinicus', 'Daun tebal sukulen berbulu halus rapat dengan tepi beringgit dan aroma oregano-jinten menyengat; berbeda dari Daun Mint yang tipis.'],
            ['Miana Merah', 'Coleus scutellarioides', 'Daun bertepi beringgit dengan warna merah marun hingga ungu kehitaman mencolok; berbeda dari Bayam Merah karena batangnya bersegi empat dan beraroma khas.'],
            ['Bunga Telang Biru', 'Clitoria ternatea', 'Tanaman merambat dengan bunga berbentuk corong warna biru keunguan pekat (ada pula varian mahkota ganda dan putih) yang menghasilkan pigmen antosianin biru.'],
            ['Rosella Merah', 'Hibiscus sabdariffa', 'Kelopak bunga berdaging tebal berwarna merah tua pekat berasa masam segar; berbeda dari Kembang Sepatu (Hibiscus rosa-sinensis) yang kelopaknya tipis.'],
            ['Kembang Sepatu', 'Hibiscus rosa-sinensis', 'Bunga besar berbenang sari menjulur dengan daun hijau mengilap bertepi bergerigi; berbeda dari Rosella yang kelopak buahnya berdaging merah.'],
            ['Daun Katuk', 'Sauropus androgynus', 'Perdu berdaun lonjong tersusun berseling dengan bercak keperakan di bagian tengah daun muda; sering tertukar dengan daun Meniran ukuran besar.'],
            ['Daun Suji', 'Dracaena angustifolia', 'Daun pita hijau tua tanpa aroma wangi kuat yang menghasilkan pewarna hijau pekat; sering tertukar dengan Pandan Wangi yang beraroma khas namun warnanya lebih pucat.'],
            ['Pandan Wangi', 'Pandanus amaryllifolius', 'Daun pita panjang beraroma harum khas vanila-pandan dengan tulang daun tengah jelas; berbeda dari Daun Suji yang tidak wangi.'],
            ['Daun Ungu', 'Graptophyllum pictum', 'Daun lebar berwarna ungu tua kecokelatan mengilap; berbeda dari Miana Ungu karena daunnya licin tidak berbulu dan tepinya rata.'],
            ['Kejibeling', 'Strobilanthes crispa', 'Daun lonjong hijau tua berpermukaan kasar berbulu halus dengan tepi bergerigi jelas; sering tertukar dengan Pecah Beling ungu (Hemigraphis alternata).'],
            ['Pecah Beling', 'Hemigraphis alternata', 'Daun berkerut dengan permukaan atas hijau keperakan dan bagian bawah merah keunguan; berbeda dari Kejibeling hijau.'],
            ['Tempuyung', 'Sonchus arvensis', 'Terna bergetah putih dengan daun berlekuk-lekuk bertelinga memeluk batang dan bunga kuning mirip dandelion; berbeda dari Tapak Liman.'],
            ['Tapak Liman', 'Elephantopus scaber', 'Daun berbulu kasar tersusun roset menempel rata di permukaan tanah dengan tangkai bunga kaku bercabang; berbeda dari Tempuyung yang tumbuh tegak.'],
            ['Ciplukan', 'Physalis angulata', 'Terna bercabang dengan buah bulat kecil terbungkus kelopak menggelembung seperti lampion; daunnya mirip tanaman cabai/terung muda.'],
            ['Patikan Kebo', 'Euphorbia hirta', 'Terna menjalar berbatang kemerahan berbulu dan mengeluarkan getah putih saat dipatahkan, daun berhadapan dengan bercak keunguan di tengah.'],
            ['Sidaguri', 'Sida rhombifolia', 'Perdu liar berakar kuat dengan daun berbentuk belah ketupat bergerigi di bagian ujung dan bunga kuning kecil lima kelopak.'],
            ['Alang-Alang', 'Imperata cylindrica', 'Rumput tinggi berdaun pita tajam di tepinya dengan malai bunga putih kapas dan rimpang putih manis menjalar di tanah.'],
            ['Mengkudu', 'Morinda citrifolia', 'Pohon kecil berdaun besar lebar hijau mengilap dengan buah majemuk berbenjol-benjol yang berbau menyengat saat matang.'],
            ['Mahkota Dewa', 'Phaleria macrocarpa', 'Buah bulat menggantung di batang berwarna hijau saat muda dan merah menyala saat matang; daging buah berkhasiat namun bijinya beracun.'],
            ['Daun Dewa', 'Gynura divaricata', 'Daun berbulu halus berwarna hijau keunguan dengan tepi berlekuk dan umbi akar keabu-abuan; sering tertukar dengan Sambung Nyawa.'],
            ['Sambung Nyawa', 'Gynura procumbens', 'Tanaman merambat berdaun licin tidak berbulu dengan tepi bergerigi halus; berbeda dari Daun Dewa yang berbulu dan berumbi.'],
            ['Brotowali', 'Tinospora crispa', 'Batang merambat berbintil-bintil rapat berwarna hijau kecokelatan dengan rasa sangat pahit dan daun berbentuk jantung.'],
            ['Pasak Bumi', 'Eurycoma longifolia', 'Pohon hutan berdaun majemuk menyirip dengan akar tunggang keras berwarna putih kekuningan dan rasa sangat pahit.'],
            ['Purwoceng', 'Pimpinella pruatjan', 'Terna pegunungan berdaun majemuk kecil bergerigi dengan akar tunggang aromatik pedas khas dataran tinggi Dieng.'],
            ['Secang', 'Biancaea sappan', 'Perdu berduri dengan kayu teras berwarna merah jingga yang mengeluarkan warna merah cerah saat direbus.'],
            ['Kayu Putih', 'Melaleuca leucadendra', 'Pohon berkulit batang putih berlapis-lapis mudah mengelupas dengan daun sempit beraroma sineol/kayu putih khas.'],
            ['Mimba', 'Azadirachta indica', 'Daun majemuk menyirip dengan anak daun bergerigi melengkung sabit dan rasa pahit; mirip daun Mindi (Melia azedarach) yang buahnya beracun.'],
            ['Sirsak', 'Annona muricata', 'Daun lonjong hijau tua mengilap berbau langu khas saat diremas dengan buah hijau berduri lunak; berbeda dari Srikaya yang daunnya lebih sempit kusam.'],
            ['Srikaya', 'Annona squamosa', 'Daun lonjong memanjang hijau kebiruan kusam dengan buah berbenjol-benjol manis; bijinya mengandung senyawa asetogenin iritan bagi mata.'],
            ['Jambu Biji Merah', 'Psidium guajava', 'Daun berurat menyirip menonjol dengan kulit batang licin mengelupas dan buah berdaging merah kaya likopen; berbeda dari Jambu Biji Putih.'],
            ['Belimbing Wuluh', 'Averrhoa bilimbi', 'Buah lonjong hijau asam tumbuh bergerombol langsung pada batang utama dengan daun majemuk berbulu halus; berbeda dari Belimbing Manis.'],
            ['Jeruk Nipis', 'Citrus aurantiifolia', 'Buah bulat kecil berkulit tipis hijau kekuningan sangat asam dengan tangkai daun bersayap sempit; berbeda dari Jeruk Purut.'],
            ['Jeruk Purut', 'Citrus hystrix', 'Daun berlekuk ganda seperti angka 8 beraroma sitrus sangat kuat dengan kulit buah berkerut-kerut; berbeda dari daun Jeruk Nipis.'],
            ['Delima Merah', 'Punica granatum', 'Buah berkulit tebal kemerahan berisi biji berair merah rubi manis-sepat dengan bunga jingga kemerahan.'],
            ['Manggis', 'Garcinia mangostana', 'Buah berkulit ungu tua tebal bergetah kuning pahit dengan daging buah putih bersegmen; kulitnya kaya alfa-mangostin.'],
            ['Pepaya', 'Carica papaya', 'Batang berongga bergetah putih dengan daun menjari besar berlekuk dalam; getah daun dan buah muda mengandung enzim papain.'],
            ['Kemukus', 'Piper cubeba', 'Buah bulat kecil bertangkai pendek seperti ekor dengan aroma pedas-kamper khas; mirip Lada Hitam namun memiliki tangkai buah.'],
            ['Cabe Jawa', 'Piper retrofractum', 'Buah majemuk memanjang merah cerah saat matang dengan rasa pedas hangat; berbeda dari Lada Hitam dan Cabai rawit.'],
            ['Lada Hitam', 'Piper nigrum', 'Buah bulat kecil tanpa tangkai ekor yang menghitam keriput saat dikeringkan; berbeda dari Kemukus yang bertangkai.'],
            ['Bawang Putih Tunggal', 'Allium sativum', 'Umbi terdiri dari satu siung bulat utuh dengan aroma alisin lebih tajam dibanding bawang putih majemuk biasa.'],
            ['Bawang Dayak', 'Eleutherine bulbosa', 'Umbi berlapis berwarna merah menyala terang dengan daun berlipat memanjang seperti daun anggrek; berbeda dari Bawang Merah dapur.'],
            ['Kucai', 'Allium tuberosum', 'Daun pipih panjang padat berwarna hijau tua dengan aroma bawang lembut; sering tertukar dengan Daun Bawang (berongga) dan daun Bakung beracun.'],
            ['Seledri', 'Apium graveolens', 'Batang beralur aromatik dengan daun majemuk bergerigi; di luar negeri sering tertukar dengan Water Hemlock beracun yang berakar umbi berongga.'],
            ['Bandotan', 'Ageratum conyzoides', 'Terna berbulu halus dengan daun berbentuk telur bergerigi berbau khas kambing dan bunga bonggol kecil ungu-putih.'],
            ['Sembung', 'Blumea balsamifera', 'Perdu berdaun besar berbulu beludru keabu-abuan dengan aroma kamper kuat saat diremas.'],
            ['Beluntas', 'Pluchea indica', 'Perdu pagar berdaun bulat telur bergerigi kecil berwarna hijau terang dengan aroma langu segar khas lalapan.'],
            ['Ketepeng Cina', 'Senna alata', 'Perdu berdaun majemuk besar dengan tandan bunga kuning tegak menyerupai lilin; efektif untuk jamur kulit namun bersifat pencahar kuat jika diminum.'],
            ['Ginseng Jawa', 'Talinum paniculatum', 'Terna berbatang lunak dengan daun hijau mengilap agak tebal, bunga merah muda kecil, dan akar tunggang menggembung mirip ginseng.'],
            ['Ashwagandha', 'Withania somnifera', 'Semak obat Ayurveda berdaun oval berbulu halus dengan buah beri merah-jingga terbungkus kelopak mirip ciplukan.'],
            ['Brahmi', 'Bacopa monnieri', 'Terna merambat lahan basah berdaun sukulen kecil bulat telur tersusun berhadapan dengan bunga putih keunguan.'],
            ['Echinacea', 'Echinacea purpurea', 'Tanaman berbunga mirip aster besar dengan kelopak ungu kemerahan menjuntai dan bagian tengah kerucut berduri cokelat.'],
            ['Kamomil', 'Matricaria chamomilla', 'Bunga kecil mirip aster dengan mahkota putih, bagian tengah kuning cembung berongga, dan daun menyirip halus beraroma apel.'],
            ['Lavender', 'Lavandula angustifolia', 'Semak aromatik berdaun sempit keperakan dengan bulir bunga ungu harum khas minyak linalool.'],
            ['Rosemary', 'Salvia rosmarinus', 'Daun berbentuk jarum sempit berwarna hijau tua di atas dan keputihan di bawah dengan aroma pinus-kamper kuat.'],
            ['Thyme', 'Thymus vulgaris', 'Semak mini berkayu dengan daun sangat kecil aromatik kaya timol; berbeda dari Oregano yang daunnya lebih lebar.'],
            ['Oregano', 'Origanum vulgare', 'Daun bulat telur kecil berbulu halus dengan aroma hangat khas piza yang kaya karvakrol; berbeda dari Thyme.'],
            ['Stevia', 'Stevia rebaudiana', 'Daun hijau bergerigi di bagian ujung yang terasa sangat manis alami (glikosida steviol) saat dikunyah.'],
            ['Bidara Arab', 'Ziziphus mauritiana', 'Pohon berduri bengkok di ketiak daun dengan daun bulat telur berurat tiga utama dan bagian bawah daun berbulu keputihan.'],
            ['Murbei Hitam', 'Morus nigra', 'Daun bertepi bergerigi sering berlekuk dengan buah majemuk berwarna merah tua hingga ungu kehitaman manis-asam.'],
            ['Kersen', 'Muntingia calabura', 'Pohon peneduh berdaun miring berbulu lengket dengan buah bulat kecil merah manis; berbeda dari buah Saga Rambat yang keras beracun.'],
            ['Kemuning', 'Murraya paniculata', 'Daun majemuk kecil hijau mengilap dengan bunga putih sangat harum mirip melati dan buah kecil merah lonjong.'],
            ['Pule Pandak', 'Rauvolfia serpentina', 'Perdu berakar berliku mengandung reserpin dengan daun tersusun melingkar 3-4 helai dan tangkai bunga kemerahan.'],
            ['Pulai', 'Alstonia scholaris', 'Pohon tinggi bergetah putih sangat pahit dengan daun tersusun melingkar 4-8 helai berujung tumpul.'],
            ['Mahoni', 'Swietenia mahagoni', 'Pohon besar dengan buah kapsul berkayu keras pecah lima berisi biji bersayap pipih berwarna cokelat sangat pahit.'],
            ['Wijayakusuma', 'Epiphyllum oxypetalum', 'Kaktus epifit tanpa duri berbatang pipih menyerupai daun berlekuk dengan bunga putih besar harum mekar di malam hari.'],
            ['Lidah Mertua', 'Dracaena trifasciata', 'Daun tegak kaku berbentuk pedang bercorak belang hijau-kuning tanpa gel berlendir; berbeda dari Lidah Buaya.'],
        ];

        $toxics = [
            ['Sri Rejeki', 'Dieffenbachia seguine', 'Daun lebar bercorak bercak putih/kuning dengan batang beruas bergetah; mengandung kristal kalsium oksalat jarum (raphides) yang memicu pembengkakan lidah dan tenggorokan.'],
            ['Aglaonema', 'Aglaonema commutatum', 'Mencakup varian daun corak merah, pink, maupun hijau keperakan; mengandung kristal kalsium oksalat tak larut yang menyebabkan iritasi mulut dan lambung jika tertelan.'],
            ['Keladi Hias', 'Caladium bicolor', 'Daun tipis berbentuk hati/panah bercorak merah-putih-hijau tanpa batang tinggi; berbeda dari Talas sayur karena mengandung kalsium oksalat tinggi penyebab iritasi hebat.'],
            ['Talas Sente', 'Alocasia macrorrhizos', 'Berdaun sangat besar mengarah ke atas dengan getah gatal tajam; sering tertukar dengan Talas konsumsi (Colocasia esculenta) yang daunnya lebih kusam dan menunduk.'],
            ['Kuping Gajah Hias', 'Anthurium crystallinum', 'Daun besar berbentuk jantung beludru hijau tua dengan urat daun putih perak mencolok; mengandung kristal kalsium oksalat penyebab iritasi mukosa.'],
            ['Janda Bolong', 'Monstera deliciosa', 'Daun besar berlubang dan terbelah alami; seluruh bagian tanaman (kecuali buah matang sempurna) mengandung kristal kalsium oksalat penyebab iritasi mulut.'],
            ['Sirih Gading', 'Epipremnum aureum', 'Tanaman merambat berdaun jantung belang hijau-kuning; sering dikira Sirih herbal padahal beracun bagi manusia dan hewan peliharaan karena kalsium oksalat.'],
            ['Lili Perdamaian', 'Spathiphyllum wallisii', 'Daun hijau mengilap dengan seludang bunga putih tegak; mengandung kristal kalsium oksalat yang memicu rasa terbakar di mulut dan muntah jika tertelan.'],
            ['Kecubung Wulung', 'Datura metel', 'Bunga terompet tegak berwarna ungu keputihan dan buah bulat berduri tumpul; mengandung alkaloid tropana (skopolamin, atropin) penyebab halusinasi berat hingga henti napas.'],
            ['Kecubung Putih', 'Datura stramonium', 'Bunga terompet putih tegak dengan daun berlekuk tajam berbau tidak sedap dan buah berduri; sangat beracun bagi sistem saraf pusat.'],
            ['Terompet Malaikat', 'Brugmansia suaveolens', 'Perdu besar dengan bunga terompet panjang menggantung ke bawah (kuning/putih/merah muda); berkerabat dengan Kecubung dan mengandung alkaloid tropana mematikan.'],
            ['Oleander', 'Nerium oleander', 'Perdu berbunga merah muda/putih dengan daun sempit kaku bergetah bening; mengandung glikosida jantung (oleandrin) yang dapat memicu gangguan irama jantung fatal.'],
            ['Ginje', 'Cascabela thevetia', 'Perdu bergetah putih dengan daun sempit mengilap, bunga terompet kuning, dan buah hijau-hitam keras; seluruh bagian terutama bijinya mengandung glikosida jantung mematikan.'],
            ['Bintaro', 'Cerbera manghas', 'Pohon peneduh berbuah bulat besar hijau lalu merah mirip mangga dengan biji berserat; mengandung cerberin yang sangat beracun bagi jantung.'],
            ['Bintaro Laut', 'Cerbera odollam', 'Buah bulat hijau mirip mangga muda dengan getah putih pekat; sering disalahartikan sebagai buah konsumsi padahal bijinya mengandung racun jantung cerberin.'],
            ['Jarak Kepyar', 'Ricinus communis', 'Daun menjari besar kemerahan dengan buah berduri lunak berisi biji bercorak belang mirip kutu; bijinya mengandung risin, salah satu racun alami paling mematikan.'],
            ['Jarak Pagar', 'Jatropha curcas', 'Perdu bergetah bening keruh dengan daun berlekuk 3-5 dan biji hitam; sering tertukar dengan Jarak Kepyar, bijinya mengandung kurkasin penyebab muntah dan diare berat.'],
            ['Jarak Tintir', 'Jatropha multifida', 'Daun menjari terbelah sangat dalam dengan bunga merah koral; getahnya dipakai untuk luka luar namun bijinya beracun jika tertelan.'],
            ['Saga Rambat', 'Abrus precatorius', 'Tanaman merambat berdaun majemuk kecil mirip Kelor/Asam dengan biji merah menyala bertitik hitam; satu biji yang tergigit/tertelan dapat melepaskan racun abrin mematikan.'],
            ['Gadung', 'Dioscorea hispida', 'Umbi merambat berduri dengan daun majemuk beranak daun tiga; mengandung alkaloid dioskorin yang memicu pusing, kejang, dan kelumpuhan saraf jika diolah tanpa detoksifikasi khusus.'],
            ['Patah Tulang', 'Euphorbia tirucalli', 'Ranting silindris hijau tanpa daun seperti pensil yang mengeluarkan getah putih susu melimpah; getahnya sangat korosif dan dapat menyebabkan kebutaan sementara bila terkena mata.'],
            ['Kastuba', 'Euphorbia pulcherrima', 'Daun pelindung pucuk berwarna merah menyala dengan getah putih susu; getahnya mengiritasi kulit dan lambung.'],
            ['Mahkota Duri', 'Euphorbia milii', 'Batang berduri tajam rapat dengan bunga kecil merah/kuning dan getah putih iritan bagi kulit dan mata.'],
            ['Tapak Dara', 'Catharanthus roseus', 'Bunga lima kelopak berwarna merah muda atau putih dengan daun hijau mengilap; mengandung alkaloid vinka (vinkristin/vinblastin) yang sangat toksik bila direbus/diminum sembarangan.'],
            ['Tembelekan', 'Lantana camara', 'Semak berbunga majemuk warna-warni (jingga-merah-kuning) dengan daun berbau menyengat dan buah buni hijau-hitam; buah mentahnya beracun bagi hati (lantadene).'],
            ['Buta-Buta', 'Excoecaria agallocha', 'Pohon mangrove bergetah putih melimpah yang sangat kaustik; percikan getahnya dapat menyebabkan iritasi kulit hebat dan kebutaan pada mata.'],
            ['Pohon Upas', 'Antiaris toxicaria', 'Pohon hutan tinggi dengan getah putih kekuningan yang secara historis dipakai sebagai racun panah karena mengandung glikosida jantung antiarin.'],
            ['Bidara Laut', 'Strychnos lucida', 'Kayu dan biji sangat pahit yang mengandung striknina dan brusina; berbahaya jika dikonsumsi tanpa pengawasan ahli farmasi.'],
            ['Kamboja Jepang', 'Adenium obesum', 'Batang bawah menggembung (caudex) bergetah bening-putih pahit yang mengandung glikosida jantung toksik.'],
            ['Alamanda', 'Allamanda cathartica', 'Tanaman merambat berbunga terompet kuning cerah dengan getah putih susu yang mengiritasi kulit dan saluran cerna.'],
            ['Bakung Putih', 'Crinum asiaticum', 'Daun pita besar tebal berumbi mirip bawang besar; mengandung alkaloid likorin yang memicu muntah, diare, dan gangguan saraf jika tertelan.'],
            ['Amarilis', 'Hippeastrum puniceum', 'Bunga terompet besar merah-jingga dengan umbi lapis mirip bawang bombay; umbinya mengandung likorin beracun.'],
            ['Kembang Sungsang', 'Gloriosa superba', 'Tanaman merambat dengan bunga merah-kuning melengkung ke atas dan ujung daun bersulur; umbinya mengandung kolkisina yang sangat mematikan.'],
            ['Belladonna', 'Atropa belladonna', 'Buah beri hitam mengilap manis-pahit dengan kelopak bintang; mengandung atropin dan skopolamin yang mematikan.'],
            ['Digitalis', 'Digitalis purpurea', 'Bunga lonceng ungu bertotol menggantung dalam tandan tinggi; mengandung digoksin/digitoksin yang memicu henti jantung bila tertelan.'],
            ['Aconitum', 'Aconitum napellus', 'Bunga ungu berbentuk tudung helm dengan daun menjari dalam; mengandung akonitina yang diserap cepat dan melumpuhkan jantung serta saraf.'],
            ['Hemlock Beracun', 'Conium maculatum', 'Batang berongga berbintik ungu dengan daun menyirip halus sangat mirip Seledri dan Wortel liar; mengandung koniina penyebab kelumpuhan otot napas.'],
            ['Pokeweed', 'Phytolacca americana', 'Batang merah keunguan dengan tandan buah beri ungu kehitaman mengilap mirip anggur kecil; seluruh bagian terutama akar dan bijinya beracun.'],
            ['Tembakau', 'Nicotiana tabacum', 'Daun lebar lengket berbulu halus kaya nikotin; konsumsi daun segar atau ekstrak pekatnya menyebabkan keracunan nikotin akut.'],
            ['Pakis Haji', 'Cycas revoluta', 'Tanaman mirip palem mini berdaun kaku tajam dengan biji jingga kemerahan; mengandung sikasin yang merusak hati secara berat.'],
            ['Kecubung Pendek', 'Datura innoxia', 'Daun berbulu lembut keabu-abuan dengan bunga terompet putih harum di malam hari dan buah berduri; mengandung alkaloid tropana tinggi.'],
            ['Leunca Hutan Beracun', 'Solanum americanum', 'Buah bulat kecil hijau saat mentah dan hitam saat matang mirip Leunca sayur; buah mentahnya mengandung solanin tinggi yang beracun.'],
        ];

        $merged = [];
        $maxLen = max(count($herbals), count($toxics));
        for ($i = 0; $i < $maxLen; $i++) {
            if (isset($herbals[$i])) {
                $merged[] = [
                    'name' => $herbals[$i][0],
                    'scientific_name' => $herbals[$i][1],
                    'is_toxic' => false,
                    'lookalike' => $herbals[$i][2],
                ];
            }
            if (isset($toxics[$i])) {
                $merged[] = [
                    'name' => $toxics[$i][0],
                    'scientific_name' => $toxics[$i][1],
                    'is_toxic' => true,
                    'lookalike' => $toxics[$i][2],
                ];
            }
        }

        return $merged;
    }
}
