# Balasan Handover Family: BE ke agent FE

Tanggal: 14 Des 2026. Menjawab "Handover Family: FE ke agent Backend" (9 Des 2026) per nomor §2 sampai §5.
Semua perubahan ada di branch `feat/family-handover`. Kontrak kripto yang baru ada di `docs/encryption.md` §9.2–§9.4,
aturan keanggotaan di `docs/family-membership.md`. Keputusan produk yang dipakai: admin terakhir diblokir saat leave,
nama anggota disegel ke family key, undangan berupa QR dinamis gaya TOTP yang membawa Family Secret Key.

## §2 Koreksi dokumentasi / kontrak

| # | Jawaban |
|---|---|
| 1 | Benar. OpenAPI `PUT /family/{id}` sekarang mencantumkan `key_version` (wajib), `409` dan `423`. Validasinya tetap di middleware `family.writable`. |
| 2 | Benar. `POST /wallet` (family), `PUT /wallet/{id}`, `POST`/`PUT`/`DELETE /transaction` kini mendokumentasikan `key_version`, `409`, `423`. |
| 3 | Diperbaiki: `docs/family-membership.md` tidak lagi menyebut `rotate-key`. |
| 4 | Kode memakai timezone aplikasi. Sekarang `expired_at_datetime` diformat ISO 8601 Asia/Jakarta (`+07:00`) seperti timestamp lain. `expired_at_timestamp` tetap sumber yang aman. |
| 5 | Diseragamkan: TTL Redis = yang diumumkan = 300 detik (`FamilyServiceImplement::INVITATION_TTL`), dan join menolak bila `now >= expires_at`. |
| 6 | Diperbaiki: `meta.total_page` berisi jumlah halaman. |
| 7 | Diperbaiki: `POST /family` menjawab HTTP `201`. |

## §3 Gap yang menghambat FE

| # | Diperbaiki / tetap |
|---|---|
| 1 | **Diperbaiki.** Daftar anggota (`GET /family/{id}`, `member`, `admin`) kini membawa `status`, `key_status` (`granted`/`pending`), dan `display_name` tersegel + `display_name_revision` (§9.4). Nama diatur lewat `PUT /family/{id}/profile`. `email` masih ada demi kompatibilitas, tapi isinya ciphertext server dan tidak berguna bagi FE; jangan dipakai. |
| 2 | **Diperbaiki.** Undangan berbasis waktu (§9.3): QR berganti tiap 30 detik, kode manual 8 karakter, `GET /family/invite/{id}/preview` dengan preview tersegel (nama family + pengundang, dibuka dengan kunci dari QR) dan `member_count`. |
| 3 | **Diperbaiki sebagian.** Admin `Active` terakhir tidak boleh leave selama masih ada anggota lain (`409` `last_admin`). `DELETE /family` tetap tidak ada. |
| 4 | **Diperbaiki.** `POST /family` dan join mengunci baris user (`FOR UPDATE`) selama pengecekan "satu family aktif". |
| 5 | **Diperbaiki.** `member-key` untuk anggota yang sudah memegang wrap dijawab `409` `already_granted`. Wrap hanya diganti lewat rotasi. |
| 6 | **Diperbaiki.** Item `GET /wallet` membawa `family_id`, `key_version` (null untuk personal), dan `role`. `?family_id=` kini hanya mengembalikan wallet family itu (dulu semua wallet); tanpa parameter hanya wallet personal. |
| 7 | **Tetap untuk tahap ini.** `GET /transaction` mode family ditunda ke tahap wallet/transaksi family. Untuk sementara, admin bisa membaca semua transaksi family hanya lewat manifest rotasi. |
| 8 | **Diperbaiki.** `family_keys.rotation_required_at` diisi saat anggota yang bisa membuka key dicabut atau keluar, tampil di `GET /family/{id}` dan `my-key`, dikosongkan saat commit rotasi (untuk family dengan Secret Key: hanya bila commit membawa `secret_change`). FE yang menagih rotasinya. |
| 9 | **Diperbaiki.** Join mengembalikan `{ id, family, role, public_key, key_version, key_status, has_secret_key, unseal_key? }`. `wrapped_private_key: null` dihapus dari respons join. |

## §4 Family Secret Key

Dibangun sebagai opsi C (§9.2). Ringkasnya: KEK = HKDF(Secret Key, salt = id family, `uangku-family-secret-v1`),
wrap kedua = AES-GCM dengan AAD `uangku-fsk-v1|family|key_version|secret_generation`, plus `secret_kek` (KEK yang
disegel ke family key) agar rotasi tidak perlu mengetik Secret Key. Endpoint: `GET secret-wrap`, `POST my-key`
(self-grant), `PUT secret` (ganti Secret Key), field tambahan di `POST /family` dan commit rotasi.

1. **Model ancaman.** Pemegang Secret Key yang sudah join bisa membuka family key tanpa admin, jadi safety number
   bukan lagi gerbang masuk. Saran: tetap tampilkan verifikasi safety number sebagai langkah yang dianjurkan. Library
   tetap menolak record dari signing key yang belum `verified`, jadi anggota baru melihat penulis yang belum
   terverifikasi sebagai "belum diverifikasi" dan datanya baru terbuka setelah verifikasi. Itu perilaku yang
   diinginkan, bukan bug.
2. **Rotasi dan revoke.** (a) `secret-wrap` hanya untuk anggota `Active`, diberi throttle (5/menit, 30/jam per user)
   dan tercatat di `family_audit_logs`. (b) Server hanya menyimpan dan menyajikan wrap untuk `key_version` terbaru,
   jadi tidak ada versi lama yang bisa diminta. (c) Penilaian risiko: karena Secret Key tidak dirotasi, anggota yang
   dicabut menyimpan rahasia yang membuka wrap versi baru; yang menghalanginya hanya server. Server yang dibobol bisa
   menyerahkan wrap baru ke mereka. Risiko ini diterima selama rotasi opsional. Penutupnya: rotasi dengan
   `secret_change: true`, yang mengganti family key dan Secret Key dalam satu commit. `PUT /family/{id}/secret` saja,
   atau terpisah dari rotasi, tidak cukup (`encryption.md` §9.2). Variasi "Secret Key per `key_version` di sisi turunan"
   tidak membantu, karena rahasia dasarnya tetap sama di tangan anggota yang dicabut.
3. **Brute force.** Secret Key ~135 bit; menebak secara offline tidak realistis. Unduhan dibatasi throttle dan
   hanya untuk anggota `Active`.
4. **Skema dan API.** Kolom `family_keys.secret_wrapped_private_key`, `secret_kek`, `secret_generation` (bukan tabel
   per versi, karena hanya versi terbaru yang disimpan, sama seperti wrap anggota). Validasi bentuk: `App\Rules\SealedBlob`
   (versi `0x02`, ukuran) dan `EnvelopeV3` untuk `secret_kek`. Join dan `my-key` membawa `has_secret_key`.
5. **Library.** Akan dikerjakan berikutnya: membuat Family Secret Key (pakai ulang `UangkuSecretKey`), KEK, wrap/unwrap,
   `secret_kek`, kripto undangan (§9.3), dan konteks display name, plus vektor uji lintas BE↔library.
6. **Pemulihan.** Secret Key hilang dan tidak ada admin: tidak bisa dipulihkan. Selama masih ada admin, admin bisa
   menggantinya (`PUT secret`). Saran produk: Family Kit diunduh seperti Emergency Kit.

## §5 Audit dari kode

1. **Route dan urutan middleware.** Semua route family memakai `auth:api` + `token.access`, lalu `family` (anggota
   `Active`), lalu `family-admin` bila perlu, lalu `throttle:*`, lalu `family.writable` (route `->middleware()` berjalan
   setelah middleware grup). Daftar lengkap: `php artisan route:list --path=api/family -v`. Celah yang ditemukan dan
   ditutup:
   - `POST /family/join` menjalankan kunci tulis berdasarkan `family_id` mentah. Orang luar bisa melihat `423` dan
     `key_version` family lain. Sekarang kunci tulis hanya berlaku untuk undangan yang sah (sumber `invitation`).
   - `POST /wallet` dengan `family_id` menjalankan kunci tulis sebelum cek keanggotaan. Sekarang bukan anggota `Active`
     → `403` lebih dulu (`family.writable:…,member`).
   - Leave oleh anggota biasa tetap membatalkan rotasi admin (`supersedes`). Ini disengaja: anggota yang keluar harus
     keluar juga dari rotasi, dan rotasi berikutnya tanpa mereka.
2. **Tabel.**
   - `family_members`: `user`, `family`, `role` (Owner/Admin/Member), `status` (Active/Revoked/Left), `display_name`,
     `display_name_revision`. Tidak ada unique (user, family); service memakai ulang baris lama saat rejoin.
   - `family_member_keys`: satu baris per (family, users), unique, cascade saat family/user dihapus, tanpa
     `key_version` (rotasi mengganti semuanya sekaligus).
   - `family_keys`: `public_key`, `key_version`, `rotation_required_at`, kolom Secret Key.
   - Transisi: revoke/leave → `Revoked`/`Left`, Admin turun ke Member, wrap dan nama dihapus, akses wallet family
     nonaktif. Rejoin: baris lama kembali `Active` sebagai Member, kecuali Owner kembali Owner. Key lama tidak kembali.
3. **Rotasi.** Revoke di tengah rotasi menghapus rotasi beserta record yang sudah di-stage (cascade) dalam transaksi
   yang sama. Commit adalah satu `DB::transaction`. `423` lepas saat abort, commit, atau kedaluwarsa (15 menit,
   diperpanjang setiap aktivitas admin pemulai). Baris yang kedaluwarsa dibersihkan saat start atau abort berikutnya.
4. **Nama family tanpa key.** Ya, lewat preview undangan tersegel (§9.3): klien menyegel nama family dan nama pengundang
   dengan kunci turunan `invite_secret` yang hanya ada di QR. Server tidak bisa membacanya.
5. **Nama tampilan.** Dibangun, disegel ke family key (§9.4). Tidak ada versi plaintext.
6. **Rate limit** (per user, plus per IP dan per jam):

   | Limiter | Route | Per user/menit | Per IP/menit | Per user/jam |
   |---|---|---|---|---|
   | `family-invite` | `POST /family/{id}/invite` | 10 | 30 | 60 |
   | `family-join` | `POST /family/join` | 10 | 30 | 60 |
   | `family-invite-preview` | `GET /family/invite/{id}/preview` | 30 | 60 | 300 |
   | `family-member-key` | `member-key`, `POST my-key`, `PUT secret` | 30 | 60 | 300 |
   | `family-secret-wrap` | `GET secret-wrap` | 5 | 20 | 30 |

7. **Pengaman.**
   - Dua undangan paralel: satu family hanya punya satu undangan hidup. Yang baru menggantikan yang lama.
   - Join dengan `invitation_id` salah: undangan tidak terpakai, dan id-nya UUID acak. Undangan berbasis waktu juga
     butuh kode; tebakan kode dibatasi 5 per undangan, lalu undangan terbakar.
   - `POST /family` konkuren: dikunci per user (lihat §3.4).
8. Lihat tabel §3 di atas.

## Bug tambahan yang ditemukan dan diperbaiki

- `GET /transaction` mengembalikan `revision: null` (kolom tidak di-select).
- `per_page` transaksi tanpa batas; sekarang maksimal 100.
- `sharesWorkspace` (dipakai `GET /user/{id}/keys`) mengabaikan status keanggotaan dan akses wallet nonaktif.
- `getMemberNotJoinWallet` memfilter `'active'` huruf kecil.

Catatan desain: undangan berbasis waktu memakai id pilihan klien (bagian dari AAD preview). Id itu dipesan dengan
`SET NX`, jadi admin family lain tidak bisa memakai id yang sama untuk mengarahkan QR family korban ke family-nya.
