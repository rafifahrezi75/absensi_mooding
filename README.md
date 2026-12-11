# Mooding Face Engine

Mode utama aplikasi ini adalah mesin kamera absensi. Aplikasi utama menyimpan master karyawan dan aturan absensi; proyek ini menjalankan kamera, liveness, pencocokan embedding, dan mengirim event absensi.

## Mode mesin

Buka `https://HOST/machine` pada perangkat kamera. Mode ini mempertahankan header Mooding, memperbesar kamera hingga hampir penuh layar, dan menyembunyikan akses Panel HRD. Route `/kiosk` tetap dipertahankan untuk kompatibilitas lokal selama migrasi.

## Kontrak integrasi aplikasi utama

Semua request ke engine memakai header `X-Biometric-Secret` dan HTTPS. Jangan kirim secret di URL atau kode frontend yang dapat dibaca publik.

### 1. Health check

```http
GET /api/face-engine/health
X-Biometric-Secret: <FACE_ENGINE_SECRET>
```

Output berisi status model, versi model, jumlah karyawan/vector yang sedang tercache, dan `gallery_version`.

### 2. Pendaftaran wajah

Pendaftaran dimulai dari aplikasi utama, bukan dari panel mesin. Kirim 3--5 foto pose `front`, `slight_left`, dan `slight_right` ke proxy berikut:

```http
POST /api/face-engine/api/v1/enroll
Content-Type: multipart/form-data
X-Biometric-Secret: <FACE_ENGINE_SECRET>

external_karyawan_id=7812
pose_label=front
images[]=@front-1.jpg
images[]=@front-2.jpg
images[]=@front-3.jpg
```

Engine memvalidasi satu wajah, kualitas, pose, blur, brightness, outlier, dan benturan identitas. Output mengandung `embeddings`, `prototypes`, `mean_embedding`, metadata kualitas, serta versi model. Aplikasi utama menyimpan hasil pendaftaran dan mengirim data gallery ke `/api/face-engine/api/v1/cache/sync`.

Embedding adalah vector float hasil model, bukan foto. Simpan sebagai JSON array atau binary terenkripsi di sisi server. Jangan menaruh embedding di localStorage atau mengirimkannya ke browser selain saat benar-benar diperlukan.

### 3. Sinkronisasi gallery

```http
POST /api/face-engine/api/v1/cache/sync
Content-Type: application/json
X-Biometric-Secret: <FACE_ENGINE_SECRET>

{
  "replace_all": true,
  "source_version": "employees-2026-12-11T10:00:00Z",
  "employees": [
    {
      "employee_id": 123,
      "external_karyawan_id": 7812,
      "company_id": 9,
      "id_karyawan": "KRY-000123",
      "nama_karyawan": "Nama Karyawan",
      "embeddings": [{"vector": [0.012, -0.031], "model_name": "buffalo_s"}]
    }
  ]
}
```

### 4. Pengenalan wajah

Kamera mengirim beberapa frame ke `/api/face-engine/api/v1/recognize`. Output engine berisi `decision`, `employee`, `confidence_score`, `liveness_passed`, `quality_metrics`, `top1_score`, `score_margin`, dan `attestation_token`. Hanya keputusan `VERIFIED` yang boleh diteruskan sebagai absensi.

### 5. Pengiriman event absensi

Aplikasi utama menerima hasil verified dan menyimpan aturan bisnisnya sendiri. Event dikirim ke:

```http
POST /api/integrations/face-attendance/events
X-Signature: <HMAC_SHA256>
Content-Type: application/json
```

Gunakan `idempotency_key` UUID yang sama saat retry. Server utama wajib menganggap key yang sama sebagai event yang sama agar jaringan retry tidak membuat absensi ganda. Tipe yang didukung: `clock_in`, `clock_out`, `break_start`, `break_end`, `overtime_start`, dan `overtime_end`.

## Pembagian kepemilikan data

| Data | Pemilik | Di engine |
|---|---|---|
| Master karyawan, NIK, cabang, shift | Aplikasi utama | Cache minimum untuk pencocokan |
| Foto pendaftaran | Aplikasi utama | Diproses sementara, tidak menjadi UI publik |
| Embedding/prototype | Aplikasi utama sebagai sumber | Cache gallery lokal terenkripsi |
| Aturan masuk/pulang dan payroll | Aplikasi utama | Tidak disimpan sebagai keputusan final |
| Hasil deteksi | Engine | Dikirim sebagai event |
| Absensi final dan laporan | Aplikasi utama | Tidak menjadi sumber kebenaran |

## Deployment VPS

Laravel menjadi proxy/API gateway, sedangkan `face-engine` berjalan sebagai service Python FastAPI pada port internal 8005. Reverse proxy hanya membuka Laravel melalui HTTPS. Set `BIOMETRIC_ENGINE_URL`, `BIOMETRIC_SHARED_SECRET`, `INTEGRATION_SECRET`, dan `APP_URL` melalui environment server. Jangan memakai secret default pada production.

## Tabel database

Tabel yang wajib untuk mode engine: `employees`, `face_embeddings`, `kiosk_locations`, `kiosk_devices`, `attendance_events`, `absensi_integration_receipts`, `system_settings`, dan tabel cache/jobs Laravel. `face_verification_attempts` dipakai untuk audit teknis.

### Fungsi tabel engine dan data dari aplikasi utama

| Tabel | Data yang dikirim dari aplikasi utama | Disimpan untuk |
|---|---|---|
| `employees` | `external_karyawan_id`, identitas ringkas, `company_id`, cabang/proyek, status aktif | Menghubungkan hasil wajah ke karyawan yang benar dan membatasi gallery per perusahaan/lokasi |
| `face_embeddings` | Hasil embedding/prototype dari proses enrollment, versi model, pose, skor kualitas | Pencocokan wajah lokal tanpa harus mengirim foto mentah pada setiap deteksi |
| `kiosk_locations` | ID lokasi, nama cabang/proyek, status aktif | Menentukan lokasi resmi perangkat dan validasi lintas lokasi |
| `kiosk_devices` | `device_id`, lokasi, token perangkat, status aktif | Mengidentifikasi kamera yang mengirim event dan mengamankan akses mesin |
| `attendance_events` | Hasil verifikasi, `employee_id`, waktu, tipe absensi, confidence, liveness, bukti foto opsional | Antrean event sebelum dikirim atau disinkronkan ke aplikasi utama |
| `absensi_integration_receipts` | `idempotency_key` dan hash payload event | Mencegah retry jaringan membuat absensi ganda |
| `face_verification_attempts` | Metadata proses deteksi: score, kualitas, liveness, alasan ditolak | Audit teknis dan pemeriksaan mengapa wajah diterima atau ditolak |
| `system_settings` | Secret/config internal yang memang diperlukan server | Menyimpan konfigurasi engine yang tidak boleh berada di frontend |

Aplikasi utama tetap menjadi sumber kebenaran untuk nama lengkap, NIK, shift, aturan masuk/pulang, payroll, laporan, dan status absensi final. Engine hanya menerima salinan minimum untuk pencocokan cepat, lalu mengirim hasil verifikasi kembali sebagai event. Jika data karyawan berubah atau dinonaktifkan, aplikasi utama harus mengirim sinkronisasi ulang agar cache `employees` dan `face_embeddings` ikut berubah.

Data foto pendaftaran diproses oleh Python untuk menghasilkan embedding. Foto mentah tidak perlu dikirim pada setiap absensi. Embedding yang tersimpan harus diperlakukan sebagai data biometrik sensitif, dibatasi aksesnya, dienkripsi saat transit, dan tidak dikirim ke browser atau pihak lain tanpa kebutuhan integrasi yang jelas.

Tabel panel HRD seperti `hrd_users`, `business_entities`, `shift_snapshots`, `attendance_button_configs`, dan `sync_logs` masih ada selama masa kompatibilitas route lama. Tabel tersebut boleh di-drop hanya setelah aplikasi utama mengambil alih sinkronisasi master dan route HRD/fallback sudah dinonaktifkan. Migration cleanup harus dijalankan pada database dummy atau setelah backup.

## Menjalankan lokal

```bash
composer run dev
python -m uvicorn app.main:app --app-dir face-engine --host 127.0.0.1 --port 8005
npm run build
```

Uji halaman mesin di `/machine`, lalu cek `/api/face-engine/health` dari server Laravel.

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
