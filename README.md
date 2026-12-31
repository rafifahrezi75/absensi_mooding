# Mooding Face Engine

Layanan **Python FastAPI** mandiri untuk pengenalan wajah (`InsightFace buffalo_s` + `OpenCV SFace`), pencarian vektor (`FAISS`), deteksi liveness & anti-spoofing, serta cache gallery SQLite lokal.

Seluruh frontend Kiosk, halaman HRD/Admin, database master karyawan, penyimpanan foto/embedding (`karyawan_face_embeddings`), dan pencatatan absensi final berada di aplikasi utama **Mooding (`Cashfllow-Kisha`)**. Proyek `absensi_mooding` murni berfungsi sebagai mesin biometrik.

---

## Arsitektur Integrasi dengan Mooding

```text
Browser Kiosk / HRD Mooding
        |
        v
Laravel Backend Mooding (AbsensiGlobalController + FaceAttendanceTransport)
        |  HTTP/HTTPS + Header: X-Biometric-Secret
        v
Python Face Engine (app.main:app di port 8005)
   ├── InsightFace (buffalo_s) + OpenCV SFace + YuNet
   └── FAISS Index + SQLite cache (./data/local_cache.sqlite3)
```

- Browser Kiosk **tidak** memanggil Face Engine secara langsung; seluruh request melewati backend Mooding (`FaceAttendanceTransport.php`).
- Pada mode non-lokal (`APP_ENV` Mooding selain `local`/`testing`), Mooding mewajibkan `FACE_ATTENDANCE_ENGINE_URL` menggunakan **HTTPS** (misalnya via Nginx reverse proxy ke `http://127.0.0.1:8005`).

---

## Menjalankan Face Engine

### Windows (Lokal)

Jalankan launcher di root proyek:

```bat
run.bat
```

Script `run.bat` otomatis berpindah ke folder `face-engine/`, memakai `.venv\Scripts\python.exe` jika tersedia, lalu menjalankan:

```bat
uvicorn app.main:app --host 127.0.0.1 --port 8005
```

> **Penting:** Selalu jalankan `uvicorn` dengan working directory di dalam `face-engine/` (sudah otomatis ditangani `run.bat`) agar `face-engine/.env`, `./models`, dan `./data/local_cache.sqlite3` terbaca dengan benar.

### Manual / Linux VPS

```bash
cd face-engine
python3.11 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
uvicorn app.main:app --host 127.0.0.1 --port 8005
```

---

## Konfigurasi `.env` (Face Engine & Mooding)

Salin `face-engine/.env.example` menjadi `face-engine/.env`. Pastikan konfigurasi kedua aplikasi saling cocok:

| Variabel di `face-engine/.env` | Variabel di `.env` Mooding | Keterangan |
|---|---|---|
| `APP_PORT=8005` | `FACE_ATTENDANCE_ENGINE_URL=http://127.0.0.1:8005` | URL engine yang dipanggil backend Mooding (wajib `https://` di production). |
| `BIOMETRIC_SHARED_SECRET=<secret-min-32-karakter>` | `FACE_ATTENDANCE_BIOMETRIC_SECRET=<secret-yang-sama>` | Secret autentikasi header `X-Biometric-Secret` dan HMAC attestation. Wajib **minimal 32 karakter** dan identik di kedua aplikasi. |
| `CORS_ORIGINS=...` | - | Daftar origin CORS jika diakses lintas origin saat pengembangan. |
| `MODEL_NAME=buffalo_s` | - | Model utama pengenalan wajah. |
| `MODELS_DIR=./models` | - | Lokasi file ONNX model (`buffalo_s`, `face_detection_yunet_2023mar.onnx`, `face_recognition_sface_2021dec.onnx`). |
| `DATABASE_PATH=./data/local_cache.sqlite3` | - | File cache SQLite gallery lokal milik Face Engine. |
| `SIMILARITY_THRESHOLD=0.50` | - | Batas default kemiripan cosine (dapat di-override saat `/api/v1/cache/sync`). |
| `AMBIGUITY_MARGIN=0.08` | - | Selisih minimum skor top-1 vs top-2 agar tidak dianggap ambigu. |
| `ENABLE_LIVENESS=true` | - | Mengaktifkan validasi liveness di server. |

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

Mengembalikan status engine untuk dipantau Mooding (`/api/absensi-global/health` dan `kioskConfig`), termasuk:
- `status` (`"ok"`), `model_name`, `model_version`
- `model_loaded`, `second_model_loaded`
- `liveness_enabled`, `passive_anti_spoof_enabled`
- `cached_employees`, `cached_vectors`, `cached_secondary_vectors`, `cached_prototypes`
- `vector_backend` (`"faiss"`), `gallery_version`, `server_time`

> Jika `gallery_version` kosong atau `cached_employees == 0`, Mooding otomatis memicu sinkronisasi gallery saat kiosk dibuka.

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

Response memuat `status: "ok"`, `synced_employees`, `total_vectors`, `total_prototypes`, `high_risk_count`, dan `gallery_version`. Mooding memvalidasi `gallery_version` serta `synced_employees` sama dengan jumlah data yang dikirim.

### 3. Pendaftaran Wajah (Enrollment)

```http
POST /api/v1/enroll
Content-Type: multipart/form-data
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

Form field:
- `external_karyawan_id` (int, wajib)
- `pose_label` (string: `"front"`, `"slight_left"`, atau `"slight_right"`)
- `images` (file gambar, satu atau lebih)

Engine memvalidasi tepat satu wajah terdeteksi, kualitas frame (blur, brightness, ukuran wajah, pose), outlier embedding, serta benturan kemiripan dengan karyawan lain di cache. Response (`status: "enrolled"`) mengembalikan `embeddings`, `prototypes`, `mean_embedding`, opsional `secondary_*` (`sface`), dan `samples_metadata` untuk disimpan oleh Mooding ke tabel `karyawan_face_embeddings`.

### 4. Pengenalan Wajah (Kiosk Recognition)

```http
POST /api/v1/recognize
Content-Type: multipart/form-data
X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>
```

Form field:
- `frames` (file gambar frame kamera)
- `company_id` (int, wajib)
- `allowed_company_ids` (JSON array atau comma-separated ID perusahaan yang diizinkan)
- `proyek_id` (int, opsional)
- `cabang_id` (int, opsional)
- `challenge_type` (string, default `"BLINK"`; kiosk Mooding memakai `"FRONTAL"` untuk mode 1-foto)

Response utama:
- `decision`: hanya `"VERIFIED"` yang dianggap lolos verifikasi; nilai penolakan lain (`RETRY`, `QUALITY_REJECTED`, `SPOOF_REJECTED`, dll.) disertai `reject_reason` dan `message`.
- `employee`: ringkasan data karyawan (`employee_id`, `external_karyawan_id`, `company_id`, `proyek_id`, `cabang_id`, `id_karyawan`, `nama_karyawan`).
- `confidence_score`, `best_score`, `top1_score`, `top2_score`, `score_margin`, `liveness_passed`, `quality_metrics`.
- `attestation_token` & `attestation_timestamp` (hadir saat `decision == "VERIFIED"`).

### 5. Verifikasi Klaim 1:1 & Scan Collision (Opsional)

- `POST /api/v1/verify/claimed` (`frames[]`, `claimed_employee_id`) untuk pencocokan wajah 1:1 terhadap satu ID karyawan.
- `GET /api/v1/gallery/collision-scan` untuk memindai pasangan identitas yang memiliki kemiripan tinggi di cache.

---

## Verifikasi `attestation_token` di Mooding

Saat `decision == "VERIFIED"`, engine membuat token HMAC-SHA256 sebagai bukti verifikasi:

```text
payload = "{employee_id}:{attestation_timestamp}:VERIFIED"
attestation_token = HMAC_SHA256(payload, BIOMETRIC_SHARED_SECRET)
```

Sisi Mooding dapat memverifikasi token ini menggunakan `FACE_ATTENDANCE_BIOMETRIC_SECRET` sebelum mencatat absensi final.

---

## Troubleshooting Cepat

1. **HTTP 401 `"Kunci akses biometrik tidak valid"` atau Mooding error `"Autentikasi Face Engine gagal"`**
   - Pastikan `BIOMETRIC_SHARED_SECRET` di `face-engine/.env` sama persis dengan `FACE_ATTENDANCE_BIOMETRIC_SECRET` di `.env` Mooding (minimal 32 karakter).
   - Pastikan engine dijalankan lewat `run.bat` atau dari dalam folder `face-engine/` supaya `.env` terbaca.
2. **`cached_employees: 0` setelah restart**
   - Cek apakah `DATABASE_PATH=./data/local_cache.sqlite3` bisa ditulis, lalu klik tombol sinkronisasi / muat ulang halaman Kiosk di Mooding agar Mooding memanggil `POST /api/v1/cache/sync`.
3. **Mooding gagal koneksi di server staging/production**
   - Pastikan `FACE_ATTENDANCE_ENGINE_URL` memakai `https://` jika `APP_ENV` Mooding bukan `local` atau `testing`.
4. **Module error saat menjalankan Python**
   - Pastikan dependency di `face-engine/requirements.txt` terpasang pada environment Python 3.11 (`face-engine/.venv`).
