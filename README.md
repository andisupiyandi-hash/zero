# Zero

Arsip dokumen program studi dan simulasi akreditasi LAMSPAK. Tampilan: TanStack Start (mode SPA). API: PHP 8.1+. Data: MySQL/MariaDB.

- `rilis/zero-1.6.0.zip` adalah paket siap unggah. Panduannya ada di `release/PANDUAN.md` dan ikut di dalam zip.
- `jalankan-di-laptop.cmd` menjalankan Zero di laptop ini.

| Perintah          | Kegunaan                                                                 |
| ----------------- | ------------------------------------------------------------------------ |
| `bun install`     | Memasang pustaka                                                         |
| `bun run dev`     | Tampilan dengan muat ulang otomatis (API PHP harus menyala di port 8080) |
| `bun run package` | Membuat zip baru di `rilis/`                                             |
| `bun test`        | Uji hitungan skor, tabel, dan API                                        |
| `bun run e2e`     | Uji zip rilis lewat browser dengan agent-browser                         |
| `bun run check`   | Ultracite (Biome)                                                        |

Data instrumen ada di `src/data`: `rubric.json` (teks matriks resmi), `indicators.ts` (judul, bobot, CRAM, daftar bukti), `tables.ts` (tabel FED). Rumus skor ada di `src/lib/scoring.ts`. Warna gradient ada di baris awal `src/styles.css`.
