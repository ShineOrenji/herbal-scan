# 🌿 HerbalScan — Sistem Identifikasi & Asisten Botani Berbasis Hybrid AI

**HerbalScan** adalah aplikasi mobile lintas platform (*Android & iOS*) untuk mengidentifikasi spesies tumbuhan herbal, tanaman budidaya/hias/bonsai, serta tumbuhan liar beracun secara instan melalui kamera maupun galeri smartphone. Aplikasi ini memadukan **Hybrid Cloud Vision (PlantNet API + Google Gemini 2.5 Flash)** dengan dukungan pemindaian **1–3 sudut spesimen**, deteksi **multi-spesimen (1–5 tanaman sekaligus)**, validasi literatur jurnal ilmiah terindeks DOI, galeri **multi-foto referensi iNaturalist**, serta **HerbBOT AI** sebagai asisten konsultasi botani dan etnofarmakologi kontekstual.

---

## 🎯 Ringkasan Eksekutif (Bahan Pitching & Presentasi)

- **Latar Belakang Masalah:** Masyarakat sering kesulitan membedakan tanaman herbal maupun tanaman budidaya yang aman dengan tumbuhan liar beracun yang bentuk daunnya mirip (misalnya *Daun Dewa* vs *Jonghe*, *Anting Putri* vs *Melati*, atau kerabat *Citrus*), termasuk saat mengamati beberapa tanaman sekaligus di pekarangan maupun kebun, serta minimnya akses cepat ke bukti ilmiah dan panduan pengolahan yang aman.
- **Solusi:** Aplikasi pemindai tanaman cerdas yang mampu mendeteksi 1 hingga 5 spesimen tumbuhan berbeda dalam satu foto maupun menganalisis hingga **3 sudut foto dari satu tanaman** (Daun, Batang/Ranting, Bunga/Buah), menampilkan identitas spesies berbahasa Indonesia, kotak deteksi berwarna (*color-coded bounding box*), status keamanan (*Aman vs Beracun*), hingga **3 foto referensi morfologi iNaturalist** yang dapat digeser pada halaman detail, referensi jurnal ilmiah terbaru (≥ 2020), serta asisten AI **HerbBOT** untuk tanya-jawab interaktif.
- **Nilai Jual Utama (*Unique Value Proposition*):**
  1. **Arsitektur Multi-Layer Hybrid AI:** Menggabungkan akurasi taksonomi **PlantNet** dengan penalaran botani spasial **Google Gemini 2.5 Flash** di server serta aset model **MobileNetV2 (TensorFlow Lite)** di paket aplikasi.
  2. **Pemindaian Multi-Sudut Opsional (1–3 Foto):** Foto tunggal langsung dapat dipindai dalam satu klik, sedangkan untuk spesies yang daunnya mirip pengguna dapat menambahkan hingga 3 sudut (**1. Daun**, **2. Batang**, **3. Bunga**) agar sistem menggabungkan seluruh ciri morfologi sebelum mengunci spesies.
  3. **Deteksi Multi-Spesimen & Color-Coded Bounding Box (1–5 Tanaman):** Mampu mengidentifikasi hingga 5 spesies berbeda dalam satu tangkapan kamera dan memetakannya dengan kotak deteksi berwarna berbeda (`#1`–`#5`) beserta kartu detail geser.
  4. **Botanical Guardrails & Anti-Ngasal (*Low-Confidence Rejection*):** Menormalisasi nama asing ke nama populer Indonesia (misalnya *Ficus racemosa* sebagai **Loa**), membedakan spesies mirip (*Anting Putri* vs *Melati Putih*, *Daun Dewa* vs *Jonghe*, *Sancang* vs *Jati Emas*, *Pepaya Muda* vs *Ginseng Jawa*), serta menolak foto buram/non-tanaman agar AI tidak menebak sembarangan.
  5. **Deteksi Dini Tanaman Beracun (*Toxic Alert*):** Menandai otomatis spesies berbahaya dengan label peringatan khusus serta kotak deteksi berwarna **merah** di layar pemindai.
  6. **Asisten AI Botani Kontekstual (*HerbBOT*):** Asisten tanya-jawab cerdas yang otomatis memahami profil lengkap tanaman yang sedang dibuka (cara pengolahan, takaran pakai, kontraindikasi, peringatan toksisitas) maupun konsultasi herbal umum dengan riwayat tersinkronisasi per akun.
  7. **Validasi Literatur Ilmiah & Katalog 500+ Spesies Terkurasi:** Katalog monograf memuat hingga **500 spesies herbal, tanaman budidaya, & spesies beracun terkurasi** dengan grid 2 kolom yang ringan di perangkat RAM 2 GB, lengkap dengan hingga **3 foto referensi iNaturalist** (*swipeable*) di halaman detail dan jurnal ilmiah ber-DOI (≥ 2020) dari **Europe PMC**, **Crossref**, dan **OpenAlex**.

---

## 🧠 Arsitektur AI & Alur Kerja Sistem (*End-to-End Pipeline*)

```text
[Kamera / Galeri Smartphone — 1 Foto Utama atau Hingga 3 Sudut Spesimen]
             │
             ▼
1. Adaptive Image Normalization & Multi-Angle Transport (mobile/services/classifier.ts)
   └─ Penyesuaian rotasi EXIF, resize optimal (1024px utama / 960px sudut tambahan),
      & kompresi JPEG hemat bandwidth
             │
             ▼
2. Cloud Taxonomic Matching (PlantNet API — HerbalVisionService.php)
   └─ Pencocokan morfologi multi-organ (daun, batang, bunga/buah) ke database botani global (Top-5)
             │
             ▼
3. Multimodal Spatial & Botanical Guardrails (Google Gemini 2.5 Flash)
   └─ Penggabungan analisis 1–3 sudut, deteksi 1–5 spesimen (`box_2d`), kunci determinasi
      pembeda spesies mirip, normalisasi nama Indonesia, & penolakan foto tidak valid
             │
             ▼
4. Conversational Botanical Assistant (HerbBOT AI — HerbBotService.php)
   └─ Konsultasi interaktif berbasis konteks monograf tanaman & riwayat percakapan pengguna
             │
             ▼
5. Visual, Academic & Persistence Layer (iNaturalist + Europe PMC/Crossref/OpenAlex + TiDB Cloud)
   └─ Pengambilan hingga 3 foto referensi morfologi, jurnal ilmiah ber-DOI (≥ 2020), & sinkronisasi cloud
```

### Pembagian Peran Engine AI

- **Taxonomic Vision — PlantNet API**
  - **Lokasi Kode:** `backend/app/Services/HerbalVisionService.php`
  - **Fungsi Utama:** Menghasilkan 5 kandidat spesies botani teratas berdasarkan kemiripan morfologi organ tumbuhan (mendukung lampiran multi-foto dari spesimen yang sama).
- **Multimodal Vision LLM — Google Gemini 2.5 Flash**
  - **Lokasi Kode:** `backend/app/Services/HerbalVisionService.php`
  - **Fungsi Utama:** Menggabungkan informasi dari 1–3 sudut foto, mengidentifikasi seluruh spesimen berbeda (1–5 tanaman), menghasilkan koordinat `box_2d`, menjalankan kunci determinasi pembeda spesies mirip, menormalisasi nama populer Indonesia, mendeteksi status beracun, dan menyusun informasi etnofarmakologi.
- **Conversational AI — Google Gemini 2.5 Flash (`HerbBOT`)**
  - **Lokasi Kode:** `backend/app/Services/HerbBotService.php` & `mobile/components/herbbot/`
  - **Fungsi Utama:** Menjawab pertanyaan pengguna seputar khasiat, cara pengolahan, takaran, dan keamanan tanaman secara kontekstual berlatensi rendah (< 1,5 detik) dengan chip saran pertanyaan lanjutan otomatis.
- **Bundled Edge Model — MobileNetV2 (TensorFlow Lite)**
  - **Lokasi Kode:** `mobile/assets/model/herbal_model.tflite`
  - **Fungsi Utama:** Aset model klasifikasi ringan 11 kelas herbal yang dibundel di dalam repositori mobile.

---

## ✨ Fitur Lengkap Aplikasi

1. **Pemindaian Kamera & Galeri Cerdas (1–3 Sudut Spesimen & Multi-Spesimen 1–5 Tanaman)**
   - **Alur Cepat 1 Foto:** Satu tangkapan kamera atau galeri langsung dapat dipindai tanpa langkah tambahan.
   - **Opsi Multi-Sudut (Hingga 3 Foto):** Pada layar pratinjau tersedia 3 slot sudut (**`1. Daun`**, **`2. Batang`**, **`3. Bunga`**) untuk merekam organ tambahan dari kamera maupun galeri, yang kemudian dapat ditinjau kembali lewat pemilih **`Sudut 1`**, **`Sudut 2`**, **`Sudut 3`** di halaman detail.
   - **Mode Multi-Spesimen (`2–5 Tanaman`):** Menampilkan *color-coded bounding box* interaktif pada foto (**#1 Hijau, #2 Biru, #3 Kuning, #4 Ungu, #5 Merah Muda**) lengkap dengan kartu geser (*horizontal drawer*) dan skor keyakinan masing-masing.
2. **HerbBOT — Asisten AI Botani & Herbal Kontekstual**
   - **Mode Kontekstual Tanaman:** Saat dibuka dari halaman Detail tanaman (lewat tombol melayang *Draggable FAB*), HerbBOT otomatis membaca profil lengkap tanaman tersebut—termasuk status toksisitas, cara pengolahan, takaran pakai, dan kontraindikasi.
   - **Mode Konsultasi Umum:** Dapat diakses langsung dari Beranda untuk berdiskusi seputar perbandingan spesies herbal, racikan aman, maupun perawatan tanaman.
   - **Pengalaman Chat Modern:** Dilengkapi saran pertanyaan lanjutan interaktif (*suggestion chips*), format teks terstruktur, penyimpanan riwayat percakapan di cloud (TiDB) dan lokal (`AsyncStorage`), gestur *swipe-to-delete* pada panel riwayat, serta dialog konfirmasi hapus/reset terpusat.
3. **Botanical Guardrails & Peringatan Tanaman Beracun (*Toxic Alert*)**
   - **Pembeda Spesies Mirip:** Memisahkan spesies yang sering tertukar secara visual maupun terjemahan nama umum, antara lain **Anting Putri** (*Wrightia religiosa*) vs **Melati Putih** (*Jasminum sambac*), **Daun Dewa** (*Gynura divaricata*) vs **Jonghe/Sintrong** (*Crassocephalum crepidioides*), **Loa** (*Ficus racemosa*), **Sancang** (*Premna*), **Saeng Simbar** (*Serissa japonica*), dan **Pepaya Muda** (*Carica papaya*) vs **Ginseng Jawa** (*Talinum paniculatum*).
   - **Peringatan Toksisitas:** Spesies beracun (seperti *Pakis Haji*, *Kamboja Jepang*, *Kecubung*, *Bintaro*, *Tapak Dara*, *Patah Tulang*, *Jonghe/Sintrong*, *Dieffenbachia*, *Oleander*) otomatis diberi penanda **`(Beracun)`**, kotak deteksi berwarna **merah**, dan peringatan keamanan tegas.
4. **Katalog Monograf 500+ Spesies, Galeri 3 Foto Referensi & Filter Kategori**
   - Memuat **500+ monograf spesies herbal & tanaman beracun terkurasi** dengan tata letak grid 2 kolom di Beranda dan Pencarian, diurutkan dari pemindaian/pembaruan terbaru.
   - **Galeri Multi-Foto Referensi (Hingga 3 Foto):** Pada halaman detail tanaman, pengguna dapat menggeser kiri-kanan foto utama untuk membandingkan ciri daun, bunga/buah, dan batang dari observasi *research-grade* **iNaturalist**.
   - Pencarian instan berdasarkan nama populer Indonesia, nama daerah (Sunda, Jawa, Melayu, dll.), maupun nama ilmiah, dilengkapi filter pintar: `Semua`, `Herbal Aman`, `Beracun`, `Daun`, `Rimpang`, `Buah & Bunga`, serta kategori manfaat kesehatan.
5. **Optimasi Perangkat Kelas Ringan (*Low-End Hardware Ready*)**
   - Virtualisasi daftar `FlatList` + render bertahap di Beranda agar hemat memori pada perangkat RAM 2 GB, *Skeleton Loading* beranimasi *native driver* di seluruh tab, tombol cepat kembali ke atas (*Back to Top*), serta sinkronisasi cache lokal `AsyncStorage`.
6. **Referensi Jurnal Ilmiah Terindeks DOI (≥ 2020) & Riwayat Pemindaian**
   - Menarik publikasi penelitian terbaru ber-DOI dari **Europe PMC**, **Crossref**, dan **OpenAlex**, serta mengklasifikasikan tingkat bukti ke dalam **`Tradisional`**, **`Laboratorium`**, dan **`Uji Klinis`**.
   - Registrasi akun dengan verifikasi **OTP Email (Gmail SMTP)**, Login standar, **Google Sign-In (OAuth)**, manajemen profil/avatar, dan riwayat pemindaian tersinkronisasi per akun lengkap dengan fitur pencarian riwayat.

---

## 🏷️ Riwayat Rilis

- **`HerbalScan v1.0`** — Rilis penuh sistem Hybrid AI (PlantNet + Google Gemini 2.5 Flash), deteksi multi-spesimen 1–5 tanaman dengan *color-coded bounding box*, asisten AI **HerbBOT**, integrasi jurnal ilmiah DOI (≥ 2020), autentikasi OTP Gmail & Google OAuth, serta katalog dinamis TiDB Cloud.
- **`HerbalScan v1.5`** — Penambahan fitur opsional **pemindaian 1–3 sudut spesimen** (Daun, Batang, Bunga) dengan pemilih `Sudut 1 / 2 / 3` pada halaman detail, penguatan **Botanical Guardrails** untuk spesies mirip (*Anting Putri vs Melati Putih*, *Daun Dewa vs Jonghe*), sinkronisasi sesi foto hasil scan langsung ke detail & riwayat, serta validasi anti-crash untuk seluruh kolom monograf.
- **`HerbalScan v2.0`** — Ekspansi database hingga **500 spesies terkurasi** dengan galeri **maksimal 3 foto referensi iNaturalist** yang dapat digeser (*swipeable*) di halaman detail, optimasi rendering ringan untuk perangkat RAM 2 GB (virtualisasi katalog, *Skeleton Loading* di seluruh layar, grid 2 kolom di Beranda, tombol kembali ke atas), serta pencarian riwayat pemindaian.

---

## 🛠️ Tech Stack Lengkap

### Frontend Mobile (`/mobile`)
- **Core Framework:** React Native, Expo SDK 58, Expo Router (*File-based Routing*), TypeScript
- **Penyimpanan Lokal & Offline Cache:** `@react-native-async-storage/async-storage`, `expo-file-system`, `expo-image-manipulator`
- **UI & Navigasi:** `@expo/vector-icons` (`Ionicons` & `MaterialCommunityIcons`), `CurvedTabBar`, `GlassView`, `SkeletonBox`, `ScrollToTopButton`, `HerbalConfirmModal`, *Draggable FAB*, dan modul komponen `components/herbbot/`

### Backend API (`/backend`)
- **Framework:** Laravel (PHP 8.2+) REST API
- **Autentikasi:** Laravel Sanctum (*Bearer Token*)
- **Hosting:** Vercel Serverless Functions (`vercel-php@0.9.0`, region `sin1`)
- **Database:** TiDB Cloud (*MySQL-compatible Distributed Serverless SQL*)
- **Resiliensi API:** *Multi-key pool rotation* untuk `GEMINI_API_KEYS` dan `PLANTNET_API_KEYS` guna mencegah *rate-limit* (HTTP 429) dan menjaga latensi tetap rendah.

---

## 📁 Peta Struktur Direktori & Audit Kode

```text
herbal-scan/
├── backend/                                    # Laravel REST API (Vercel Serverless)
│   ├── app/
│   │   ├── Console/Commands/
│   │   │   └── PopulateHerbalsCommand.php      # Generator otomatis 500+ spesies terkurasi & jurnal DOI
│   │   ├── Http/Controllers/Api/
│   │   │   ├── AuthController.php              # OTP Gmail, Login, Google OAuth, Profil & Avatar
│   │   │   ├── HerbalController.php            # Katalog Dinamis, Multi-Foto Referensi, Detail & Riwayat
│   │   │   └── HerbBotController.php           # Sesi chat, thread per tanaman/umum, & manajemen pesan
│   │   ├── Models/
│   │   │   ├── Herbal.php                      # Model spesies tanaman, atribut toksisitas, & reference_images
│   │   │   ├── ScientificReference.php         # Model referensi jurnal DOI
│   │   │   ├── ScanHistory.php                 # Model riwayat pemindaian user
│   │   │   ├── HerbBotSession.php              # Model sesi percakapan HerbBOT
│   │   │   ├── HerbBotMessage.php              # Model pesan percakapan HerbBOT
│   │   │   └── User.php                        # Model pengguna & token Sanctum
│   │   └── Services/
│   │       ├── HerbalVisionService.php         # Pipeline Hybrid PlantNet + Gemini (1–3 Sudut, 1–5 Spesimen & Guardrails)
│   │       ├── HerbBotService.php              # Layanan AI percakapan botani berlatensi rendah
│   │       ├── EuropePmcService.php            # Pencarian jurnal Europe PMC, Crossref, OpenAlex
│   │       └── BotanicalImageService.php       # Pengambilan hingga 3 foto referensi botani (iNaturalist)
│   ├── database/
│   │   ├── migrations/                         # Definisi skema tabel & kolom reference_images
│   │   └── seeders/                            # Data tanaman herbal kurasi default & panduan pengolahan
│   └── routes/api.php                          # Definisi seluruh endpoint /api/v1/*
│
└── mobile/                                     # Aplikasi Mobile Expo (React Native)
    ├── app/
    │   ├── (tabs)/
    │   │   ├── index.tsx                       # Beranda, Filter Chips, Pintasan HerbBOT & Katalog Grid 2 Kolom
    │   │   ├── scan.tsx                        # Kamera/Galeri, Slot 1–3 Sudut, Bounding Box & Multi-Drawer
    │   │   ├── search.tsx                      # Pencarian katalog herbal virtualized & filter kategori
    │   │   ├── history.tsx                     # Riwayat pemindaian pengguna dengan fitur pencarian
    │   │   └── profile.tsx                     # Pengaturan akun & profil pengguna
    │   ├── detail/[slug].tsx                   # Detail tanaman, galeri geser 3 foto referensi, klinis & jurnal DOI
    │   ├── auth.tsx                            # Layar Login, Register OTP, & Google Sign-In
    │   └── index.tsx                           # Entry point & navigasi awal
    ├── components/
    │   ├── herbbot/                            # Arsitektur modular UI & state HerbBOT AI
    │   │   ├── HerbBotHeader.tsx               # Header kontekstual tanaman/umum & tombol aksi
    │   │   ├── HistoryPanel.tsx                # Panel riwayat percakapan & swipe-to-delete
    │   │   ├── MessageBubble.tsx               # Gelembung pesan user & asisten
    │   │   ├── RichMessageBody.tsx             # Parser teks tebal, miring, & daftar terstruktur
    │   │   ├── ChatInputBar.tsx                # Kolom input responsif keyboard
    │   │   ├── Suggestions.tsx                 # Chip & daftar pertanyaan lanjutan cerdas
    │   │   ├── MessageActionsSheet.tsx         # Lembar aksi salin/bagikan & hapus pesan
    │   │   └── useHerbBotChat.ts               # State management, sinkronisasi API, & cache lokal
    │   ├── HerbBotModal.tsx                    # Modal utama chat HerbBOT dengan gestur tarik
    │   ├── DraggableBotFab.tsx                 # Tombol melayang HerbBOT yang dapat digeser bebas
    │   ├── CurvedTabBar.tsx                    # Navigasi bawah kustom melengkung
    │   ├── GlassView.tsx                       # Komponen efek kaca (*glassmorphism*)
    │   ├── SkeletonBox.tsx                     # Animasi skeleton loading ringan native driver
    │   ├── ScrollToTopButton.tsx               # Tombol kembali ke atas bergaya kaca transparan
    │   └── HerbalConfirmModal.tsx              # Dialog konfirmasi terpusat untuk aksi hapus/reset
    └── services/
        ├── api.ts                              # Klien HTTP Axios, cache katalog, & endpoint HerbBOT
        └── classifier.ts                       # Optimasi multi-foto, store sesi scan, & payload identifikasi
```

---

## 🗄️ Skema Database Utama (TiDB Cloud)

1. **`users`**: Kredensial pengguna (`name`, `email`, `password`, `google_id`, `avatar_url`, `email_verified_at`).
2. **`herbals`**: Katalog spesies global (`slug`, `name`, `scientific_name`, `local_name`, `description`, `plant_parts_used`, `traditional_usage`, `preparation_method`, `dosage_notes`, `contraindications`, `lab_evidence`, `clinical_evidence`, `safety_warning`, `image_url`, `reference_images` JSON array maks 3 foto, `is_curated`, disertai atribut komputasi `is_toxic`).
3. **`scientific_references`**: Daftar publikasi ilmiah yang terhubung ke `herbal_id` (`title`, `author_year`, `evidence_level` ENUM `['Tradisional', 'Laboratorium', 'Uji Klinis']`, `doi_or_url`).
4. **`scan_histories`**: Rekam jejak pemindaian pengguna (`user_id`, `detected_slug`, `image_path`, `confidence_score`, `created_at`).
5. **`herbbot_sessions` & `herbbot_messages`**: Penyimpanan sesi percakapan per pengguna (baik sesi umum maupun sesi khusus per `plant_slug`) beserta riwayat pesan `user` dan `assistant`.

---

## 🚀 Panduan Instalasi & Menjalankan Secara Lokal

### 1. Clone Repositori

```bash
git clone https://github.com/ShineOrenji/herbal-scan.git
cd herbal-scan
```

### 2. Instalasi Backend (Laravel)

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Lengkapi konfigurasi berikut pada file `backend/.env`:

```env
DB_CONNECTION=mysql
DB_HOST=your-tidb-cloud-host
DB_PORT=4000
DB_DATABASE=test
DB_USERNAME=your-tidb-username
DB_PASSWORD=your-tidb-password

GEMINI_API_KEYS=key_gemini_1,key_gemini_2
GEMINI_MODEL=gemini-2.5-flash
PLANTNET_API_KEYS=key_plantnet_1,key_plantnet_2

MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-email@gmail.com
MAIL_PASSWORD=your-gmail-app-password
```

Jalankan migrasi database beserta populasi katalog spesies, lalu nyalakan server lokal:

```bash
php artisan migrate --seed
php artisan herbal:populate --target=500
php artisan serve
```

### 3. Instalasi Mobile App (Expo / React Native)

Buka terminal baru pada direktori utama proyek:

```bash
cd mobile
npm install
npx expo start
```

Pindai QR Code menggunakan aplikasi **Expo Go** di perangkat Android/iOS, atau buat paket aplikasi Android (`.apk`) mandiri menggunakan EAS:

```bash
eas build --platform android --profile preview
```

---

## 🎤 Poin Kunci Tanya-Jawab (Persiapan Audit & Presentasi)

- **Q: Bagaimana pemindaian multi-sudut (1–3 foto) meningkatkan akurasi tanpa membebani pengguna?**
  > *Jawab:* Pengguna tetap dapat langsung memindai 1 foto daun/bunga seperti biasa. Namun jika tanaman memiliki daun yang mirip dengan spesies lain, pengguna dapat menambahkan hingga 2 foto tambahan (batang/ranting dan bunga/buah). Backend mengirimkan seluruh foto tersebut secara bersamaan ke **PlantNet** dan **Google Gemini 2.5 Flash** sehingga sistem mengunci satu spesies berdasarkan gabungan morfologi seluruh organ tumbuhan.
- **Q: Bagaimana sistem mampu mendeteksi hingga 5 tanaman berbeda sekaligus dalam satu foto meskipun PlantNet dirancang untuk satu spesies?**
  > *Jawab:* Pada arsitektur Hybrid AI HerbalScan, PlantNet berperan memberikan 5 kandidat taksonomi untuk tanaman paling dominan di bingkai, sementara **Google Gemini 2.5 Flash** diinstruksikan memindai seluruh area foto untuk mengidentifikasi spesimen ke-2 hingga ke-5 secara mandiri serta mengembalikan koordinat spasial `box_2d` masing-masing. Aplikasi mobile kemudian merender kotak deteksi berwarna berbeda (`#1`–`#5`) agar pengguna dapat mengetuk tiap tanaman secara terpisah.
- **Q: Bagaimana sistem menjaga performa tetap ringan di smartphone spesifikasi rendah (RAM 2 GB) meskipun katalog berisi 500 spesies?**
  > *Jawab:* Daftar katalog memakai virtualisasi memori (`FlatList`) dan pemuatan bertahap sehingga hanya merender kartu yang tampil di layar, memakai cache lokal `AsyncStorage` untuk mencegah permintaan jaringan berulang, serta memuat 1 gambar utama di halaman katalog dan baru memuat hingga 3 foto referensi resolusi sedang (`medium`) saat halaman detail dibuka.
- **Q: Bagaimana sistem menjaga akurasi pada foto non-HD serta mencegah AI menebak asal-asalan?**
  > *Jawab:* Foto dari kamera maupun galeri dinormalisasi ke resolusi optimal (`1024px` untuk foto utama, `960px` untuk sudut tambahan) sebelum dianalisis. Jika citra terlalu buram, gelap, atau bukan tumbuhan sehingga skor keyakinan di bawah ambang aman, sistem menolak pemindaian secara otomatis (`rejected`) alih-alih menghasilkan tebakan acak. Selain itu, lapisan *Botanical Guardrails* mencegah salah identifikasi pada spesies mirip (*Anting Putri vs Melati Putih*, *Daun Dewa vs Jonghe*, *Loa*, *Sancang*).
- **Q: Bagaimana HerbBOT menjaga akurasi informasi medis/keamanan dan tetap merespons cepat (< 1,5 detik)?**
  > *Jawab:* HerbBOT menyuntikkan data terkurasi dari database `herbals` (status toksisitas, cara pengolahan, takaran pakai, dan kontraindikasi) ke dalam *system instruction*, menonaktifkan *thinking budget* agar generasi teks dimulai seketika, merotasi *pool* API key secara acak, serta membedakan khasiat empiris dengan bukti ilmiah klinis.
- **Q: Dari mana sumber referensi ilmiah pada filter "Berjurnal Ilmiah" berasal?**
  > *Jawab:* Backend menarik metadata publikasi ilmiah asli ber-DOI yang terbit mulai tahun **2020 ke atas** secara otomatis dari **EMBL-EBI Europe PMC**, **Crossref**, dan **OpenAlex** berdasarkan nama binomial spesies yang teridentifikasi.

---

## ⚠️ Disclaimer Botani & Medis

Seluruh informasi yang disajikan oleh **HerbalScan** dan **HerbBOT** disusun untuk tujuan edukasi, riset botani, dan referensi awal. Identifikasi berbasis citra kamera dan jawaban AI tidak menggantikan verifikasi langsung oleh ahli taksonomi botani maupun konsultasi dengan dokter/apoteker sebelum mengonsumsi tumbuhan liar atau ramuan herbal untuk pengobatan.

---

## 📄 Kredit & Atribusi

- **Machine Learning & Vision:** PlantNet API, Google Gemini 2.5 Flash API, MobileNetV2 (TensorFlow Lite)
- **Data Botani & Literatur Akademik:** iNaturalist, EMBL-EBI Europe PMC, Crossref, OpenAlex
- **Antarmuka & Ikon:** Expo / React Native, Ionicons & MaterialCommunityIcons (`@expo/vector-icons`)