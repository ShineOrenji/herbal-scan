<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Herbal;
use App\Models\ScanHistory;
use App\Models\ScientificReference;
use App\Services\BotanicalImageService;
use App\Services\EuropePmcService;
use App\Services\HerbalVisionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class HerbalController extends Controller
{
    private const MIN_JOURNAL_YEAR = 2020;

    public function __construct(
        private readonly HerbalVisionService $visionService,
        private readonly EuropePmcService $journalService,
        private readonly BotanicalImageService $botanicalImageService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));

        $query = Herbal::withCount('references')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('scientific_name', 'LIKE', "%{$search}%")
                    ->orWhere('local_name', 'LIKE', "%{$search}%");
            });
        }

        $herbals = $query->get();

        $missingMap = [];
        foreach ($herbals as $item) {
            if (stripos((string) $item->name, 'crattock') !== false || stripos((string) $item->scientific_name, 'ficus racemosa') !== false && stripos((string) $item->name, 'loa') === false) {
                try {
                    \Illuminate\Support\Facades\DB::table('herbals')->where('id', $item->id)->update([
                        'name' => 'Loa',
                        'slug' => 'loa',
                        'local_name' => 'Loa, Pohon Loa, Ara, Elo',
                    ]);
                } catch (\Throwable) {}
                $item->name = 'Loa';
                $item->slug = 'loa';
            }
            if ($item->is_toxic && !str_contains(strtolower((string) $item->name), 'beracun')) {
                $fixedName = trim((string) $item->name) . ' (Beracun)';
                try { \Illuminate\Support\Facades\DB::table('herbals')->where('id', $item->id)->update(['name' => $fixedName]); } catch (\Throwable) {}
                $item->name = $fixedName;
            }
            $needsPhoto = empty($item->image_url) || str_contains(strtolower((string) $item->image_url), 'wikimedia.org');
            if ($needsPhoto && !empty($item->scientific_name)) {
                $missingMap[$item->id] = [
                    'scientific_name' => $item->scientific_name,
                    'name' => $item->name,
                ];
            }
        }

        $batchCacheKey = 'herbal_batch_photos_' . md5(json_encode(array_keys($missingMap)));
        if (!empty($missingMap) && !\Illuminate\Support\Facades\Cache::has($batchCacheKey)) {
            \Illuminate\Support\Facades\Cache::put($batchCacheKey, true, 180);
            try {
                $batchPhotos = $this->botanicalImageService->fetchBatchReferencePhotos($missingMap);
                foreach ($herbals as $item) {
                    if (isset($batchPhotos[$item->id])) {
                        $photoUrl = $batchPhotos[$item->id];
                        Model::unguarded(fn () => $item->update(['image_url' => $photoUrl]));
                        $item->image_url = $photoUrl;
                    }
                }
            } catch (\Throwable $e) {
                Log::info('Batch foto di index dilewati: ' . $e->getMessage());
            }
        }

        $enrichedCount = 0;
        foreach ($herbals as $item) {
            if ($enrichedCount >= 4) break;
            if ((int) ($item->references_count ?? 0) === 0 && !empty($item->scientific_name)) {
                $refCache = 'herbal_auto_refs_' . $item->id;
                if (!\Illuminate\Support\Facades\Cache::has($refCache)) {
                    \Illuminate\Support\Facades\Cache::put($refCache, true, 3600);
                    $enrichedCount++;
                    try {
                        $fetched = $this->journalService->fetchVerifiedReferences($item->scientific_name, $item->name, 3);
                        foreach ($fetched as $refData) {
                            ScientificReference::firstOrCreate(
                                ['herbal_id' => $item->id, 'title' => $refData['title']],
                                [
                                    'authors' => $refData['authors'] ?? 'Tim Peneliti Etnobotani',
                                    'journal_name' => $refData['journal_name'] ?? 'Europe PMC',
                                    'publication_year' => $refData['publication_year'] ?? 2023,
                                    'doi' => $refData['doi'] ?? null,
                                    'url' => $refData['url'] ?? null,
                                    'abstract_summary' => $refData['abstract_summary'] ?? null,
                                ]
                            );
                        }
                        $item->references_count = count($fetched);
                    } catch (\Throwable) {}
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $herbals,
        ]);
    }

    public function showBySlug(string $slug): JsonResponse
    {
        $herbal = Herbal::with('references')
            ->where('slug', $slug)
            ->firstOrFail();

        if ($herbal->is_toxic && !str_contains(strtolower((string) $herbal->name), 'beracun')) {
            $fixedName = trim((string) $herbal->name) . ' (Beracun)';
            try { \Illuminate\Support\Facades\DB::table('herbals')->where('id', $herbal->id)->update(['name' => $fixedName]); } catch (\Throwable) {}
            $herbal->name = $fixedName;
        }

        $enrichCacheKey = 'herbal_enriched_' . $herbal->slug;
        $canEnrichRemote = !\Illuminate\Support\Facades\Cache::has($enrichCacheKey);


        $hasRefCols = Schema::hasColumn('herbals', 'reference_images');
        $existingRefList = $hasRefCols ? (array) ($herbal->reference_images ?? []) : [];
        $needsPhoto = empty($herbal->image_url) || str_contains(strtolower((string) $herbal->image_url), 'wikimedia.org');
        $needsMultiRef = $hasRefCols && count($existingRefList) < 3;

        if ($canEnrichRemote && ($needsPhoto || $needsMultiRef) && !empty($herbal->scientific_name)) {
            try {
                $refPhotos = $this->botanicalImageService->fetchReferencePhotos($herbal->scientific_name, $herbal->name, 3);
                if (!empty($refPhotos)) {
                    $updates = [];
                    if ($needsPhoto) {
                        $updates['image_url'] = $refPhotos[0];
                        $herbal->image_url = $refPhotos[0];
                    } elseif (!empty($herbal->image_url) && !in_array($herbal->image_url, $refPhotos, true)) {
                        array_unshift($refPhotos, $herbal->image_url);
                        $refPhotos = array_slice(array_values(array_unique($refPhotos)), 0, 3);
                    }
                    if ($hasRefCols) {
                        $updates['reference_images'] = $refPhotos;
                        $herbal->reference_images = $refPhotos;
                    }
                    if (!empty($updates)) {
                        Model::unguarded(fn () => $herbal->update($updates));
                    }
                    if (count($refPhotos) >= 3) {
                        \Illuminate\Support\Facades\Cache::put($enrichCacheKey, true, 86400);
                    }
                }
            } catch (\Throwable $e) {
                Log::info('Ambil foto detail dilewati: ' . $e->getMessage());
            }
        }

        // Bersihkan referensi lawas (< 2020) jika pernah tersimpan sebelumnya
        $staleIds = [];
        foreach ($herbal->references as $existingRef) {
            $refYear = $this->extractReferenceYear($existingRef);
            if ($refYear > 0 && $refYear < self::MIN_JOURNAL_YEAR) {
                $staleIds[] = $existingRef->id;
            }
        }

        if (!empty($staleIds)) {
            ScientificReference::whereIn('id', $staleIds)->delete();
            $herbal->load('references');
        }

        $fetchedFallbackRefs = [];

        if ($herbal->references->count() === 0 && !empty($herbal->scientific_name)) {
            try {
                $references = $this->journalService->fetchReferences($herbal->scientific_name, 3);
                if (!empty($references)) {
                    $fetchedFallbackRefs = $references;
                    $this->persistScientificReferences($herbal, $references);
                    $herbal->load('references');
                }
            } catch (\Throwable $e) {
                Log::warning('Ambil/simpan jurnal detail dilewati: ' . $e->getMessage());
            }
        }

        $payload = $herbal->toArray();

        if (empty($payload['references']) && !empty($fetchedFallbackRefs)) {
            $payload['references'] = array_map(function ($ref, $index) {
                return [
                    'id' => $index + 1,
                    'title' => $ref['title'],
                    'author_year' => $ref['author_year'],
                    'authors' => $ref['authors'] ?? $ref['author_year'],
                    'year' => $ref['year'] ?? (int) date('Y'),
                    'journal' => $ref['journal'] ?? 'Peer-Reviewed Journal',
                    'evidence_level' => $ref['evidence_level'],
                    'doi' => $ref['doi'] ?? '',
                    'doi_or_url' => $ref['doi_or_url'],
                    'url' => $ref['doi_or_url'],
                ];
            }, $fetchedFallbackRefs, array_keys($fetchedFallbackRefs));
        }

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ]);
    }

    private function extractReferenceYear(ScientificReference $ref): int
    {
        if (!empty($ref->year) && is_numeric($ref->year)) {
            return (int) $ref->year;
        }

        $authorYear = (string) ($ref->author_year ?? '');
        if (preg_match('/\b(19\d{2}|20\d{2})\b/', $authorYear, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function persistScientificReferences(Herbal $herbal, array $references): void
    {
        try {
            $columns = Schema::getColumnListing('scientific_references');

            Model::unguarded(function () use ($herbal, $references, $columns) {
                foreach ($references as $ref) {
                    if (($ref['year'] ?? 0) < self::MIN_JOURNAL_YEAR) {
                        continue;
                    }

                    $attributes = [
                        'herbal_id' => $herbal->id,
                        'title' => mb_substr($ref['title'], 0, 250),
                    ];

                    $values = [];
                    if (in_array('author_year', $columns, true)) {
                        $values['author_year'] = $ref['author_year'];
                    }
                    if (in_array('authors', $columns, true)) {
                        $values['authors'] = $ref['authors'] ?? $ref['author_year'];
                    }
                    if (in_array('year', $columns, true)) {
                        $values['year'] = $ref['year'] ?? (int) date('Y');
                    }
                    if (in_array('journal', $columns, true)) {
                        $values['journal'] = $ref['journal'] ?? 'Peer-Reviewed Journal';
                    }
                    if (in_array('evidence_level', $columns, true)) {
                        $rawLvl = strtolower((string) ($ref['evidence_level'] ?? ''));
                        if (str_contains($rawLvl, 'klinis')) {
                            $values['evidence_level'] = 'Uji Klinis';
                        } elseif (str_contains($rawLvl, 'lab') || str_contains($rawLvl, 'vitro') || str_contains($rawLvl, 'vivo') || str_contains($rawLvl, 'fitokimia')) {
                            $values['evidence_level'] = 'Laboratorium';
                        } else {
                            $values['evidence_level'] = 'Tradisional';
                        }
                    }
                    if (in_array('doi_or_url', $columns, true)) {
                        $values['doi_or_url'] = $ref['doi_or_url'];
                    }
                    if (in_array('doi', $columns, true)) {
                        $values['doi'] = $ref['doi'] ?? '';
                    }
                    if (in_array('url', $columns, true)) {
                        $values['url'] = $ref['doi_or_url'];
                    }

                    ScientificReference::firstOrCreate($attributes, $values);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Persist scientific_references fallback aktif: ' . $e->getMessage());
        }
    }

    public function histories(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        if (!$user) {
            return response()->json([
                'status' => 'success',
                'requires_auth' => true,
                'data' => [],
            ]);
        }

        $hostUrl = rtrim($request->getSchemeAndHttpHost(), '/');

        $items = ScanHistory::with('herbal')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(60)
            ->get()
            ->map(function (ScanHistory $history) use ($hostUrl) {
                $scanAngleUrls = $this->decodeHistoryImagePaths($history->image_path, $hostUrl);
                $validScanUrl = $scanAngleUrls[0] ?? null;
                $plantName = $history->herbal?->name ?: Str::headline((string) $history->detected_slug);

                return [
                    'id' => $history->id,
                    'detected_slug' => $history->detected_slug,
                    'confidence_score' => round((float) $history->confidence_score),
                    'image_url' => $validScanUrl ?: $history->herbal?->image_url,
                    'scan_image_url' => $validScanUrl,
                    'scan_image_urls' => $scanAngleUrls,
                    'catalog_image_url' => $history->herbal?->image_url,
                    'created_at' => $history->created_at?->toISOString(),
                    'plant_name' => $plantName,
                    'scientific_name' => $history->herbal?->scientific_name ?? '',
                    'is_toxic' => (bool) ($history->herbal?->is_toxic ?? false) || str_contains(strtolower($plantName), 'beracun'),
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function destroyHistory(Request $request, int $id): JsonResponse
    {
        $user = $request->user('sanctum');
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Silakan masuk terlebih dahulu.',
            ], 401);
        }

        $history = ScanHistory::where('user_id', $user->id)
            ->where('id', $id)
            ->firstOrFail();

        $this->deleteFileIfUnused($history->image_path, $history->id);
        $history->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat pemindaian berhasil dihapus.',
        ]);
    }

    public function clearHistories(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Silakan masuk terlebih dahulu.',
            ], 401);
        }

        $items = ScanHistory::where('user_id', $user->id)->get();
        foreach ($items as $item) {
            $this->deleteFileIfUnused($item->image_path, $item->id);
            $item->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Seluruh riwayat pemindaian berhasil dibersihkan.',
        ]);
    }

    public function identify(Request $request): JsonResponse
    {
        @set_time_limit(120);
        @ini_set('memory_limit', '512M');

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
        ]);

        $hostUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $fullImagePath = $request->file('image')->getRealPath();
        if (@getimagesize($fullImagePath) === false) {
            return response()->json(['status' => 'error', 'message' => 'Format file gambar tidak didukung (seperti AVIF). Gunakan foto kamera langsung atau gambar JPG/PNG.'], 422);
        }
        $qualityIssue = $this->visionService->checkImageQuality($fullImagePath);
        if ($qualityIssue !== null) {
            $rejectPayload = [
                'mode' => 'rejected',
                'slug' => 'bukan_herbal',
                'confidence' => 0,
                'is_herbal' => false,
                'is_toxic' => false,
                'message' => $qualityIssue,
                'plants' => [],
                'top_3' => [],
                'observed_traits' => null,
                'has_toxic_lookalike' => false,
                'source' => 'image_quality_rejected',
            ];

            return response()->json([
                'status' => 'success',
                'data' => $rejectPayload,
                ...$rejectPayload,
            ]);
        }
        $publicScanPath = null;
        $userId = $request->user('sanctum')?->id;

        $knownSpecies = Herbal::select('name', 'scientific_name')
            ->orderBy('id', 'asc')
            ->get()
            ->toArray();

        $extraImagePaths = [];
        if ($request->hasFile('images')) {
            foreach ((array) $request->file('images') as $extraFile) {
                if ($extraFile && $extraFile->isValid()) {
                    $p = $extraFile->getRealPath();
                    if ($p && $p !== $fullImagePath && @getimagesize($p) !== false) {
                        $extraImagePaths[] = $p;
                    }
                }
                if (count($extraImagePaths) >= 2) {
                    break;
                }
            }
        }

        try {
            $vision = $this->visionService->identifyPlant($fullImagePath, $knownSpecies, $extraImagePaths);
        } catch (\Throwable $visionError) {
            Log::warning('Vision AI gagal, mencoba fallback TFLite offline: ' . $visionError->getMessage());

            $tfliteResult = $this->runLocalTflite($fullImagePath);
            if (
                ($tfliteResult['is_herbal'] ?? false) === true &&
                ($tfliteResult['confidence'] ?? 0) >= 85
            ) {
                $fallbackHerbal = Herbal::where('slug', $tfliteResult['slug'])->first();
                if ($fallbackHerbal) {
                    try {
                        $publicScanPath = app(\App\Services\CloudinaryService::class)->upload($fullImagePath, 'herbal-scan/history_scans');
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Cloudinary fallback dilewati: ' . $e->getMessage());
                        $publicScanPath = '';
                    }
                    $history = $userId !== null
                        ? $this->recordHistory($userId, $fallbackHerbal->slug, (float) $tfliteResult['confidence'], $publicScanPath)
                        : null;

                    $scanFrameUrl = $publicScanPath;

                    return $this->formatSuccessResponse(
                        [
                            $this->buildDetectedPlantPayload(
                                $fallbackHerbal,
                                (int) $tfliteResult['confidence'],
                                false,
                                [150, 150, 850, 850],
                                $history,
                                $scanFrameUrl
                            ),
                        ],
                        'tflite_offline_fallback',
                        $scanFrameUrl
                    );
                }
            }

            return response()->json([
                'status' => 'error',
                'message' => $visionError->getMessage(),
            ], 502);
        }

        $isPlant = (bool) ($vision['is_plant'] ?? false);
        $isCookedFood = (bool) ($vision['is_cooked_or_processed_food'] ?? false);
        $rawDetected = is_array($vision['detected_plants'] ?? null) ? $vision['detected_plants'] : [];

        if (!$isPlant || $isCookedFood || empty($rawDetected)) {
            $defaultMsg = $isCookedFood
                ? 'Objek terdeteksi sebagai olahan masakan/makanan matang. HerbalScan hanya memindai spesimen tumbuhan segar/mentah.'
                : (!$isPlant
                    ? 'Objek pada foto tidak terdeteksi sebagai tumbuhan. Arahkan kamera ke daun, batang, atau bunga segar.'
                    : 'Ciri morfologi tumbuhan belum cukup jelas untuk dipastikan spesiesnya. Coba foto ulang lebih dekat dengan pencahayaan terang.');

            $rejectPayload = [
                'mode' => 'rejected',
                'slug' => 'bukan_herbal',
                'confidence' => 0,
                'is_herbal' => false,
                'is_toxic' => false,
                'message' => !empty($vision['rejection_reason']) ? $vision['rejection_reason'] : $defaultMsg,
                'plants' => [],
                'top_3' => $vision['top_3'] ?? [],
                'observed_traits' => $vision['observed_traits'] ?? null,
                'has_toxic_lookalike' => (bool) ($vision['has_toxic_lookalike'] ?? false),
                'source' => $isCookedFood ? 'cooked_food_rejected' : 'vision_uncertain_rejected',
            ];

            return response()->json([
                'status' => 'success',
                'data' => $rejectPayload,
                ...$rejectPayload,
            ]);
        }

        $validPlantsPayload = [];
        $seenSlugsInFrame = [];
        $scanFrameUrl = '';
        $scanFrameUrls = [];

        $lowConfMsg = null;

        foreach ($rawDetected as $plantData) {
            $confidence = (int) ($plantData['confidence'] ?? 0);
            $isConfidentSpecies = (bool) ($plantData['is_confident_species'] ?? false);

            if (trim((string) ($plantData['scientific_name'] ?? '')) === '') {
                continue;
            }
            if (!$isConfidentSpecies || $confidence < 52) {
                $lowConfMsg = 'Ciri morfologi daun/batang pada foto belum cukup jelas untuk dipastikan spesiesnya. Dekatkan kamera 15–30 cm dengan cahaya terang lalu pindai ulang.';
                continue;
            }

            $herbal = $this->upsertGlobalHerbal($plantData);
            if (!$herbal || isset($seenSlugsInFrame[$herbal->slug])) {
                continue;
            }

            $seenSlugsInFrame[$herbal->slug] = true;

            if ($publicScanPath === null) {
                $cloudinary = app(\App\Services\CloudinaryService::class);
                $uploadedAngles = [];
                $pathsToUpload = array_values(array_filter(array_merge([$fullImagePath], array_slice($extraImagePaths, 0, 2))));

                foreach ($pathsToUpload as $anglePath) {
                    try {
                        $uUrl = $cloudinary->upload($anglePath, 'herbal-scan/history_scans');
                        if (!empty($uUrl)) {
                            $uploadedAngles[] = $uUrl;
                        }
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Cloudinary upload sudut dilewati: ' . $e->getMessage());
                    }
                }

                $scanFrameUrls = $uploadedAngles;
                $scanFrameUrl = $uploadedAngles[0] ?? '';
                $publicScanPath = $this->encodeHistoryImagePaths($uploadedAngles);
            }

            $history = $userId !== null
                ? $this->recordHistory($userId, $herbal->slug, (float) $confidence, $publicScanPath)
                : null;

            $validPlantsPayload[] = $this->buildDetectedPlantPayload(
                $herbal,
                $confidence,
                (bool) $herbal->is_toxic,
                $plantData['box_2d'] ?? null,
                $history,
                $scanFrameUrl,
                $scanFrameUrls
            );
        }

        if (empty($validPlantsPayload)) {
            $rejectMsg = $lowConfMsg
                ?? (!empty($vision['rejection_reason'])
                    ? $vision['rejection_reason']
                    : 'Foto kurang fokus atau kamera belum mengarah jelas ke spesimen tanaman. Dekatkan kamera 15–30 cm ke satu helai daun/bunga dengan cahaya terang hingga tekstur daun terlihat jelas, lalu pindai ulang.');

            $rejectPayload = [
                'mode' => 'rejected',
                'slug' => 'bukan_herbal',
                'confidence' => 0,
                'is_herbal' => false,
                'is_toxic' => false,
                'message' => $rejectMsg,
                'plants' => [],
                'top_3' => $vision['top_3'] ?? [],
                'observed_traits' => $vision['observed_traits'] ?? null,
                'has_toxic_lookalike' => (bool) ($vision['has_toxic_lookalike'] ?? false),
                'source' => 'low_confidence_rejected',
            ];

            return response()->json([
                'status' => 'success',
                'data' => $rejectPayload,
                ...$rejectPayload,
            ]);
        }

        return $this->formatSuccessResponse(
            $validPlantsPayload,
            'hybrid_vision_inaturalist_gbif',
            $scanFrameUrl,
            $scanFrameUrls
        );
    }

    private function upsertGlobalHerbal(array $plantData): ?Herbal
    {
        $canonicalScientific = $this->visionService->canonicalScientificName((string) ($plantData['scientific_name'] ?? ''));
        $commonName = trim((string) ($plantData['common_name_id'] ?? ''));
        if ($commonName === '' || strcasecmp($commonName, $canonicalScientific) === 0 || preg_match('/^[A-Z][a-z]+ [a-z-]+$/', $commonName)) {
            return null;
        }

        $isGrape = str_starts_with(strtolower($canonicalScientific), 'vitis ') || str_contains(strtolower($commonName), 'anggur') || str_contains(strtolower($commonName), 'grape');
        $isToxic = $isGrape ? false : ((bool) ($plantData['is_toxic'] ?? false) || (bool) preg_match('/\(\s*beracun\s*\)/i', $commonName));
        $baseNameWithoutTag = trim((string) preg_replace('/\s*\([^)]*\)/', '', $commonName));
        $commonName = $isToxic ? "{$baseNameWithoutTag} (Beracun)" : $baseNameWithoutTag;

        $rawSlug = Str::slug($baseNameWithoutTag, '_');
        $coreSlug = preg_replace('/^(daun|pohon|tanaman|bunga|buah|rimpang|akar|sayur)_/', '', $rawSlug);
        $strippedColorSlug = preg_replace('/_(hijau|liar|hutan)$/', '', (string) $coreSlug);

        $slugCandidates = array_values(array_unique(array_filter([
            $rawSlug,
            $coreSlug,
            $strippedColorSlug,
            'daun_' . $coreSlug,
            $coreSlug . '_hijau',
            $strippedColorSlug . '_hijau',
            $rawSlug . '_beracun',
        ])));
        $herbal = null;
        $isDistinctCultivar = str_contains($rawSlug, 'aglonema_merah') || str_contains($rawSlug, 'aglonema_pink');
        $sciParts = $canonicalScientific !== '' ? array_values(array_filter(explode(' ', $canonicalScientific))) : [];

        // 1. Cocokkan scientific_name terlebih dahulu agar alias lokal (mis. Kenikir Hutan) tidak membajak spesies lain
        if (!$isDistinctCultivar && $canonicalScientific !== '' && !str_ends_with(strtolower($canonicalScientific), ' hybrid')) {
            if (count($sciParts) >= 2) {
                $rawBinomial = strtolower($sciParts[0] . ' ' . $sciParts[1]);
                $synonymLookup = [
                    'phyllanthus urinaria' => 'phyllanthus niruri',
                    'phyllanthus amarus' => 'phyllanthus niruri',
                    'manihot utilissima' => 'manihot esculenta',
                    'erigeron bonariensis' => 'erigeron sumatrensis',
                    'conyza sumatrensis' => 'erigeron sumatrensis',
                    'microsorum scolopendria' => 'phymatosorus scolopendria',
                    'cycas rumphii' => 'cycas revoluta',
                    'laportea interrupta' => 'laportea aestuans',
                ];
                $baseBinomial = $synonymLookup[$rawBinomial] ?? $rawBinomial;
                $herbal = Herbal::whereRaw('LOWER(scientific_name) = ? OR LOWER(scientific_name) LIKE ?', [$baseBinomial, $baseBinomial . ' %'])->first();
                if (!$herbal) {
                    $herbal = Herbal::where('scientific_name', 'LIKE', "{$sciParts[0]}%{$sciParts[1]}%")->first();
                }
            } else {
                $herbal = Herbal::where('scientific_name', 'LIKE', "{$canonicalScientific}%")->first();
            }
        }

        // 2. Fallback slug/name hanya jika belum ketemu lewat scientific_name, dan tolak bila beda genus
        if (!$herbal) {
            $candidateHerbal = Herbal::whereIn('slug', $slugCandidates)->first();
            if (!$candidateHerbal) {
                $candidateHerbal = Herbal::whereRaw('LOWER(name) = ?', [strtolower($commonName)])
                    ->orWhereRaw('LOWER(name) = ?', [strtolower($baseNameWithoutTag)])
                    ->first();
            }
            if ($candidateHerbal) {
                $rowSci = $this->visionService->canonicalScientificName((string) ($candidateHerbal->scientific_name ?? ''));
                $rowGenus = strtolower((string) (explode(' ', trim($rowSci))[0] ?? ''));
                $incGenus = strtolower((string) ($sciParts[0] ?? ''));
                if ($rowGenus === '' || $incGenus === '' || $rowGenus === $incGenus) {
                    $herbal = $candidateHerbal;
                }
            }
        }

        $isGrape = str_starts_with(strtolower($canonicalScientific), 'vitis ') || str_contains(strtolower($commonName), 'anggur') || str_contains(strtolower($commonName), 'grape');
        $isToxic = $isGrape ? false : (bool) ($plantData['is_toxic'] ?? false);
        $confScore = (int) ($plantData['confidence'] ?? 70);
        $baseWarning = (string) ($plantData['safety_warning'] ?? '');
        $lowerWarn = strtolower($baseWarning);
        if (!$isToxic && $confScore < 70 && !str_contains($lowerWarn, 'kemiripan')) {
            $baseWarning = trim("Catatan Kemiripan ({$confScore}%): Bentuk daun pada foto ini dapat menyerupai tanaman lain. Pastikan kembali ciri batang, bunga, buah, atau aromanya sebelum dikonsumsi atau diolah. " . $baseWarning);
        } elseif (!$isToxic && $confScore < 88 && !str_contains($lowerWarn, 'verifikasi') && !str_contains($lowerWarn, 'kemiripan')) {
            $baseWarning = trim("Verifikasi Sebelum Digunakan: Hasil ini adalah panduan visual awal. Tetap pastikan ciri batang, bunga, buah, atau aromanya sebelum dikonsumsi atau digunakan. " . $baseWarning);
        }
        $formattedWarning = $isToxic
            ? "⚠️ PERINGATAN TANAMAN BERACUN: {$baseWarning}"
            : $baseWarning;

        if (!$herbal) {
            $herbal = Model::unguarded(function () use ($plantData, $rawSlug, $commonName, $canonicalScientific, $formattedWarning, $isToxic) {
                return Herbal::firstOrCreate(
                    ['slug' => $rawSlug],
                    [
                        'name' => Str::limit($commonName, 250, ''),
                        'scientific_name' => Str::limit($canonicalScientific, 250, ''),
                        'local_name' => Str::limit(trim((string) ($plantData['local_name'] ?? '')) ?: $commonName, 250, ''),
                        'description' => $plantData['description'],
                        'plant_parts_used' => Str::limit((string) ($plantData['plant_parts_used'] ?? 'Daun'), 250, ''),
                        'traditional_usage' => $plantData['traditional_usage'],
                        'lab_evidence' => $plantData['lab_evidence'] ?: null,
                        'clinical_evidence' => $plantData['clinical_evidence'] ?: null,
                        'safety_warning' => $formattedWarning,
                        'preparation_method' => $plantData['preparation_method'] ?? null,
                        'dosage_notes' => $plantData['dosage_notes'] ?? null,
                        'contraindications' => $plantData['contraindications'] ?? null,
                        'scientific_reference' => $plantData['scientific_reference'] ?? null,
                        'image_url' => null,
                        'is_curated' => false,
                    ]
                );
            });
        } else {
            Model::unguarded(function () use ($herbal, $isToxic, $commonName, $formattedWarning, $plantData) {
                $updates = [];

                if ($isToxic && (!$herbal->is_toxic || !str_contains(strtolower($herbal->name), 'beracun'))) {
                    $updates['name'] = Str::limit($commonName, 250, '');
                    $updates['traditional_usage'] = $plantData['traditional_usage'];
                    $updates['lab_evidence'] = $plantData['lab_evidence'] ?: $herbal->lab_evidence;
                    $updates['clinical_evidence'] = $plantData['clinical_evidence'] ?: $herbal->clinical_evidence;
                    $updates['safety_warning'] = $formattedWarning;
                } elseif (!$isToxic && (str_contains(strtolower($herbal->name), 'beracun') || $herbal->is_toxic || stripos($herbal->name, 'crattock') !== false)) {
                    $updates['name'] = Str::limit($commonName, 250, '');
                    $updates['safety_warning'] = $formattedWarning;
                }

                if (!empty($updates)) { $herbal->update($updates); }
            });
        }

        if ($herbal && !empty($herbal->scientific_name)) {
            $hasRefCols = Schema::hasColumn('herbals', 'reference_images');
            $curRefs = $hasRefCols ? array_values(array_filter((array) ($herbal->reference_images ?? []))) : [];
            if (empty($curRefs) && !empty($herbal->image_url)) {
                $curRefs = [$herbal->image_url];
            }
            if (empty($herbal->image_url) || ($hasRefCols && count($curRefs) < 3)) {
                try {
                    $refPhotos = $this->botanicalImageService->fetchReferencePhotos($herbal->scientific_name, $herbal->name, 3);
                    if (!empty($refPhotos)) {
                        $mergedRefs = array_slice(array_values(array_unique(array_merge($curRefs, $refPhotos))), 0, 3);
                        $photoUpdates = [];
                        if (empty($herbal->image_url)) {
                            $photoUpdates['image_url'] = $mergedRefs[0];
                            $herbal->image_url = $mergedRefs[0];
                        }
                        if ($hasRefCols) {
                            $photoUpdates['reference_images'] = $mergedRefs;
                            $herbal->reference_images = $mergedRefs;
                        }
                        if (!empty($photoUpdates)) {
                            Model::unguarded(fn () => $herbal->update($photoUpdates));
                        }
                    }
                } catch (Throwable) {}
            }
        }

        return $herbal;
    }

    private function buildDetectedPlantPayload(
        Herbal $herbal,
        int $confidence,
        bool $isToxic,
        ?array $box2d,
        ?ScanHistory $history,
        string $scanFrameUrl,
        array $scanFrameUrls = []
    ): array {
        $resolvedUrls = !empty($scanFrameUrls)
            ? $scanFrameUrls
            : ($scanFrameUrl !== '' ? [$scanFrameUrl] : []);

        return [
            'slug' => $herbal->slug,
            'name' => $herbal->name,
            'scientific_name' => $herbal->scientific_name,
            'plant_parts_used' => $herbal->plant_parts_used,
            'confidence' => $confidence,
            'is_toxic' => $isToxic || str_contains(strtolower($herbal->name), 'beracun'),
            'box_2d' => $box2d,
            'reference_image_url' => $herbal->image_url,
            'scan_image_url' => $scanFrameUrl,
            'scan_image_urls' => $resolvedUrls,
            'history_id' => $history?->id,
        ];
    }

    private function recordHistory(?int $userId, string $slug, float $confidence, string $newImagePath): ScanHistory
    {
        $existing = ScanHistory::where('detected_slug', $slug)
            ->when(
                $userId !== null,
                fn ($q) => $q->where('user_id', $userId),
                fn ($q) => $q->whereNull('user_id')
            )
            ->first();

        if ($existing) {
            $oldPath = $existing->image_path;
            $existing->confidence_score = $confidence;
            $existing->image_path = $newImagePath;
            $existing->created_at = now();
            $existing->updated_at = now();
            $existing->save();

            if (!empty($oldPath) && $oldPath !== $newImagePath) {
                $this->deleteFileIfUnused($oldPath, $existing->id);
            }

            return $existing;
        }

        return ScanHistory::create([
            'user_id' => $userId,
            'detected_slug' => $slug,
            'confidence_score' => $confidence,
            'image_path' => $newImagePath,
        ]);
    }

    private function encodeHistoryImagePaths(array $urls): string
    {
        $clean = array_values(array_unique(array_filter(array_map('trim', $urls))));
        if (empty($clean)) {
            return '';
        }
        if (count($clean) === 1) {
            return $clean[0];
        }

        $marker = '/image/upload/';
        $firstPos = strpos($clean[0], $marker);
        if ($firstPos !== false) {
            $prefix = substr($clean[0], 0, $firstPos + strlen($marker));
            $rels = [];
            $allSharePrefix = true;
            foreach ($clean as $u) {
                if (str_starts_with($u, $prefix)) {
                    $rels[] = substr($u, strlen($prefix));
                } else {
                    $allSharePrefix = false;
                    break;
                }
            }
            if ($allSharePrefix) {
                $packed = 'multi::' . $prefix . '::' . implode('|', $rels);
                if (strlen($packed) <= 250) {
                    return $packed;
                }
            }
        }

        $joined = implode('|', $clean);
        return strlen($joined) <= 250 ? $joined : $clean[0];
    }

    private function decodeHistoryImagePaths(?string $storedPath, string $hostUrl = ''): array
    {
        $raw = trim((string) $storedPath);
        if ($raw === '') {
            return [];
        }

        $urls = [];
        if (str_starts_with($raw, 'multi::')) {
            $rest = substr($raw, 7);
            $sep = strpos($rest, '::');
            if ($sep !== false) {
                $prefix = substr($rest, 0, $sep);
                $tail = substr($rest, $sep + 2);
                foreach (explode('|', $tail) as $rel) {
                    $rel = trim($rel);
                    if ($rel !== '') {
                        $urls[] = $prefix . $rel;
                    }
                }
            }
        } elseif (str_contains($raw, '|http')) {
            foreach (explode('|', $raw) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $urls[] = $part;
                }
            }
        } else {
            $urls[] = $raw;
        }

        $resolved = [];
        foreach ($urls as $u) {
            if (str_starts_with($u, 'http')) {
                $resolved[] = $u;
            } elseif ($hostUrl !== '') {
                $full = $hostUrl . '/storage/' . ltrim($u, '/');
                if (!str_contains($full, '/storage/')) {
                    $resolved[] = $full;
                }
            }
        }

        return array_values(array_unique($resolved));
    }

    private function deleteFileIfUnused(?string $imagePath, int $excludeHistoryId): void
    {
        if (empty($imagePath)) {
            return;
        }

        $stillUsed = ScanHistory::where('image_path', $imagePath)
            ->where('id', '!=', $excludeHistoryId)
            ->exists();

        if (!$stillUsed) {
            $urls = $this->decodeHistoryImagePaths($imagePath);
            if (!empty($urls)) {
                $cloudinary = app(\App\Services\CloudinaryService::class);
                foreach ($urls as $u) {
                    if (str_starts_with($u, 'http')) {
                        $cloudinary->deleteByUrl($u);
                    }
                }
            } elseif (!str_starts_with($imagePath, 'http')) {
                Storage::disk('public')->delete($imagePath);
            }
        }
    }

    private function formatSuccessResponse(
        array $plants,
        string $source,
        string $scanFrameUrl,
        array $scanFrameUrls = []
    ): JsonResponse {
        $primary = $plants[0];
        $mode = count($plants) > 1 ? 'multiple' : 'single';
        $resolvedUrls = !empty($scanFrameUrls)
            ? $scanFrameUrls
            : ($scanFrameUrl !== '' ? [$scanFrameUrl] : []);

        $top3 = array_map(fn ($p) => [
            'slug' => $p['slug'],
            'confidence' => $p['confidence'],
        ], array_slice($plants, 0, 3));

        $payload = [
            'mode' => $mode,
            'count' => count($plants),
            'slug' => $primary['slug'],
            'name' => $primary['name'],
            'scientific_name' => $primary['scientific_name'],
            'confidence' => $primary['confidence'],
            'is_herbal' => true,
            'is_toxic' => $primary['is_toxic'],
            'plants' => $plants,
            'top_3' => $top3,
            'source' => $source,
            'history_id' => $primary['history_id'],
            'scan_image_url' => $scanFrameUrl,
            'scan_image_urls' => $resolvedUrls,
        ];

        return response()->json([
            'status' => 'success',
            'data' => $payload,
            ...$payload,
        ]);
    }

    private function runLocalTflite(string $imagePath): array
    {
        $scriptPath = base_path('predict.py');
        $modelPath = base_path('../mobile/assets/model/herbal_model.tflite');
        $labelsPath = base_path('../mobile/assets/model/labels.txt');

        if (!file_exists($scriptPath) || !file_exists($modelPath)) {
            return ['is_herbal' => false, 'confidence' => 0];
        }

        try {
            $process = new Process(['python3', $scriptPath, $imagePath, $modelPath, $labelsPath]);
            $process->setTimeout(25);
            $process->run();

            if (!$process->isSuccessful()) {
                return ['is_herbal' => false, 'confidence' => 0];
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            return is_array($decoded) ? $decoded : ['is_herbal' => false, 'confidence' => 0];
        } catch (\Throwable $e) {
            Log::warning('TFLite lokal dilewati: ' . $e->getMessage());
            return ['is_herbal' => false, 'confidence' => 0];
        }
    }
}