# Mooding Face Engine

Layanan **Python FastAPI** mandiri untuk pengenalan wajah (`InsightFace buffalo_s` + `OpenCV SFace`), pencarian vektor (`FAISS`), deteksi liveness & anti-spoofing, serta cache gallery SQLite lokal.

Seluruh frontend Kiosk (`/kiosk-absensi`), halaman HRD/Admin, database master karyawan, penyimpanan foto/embedding (`karyawan_face_embeddings`), dan pencatatan absensi final berada di aplikasi utama **Mooding (`Cashfllow-Kisha`)**. Proyek `absensi_mooding` murni berfungsi sebagai mesin biometrik.

---

## Arsitektur Integrasi dengan Mooding

```text
Browser Kiosk / HRD Mooding (/kiosk-absensi)
        |
        v  (HTTPS)
Laravel Backend Mooding (AbsensiGlobalController + FaceAttendanceTransport)
        |
        |  HTTPS (Production) / HTTP (Local)
        |  Header: X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
        v
Nginx Reverse Proxy (HTTPS :443)  --->  Uvicorn Face Engine (127.0.0.1:8005)
                                           ├── InsightFace (buffalo_s) + OpenCV SFace + YuNet
                                           └── FAISS Index + SQLite cache (./data/local_cache.sqlite3)
```

- Browser Kiosk **tidak** memanggil Face Engine secara langsung; seluruh request melewati backend Mooding (`FaceAttendanceTransport.php`).
- Di luar environment `local`/`testing`, Mooding **mewajibkan** `FACE_ATTENDANCE_ENGINE_URL` menggunakan protokol **`https://`** (divalidasi di `FaceAttendanceTransport::base()` dan `DispatchAttendanceWebhooks`).

---

## Tabel Sinkronisasi `.env` Production (Mooding <-> Face Engine)

Pastikan nilai antara `.env` di **VPS/Server Face Engine** (`absensi_mooding/face-engine/.env`) dan `.env` di **Server Mooding** (`Cashfllow-Kisha/.env`) **sinkron 100%**:

| Sisi Mooding (`Cashfllow-Kisha/.env`) | Sisi Face Engine (`face-engine/.env`) | Aturan Sinkronisasi |
|---|---|---|
| `FACE_ATTENDANCE_ENGINE_URL=https://face.domain-anda.com` | `APP_PORT=8005` (diproxy Nginx HTTPS `:443 -> 127.0.0.1:8005`) | Wajib `https://` saat `APP_ENV=production` di Mooding. Jangan pakai trailing slash dan jangan pakai IP tanpa SSL di production. |
| `FACE_ATTENDANCE_BIOMETRIC_SECRET=<secret-biometrik-32-karakter-atau-lebih>` | `BIOMETRIC_SHARED_SECRET=<secret-biometrik-32-karakter-atau-lebih>` | **Harus identik persis** dan panjang **minimal 32 karakter**. Dipakai untuk header `X-Biometric-Secret` dan tanda tangan HMAC `attestation_token`. |
| `FACE_ATTENDANCE_COMPANY_IDS=8` (atau `1,8` atau `*`) | - | Daftar ID company yang diizinkan memakai Face Attendance di Mooding (`*` untuk semua perusahaan). |
| `FACE_ATTENDANCE_INTEGRATION_KEY=<kunci-integrasi>` | - | Key non-kosong yang dibaca `config/face_attendance.php` di Mooding untuk `FaceAttendanceTransport::verify()` & command webhook. |
| `FACE_ATTENDANCE_INTEGRATION_SECRET=<secret-integrasi-32-karakter-atau-lebih>` | - | Secret HMAC integrasi Mooding, minimal **32 karakter** (isi dengan string acak berbeda dari biometric secret). |

---

## Panduan Setup Production: Server / VPS Face Engine (`absensi_mooding`)

### 1. Siapkan Runtime & Dependency Python

Jalankan di dalam folder `face-engine/` pada VPS (Ubuntu/Debian Linux dengan Python 3.11):

```bash
cd /var/www/absensi_mooding/face-engine
python3.11 -m venv .venv
source .venv/bin/activate
pip install --upgrade pip
pip install -r requirements.txt
```

### 2. Pastikan File Model `.onnx` & Folder Cache SQLite Tersedia

File `.onnx` dan database SQLite lokal tidak masuk ke Git (`.gitignore`). Pastikan struktur berikut ada di VPS:

```text
face-engine/
├── data/                         # Harus writable oleh user service (menampung local_cache.sqlite3)
└── models/
    ├── face_detection_yunet_2023mar.onnx
    ├── face_recognition_sface_2021dec.onnx
    └── models/
        └── buffalo_s/
            ├── 1k3d68.onnx
            ├── 2d106det.onnx
            ├── det_500m.onnx
            ├── genderage.onnx
            └── w600k_mbf.onnx
```

### 3. Buat File `face-engine/.env` Production

Salin dari template lalu sesuaikan:

```bash
cp .env.example .env
```

Isi `face-engine/.env` untuk production:

```ini
APP_NAME=FaceEngine
APP_ENV=production
APP_PORT=8005
CORS_ORIGINS=https://mooding.domain-anda.com
MODEL_NAME=buffalo_s
MODELS_DIR=./models
DATABASE_PATH=./data/local_cache.sqlite3
SIMILARITY_THRESHOLD=0.50
AMBIGUITY_MARGIN=0.08
ENABLE_LIVENESS=true
ENABLE_PASSIVE_ANTI_SPOOF=true
PASSIVE_SPOOF_THRESHOLD=0.55
BIOMETRIC_SHARED_SECRET=GANTI_DENGAN_RANDOM_SECRET_MINIMAL_32_KARAKTER
```

Tips generate secret 64 karakter hex yang aman di Linux:

```bash
openssl rand -hex 32
```

### 4. Buat Service `systemd` (Bind ke Localhost `127.0.0.1:8005`)

Buat `/etc/systemd/system/mooding-face-engine.service` agar engine berjalan otomatis sebagai daemon dan selalu memakai working directory `face-engine/`:

```ini
[Unit]
Description=Mooding Python Face Engine
After=network.target

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/absensi_mooding/face-engine
ExecStart=/var/www/absensi_mooding/face-engine/.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8005
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

Aktifkan dan jalankan service:

```bash
chown -R www-data:www-data /var/www/absensi_mooding/face-engine/data
systemctl daemon-reload
systemctl enable --now mooding-face-engine
systemctl status mooding-face-engine
```

### 5. Pasang Nginx Reverse Proxy HTTPS

Karena Mooding production mewajibkan `https://`, teruskan domain Face Engine melalui Nginx ke `127.0.0.1:8005` dan biarkan port `8005` tertutup dari akses internet publik:

```nginx
server {
    listen 443 ssl http2;
    server_name face.domain-anda.com;

    ssl_certificate /etc/letsencrypt/live/face.domain-anda.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/face.domain-anda.com/privkey.pem;

    client_max_body_size 20M;

    location / {
        proxy_pass http://127.0.0.1:8005;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_connect_timeout 10s;
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
    }
}
```

- `client_max_body_size 20M`: menampung upload foto saat `/api/v1/enroll` dan `/api/v1/recognize`.
- `proxy_read_timeout 120s`: mencegah timeout saat Mooding mengirim `POST /api/v1/cache/sync` berkapasitas besar (timeout HTTP client di Mooding adalah `90s`).

---

## Panduan Setup Production: Server Mooding (`Cashfllow-Kisha`)

### 1. Tambahkan / Perbarui Variabel di `.env` Mooding

Tambahkan baris berikut ke `.env` server production Mooding:

```ini
FACE_ATTENDANCE_ENGINE_URL=https://face.domain-anda.com
FACE_ATTENDANCE_BIOMETRIC_SECRET=GANTI_HARUS_SAMA_PERSIS_DENGAN_BIOMETRIC_SHARED_SECRET_DI_VPS
FACE_ATTENDANCE_INTEGRATION_KEY=mooding-prod
FACE_ATTENDANCE_INTEGRATION_SECRET=GANTI_DENGAN_RANDOM_SECRET_LAIN_MINIMAL_32_KARAKTER
FACE_ATTENDANCE_COMPANY_IDS=8
```

Catatan penting:
- `FACE_ATTENDANCE_ENGINE_URL`: isi URL HTTPS domain/subdomain VPS Face Engine (atau `http://127.0.0.1:8005` hanya jika masih `APP_ENV=local`).
- `FACE_ATTENDANCE_BIOMETRIC_SECRET`: **wajib sama persis** dengan `BIOMETRIC_SHARED_SECRET` di `face-engine/.env`, minimal 32 karakter.
- `FACE_ATTENDANCE_COMPANY_IDS`: isi daftar ID perusahaan (contoh `8` atau `1,2,8`), atau `*` jika ingin mengizinkan seluruh perusahaan yang terdaftar di tabel `companies`.
- `FACE_ATTENDANCE_INTEGRATION_KEY` & `FACE_ATTENDANCE_INTEGRATION_SECRET`: dibaca oleh `config/face_attendance.php`, `FaceAttendanceTransport::verify()`, dan `attendance:dispatch-webhooks`. Catatan: pada mode Python standalone ini, `face-engine` tidak melayani endpoint webhook `/api/integrations/face-attendance/master-changed`; sinkronisasi karyawan ke engine dijalankan langsung oleh Mooding melalui `POST /api/v1/cache/sync`.

### 2. Clear & Rebuild Cache + Frontend Asset di Server Mooding

Setiap kali mengubah `.env` atau memperbarui kode Mooding, jalankan di root `Cashfllow-Kisha`:

```bash
php artisan config:clear
php artisan config:cache
npm ci
NODE_OPTIONS="--max-old-space-size=4096" npm run build
```

Pastikan juga folder model detektor browser tersedia di `public/models/`:
- `public/models/tiny_face_detector_model-weights_manifest.json`
- `public/models/tiny_face_detector_model.bin`

File tersebut dimuat oleh browser dari `/models` saat halaman `/kiosk-absensi` dibuka (`biometricEngine.js`).

---

## Menjalankan Lokal (Windows)

Untuk development lokal di Windows, jalankan langsung file di root proyek:

```bat
run.bat
```

Script `run.bat` otomatis berpindah ke `face-engine/`, memakai `.venv\Scripts\python.exe` jika tersedia, lalu menjalankan `uvicorn app.main:app --host 127.0.0.1 --port 8005`.

> **Penting:** Selalu jalankan `uvicorn` dengan working directory di dalam `face-engine/` agar `face-engine/.env`, `./models`, dan `./data/local_cache.sqlite3` termuat dengan benar.

---

## Checklist Verifikasi Pasca-Deploy

1. **Cek Health Engine langsung di VPS / via Domain HTTPS**:
   ```bash
   curl -s https://face.domain-anda.com/health
   ```
   Pastikan respon mengandung `"status":"ok"`, `"model_loaded":true`, `"second_model_loaded":true`, `"vector_backend":"faiss"`.
2. **Cek Koneksi dari Backend Mooding**:
   Login ke Mooding lalu buka menu **Absensi Global** atau cek endpoint `/api/absensi-global/health`. Pastikan status terhubung (`connected: true`).
3. **Sinkronisasi Gallery Karyawan**:
   Buka `/kiosk-absensi` (Mooding otomatis memicu `POST /api/v1/cache/sync` jika `cached_employees == 0`), atau jalankan sinkronisasi gallery dari dashboard Mooding (`POST /api/absensi-global/gallery-sync`).
4. **Uji Enrollment & Scan Kiosk**:
   Daftarkan 3 pose wajah (`front`, `slight_left`, `slight_right`) untuk satu karyawan di Mooding, pastikan status tersimpan & ter-sync, lalu uji pemindaian 1 foto di `/kiosk-absensi`.

---

## Kontrak Endpoint API

Semua endpoint di bawah ini (kecuali `GET /health`) wajib mengirim header:

```http
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

### 1. Health Check

```http
GET /health
```

Mengembalikan status engine (`status`, `model_name`, `model_version`, `model_loaded`, `second_model_loaded`, `liveness_enabled`, `passive_anti_spoof_enabled`, `cached_employees`, `cached_vectors`, `cached_secondary_vectors`, `cached_prototypes`, `vector_backend`, `gallery_version`, `server_time`).

### 2. Sinkronisasi Gallery Karyawan

```http
POST /api/v1/cache/sync
Content-Type: application/json
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

Payload JSON:

```json
{
  "replace_all": true,
  "source_version": "gallery-version-hash",
  "similarity_threshold": 0.50,
  "ambiguity_margin": 0.08,
  "employees": [
    {
      "employee_id": 123,
      "external_karyawan_id": 123,
      "company_id": 8,
      "entitasshelter_id": null,
      "cabang_id": 1,
      "proyek_id": null,
      "id_karyawan": "EMP-123",
      "id_absensi": null,
      "nama_karyawan": "Nama Karyawan",
      "embeddings": [
        {
          "vector": [0.012, -0.031],
          "model_name": "buffalo_s",
          "pose_label": "front",
          "quality_score": 92.5
        }
      ]
    }
  ]
}
```

Mooding memvalidasi respons `status: "ok"`, `gallery_version`, dan `synced_employees` sama dengan jumlah data yang dikirim.

### 3. Pendaftaran Wajah (Enrollment)

```http
POST /api/v1/enroll
Content-Type: multipart/form-data
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

Form field: `external_karyawan_id` (int), `pose_label` (`"front"` | `"slight_left"` | `"slight_right"`), dan `images` (file gambar). Mengembalikan `embeddings`, `prototypes`, `mean_embedding`, opsional `secondary_*` (`sface`), dan `samples_metadata`.

### 4. Pengenalan Wajah (Kiosk Recognition)

```http
POST /api/v1/recognize
Content-Type: multipart/form-data
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

Form field: `frames` (file gambar), `company_id` (int), `allowed_company_ids` (JSON array / comma-separated), opsional `proyek_id`, `cabang_id`, `challenge_type` (kiosk Mooding mengirim `"FRONTAL"`). Mengembalikan `decision`, `employee`, skor kemiripan, metrik kualitas, `attestation_token`, dan `attestation_timestamp`.

### 5. Verifikasi Klaim 1:1 & Scan Collision (Opsional)

- `POST /api/v1/verify/claimed` (`frames[]`, `claimed_employee_id`)
- `GET /api/v1/gallery/collision-scan`

---

## Verifikasi `attestation_token` di Mooding

Saat `decision == "VERIFIED"`, engine menghasilkan token HMAC-SHA256:

```text
payload = "{employee_id}:{attestation_timestamp}:VERIFIED"
attestation_token = HMAC_SHA256(payload, BIOMETRIC_SHARED_SECRET)
```

Mooding memverifikasi token tersebut di `AbsensiGlobalController::kioskRecognize` menggunakan `FACE_ATTENDANCE_BIOMETRIC_SECRET` (selisih timestamp maksimal 60 detik, dan token hanya boleh dipakai satu kali via lock cache `kiosk-used:{token}`).

---

## Troubleshooting Cepat

1. **HTTP 401 `"Kunci akses biometrik tidak valid"` atau Mooding menampilkan `"Autentikasi Face Engine gagal"`**
   - `BIOMETRIC_SHARED_SECRET` di `face-engine/.env` berbeda dengan `FACE_ATTENDANCE_BIOMETRIC_SECRET` di `.env` Mooding, atau panjangnya kurang dari 32 karakter.
   - Jalankan `php artisan config:clear && php artisan config:cache` di Mooding setelah mengubah `.env`.
   - Pastikan engine dijalankan dari dalam folder `face-engine/` agar `.env` terbaca.
2. **Error `"HTTPS wajib digunakan."` atau `"URL Face Engine belum dikonfigurasi."` di Mooding**
   - `APP_ENV` Mooding bukan `local`/`testing`, sedangkan `FACE_ATTENDANCE_ENGINE_URL` masih memakai `http://`. Gunakan domain HTTPS melalui Nginx reverse proxy.
3. **`cached_employees: 0` setelah VPS restart**
   - Pastikan folder `face-engine/data/` writable oleh user service `systemd`, lalu buka `/kiosk-absensi` atau klik sync gallery di Mooding agar `POST /api/v1/cache/sync` mengisi ulang SQLite cache.
4. **Error `413 Request Entity Too Large` atau timeout saat enroll/sync**
   - Naikkan `client_max_body_size 20M;` dan `proxy_read_timeout 120s;` pada blok `server` Nginx Face Engine.
5. **Kamera Kiosk di browser gagal mendeteksi wajah (`tinyFaceDetector`)**
   - Pastikan `public/models/tiny_face_detector_model-weights_manifest.json` dan `public/models/tiny_face_detector_model.bin` ada dan dapat diakses melalui `https://mooding.domain-anda.com/models/...`.
