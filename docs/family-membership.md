# Status Keanggotaan Family

Baris `family_members` tidak dihapus saat anggota dicabut atau keluar; hanya `status`-nya yang berubah (`Active`,
`Revoked`, `Left`). **Hanya status `Active` yang memberi hak apa pun.** Tidak ada status "pending": anggota `Active`
yang belum memegang wrap family key tampil dengan `key_status: pending`.

## Saat anggota dicabut atau keluar

`POST /family/{id}/member/{userId}/revoke` dan `POST /family/{id}/leave`:

- `status` menjadi `Revoked` atau `Left`.
- Role `Admin` turun menjadi `Member`. Role `Owner` tetap tersimpan sebagai catatan pemilik, tanpa hak selama tidak
  `Active`.
- Wrapped family key miliknya dan nama tersegelnya (`display_name`) dihapus.
- Bila ia bisa membuka family key (punya wrap, atau family punya Family Secret Key), `rotation_required_at` diisi
  sampai rotasi berikutnya di-commit; untuk family dengan Secret Key, sampai rotasi yang juga mengganti Secret Key
  (`encryption.md` §9.1).
- Seluruh akses ke wallet family tersebut dinonaktifkan. Wallet personal dan wallet family lain tidak tersentuh.
- Undangan family yang sedang terbuka dibatalkan; admin perlu membuat yang baru (`POST /family/{id}/invite`), juga
  untuk orang lain yang belum sempat memakainya.
- Rotasi yang sedang berjalan dibatalkan (`encryption.md` §9.1).

**Admin terakhir tidak boleh keluar.** `POST /family/{id}/leave` dijawab `409` dengan `data.reason = last_admin` bila
pemanggil adalah admin `Active` terakhir (Owner dihitung admin) dan masih ada anggota `Active` lain. Ia harus
menjadikan anggota lain admin dulu (`POST /family/{id}/admin`). Owner boleh keluar bila masih ada admin `Active` lain.
Anggota terakhir boleh keluar. Family tidak bisa dihapus (`DELETE /family` tidak ada).

## Bergabung ulang

Anggota yang dicabut atau keluar boleh bergabung ke family mana pun atau membuat family baru. Batasnya hanya **satu
keanggotaan `Active` pada satu waktu**: selama masih punya satu, `POST /family/join` membalas
`You only can join one family` dan `POST /family` membalas `Users cannot create more than one family.` Kedua route
mengunci baris user selama pengecekan, jadi dua permintaan paralel tidak bisa sama-sama lolos.

- Bergabung (termasuk kembali) selalu memerlukan undangan yang berlaku (`encryption.md` §9.3).
- Kembali ke family lama: baris lama diaktifkan lagi sebagai `Member`, tidak dibuat baris baru. Pengecualian: owner
  yang keluar kembali sebagai `Owner`.
- Ke family lain: baris baru dibuat, baris lama tetap tersimpan dengan statusnya.
- Role admin, akses wallet, dan family key lama tidak pulih. `key_status` bernilai `pending` sampai admin memberi key
  (`POST /family/{id}/member-key`) atau anggota membukanya sendiri dengan Family Secret Key (`POST /family/{id}/my-key`),
  dan wallet admin harus menambahkannya lagi ke tiap wallet.

## Akses wallet

Akses wallet berlaku bila `is_active`, dan untuk wallet family pemiliknya juga anggota `Active` family itu
(`WalletAccess::usable()`). Baris akses yang masih aktif milik anggota yang sudah tidak `Active` diabaikan. Ini
berlaku untuk:

- middleware `wallet`, `wallet-admin`, dan `transaction` (403; yang terakhir menjaga `POST /transaction` serta
  `PUT`/`DELETE /transaction/{id}`);
- middleware `transfer` (403), yang menjaga `/transaction/transfer`: akses ke **kedua** wallet wajib. Transfer yang salah
  satu wallet-nya tidak lagi bisa diakses karena itu tidak bisa diubah atau dihapus;
- daftar `GET /wallet`, `GET /wallet/{id}/member`, dan `GET /transaction`;
- pemeriksaan "berbagi workspace" di `GET /user/{id}/keys`.

Akses yang dipulihkan lewat `POST /wallet/{id}/member` memakai role yang berlaku sekarang, bukan role lama.

## Penolakan

| Endpoint                                  | Kondisi                                              | Jawaban                                |
|-------------------------------------------|------------------------------------------------------|----------------------------------------|
| `POST /wallet` dengan `family_id`         | pemanggil bukan anggota `Active` family itu           | `403` (sebelum kunci tulis)            |
| `POST /wallet` dengan `family_id`         | pemanggil bukan admin/owner `Active`                 | `400` `You don't have permission to create a wallet in this family` |
| `POST /family/{id}/admin`                 | target bukan anggota `Active`                        | `400` `User is not a member of this family` |
| `POST /family/{id}/member/{userId}/revoke` | target adalah owner                                 | `400` `User is owner of this family`   |
| `POST /family/{id}/leave`                 | admin `Active` terakhir, masih ada anggota lain      | `409` `data.reason = last_admin`       |
| `POST /family/{id}/member-key`            | target sudah memegang wrap                           | `409` `data.reason = already_granted`  |
| `POST /family/{id}/rotation/commit`       | ada `member_keys[].user_id` yang bukan anggota `Active` (seluruh rotasi dibatalkan) | `400` `User is not a member of this family` |
| `POST /wallet/{id}/member` (wallet family) | target bukan anggota `Active` family wallet tersebut | `400` `User is not a member of this family` |

`GET /family/{id}/admin`, `GET /family/{id}/pending-keys`, dan field `family` pada `GET /user` hanya memuat
keanggotaan `Active`.

## Jejak audit

`family_audit_logs` mencatat undangan, join, keluar, revoke, perubahan admin, pemberian key (oleh admin atau sendiri),
pengambilan wrap Secret Key, penggantian Secret Key, serta commit dan abort rotasi: id family, pelaku, target, IP, dan
metadata berupa id dan nomor versi saja. Isi tersegel tidak pernah dicatat.
