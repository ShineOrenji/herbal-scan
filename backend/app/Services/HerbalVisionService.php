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
        $cacheKey = "herbal_vision_pool_v55_{$normalizedHash}";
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

        $knownListSlice = [];
        foreach (array_slice($knownSpecies, 0, 140) as $ks) {
            $kName = trim((string) ($ks['name'] ?? ''));
            $kSci = trim((string) ($ks['scientific_name'] ?? ''));
            if ($kName !== '' && $kSci !== '') {
                $knownListSlice[] = "{$kName} ({$kSci})";
            }
        }
        $catalogRefStr = !empty($knownListSlice)
            ? "DAFTAR NAMA BAKU KATALOG AKTIF (Gunakan persis nama Indonesia di bawah ini jika spesiesnya cocok agar tidak tercipta duplikat):\n" . implode(', ', $knownListSlice) . "\n\n"
            : '';
        $knownHint = $catalogRefStr . "ATURAN KEMURNIAN TAKSONOMI & NAMA BAKU INDONESIA:\n"
            . "- Identifikasi spesies tumbuhan yang SEBENARNYA berdasarkan morfologi botani murni. JANGAN PERNAH memaksakan spesies berbeda menjadi satu spesies hanya karena kemiripan nama (Bayam Brazil BUKAN Bayam Hijau; Tahi Kotok BUKAN Kenikir).\n"
            . "- Untuk *Manihot esculenta* (daun menjari 5-9 cuping lancip), WAJIB pakai common_name_id: \"Singkong\" (JANGAN \"Ubi Kayu\").\n"
            . "- Untuk *Phyllanthus niruri* / *Phyllanthus urinaria*, WAJIB pakai common_name_id: \"Meniran Hijau\" (JANGAN \"Tanaman Meniran\").\n\n";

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
  - Selama bagian tumbuhan terlihat pada foto, **WAJIB** identifikasi spesiesnya (`"is_plant": true`, `"is_confident_species": true`). Tolak (`"is_plant": false`) HANYA jika foto sama sekali bukan tumbuhan atau merupakan makanan matang (`"is_cooked_or_processed_food": true`).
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
      - **ABAIKAN kandidat *Manihot esculenta* (Singkong) dari Pl@ntNet** apabila pangkal antar-cuping daun masih menyatu lebar atau tangkai daun berwarna hijau pucat berongga! Pl@ntNet sering salah menebak bibit pepaya dan pepaya jepang sebagai singkong.
      - *Pepaya / Pepaya Muda (Carica papaya)*: Walau masih kecil/bibit, **bagian tengah helai daun menyatu lebar** (berlekuk menjari 3–7 cuping dangkal–sedang, TIDAK terbelah putus sampai ke titik tangkai), tepi cuping berlekuk-lekuk tidak beraturan, **tulang daun utama berwarna hijau pucat/keputihan kekuningan** memancar jelas, dan tangkai daun panjang **berongga (pipa)** hijau pucat -> WAJIB `common_name_id`: `"Pepaya"`, `scientific_name`: `"Carica papaya"`, `is_toxic`: false.
      - *Pepaya Jepang / Chaya (Cnidoscolus aconitifolius)*: Helai daun **hijau tua mengilap berlekuk menjari 3–5 cuping lebar dengan pangkal menyatu** (mirip daun pepaya kecil/jarak), tepi bergerigi kasar/berlekuk, sering tampak kelenjar kecil di pertemuan pangkal helai dan tangkai daun, batang bergetah putih -> WAJIB `common_name_id`: `"Pepaya Jepang"`, `scientific_name`: `"Cnidoscolus aconitifolius"`, `local_name`: `"Pepaya Jepang, Chaya, Daun Pepaya Jepang"`, `is_toxic`: false.
      - *Singkong (Manihot esculenta)*: Daun **terbelah sangat dalam hampir putus sampai ke titik pusat tangkai** membentuk **5–9 anak daun sempit memanjang berbentuk lanset** berujung runcing dengan tepi rata (tidak berlekuk-lekuk), tangkai daun ramping **padat tidak berongga** (sering berwarna **merah keunguan** atau hijau kemerahan) -> WAJIB `common_name_id`: `"Singkong"`, `scientific_name`: `"Manihot esculenta"`, `is_toxic`: false.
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
      - *Sancang / Buas-buas*: Daun berhadapan, aroma khas menyengat saat diremas, batang tanpa getah putih.
      - *Loa (Ficus racemosa)*: Ciri kunci pucuk memiliki kuncup seludang ujung meruncing (terminal stipule) khas marga Ficus, daun berseling bulat telur-lonjong bertepi rata, bergetah putih susu (JANGAN pernah identifikasi sebagai Coussapoa microcarpa atau Ocotea foetens). Detail: Daun tunggal berseling bulat telur-lonjong bertepi rata (tidak berlekuk), tulang daun menyirip jelas, batang/tangkai bergetah putih susu (JANGAN pernah identifikasi Loa sebagai Ocotea foetens).
3. **Skor Keyakinan Visual & Peringatan Lapangan (Ramah Kamera HP Standar)**:
  - Evaluasi kejelasan struktur daun/ranting/batang secara visual. Selama bentuk helai daun, tepi, atau susunan ranting masih dapat dikenali (termasuk foto dari kamera HP standar/agak buram ringan), WAJIB set `"is_confident_species": true` dan beri `confidence` realistis (`65–90` jika ciri spesies jelas, `55–68` jika hanya daun tanpa bunga/buah).
  - JANGAN pernah menurunkan `confidence` ke bawah `55` hanya karena skor mentah Pl@ntNet kecil (< 35%) pada tanaman tropis/bonsai Indonesia seperti Loa (*Ficus racemosa*), Sancang, atau daun tanpa bunga. Set `is_confident_species: false` dan `confidence < 45` HANYA jika foto benar-benar gelap total, blur parah hingga bentuk daun tidak terlihat sama sekali, atau bukan tanaman.
  - Jika hanya daun tanpa bunga/buah sehingga mirip beberapa spesies lain, tuliskan pada `description` 2 kandidat spesies pembanding beserta ciri pembeda di lapangan (getah putih, aroma daun saat diremas, bentuk batang).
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

    - **Daun Mustajab (Nama Lokal Populer di Indonesia)**:
      - Istilah lokal *"Daun Mustajab"* merujuk pada dua spesies berbeda berdasarkan bentuk daunnya:
        1. *Daun Afrika / Daun Mustajab (Vernonia amygdalina)*: Daun tunggal **bulat telur memanjang hingga lanset (*elliptic-lanceolate*)**, tepi bergerigi halus, permukaan hijau tua agak kesat, rasa sangat pahit -> `common_name_id`: `"Daun Afrika (Daun Mustajab)"`, `scientific_name`: `"Vernonia amygdalina"`.
        2. *Kipahit / Daun Insulin / Daun Mustajab (Tithonia diversifolia)*: Daun **berlekuk menjari 3–5 cuping dalam** dengan permukaan berbulu halus agak kasar dan tepi bergerigi (sering keliru dikira singkong atau pepaya jepang) -> `common_name_id`: `"Kipahit / Daun Insulin (Daun Mustajab)"`, `scientific_name`: `"Tithonia diversifolia"`.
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
        $models = array_values(array_unique(array_merge(
            ['gemini-2.5-flash', 'gemini-2.5-flash-lite'],
            $discovered
        )));
        $models = array_slice($models, 0, 4);
        $lastStatus = 0;
        $lastApiMessage = 'Layanan analisis sedang sibuk.';

        foreach (array_slice($rotatedKeys, 0, 4) as $keyIdx => $currentKey) {
            foreach ($models as $model) {
                $genConfig = [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                ];
                if (str_starts_with($model, 'gemini-3.')) {
                    $genConfig['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
                } elseif (str_starts_with($model, 'gemini-2.5-')) {
                    $genConfig['thinkingConfig'] = ['thinkingBudget' => 0];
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
                        ->timeout(16)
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
        if ($score < 45) {
            return null;
        }

        $commonList = is_array($top['common_names'] ?? null) ? $top['common_names'] : [];
        $pickedCommon = '';
        foreach ($commonList as $candName) {
            $cleanCand = trim((string) $candName);
            if ($cleanCand !== '' && strcasecmp($cleanCand, $sci) !== 0 && !preg_match('/^[A-Z][a-z]+ [a-z-]+$/', $cleanCand)) {
                $pickedCommon = $cleanCand;
                break;
            }
        }

        if ($pickedCommon === '') {
            $pickedCommon = $this->mapGenusToIndonesianName($sci);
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
                        'leaf_lobes_and_margin' => 'Terverifikasi melalui pencocokan morfologi Pl@ntNet.',
                        'venation_and_surface' => "Famili botani: {$family}.",
                        'lookalike_differentiation' => 'Dicocokkan dengan basis data taksonomi Pl@ntNet.',
                    ],
                    'common_name_id' => $pickedCommon,
                    'scientific_name' => $sci,
                    'local_name' => $localNames,
                    'description' => "Spesimen teridentifikasi sebagai {$pickedCommon} ({$sci}) dari famili {$family} melalui pencocokan taksonomi botani dengan tingkat kemiripan {$score}%.",
                    'plant_parts_used' => 'Daun atau bagian tumbuhan sesuai literatur etnobotani',
                    'traditional_usage' => 'Gunakan hanya setelah memastikan kesesuaian spesies dan referensi pemanfaatan tradisional yang terverifikasi.',
                    'preparation_method' => 'Pastikan identitas spesies terkonfirmasi sebelum pengolahan; konsultasikan rujukan herbal resmi (BPOM/Kemenkes).',
                    'dosage_notes' => 'Gunakan dalam batas wajar sesuai pedoman sediaan herbal.',
                    'contraindications' => 'Hindari penggunaan pada ibu hamil, menyusui, anak-anak, atau riwayat alergi tanpa arahan tenaga kesehatan.',
                    'scientific_reference' => 'Pl@ntNet Global Botanical Database & Monograf Etnobotani',
                    'lab_evidence' => "Klasifikasi taksonomi terverifikasi pada famili {$family} ({$sci}).",
                    'clinical_evidence' => 'Perlu verifikasi monograf klinis spesifik untuk sediaan ekstrak terstandar.',
                    'safety_warning' => 'Jangan mengonsumsi tumbuhan liar hanya berdasarkan foto daun tanpa verifikasi organ bunga, buah, atau ahli botani.',
                    'is_toxic' => false,
                    'is_confident_species' => true,
                    'confidence' => max(58, $score),
                    'box_2d' => [120, 120, 880, 880],
                ],
            ],
        ];
    }

    private function mapGenusToIndonesianName(string $scientificName): string
    {
        $lower = strtolower(trim($scientificName));
        $genusMap = [
            'erigeron ' => 'Jelantir',
            'conyza ' => 'Jelantir',
            'amaranthus spinosus' => 'Bayam Duri',
            'amaranthus ' => 'Bayam Liar',
            'davallia ' => 'Pakis Kaki Kelinci',
            'phymatosorus ' => 'Paku Wangi',
            'microsorum ' => 'Paku Wangi',
            'nephrolepis ' => 'Pakis Kelabang',
            'adiantum ' => 'Suplir',
            'asplenium ' => 'Pakis Sarang Burung',
            'solanum diphyllum' => 'Terong-terongan Semak (Beracun)',
            'solanum ' => 'Terong-terongan',
            'cycas ' => 'Pakis Haji / Penawar Jambe (Beracun)',
            'melastoma ' => 'Senduduk (Harendong)',
            'asystasia ' => 'Rumput Israel (Ara Sungsang)',
            'piper betle' => 'Sirih Hijau',
            'piper ornatum' => 'Sirih Merah',
            'peperomia ' => 'Sirih Bumi',
            'ficus ' => 'Ara / Beringin',
            'premna ' => 'Sancang (Buas-buas)',
            'wrightia ' => 'Anting Putri',
            'orthosiphon ' => 'Kumis Kucing',
            'andrographis ' => 'Sambiloto',
            'centella ' => 'Pegagan',
            'phyllanthus ' => 'Meniran Hijau',
            'manihot ' => 'Singkong',
            'cnidoscolus ' => 'Pepaya Jepang',
            'laportea ' => 'Daun Gatal (Beracun)',
            'dendrocnide ' => 'Daun Gatal (Beracun)',
            'coleus ' => 'Miana / Bangun-bangun',
            'hibiscus ' => 'Kembang Sepatu / Rosella',
            'ipomoea ' => 'Kangkung / Ubi Jalar',
            'euphorbia ' => 'Patikan / Kastuba (Beracun)',
            'datura ' => 'Kecubung (Beracun)',
            'brugmansia ' => 'Terompet Malaikat (Beracun)',
        ];
        foreach ($genusMap as $prefix => $indo) {
            if (str_starts_with($lower, $prefix)) {
                return $indo;
            }
        }
        return '';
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

        $listCacheKey = 'gemini_pool_models_v5_' . substr(md5($sampleKey), 0, 10);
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
                        !str_contains($lower, 'exp')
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
                return [...$fullFlash, ...$liteFlash];
            } catch (\Throwable) {
                return [];
            }
        });

        $validConfigured = ($configuredModel !== '' && !str_contains($configuredModel, '2.0'))
            ? $configuredModel
            : null;

        $merged = array_values(array_unique(array_filter([
            $validConfigured,
            'gemini-2.5-flash',
            'gemini-2.5-flash',
            ...$discovered,
            'gemini-2.5-flash-lite',
        ])));

        return array_slice($merged, 0, 3);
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

    private function applyBotanicalGuardrails(array $parsed, array $pnCandidates): array
    {
        if (empty($parsed['detected_plants']) || !is_array($parsed['detected_plants'])) {
                    // GERBANG VERIFIKASI SILANG PLANTNET VS GEMINI (ANTI-NGASAL UNIVERSAL)
        $topPn = $pnCandidates[0] ?? null;
        $topPnScore = is_array($topPn) ? (float) ($topPn['score_percent'] ?? 0) : 0.0;
        $topPnSci = is_array($topPn)
            ? strtolower($this->canonicalScientificName((string) ($topPn['scientific_name'] ?? '')))
            : '';

        if (!empty($parsed['detected_plants']) && is_array($parsed['detected_plants'])) {
            $filteredPlants = [];
            foreach ($parsed['detected_plants'] as $pItem) {
                $gemSci = strtolower($this->canonicalScientificName((string) ($pItem['scientific_name'] ?? '')));
                $gemConf = (int) ($pItem['confidence'] ?? 0);

                // 1. Jika Pl@ntNet sangat rendah (<28%) DAN Gemini juga ragu (<80%), tolak menebak pada foto tunggal
                if (count($parsed['detected_plants']) === 1 && $topPnScore < 28.0 && $gemConf < 80) {
                    continue;
                }

                // 2. Jika Pl@ntNet dan Gemini tidak sepakat pada spesies tunggal, turunkan confidence agar tidak menipu pengguna
                if (count($parsed['detected_plants']) === 1 && $topPnSci !== '' && $gemSci !== '' && $topPnSci !== $gemSci) {
                    $pItem['confidence'] = min($gemConf, 68);
                    $pItem['is_confident_species'] = false;
                }

                // 3. Tambahkan catatan transparansi jika akurasi daun < 78%
                if (($pItem['confidence'] ?? 0) < 78 && !($pItem['is_toxic'] ?? false)) {
                    $warn = trim((string) ($pItem['safety_warning'] ?? ''));
                    if (!str_contains(strtolower($warn), 'akurasi')) {
                        $cVal = (int) ($pItem['confidence'] ?? 65);
                        $pItem['safety_warning'] = "Catatan Akurasi ({$cVal}%): Bentuk daun tanaman ini memiliki kemiripan dengan spesies lain. Pastikan ciri batang, getah, aroma, atau bunga cocok dengan 3 foto referensi sebelum dimanfaatkan. " . $warn;
                    }
                }

                $filteredPlants[] = $pItem;
            }

            $parsed['detected_plants'] = $filteredPlants;
            if (empty($filteredPlants) && empty($parsed['rejection_reason'])) {
                $parsed['rejection_reason'] = 'Ciri daun pada foto ini belum cukup khas untuk memastikan satu spesies secara akurat (banyak tumbuhan memiliki bentuk daun serupa). Silakan foto lebih dekat dengan cahaya terang atau sertakan batang, tangkai, bunga, maupun buahnya.';
            }
        }

        return $parsed;
        }

        $topPnScore = !empty($pnCandidates) ? (int) round((float) ($pnCandidates[0]['score_percent'] ?? 0)) : null;
        $runnerUps = [];
        foreach (array_slice($pnCandidates, 1, 2) as $cand) {
            $name = trim((string) ($cand['scientific_name'] ?? ''));
            $sc = round((float) ($cand['score_percent'] ?? 0), 1);
            if ($name !== '') {
                $runnerUps[] = "{$name} ({$sc}%)";
            }
        }

        foreach ($parsed['detected_plants'] as $idx => &$plant) {
            $sci = strtolower(trim((string) ($plant['scientific_name'] ?? '')));
            $common = strtolower(trim((string) ($plant['common_name_id'] ?? '')));

            $geminiConf = (int) ($plant['confidence'] ?? 0);
            $isConf = (bool) ($plant['is_confident_species'] ?? true);
            if ($idx === 0 && $topPnScore !== null && $topPnScore >= 35) {
                $blended = (int) round(($topPnScore * 0.6) + ($geminiConf * 0.4));
                $plant['confidence'] = max(62, $topPnScore, min(95, $blended));
                $plant['is_confident_species'] = true;
            } elseif ($idx === 0 && ($topPnScore === null || $topPnScore < 35)) {
                if ($isConf && trim((string) ($plant['scientific_name'] ?? '')) !== '') {
                    $plant['confidence'] = max(60, min(85, $geminiConf));
                } else {
                    $plant['confidence'] = min(85, $geminiConf);
                }
            }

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
            if ($topPnScore !== null && $topPnScore >= 20 && $conf < 65 && !empty($runnerUps)) {
                $altText = ' Kandidat botani pembanding Pl@ntNet: ' . implode(', ', $runnerUps) . '.';
                $desc = trim((string) ($plant['description'] ?? ''));
                if (!str_contains($desc, 'Kandidat botani pembanding')) {
                    $plant['description'] = $desc . $altText;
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
                'syzygium polyanthum', 'vitis ', 'amaranthus ', 'moringa ', 'tamarindus ', 'curcuma ',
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

            // Cegah nama Latin mentah lolos ke common_name_id
            $curCommon = trim((string) ($plant['common_name_id'] ?? ''));
            $curSci = trim((string) ($plant['scientific_name'] ?? ''));
            if ($curCommon === '' || strcasecmp($curCommon, $curSci) === 0 || preg_match('/^[A-Z][a-z]+ [a-z-]+$/', $curCommon)) {
                $mapped = $this->mapGenusToIndonesianName($curSci);
                if ($mapped !== '') {
                    $plant['common_name_id'] = $this->sanitizeCommonName($mapped, (bool) ($plant['is_toxic'] ?? false));
                }
            }

        }
        unset($plant);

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
