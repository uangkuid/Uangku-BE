# Status Keanggotaan Family

Baris `family_members` tidak dihapus saat anggota dicabut atau keluar; hanya `status`-nya yang berubah (`Active`,
`Revoked`, `Left`). **Hanya status `Active` yang memberi hak apa pun.**

## Saat anggota dicabut atau keluar

`POST /family/{id}/member/{userId}/revoke` dan `POST /family/{id}/leave`:

- `status` menjadi `Revoked` atau `Left`.
- Role `Admin` turun menjadi `Member`. Role `Owner` tetap tersimpan sebagai catatan pemilik, tanpa hak selama tidak
  `Active`.
- Wrapped family key miliknya dihapus (rotasi key tetap disarankan, lihat `encryption.md` §9).
- Seluruh akses ke wallet family tersebut dinonaktifkan. Wallet personal dan wallet family lain tidak tersentuh.
- Undangan family yang sedang terbuka dibatalkan; admin perlu membuat yang baru (`POST /family/{id}/invite`), juga
  untuk orang lain yang belum sempat memakainya.

## Bergabung ulang

Anggota yang dicabut atau keluar boleh bergabung ke family mana pun atau membuat family baru. Batasnya hanya **satu
keanggotaan `Active` pada satu waktu**: selama masih punya satu, `POST /family/join` membalas
`You only can join one family` dan `POST /family` membalas `Users cannot create more than one family.`

- Bergabung (termasuk kembali) selalu memerlukan undangan yang berlaku.
- Kembali ke family lama: baris lama diaktifkan lagi sebagai `Member`, tidak dibuat baris baru. Pengecualian: owner
  yang keluar kembali sebagai `Owner`.
- Ke family lain: baris baru dibuat, baris lama tetap tersimpan dengan statusnya.
- Role admin, akses wallet, dan family key lama tidak pulih. `key_status` bernilai `pending` sampai admin memberi key
  (`POST /family/{id}/member-key`), dan wallet admin harus menambahkannya lagi ke tiap wallet.

## Akses wallet

Akses wallet berlaku bila `is_active`, dan untuk wallet family pemiliknya juga anggota `Active` family itu
(`WalletAccess::usable()`). Baris akses yang masih aktif milik anggota yang sudah tidak `Active` diabaikan. Ini
berlaku untuk:

- middleware `wallet`, `wallet-admin`, dan `transaction` (403; yang terakhir menjaga `POST /transaction` serta
  `PUT`/`DELETE /transaction/{id}`);
- daftar `GET /wallet`, `GET /wallet/{id}/member`, dan `GET /transaction`.

Akses yang dipulihkan lewat `POST /wallet/{id}/member` memakai role yang berlaku sekarang, bukan role lama.

## Penolakan (400)

| Endpoint                                  | Kondisi                                              | Pesan                                  |
|-------------------------------------------|------------------------------------------------------|----------------------------------------|
| `POST /wallet` dengan `family_id`         | pemanggil bukan admin/owner `Active`                 | `You don't have permission to create a wallet in this family` |
| `POST /family/{id}/admin`                 | target bukan anggota `Active`                        | `User is not a member of this family`  |
| `POST /family/{id}/member/{userId}/revoke` | target adalah owner                                 | `User is owner of this family`         |
| `POST /family/{id}/rotate-key`            | ada `member_keys[].user_id` yang bukan anggota `Active` (seluruh rotasi dibatalkan) | `User is not a member of this family` |
| `POST /wallet/{id}/member` (wallet family) | target bukan anggota `Active` family wallet tersebut | `User is not a member of this family`  |

`GET /family/{id}/admin`, `GET /family/{id}/pending-keys`, dan field `family` pada `GET /user` hanya memuat
keanggotaan `Active`.
