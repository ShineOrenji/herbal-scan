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
        $engineTag = empty($plantNetKeys) ? 'gemini_only' : 'hybrid_pn_gemini';

        $hashSeed = $base64Image . '_' . $engineTag;
        if (!empty($extraOptimized)) {
            $extraHashPart = implode('_', array_map(fn ($e) => substr(hash('sha256', $e['data']), 0, 16), $extraOptimized));
            $hashSeed = $base64Image . '_' . $extraHashPart . '_' . $engineTag;
        }
        $normalizedHash = hash('sha256', $hashSeed);
        $cacheKey = "herbal_vision_pool_v58_{$normalizedHash}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['detected_plants'])) {
            return $cached;
        }

        $plantNetCandidates = [];
        if (!empty($plantNetKeys)) {
            $plantNetCandidates = $this->queryPlantNetCandidates($rawBytes, $mimeType, $plantNetKeys, $extraOptimized);
        }

        $plantNetHint = '';
        if (!empty($plantNetCandidates)) {
            $lines = [];
            foreach ($plantNetCandidates as $idx => $cand) {
                $rank = $idx + 1;
                $commonStr = !empty($cand['common_names']) ? ' | Nama umum: ' . implode(', ', array_slice($cand['common_names'], 0, 3)) : '';
                $familyStr = $cand['family'] !== '' ? " | Famili: {$cand['family']}" : '';
                $lines[] = "{$rank}. {$cand['scientific_name']} (Skor PlantNet: {$cand['score_percent']}%{$familyStr}{$commonStr})";
            }

            $plantNetHint = "PETUNJUK REFERENSI TAKSONOMI PLANTNET (UNTUK SPESIMEN UTAMA / MASING-MASING FOTO):\n"
                . implode("\n", $lines) . "\n\n"
                . "ATURAN WAJIB HIBRIDA GLOBAL:\n"
                . "1. Pl@ntNet hanya menganalisis satu objek dominan per foto. Jika dalam 1 bingkai terdapat LEBIH DARI 1 SPESIES TUMBUHAN berbeda (misalnya Bayam Liar, Bayam Duri, dan Jelantir tumbuh berdampingan), WAJIB deteksi SEMUA spesies berbeda tersebut dalam array detected_plants lengkap dengan box_2d masing-masing—JANGAN pernah menyusutkannya menjadi 1 spesies hanya karena Pl@ntNet cuma memberi 1 kandidat!\n"
                . "2. Jika pengguna mengunggah 2–3 foto: periksa apakah foto-foto tersebut adalah sudut berbeda dari 1 tanaman yang sama ATAU beberapa spesies berbeda (misalnya 2 jenis pakis/tanaman berbeda). Jika berbeda spesies, keluarkan SEMUANYA sebagai objek terpisah di detected_plants.\n"
                . "3. Gunakan kandidat Pl@ntNet sebagai referensi HANYA jika skornya >= 45% dan morfologi daun/batang cocok. Abaikan kandidat Pl@ntNet beriklim dingin/asing (seperti Polypodium cambricum, Cornus sericea, Ocotea foetens, Coussapoa) jika foto diambil di lingkungan tropis, lalu tentukan spesies sebenarnya berdasarkan morfologi visual.\n"
                . "4. DILARANG KERAS menulis nama Latin mentah di kolom common_name_id. Wajib pakai nama populer Bahasa Indonesia.\n\n";
        }

        $knownHint = "ATURAN KEMURNIAN TAKSONOMI & NAMA BAKU INDONESIA:\n"
            . "- Identifikasi spesies tumbuhan yang SEBENARNYA berdasarkan morfologi botani murni. JANGAN memaksakan spesies berbeda menjadi satu spesies hanya karena kemiripan nama lokal (Bayam Brazil BUKAN Bayam Hijau; Tahi Kotok BUKAN Kenikir).\n"
            . "- Untuk *Manihot esculenta*, gunakan common_name_id: \"Singkong\". Untuk *Phyllanthus niruri* / *Phyllanthus urinaria*, gunakan common_name_id: \"Meniran Hijau\".\n"
            . "- JANGAN menebak nama spesies hanya karena familinya umum jika ciri pembeda belum tampak di foto.\n\n";

        $prompt = <<<PROMPT
Anda adalah ahli taksonomi botani global, agronomi, dan etnofarmakologi. Tugas Anda mengidentifikasi spesies tumbuhan apa pun di dunia (tanaman herbal, tanaman buah, sayuran, tanaman hias, bonsai, maupun tumbuhan liar) secara presisi tinggi dalam kondisi dan sudut kamera apa pun. Kembalikan HANYA JSON valid.

{$plantNetHint}{$knownHint}ANALISIS MULTI-FOTO (JIKA ADA 2–3 FOTO): Periksa seluruh foto yang diunggah. Jika semua foto menampilkan bagian berbeda dari 1 spesies yang sama (daun, batang, bunga/buah), gabungkan cirinya untuk mengunci 1 spesies paling presisi. Namun jika foto-foto tersebut menampilkan 2–3 spesies tumbuhan yang berbeda (misalnya Foto 1 Pakis Kaki Kelinci dan Foto 2 Paku Wangi), identifikasi SEMUA spesies berbeda tersebut sebagai objek terpisah dalam array detected_plants!

ATURAN PENAMAAN INDONESIA: Kolom common_name_id WAJIB memakai nama populer Bahasa Indonesia yang dikenal luas (contoh: Loa, Anggur, Sirih, Sambiloto). DILARANG memakai nama Inggris/asing (seperti Crattock, Cluster fig, Puero) atau nama Latin di common_name_id.

ATURAN UTAMA ANTI-BIAS & PEMBACAAN SEGALA JARAK KAMERA:
1. **Deteksi Menyeluruh 1 hingga 5 Tanaman dalam 1 Bingkai (Pusat + Keempat Sudut)**:
  - Pindai gambar secara sistematis dari **bagian tengah, kiri-atas, kanan-atas, kiri-bawah, hingga kanan-bawah**.
  - Jika terdapat **2, 3, 4, atau 5 spesies tumbuhan berbeda** yang terlihat jelas dalam satu bingkai (termasuk tanaman yang ukurannya lebih kecil di sisi/sudut frame), **WAJIB** deteksi dan kembalikan **SEMUA** spesies berbeda tersebut dalam array `"detected_plants"` (maksimal 5 spesimen)—JANGAN berhenti di 1 atau 2 tanaman saja jika masih ada tanaman berbeda yang terlihat!
  - Setiap objek dalam `"detected_plants"` WAJIB memiliki koordinat `"box_2d": [ymin, xmin, ymax, xmax]` (skala 0–1000) yang membungkus tepat masing-masing tanaman secara terpisah (bukan satu kotak besar untuk semua).
  - Abaikan benda mati (pot, lantai, tembok, meja) dan jangan menduplikasi spesies yang sama dua kali kecuali benar-benar spesies berbeda.
  - Jika foto bukan tumbuhan atau merupakan makanan matang/olahan, tolak (`"is_plant": false`, `"is_cooked_or_processed_food": true`). Jika foto berupa tumbuhan namun hanya terlihat daun generik/ambigu (tanpa ciri pembeda khas seperti tangkai, batang, bunga, atau buah) sehingga mirip beberapa spesies, **DILARANG menebak yakin**: set `"is_plant": true`, `"is_confident_species": false`, beri `confidence` jujur (`25–50`), tulis 2–3 kandidat pembanding di `description`, dan isi alasan singkat di `rejection_reason`.
2. **Kunci Determinasi Botani Wajib (`botanical_key_check`)**:
  - **Bentuk & Lekukan Tepi Daun (`leaf_lobes_and_margin`)**: Periksa apakah berlekuk menjari (*palmately lobed* seperti Daun Tin *Ficus carica*, Anggur, Pepaya, Singkong) atau utuh tanpa lekukan (*unlobed* seperti Loa *Ficus racemosa*, Sancang *Premna*, Saeng Simbar *Serissa*, Hokianti *Ehretia*).
  - **Pola Pertulangan & Tekstur (`venation_and_surface`)**: Periksa tulang daun (menyirip, menjari, melengkung, sejajar) dan tekstur permukaan (mengilap, berbulu halus, berbintik putih mikro, atau tebal berdaging).
  - **Pembeda Spesies Mirip & Bonsai Populer (`lookalike_differentiation`)**:
    - **Aglonema Merah / Pink (*Aglaonema rotundum* / *Aglaonema costatum* / kultivar *Red Anjamani* / *Lady Valentine*) vs Sri Rejeki Hijau (*Dieffenbachia seguine* / *Aglaonema commutatum*)**:
      - *Aglonema Merah / Pink*: Helai daun bulat telur-lonjong dengan corak/tulang daun/pinggiran berwarna **merah muda (pink), merah tua, atau magenta** yang kontras di atas hijau; tangkai daun sering bersemu merah muda/putih. WAJIB identifikasi sebagai **`Aglonema Merah / Pink (Beracun)`** (`scientific_name`: `"Aglaonema rotundum"` atau `"Aglaonema hybrid"`, `is_toxic`: true), JANGAN disamakan dengan `"Sri Rejeki"` hijau.
      - *Sri Rejeki (Dieffenbachia / Aglaonema hijau-perak)*: Helai daun hijau dengan bercak/garis **putih kehijauan atau perak** tanpa dominasi warna pink/merah; mengandung kristal kalsium oksalat (`is_toxic`: true).
    - **Anggur Budidaya (*Vitis vinifera* / *Vitis labrusca*) vs Anggur Liar / Galing / Moonseed (*Cayratia trifolia*, *Ampelopsis*, *Menispermum*)**:
      - *Anggur Budidaya (Vitis)*: Daun tunggal berlekuk menjari (3–5 cuping) bertepi bergerigi kasar, sulur bercabang tumbuh berhadapan dengan tangkai daun pada batang berkayu; aman (`is_toxic`: false).
      - *Anggur Liar / Galing / Lakum (Cayratia trifolia)*: Daun majemuk beranak daun 3 (*trifoliate*) bertepi bergerigi, buah beri kecil hitam keunguan yang menimbulkan rasa gatal/iritasi tenggorokan (`is_toxic`: true, identifikasi sebagai **`Anggur Liar / Galing (Beracun)`**).
      - *Moonseed (Menispermum)*: Tangkai daun menempel agak ke dalam helai bawah (*peltate*), daun berlekuk dangkal tanpa gerigi tajam, buah/biji beracun (`is_toxic`: true).
    - **Talas Konsumsi (*Colocasia esculenta*) vs Sente / Keladi Hias Beracun (*Alocasia macrorrhizos*, *Caladium bicolor*)**:
      - *Talas (Colocasia)*: Tangkai daun menempel di bagian dalam permukaan bawah helai daun (*peltate*), daun hijau polos lembut dengan ujung mengarah ke bawah; aman setelah dimasak matang (`is_toxic`: false).
      - *Sente / Keladi Hias (Alocasia / Caladium)*: Pangkal daun terbelah tajam hingga ke titik tangkai (*sagittate*), ujung daun mendongak ke atas atau bercorak merah/putih mencolok; beracun (`is_toxic`: true).
    - **Sirih Hijau (*Piper betle*) vs Sirih Merah (*Piper ornatum* / *Piper crocatum*) vs Sirih Cina (*Peperomia pellucida*)**:
      - *Sirih Merah*: Permukaan atas hijau keperakan dengan tulang daun merah-keunguan, permukaan bawah daun berwarna merah marun/ungu tua.
      - *Sirih Cina / Ketumpang Air*: Terna kecil lunak berbatang bening berair, daun kecil berbentuk hati tipis mengilap.
    - **Kunyit (*Curcuma longa*) vs Temulawak (*Curcuma zanthorrhiza*) vs Jahe (*Zingiber officinale*)**:
      - *Temulawak*: Daun lebar dengan pita/garis ungu kecokelatan di sepanjang tulang tengah daun.
      - *Kunyit*: Daun hijau polos lebih lebar tanpa garis ungu, rimpang jingga pekat.
      - *Jahe*: Daun sempit memanjang seperti pita/bambu.
    - **Pandan Wangi (*Pandanus amaryllifolius*) vs Bakung Beracun (*Crinum asiaticum*)**:
      - *Pandan Wangi*: Daun pita beraroma wangi khas dengan tulang tengah cekung tajam; aman (`is_toxic`: false).
      - *Bakung (Crinum)*: Daun lebih tebal berdaging tanpa aroma pandan, berumbi lapis besar, getah beracun (`is_toxic`: true).
    - **Anting Putri (*Wrightia religiosa*) vs Melati Putih (*Jasminum sambac*)**:
      - *Anting Putri (Wrightia religiosa / Water Jasmine)*: Perdu/bonsai berkayu dengan ranting cokelat-keabuan ramping, pasangan daun berhadapan kecil-lonjong berujung meruncing (sering berwarna hijau kekuningan/kuning emas pada kultivar varigata), tulang daun menyirip halus melengkung, serta bunga putih menggantung ke bawah. Jika cocok dengan ciri ini, identifikasi sebagai **Anting Putri (*Wrightia religiosa*)**, JANGAN diterjemahkan sebagai Melati Putih hanya karena nama Inggrisnya *Water Jasmine*.
      - *Melati Putih (Jasminum sambac)*: Perdu merambat/setengah memanjat berbatang hijau berbulu halus, daun bulat telur lebar mengilap berujung tumpul/agak runcing dengan tulang daun melengkung menonjol, serta bunga putih bertumpuk tegak beraroma sangat wangi.
    - **Daun Dewa (*Gynura divaricata*) vs Jonghe / Sintrong (*Crassocephalum crepidioides*)**:
      - *Daun Dewa (Gynura divaricata)*: Bunga bonggol **tegak menghadap ke atas** berwarna kuning cerah hingga kuning-jingga; helai daun **tebal berdaging (semi-sukulen)** dengan permukaan berbulu halus beludru, batang berdaging sering bersemu ungu dan berumbi. Jika foto bunga tegak kuning-jingga atau batang/daun berdaging terlihat, pilih **Daun Dewa (*Gynura divaricata*)** (`is_toxic: false`), JANGAN terkecoh kandidat gulma *Crassocephalum crepidioides* dari Pl@ntNet.
      - *Jonghe / Sintrong (Crassocephalum crepidioides)*: Bunga bonggol berbentuk tabung silindris yang **merunduk/menunduk ke bawah** dengan ujung merah bata/jingga kecokelatan; daun **tipis seperti kertas (tidak berdaging)** dengan tepi bergerigi tajam tidak beraturan dan batang lunak berongga tanpa umbi.
    - **Pepaya Muda (*Carica papaya*) vs Ginseng Jawa/Penyu (*Talinum paniculatum*)**:
      - *Pepaya (Carica papaya)*: Walau masih bibit/kecil, daun pepaya sudah berlekuk menjari (3–7 cuping menjari dengan tulang daun utama memancar pucat dari pangkal tangkai panjang berongga). JANGAN pernah mengidentifikasi daun pepaya muda sebagai Ginseng Penyu/Ginseng Jawa (yang daunnya kecil utuh tanpa lekukan, tebal berdaging seperti sendok).
    - **Kumis Kucing (*Orthosiphon aristatus*) vs Sembung/Jaka Tua (*Blumea balsamifera*)**:
      - *Kumis Kucing*: Daun berhadapan bentuk belah ketupat/bulat telur dengan tepi bergerigi kasar pada separuh atas dan batang segi empat keunguan. JANGAN keliru dengan Jaka Tua/Sembung.

    - **PRIORITAS FLORA NUSANTARA & ANTI-TERJEMAHAN ASING LITERAL**:
      - Pengguna memindai tanaman di Indonesia / Asia Tenggara. Prioritaskan spesies flora tropis Nusantara & Asia Tenggara dibanding semak/pohon liar beriklim sedang Amerika Utara/Eropa (JANGAN pernah menerjemahkan nama Inggris asing secara literal seperti "Dogwood Sutra", "Water Jasmine", "Crattock", atau "Puero").
      - **Tata Letak Daun Wajib (*Phyllotaxy Check*) — Pembeda Marga Sirih (*Piper*) vs Daun Berhadapan**:
        - Seluruh marga *Piper* (**Sirih Hijau** *Piper betle*, **Sirih Merah** *Piper ornatum*, **Sirih Hutan / Kaduk** *Piper sarmentosum* / *Piper aduncum*) **WAJIB berdaun berseling (*alternate*)** dengan buku batang beruas membengkak. Jika daun tumbuh **berhadapan (*opposite*)** berpasangan kiri-kanan pada buku yang sama, **DILARANG keras** mengidentifikasi sebagai *Piper* / Sirih Hutan!
      - **Rumput Israel / Ara Sungsang (*Asystasia gangetica*)**:
        - Terna menjalar/tegak berbatang hijau segi empat, **daun tunggal berhadapan (*opposite*)** bentuk bulat telur-meruncing bertepi rata/berombak halus dengan bulu halus di tepi dan 4–5 pasang tulang daun menyirip melengkung. Identifikasi sebagai `"Rumput Israel (Ara Sungsang)"` (`scientific_name`: `"Asystasia gangetica"`, `local_name`: `"Rumput Israel, Ara Sungsang, Bayam Keremi"`, `is_toxic`: false). JANGAN salah identifikasi sebagai Sirih Hutan (*Piper*).
      - **Senduduk / Harendong / Senggani (*Melastoma malabathricum* / *Clidemia hirta*)**:
        - Perdu tropis Nusantara dengan ranting kecokelatan/kemerahan berbulu atau bersisik halus, **daun tunggal berhadapan (*opposite*)** dengan **3–5 tulang daun utama melengkung sejajar dari pangkal hingga ujung (*acrodromous*)**. Identifikasi sebagai `"Senduduk (Harendong)"` (`scientific_name`: `"Melastoma malabathricum"`, `local_name`: `"Senduduk, Harendong, Senggani, Kluruk"`, `is_toxic`: false). JANGAN terkecoh kandidat *Cornus sericea* / *Cornus amomum* ("Dogwood Sutra") dari Pl@ntNet.
      - **Binahong (*Anredera cordifolia*)**:
        - Tanaman merambat berdaun bentuk hati (*cordate*) tebal berdaging agak mengilap, batang kemerahan/hijau merambat. WAJIB gunakan nama kanonik `"Binahong"` (`scientific_name`: `"Anredera cordifolia"`, `local_name`: `"Binahong, Gondola"`, `is_toxic`: false) — JANGAN tambahkan kata "Hijau" menjadi "Binahong Hijau".
    - **Harendong / Senggani (*Melastoma malabathricum* / *Clidemia hirta*) vs Buntut Tikus**:
      - *Harendong/Senggani*: Daun tunggal berhadapan dengan 3–5 tulang daun melengkung sejajar dari pangkal hingga ujung (*acrodromous*) dan ranting kemerahan berbulu halus.
    - **Saeng Simbar / Seng Simbur (*Serissa japonica*) vs Hokianti (*Ehretia microphylla*) vs Sidaguri (*Sida rhombifolia*)**:
      - *Saeng Simbar (Serissa japonica)*: Daun sangat kecil (1–2 cm), tersusun rapat berhadapan pada ranting berkayu halus, helai lonjong-runcing bertepi rata mulus, bau khas menyengat bila diremas.
      - *Hokianti (Ehretia microphylla)*: Daun bulat telur sungsang mengilap, bagian ujung sering berlekuk/bergerigi tumpul, dan permukaan atas daun memiliki bintik-bintik putih kasar (*scabrous*).
      - *Sidaguri (Sida rhombifolia)*: Terna tegak berdaun belah ketupat/lonjong dengan tepi bergerigi jelas sepanjang separuh atas helai dan tulang daun menyirip menonjol.
    - **Sancang / Buas-buas (*Premna microphylla* / *Premna serratifolia*) vs Jati Emas (*Gmelina arborea* / *Tectona grandis*) vs Loa (*Ficus racemosa*)**:
      - *Sancang / Buas-buas*: Perdu/bonsai berkayu dengan daun bulat telur-lonjong berhadapan, tepi rata atau bergerigi dangkal di ujung, aroma khas menyengat saat diremas, batang tanpa getah putih (JANGAN keliru mengidentifikasi Sancang sebagai Jati Emas/Jati).
      - *Loa (Ficus racemosa)*: Ciri kunci pucuk memiliki kuncup seludang ujung meruncing (terminal stipule) khas marga Ficus, daun berseling bulat telur-lonjong bertepi rata, bergetah putih susu (JANGAN pernah identifikasi sebagai Coussapoa microcarpa atau Ocotea foetens). Detail: Daun tunggal berseling bulat telur-lonjong bertepi rata (tidak berlekuk), tulang daun menyirip jelas, batang/tangkai bergetah putih susu (JANGAN pernah identifikasi Loa sebagai Ocotea foetens).
3. **Kalibrasi Skor Keyakinan Jujur & Anti-Ngasal (Wajib)**:
  - Nilai `confidence` secara objektif sesuai bukti morfologi yang BENAR-BENAR terlihat pada foto:
    - **`80–95` (`is_confident_species: true`)**: Ciri khas spesies jelas terlihat (kombinasi daun + batang/bunga/buah/sorus/corak unik yang tegas).
    - **`60–79` (`is_confident_species: true`)**: Struktur daun, tangkai, dan susunan batang cukup khas untuk mengerucut kuat pada satu spesies tropis walau tanpa bunga/buah.
    - **`25–55` (`is_confident_species: false`)**: Foto hanya menampilkan helai daun umum (seperti daun bentuk hati merambat atau daun menjari tanpa pangkal tangkai/batang/bunga/buah), terlalu mirip spesies lain, buram, atau gelap. **DILARANG menaikkan skor palsu menjadi 70–85% pada daun ambigu!**
  - Jika `is_confident_species` bernilai `false`, isi `description` dengan 2–3 kandidat spesies paling mungkin beserta ciri pembeda di lapangan (getah, aroma, tangkai, bunga, buah), dan isi `rejection_reason` dengan saran sudut foto tambahan.
  - Pada `safety_warning`, ingatkan agar tidak mengonsumsi tumbuhan liar di alam terbuka hanya berdasarkan foto daun tanpa verifikasi bunga, buah, atau ahli botani.
4. **Standar Nama Populer Indonesia**:
  - *Cycas revoluta* -> `common_name_id`: `"Pakis Haji (Beracun)"`, `local_name`: `"Pakis Haji, Sikas"`
  - *Premna microphylla* / *Premna serratifolia* -> `common_name_id`: `"Sancang (Buas-buas)"`, `local_name`: `"Sancang, Buas-buas, Singkil"`
  - *Serissa japonica* / *Serissa foetida* -> `common_name_id`: `"Saeng Simbar (Seng Simbur)"`, `local_name`: `"Saeng Simbar, Seng Simbur, Serissa"`
  - *Ficus racemosa* -> `common_name_id`: `"Loa"`, `local_name`: `"Loa, Elo"`
  - *Alternanthera sissoo* (Bayam Brazil): Daun bulat-oval berkerut/bergelombang khas, hijau tua mengilap -> `common_name_id`: `"Bayam Brazil"`, `scientific_name`: `"Alternanthera sissoo"`, `local_name`: `"Bayam Brazil, Sissoo Spinach"`, `is_toxic`: false (BUKAN Bayam Hijau atau Binahong).
  - *Tagetes erecta* (Tahi Kotok / Gumitir): Daun menyirip berbau menyengat tajam khas, bunga bonggol besar kuning/jingga -> `common_name_id`: `"Tahi Kotok"`, `scientific_name`: `"Tagetes erecta"`, `local_name`: `"Tahi Kotok, Gumitir, Marigold"`, `is_toxic`: false (BUKAN Kenikir).
  - *Cosmos caudatus* (Kenikir): Daun menyirip ganda halus beraroma segar lalapan, bunga kecil 8 kelopak merah muda -> `common_name_id`: `"Kenikir"`, `scientific_name`: `"Cosmos caudatus"`, `local_name`: `"Kenikir, Ulam Raja"`, `is_toxic`: false.


    - **Daun Gatal (*Laportea aestuans* / *Dendrocnide*) vs Jelantir (*Erigeron sumatrensis*)**:
      - *Daun Gatal (Laportea aestuans)*: Helai daun **lebar bulat telur hingga berbentuk hati (*ovate-cordate*)** dengan **tepi bergerigi kasar tajam** dan **rambut/bulu halus penyengat** pada permukaan daun maupun tangkainya -> WAJIB `common_name_id`: `"Daun Gatal (Beracun)"`, `is_toxic`: true. (JANGAN keliru dengan Jelantir!).
      - *Jelantir (Erigeron sumatrensis)*: Daun **sempit memanjang seperti pita/lanset (*linear-lanceolate*)** tersusun rapat di batang tegak tanpa helai lebar berbentuk hati -> `common_name_id`: `"Jelantir"`, `is_toxic`: false.

    - **Pembeda Daun Afrika (*Vernonia amygdalina*) vs Kipahit (*Tithonia diversifolia*)**:
      - *Daun Afrika (Vernonia amygdalina)*: Daun tunggal **bulat telur memanjang hingga lanset (*elliptic-lanceolate*)**, tepi bergerigi halus, permukaan hijau tua agak kesat -> `common_name_id`: `"Daun Afrika"`, `scientific_name`: `"Vernonia amygdalina"`.
      - *Kipahit / Paitan (Tithonia diversifolia)*: Daun **berlekuk menjari 3–5 cuping dalam**, permukaan berbulu halus agak kasar, bunga kuning mirip bunga matahari kecil -> `common_name_id`: `"Kipahit"`, `scientific_name`: `"Tithonia diversifolia"`.
    - **Singkong (*Manihot esculenta*)**:
      - Daun majemuk menjari dalam (5–9 helai lancip memancar dari ujung tangkai panjang kemerahan/hijau) -> WAJIB `common_name_id`: `"Singkong"`, `local_name`: `"Singkong, Daun Singkong, Ubi Kayu, Ketela Pohon"`, `is_toxic`: false.
    - **Gulma & Sayuran Liar Berdampingan (Multi-Deteksi dalam 1 Frame)**:
      - *Bayam Duri (Amaranthus spinosus)*: Memiliki **sepasang duri tajam di ketiak tangkai daun**, batang kemerahan/hijau tegak -> `common_name_id`: `"Bayam Duri"`, `is_toxic`: false.
      - *Bayam Liar / Bayam Kremek (Amaranthus viridis / Amaranthus blitum)*: Daun bulat telur-belah ketupat berujung tumpul/agak berlekuk di puncak, **batang lunak TIDAK berduri** -> `common_name_id`: `"Bayam Liar"`, `is_toxic`: false.
      - *Jelantir / Sintrong (Erigeron sumatrensis / Erigeron bonariensis / Conyza)*: Daun memanjang sempit berbulu kasar tersusun rapat di batang tegak dengan malai bunga kecil-kecil -> `common_name_id`: `"Jelantir"` (JANGAN tulis nama Latin `Erigeron bonariensis` di `common_name_id`), `is_toxic`: false.
    - **Tumbuhan Paku / Pakis Hias & Herbal Tropis**:
      - *Pakis Kaki Kelinci (Davallia solida / Davallia fejeensis)*: Memiliki **rimpang menjalar di permukaan media yang tertutup sisik/bulu halus kecokelatan mirip kaki kelinci** dengan daun menyirip ganda halus -> `common_name_id`: `"Pakis Kaki Kelinci"`, `is_toxic`: false.
      - *Paku Wangi / Paku Cecerenean (Phymatosorus scolopendria / Microsorum scolopendria)*: Daun tebal mengilap **berlekuk menjari dalam (3–9 cuping lebar)** dengan titik spora (sorus) bulat besar terbenam di permukaan bawah daun, rimpang hijau-kecokelatan beraroma wangi -> `common_name_id`: `"Paku Wangi"`, `is_toxic`: false. (JANGAN identifikasi pakis tropis Indonesia sebagai pakis Eropa *Polypodium cambricum*).
    - **KONSISTENSI TOKSISITAS WAJIB (ANTI-KONTRADIKSI)**:
      - Sebelum mengeluarkan JSON, periksa ulang: jika spesies termasuk tumbuhan beracun (seperti *Cycas revoluta* Pakis Haji / Penawar Jambe, *Solanum diphyllum* / *Solanum pseudocapsicum* Terong-terongan Semak, *Datura*, *Brugmansia*, *Nerium*, *Cerbera*, *Ricinus*, *Jatropha*, *Abrus*, *Dieffenbachia*, *Aglaonema*, *Alocasia*, *Caladium*, *Monstera*, *Epipremnum*, *Euphorbia*, *Adenium*, *Allamanda*, *Catharanthus*, *Lantana*, *Gloriosa*) ATAU jika pada `description` / `safety_warning` tertulis bahwa tanaman beracun/toksik/mengandung alkaloid berbahaya/tidak boleh dikonsumsi, maka WAJIB set `"is_toxic": true` dan akhiri `common_name_id` dengan `" (Beracun)"`.
5. **Tanaman Beracun (WAJIB `is_toxic`: true & akhiran `" (Beracun)"` pada `common_name_id`)**:
  - Berlaku untuk *Pakis Haji* (*Cycas revoluta*), *Kamboja Jepang* (*Adenium obesum*), *Pokeweed*, *Saga Rambat*, *Kecubung*, *Bunga Terompet*, *Jarak Pagar*, *Jarak Kepyar*, *Bintaro*, *Gadung*, *Patah Tulang*, *Tapak Dara*, *Tembelekan*, *Dieffenbachia*, *Oleander*.

Kembalikan persis struktur JSON berikut:
{
  "is_plant": true,
  "is_cooked_or_processed_food": false,
  "rejection_reason": null,
  "detected_plants": [
    {
      "botanical_key_check": {
        "leaf_lobes_and_margin": "Deskripsi lekukan cuping & bentuk tepi daun",
        "venation_and_surface": "Pola tulang daun & ketebalan/tekstur permukaan",
        "lookalike_differentiation": "Alasan botani mengapa spesies ini berbeda dari tanaman mirip lainnya"
      },
      "common_name_id": "string",
      "scientific_name": "string",
      "local_name": "string",
      "description": "string",
      "plant_parts_used": "string",
      "traditional_usage": "string",
      "preparation_method": "Langkah pengolahan terukur (gram/lembar, volume air ml, durasi rebus/seduh) atau tulis TIDAK UNTUK DIKONSUMSI bila beracun",
      "dosage_notes": "Takaran dan frekuensi pakai wajar dewasa",
      "contraindications": "Kelompok yang dilarang menggunakan (ibu hamil, menyusui, gangguan ginjal/hati, interaksi obat)",
      "scientific_reference": "Rujukan standar etnofarmakologi / BPOM / Kemenkes / literatur botani",
      "lab_evidence": "string",
      "clinical_evidence": "string",
      "safety_warning": "string",
      "is_toxic": false,
      "is_confident_species": true,
      "confidence": 72,
      "box_2d": [100, 100, 900, 900]
    }
  ]
}
PROMPT;

        $rotatedKeys = $geminiKeys;
        shuffle($rotatedKeys);

        $discovered = $this->resolveActiveModels($rotatedKeys[0]);
        $models = !empty($discovered)
            ? array_slice(array_values(array_unique($discovered)), 0, 2)
            : ['gemini-3.5-flash-lite'];
        $lastStatus = 0;
        $lastApiMessage = 'Layanan analisis sedang sibuk.';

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
                    'contents' => [
                        [
                            'parts' => array_merge(
                                [
                                    ['text' => $prompt],
                                    [
                                        'inline_data' => [
                                            'mime_type' => $mimeType,
                                            'data' => $base64Image,
                                        ],
                                    ],
                                ],
                                array_map(
                                    fn ($item) => [
                                        'inline_data' => [
                                            'mime_type' => $item['mime_type'],
                                            'data' => $item['data'],
                                        ],
                                    ],
                                    $extraOptimized
                                )
                            ),
                        ],
                    ],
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
                        $parts = data_get($response->json(), 'candidates.0.content.parts', []);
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

                        $parsed = $this->decodeVisionJson($rawText);
                        if ($parsed !== null) {
                            if (!empty($plantNetKeys) && !empty($parsed['detected_plants']) && count($parsed['detected_plants']) > 1) {
                                $parsed = $this->verifyMultiCropsWithPlantNet($rawBytes, $parsed, $plantNetKeys);
                            }
                            $parsed = $this->applyBotanicalGuardrails($parsed, $plantNetCandidates);
                            if ($parsed['is_plant'] && !empty($parsed['detected_plants'])) {
                                Cache::put($cacheKey, $parsed, now()->addDays(14));
                            }
                            return $parsed;
                        }

                        $lastApiMessage = 'Format respons analisis tidak valid.';
                        continue;
                    }

                    $lastStatus = $response->status();
                    $lastApiMessage = (string) data_get($response->json(), 'error.message', "HTTP {$lastStatus}");
                    Log::warning("Gemini Pool [Key#" . ($keyIdx + 1) . "][{$model}] gagal ({$lastStatus}): {$lastApiMessage}");

                    if (in_array($lastStatus, [401, 403, 429], true)) {
                        break;
                    }
                } catch (ConnectionException $e) {
                    $lastStatus = 0;
                    $lastApiMessage = 'Koneksi internet server ke layanan analisis terputus sesaat.';
                    Log::warning("Koneksi Key#" . ($keyIdx + 1) . " [{$model}] terputus: " . $e->getMessage());
                    continue;
                } catch (\Throwable $e) {
                    $lastApiMessage = $e->getMessage();
                    Log::warning("Error Key#" . ($keyIdx + 1) . " [{$model}]: " . $e->getMessage());
                }
            }
        }

        if (!empty($plantNetCandidates)) {
            $pnFallback = $this->buildPlantNetFallbackResponse($plantNetCandidates);
            if ($pnFallback !== null) {
                $pnFallback = $this->applyBotanicalGuardrails($pnFallback, $plantNetCandidates);
                Cache::put($cacheKey, $pnFallback, now()->addHours(6));
                return $pnFallback;
            }
        }

        if (in_array($lastStatus, [429, 503], true)) {
            throw new RuntimeException('Seluruh jalur analisis sedang padat sesaat. Silakan tekan Identifikasi Spesimen kembali.');
        }

        throw new RuntimeException("Gagal menganalisis spesimen ({$lastStatus}): {$lastApiMessage}");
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
                        'leaf_lobes_and_margin' => 'Pencocokan sementara Pl@ntNet (analisis visual mendalam sedang sibuk).',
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

        foreach ($rotatedKeys as $keyIdx => $pnKey) {
            try {
                $url = 'https://my-api.plantnet.org/v2/identify/all?api-key=' . urlencode($pnKey)
                    . '&no-reject=true&lang=id';

                $imagesToQuery = [['bytes' => $rawBytes, 'ext' => $ext, 'label' => 'Foto 1']];
                foreach (array_slice($extraOptimized, 0, 2) as $eIdx => $extraItem) {
                    $eExt = str_contains($extraItem['mime_type'], 'png') ? 'png' : 'jpg';
                    $imagesToQuery[] = ['bytes' => $extraItem['bytes'], 'ext' => $eExt, 'label' => 'Foto ' . ($eIdx + 2)];
                }

                $combinedResults = [];
                $lastFailureStatus = null;
                foreach ($imagesToQuery as $qItem) {
                    $response = Http::withOptions([
                        'force_ip_resolve' => 'v4',
                    ])
                        ->connectTimeout(3)
                        ->timeout(5)
                        ->attach('images', $qItem['bytes'], "specimen.{$qItem['ext']}")
                        ->post($url, ['organs' => 'auto']);

                    if ($response->successful()) {
                        $rows = $response->json('results');
                        if (is_array($rows)) {
                            foreach (array_slice($rows, 0, 3) as $row) {
                                $row['_source_photo'] = $qItem['label'];
                                $combinedResults[] = $row;
                            }
                        }
                    } else {
                        $lastFailureStatus = $response->status();
                        break;
                    }
                }

                if ($lastFailureStatus === null && !empty($combinedResults)) {
                    usort($combinedResults, fn ($a, $b) => ((float) ($b['score'] ?? 0)) <=> ((float) ($a['score'] ?? 0)));
                    $results = $combinedResults;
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

                $status = $lastFailureStatus ?? 503;

                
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

            if ($isFallbackOnly) {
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
                $plant['_reject_note'] = "Hasil visual dan basis data Pl@ntNet berbeda: analisis visual menduga {$gemNameRaw} ({$gemSciRaw}), sedangkan Pl@ntNet mengarah ke {$topPnRawSci} ({$topPnScore}%).";
            } elseif ($topPnScore >= 20.0 && $topPnScore < 55.0 && $topPnBin !== '' && !$isIgnoredCold) {
                // Ketidaksepakatan ringan-sedang -> tanpa inflasi skor!
                if ($isConf && $geminiConf >= 80) {
                    $plant['confidence'] = min($geminiConf, 72);
                    $plant['is_confident_species'] = true;
                } else {
                    $plant['confidence'] = min($geminiConf, 48);
                    $plant['is_confident_species'] = false;
                    $plant['_reject_note'] = "Identifikasi belum sepakat antara analisis visual ({$gemNameRaw} / {$gemSciRaw}, {$geminiConf}%) dan kandidat Pl@ntNet (" . implode(', ', array_slice($runnerUps, 0, 2)) . ").";
                }
            } else {
                // Pl@ntNet tidak aktif / skor < 20% / spesies asing -> hormati kejujuran skor Gemini tanpa inflasi
                if ($isConf && $geminiConf >= 66 && $gemSciRaw !== '') {
                    $plant['confidence'] = min(84, $geminiConf);
                    $plant['is_confident_species'] = true;
                } else {
                    $plant['confidence'] = min($geminiConf, 48);
                    $plant['is_confident_species'] = false;
                    $plant['_reject_note'] = "Ciri daun pada foto masih terlalu ambigu (dugaan sementara: {$gemNameRaw} / {$gemSciRaw}, keyakinan {$geminiConf}%).";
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
