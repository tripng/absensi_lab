API app_token — POST /api/auth/token (username "api")
1. Tujuan
Menyediakan endpoint publik POST /api/auth/token yang mengeluarkan Sanctum Bearer token untuk aplikasi eksternal, setelah kredensial username: "api" dan password: "apiMAN1kota" divalidasi. Ini menggantikan kebutuhan provision token manual via php artisan api:token: aplikasi scanner/sumber data cukup login sekali, lalu memakai token untuk semua endpoint auth:sanctum yang sudah ada (/api/log-akses/batch, /api/data/*, dan store API). Tidak ada dependency baru; tidak ada perubahan skema — token tetap disimpan di tabel personal_access_tokens yang sudah ada (Sanctum).
2. Keputusan yang dikunci
    1. Endpoint & kontrak: POST /api/auth/token, publik (tanpa middleware auth), meniru posisi /log-akses/health di grup api. Payload {"username","password"}, respons sukses 200 {"token": "<plainToken>", "token_type": "Bearer"}. Kredensial salah → 401 JSON (bukan 422), payload tidak lengkap → 422.
    2. Kredensial tidak di-hardcode di source. Nilai "api" / "apiMAN1kota" ditulis di .env (APP_API_USERNAME, APP_API_PASSWORD) dan dibaca lewat config/services.php (key baru di array absensi_api). Password plaintext tidak pernah ditulis di kontrol versi (kredensial sudah pernah muncul di chat — dianggap masalah ops, bukan cakupan ini).
    3. Perbandingan constant-time: username memakai hash_equals terhadap config; password tidak dipakai hash (kredensial bukan pengguna tabel users), hanya dibandingkan string dari config. Aman untuk kasus hourly-rate ingest; brute-force dicekem throttle.
    4. Token diikat ke service user khusus api@absensi_lab.test — pola CreateApiToken: User::where('email', ...)->first() dan buat User baru bila belum ada (nama "API Service"). Ini satu-satunya cara tanpa mengubah skema, karena Sanctum token wajib punya pemilik User.
    5. Throttle 5:1 (5 request/menit per IP) pada endpoint ini saja — menekan brute-force password.
    6. Token non-expiring (default Sanctum), konsisten dengan token yang dibuat api:token sampai sekarang. Pertimbangan expiry/rotasi ditunda (lihat Pertanyaan terbuka #3).
    7. openapi.yaml ikut diupdate di commit yang sama dengan route — guard OpenApiDocsTest memaksa sinkronisasi spec ↔ route.
3. File yang boleh diubah / dibuat
Aksi	File
buat	app/Http/Controllers/Api/AuthTokenController.php
buat	app/Http/Requests/IssueAppTokenRequest.php — validasi payload + match kredensial vs config
ubah	routes/api.php — 1 route POST /api/auth/token + throttle:5,1
ubah	config/services.php — array absensi_api (username/password dari env)
ubah	.env (mesin lokal — tambah 2 key kredensial). .env.example TIDAK diubah.
buat	tests/Feature/Api/AuthTokenTest.php
ubah	resources/docs/openapi.yaml — path /api/auth/token + contoh
ubah	plan.md (root) — checklist progres saat implementasi

4. File yang TIDAK boleh diubah
    • composer.json, package.json (aturan keras AGENT.md)
    • Seluruh database/migrations/**, database/seeders/**, app/Models/**
    • routes/auth.php dan seluruh app/Http/Controllers/Auth/* (Breeze web auth) — endpoint ini jalur terpisah untuk mesin, bukan login manusia
    • app/Console/Commands/CreateApiToken.php — tetap ada sebagai jalur fallback admin
    • Controller/test yang sudah ada (LogAksesController, DataApiController, OpenApiDocsTest, dst.)
    • resources/js/**, .env.example, strapi/**, public/build/**
5. Tugas atomik (masing-masing satu commit, maks 6)
    [x] 1. feat(api): POST /api/auth/token — config + IssueAppTokenRequest + AuthTokenController + route (throttle:5,1) + entri minimal /api/auth/token di openapi.yaml (guard tetap hijau).
    [x] 2. test(api): AuthTokenTest — cakup: kredensial benar → token + token_type; token hasil dipakai Bearer pada GET /api/data/kelas → 200; password salah → 401; username salah → 401; payload kosong → 422; throttle → 429 pada request ke-6 dalam 1 menit; service user auto-create sekali (idempotent).
    [x] 3. docs(api): versi & contoh — bump info.version → 1.2.0, tag baru ("Auth"), contoh request/response /api/auth/token (password tidak ditulis literal di contoh — pakai placeholder).
    [x] 4. docs(plan): tutup checklist — centang progres di plan.md root + catatan bahwa .env mesin sudah diisi 2 key kredensial.
6. Tugas verifikasi (perintah persis)
# 1. Style
./vendor/bin/pint --test app/Http/Controllers/Api/AuthTokenController.php \
  app/Http/Requests/IssueAppTokenRequest.php tests/Feature/Api/AuthTokenTest.php

# 2. Test fitur + guard spec↔route
php artisan test --filter=AuthTokenTest
php artisan test --filter=OpenApiDocsTest

# 3. Suite penuh (baseline: 51 test / 261 assertions tetap hijau)
php artisan test

# 4. End-to-end manual
php artisan serve
grep -q '^APP_API_USERNAME=' .env || printf '\nAPP_API_USERNAME="api"\nAPP_API_PASSWORD="apiMAN1kota"\n' >> .env
php artisan config:clear

# 4a. Kredensial benar → token
RESP=$(curl -s -X POST http://127.0.0.1:8000/api/auth/token \
  -H "Content-Type: application/json" \
  -d '{"username":"api","password":"apiMAN1kota"}')
echo "$RESP"   # wajib berisi "token" dan "token_type":"Bearer"
TOKEN=$(echo "$RESP" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')

# 4b. Token langsung terpakai di endpoint sanctum existing → 200
curl -s http://127.0.0.1:8000/api/data/kelas -H "Authorization: Bearer $TOKEN" | head -c 200
echo

# 4c. Password salah → 401; request ke-6 dalam sekejap → 429
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://127.0.0.1:8000/api/auth/token \
  -H "Content-Type: application/json" -d '{"username":"api","password":"salah"}'

# 5. Token tercatat milik service user via tinker
php artisan tinker --execute="echo App\Models\User::where('email','api@absensi_lab.test')->count().' user / '.App\Models\User::where('email','api@absensi_lab.test')->first()->tokens()->count().' token';"
7. Di luar cakupan
    • Sistem login manusia (Breeze/session) dan integrasi keduanya
    • Lebih dari satu kredensial / multi-client / per-app token name
    • Expiry & rotasi token otomatis (diputus non-expiring dulu; lihat pertanyaan terbuka)
    • Endpoint store dari plan sebelumnya (/api/kelas, /api/siswa, /api/student-enrollments) — plan terpisah
    • Frontend React, strapi/**, perubahan skema/migration/dependency apa pun
    • Mengubah api:token command atau menghapusnya
8. Pertanyaan terbuka (jangan ditebak)
    1. Kredensial api/apiMAN1kota: final untuk produksi atau placeholder? Kedua nilai sudah pernah lewat chat — anggap sudah terpapar; perlu kebijakan rotasi (kapan)? Sementara ini hanya butuh mekanisme ganti di .env.
    2. Benarkah memakai satu pasang kredensial tunggal yang diikat ke satu service user (api@absensi_lab.test)?
    3. Token non-expiring (Keputusan #6) — ada TTL yang diinginkan, mis. 1 tahun?
    4. Tabel users tidak punya kolom username (hanya email) — konfirmasi bahwa pendekatan kredensial berbasis config seperti ini boleh, ataukah "username" harus tetap diikat ke sebuah baris users tertentu?
    5. Throttle 5/menit cukup untuk pola pemakaian scanner app?

9. Catatan hasil verifikasi
    Status: selesai (2026-11-09).

    Commit:
    - b90218b — feat(api): POST /api/auth/token
    - 9d728cd — test(api): AuthTokenTest
    - fe66068 — docs(api): add Auth tag and token examples

    Verifikasi:
    - ./vendor/bin/pint --test pada controller, request, dan test → passed.
    - php artisan test --filter=AuthTokenTest → 6 passed (27 assertions).
    - php artisan test --filter=OpenApiDocsTest → 3 passed (50 assertions).
    - php artisan test → 112 passed (718 assertions).
    - Uji e2e manual: kredensial benar → 200 + token_type Bearer; token dipakai ke GET /api/data/kelas → 200; password salah → 401; username salah → 401; payload kosong → 422 JSON; request ke-6 dalam satu menit → 429. Service user api@absensi_lab.test tercatat 1 user / 1 token. Token tidak ditampilkan di laporan.
    - .env mesin lokal sudah diisi 2 key kredensial: APP_API_USERNAME dan APP_API_PASSWORD. File .env tidak di-track Git dan .env.example tidak diubah.
    - OpenAPI: info.version 1.2.0 (sudah dicapai pada issue sebelumnya), tag Auth, contoh request/response /api/auth/token dengan placeholder password.
    - Tidak ada dependency baru, perubahan skema/migration, atau perubahan pada api:token command.
