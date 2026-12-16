# acc/laravel-agent

Mengirim error, aktivitas (login/logout/gagal login + event kustom), statistik route per jam, dan heartbeat dari aplikasi Laravel 11–13 (PHP 8.2+) ke Apps Command Center.

## Pemasangan

Package ini privat dan dipasang langsung dari repository GitHub-nya, bukan dari Packagist. Tambahkan repository di `composer.json` aplikasi:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:kaizo-nakagawa/acc-laravel-agent.git" }
]
```

Lalu pasang. Untuk versi rilis, pakai tag (`^0.1`); untuk mengikuti `main`, pakai `dev-main`.

```bash
composer require acc/laravel-agent:^0.1
php artisan acc:install
```

Composer perlu akses baca ke repository itu. Di mesin developer, SSH key GitHub sudah cukup. Di server atau CI, pakai deploy key (SSH) atau token fine-grained read-only dengan `composer config --global github-oauth.github.com <token>`. Jangan menulis token di `composer.json` atau di repository aplikasi.

Isi `.env`. Tokennya dibuat di ACC: halaman aplikasi → Environment → ikon kunci (Token agent).

```dotenv
ACC_ENDPOINT=https://acc.example.co.id
ACC_TOKEN=acc_xxxxxxxx
ACC_RELEASE=${SOURCE_COMMIT}   # opsional: commit SHA atau tag yang dideploy
```

Scheduler harus berjalan (`schedule:run` lewat cron, atau `schedule:work`). Package mendaftarkan `acc:flush` setiap menit dan `acc:sync-config` setiap 30 detik. Cek koneksinya dengan:

```bash
php artisan acc:test
```

## Cara kerja

- Event ditulis ke spool di `storage/acc` (satu baris JSON per event, append dengan lock), jadi request tidak pernah menunggu jaringan.
- `acc:flush` mengirim spool dalam batch gzip (maks. 500 event per batch), menjumlahkan hit route per route per jam (histogram durasi), lalu mengirim heartbeat.
- Error dikirim langsung setelah response terkirim (`ACC_SEND_ERRORS_IMMEDIATELY`, default aktif). Jika gagal, error tetap menunggu di spool.
- Jika ACC mati, event tetap di spool dan dikirim ulang pada flush berikutnya. Batas spool diatur lewat `ACC_SPOOL_MAX_BYTES` (default 20 MB per file). Event yang melewati batas itu dibuang.
- Scrubbing: nilai dari key yang mengandung kata di `acc.scrub` (password, token, cookie, authorization, dll.) diganti `[filtered]`, baik di input, header, query string, maupun properti aktivitas. Stack trace dikirim tanpa argumen fungsi. ACC menjalankan scrubbing yang sama sekali lagi di server.

## Maintenance dan redirect

Maintenance mode dan redirect diatur dari ACC (halaman aplikasi → tab Kontrol, atau maintenance massal di halaman grup).

- `acc:sync-config` menarik config tiap 30 detik dengan `If-None-Match`, lalu menyimpannya di cache (`acc:config`). Perubahan di ACC berlaku dalam 30 detik, tanpa deploy ulang.
- Middleware global `ApplyControl` membaca config dari cache, sehingga request tidak pernah menunggu ACC. Jika ACC mati, pengaturan terakhir tetap berlaku.
- Maintenance mengembalikan 503 dengan header `Retry-After`, berupa halaman HTML, atau JSON `{"message": ...}` untuk request JSON. Untuk memakai tampilan sendiri, buat `resources/views/vendor/acc/maintenance.blade.php` (variabel `$message` dan `$retryAfter`).
- Redirect mengembalikan 302 atau 307 ke URL tujuan.
- Tim tetap bisa masuk lewat link bypass dari ACC (`?acc_bypass=…`). Link ini memasang cookie `acc_bypass` selama 12 jam, dan cookie itu juga melewati redirect.
- Path yang tidak boleh diblokir, misalnya health check, ditulis di `acc.control.except` sebagai pola `Request::is` (contoh `['up', 'api/health']`). Untuk mematikan fitur ini, set `ACC_CONTROL=false`.
- Cache harus dipakai bersama oleh semua proses aplikasi (database atau redis, bukan `array`), supaya config dari scheduler terbaca oleh web server.

## Event kustom

```php
use Acc\Agent\Facades\Acc;

Acc::activity('order.paid', ['order_id' => $order->id, 'amount' => $order->total]);
```

Nama event: huruf, angka, dan `._:-`, maksimal 100 karakter.

## Konfigurasi

Lihat `config/acc.php`. Opsi yang bisa dimatikan: `record.errors`, `record.auth`, `record.routes`, `control.enabled`. Agent bisa dimatikan seluruhnya dengan `ACC_ENABLED=false`.

## Rilis

Ubah `CHANGELOG.md`, pastikan `vendor/bin/phpunit` hijau dan CI lolos, lalu beri tag semver. Composer membaca versi dari tag, jadi `composer.json` tidak memakai field `version`.

```bash
git tag -a v0.1.0 -m "v0.1.0"
git push origin main v0.1.0
```

## Pengembangan

```bash
composer install
vendor/bin/phpunit
```

## Kontrak dengan ACC

Package ini berbicara dengan ACC hanya lewat API ingest (`POST /api/ingest/v1/batch`, `GET /api/ingest/v1/config`), yang dijelaskan di `docs/PLAN.md` bagian 6 pada repository ACC. Batas bucket histogram durasi (`Agent::DURATION_BUCKETS`) harus sama dengan `ingest.DurationBuckets` di ACC. ACC menolak event `route_agg` yang jumlah bucket-nya berbeda.
