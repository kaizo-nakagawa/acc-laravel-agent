# Changelog

## Unreleased

- Fitur redirect dari ACC dihapus. `ApplyControl` sekarang hanya menjalankan maintenance mode; pengaturan `redirect` di config ACC diabaikan.
- Repository sekarang publik: README memakai URL HTTPS dan tidak lagi membahas akses privat.
- Lisensi diganti dari proprietary ke MIT.

## 0.1.0

Rilis pertama.

- Ingest error (dengan scrubbing dan stack trace tanpa argumen), aktivitas (login, logout, gagal login, event kustom), statistik route per jam (histogram durasi), dan heartbeat.
- Spool di disk dengan batas ukuran; event tetap aman saat ACC mati dan dikirim ulang. Batas ukuran juga berlaku untuk event yang menunggu retry.
- Maintenance mode dan redirect dari ACC lewat `acc:sync-config` (tiap 30 detik) dan middleware `ApplyControl`, dengan link bypass untuk tim.
- Perintah `acc:install`, `acc:test`, `acc:flush`, `acc:sync-config`.
- Mendukung Laravel 11–13 dan PHP 8.2+.
