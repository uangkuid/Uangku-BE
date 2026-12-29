# Orata Zero-Knowledge Encryption — Technical Specification

**Status:** Shipped on `main` — this document reflects the current backend contract, not a proposal
**Audience:** Backend (Laravel), Client KMP (Android/iOS), Client Web (Vue JS), Security reviewer

---

## Glosarium (Istilah Teknis untuk Awam)

Dokumen ini penuh istilah kriptografi. Kalau baru pertama kali baca, mulai dari sini dulu sebelum masuk ke bagian teknis.

| Istilah | Penjelasan Awam |
|---|---|
| **Zero-Knowledge (ZK)** | Desain sistem di mana pihak server **secara fisik tidak bisa** membaca data kamu, walau mau — karena kuncinya memang tidak pernah dipegang server. Bukan sekadar janji "kami tidak akan mengintip", tapi memang tidak mungkin. |
| **End-to-End Encryption (E2EE)** | Data dikunci di device kamu, dan hanya bisa dibuka lagi di device tujuan. Semua yang di tengah — termasuk server Orata — cuma meneruskan data yang terkunci, tanpa bisa membacanya. |
| **Plaintext vs Ciphertext** | *Plaintext* = data asli yang bisa dibaca (mis. "Rp500.000"). *Ciphertext* = versi acak/terkunci dari data itu setelah dienkripsi — kelihatannya seperti karakter acak tak bermakna. |
| **Encryption key (kunci enkripsi)** | Ibarat kunci fisik untuk gembok — deretan data rahasia yang dipakai untuk mengunci (enkripsi) dan membuka (dekripsi) data. |
| **Password vs Secret Key** | *Password* = yang diketik user saat login, seperti biasa. *Secret Key* (`ORATA-XXXX...`, atau `UANGKU-XXXX...` kalau dibuat sebelum rebrand) = kode acak panjang yang digenerate otomatis saat daftar, semacam "kode cadangan" yang **wajib disimpan sendiri** — hilang salah satu dari keduanya, data tidak bisa dibuka lagi. |
| **2SKD (Two-Secret-Key Derivation)** | Proses menggabungkan password + Secret Key jadi satu kunci enkripsi yang sesungguhnya. Analoginya seperti brankas bank yang butuh **dua kunci berbeda** dari dua pihak sebelum bisa dibuka — satu saja tidak cukup. |
| **Salt** | Data acak tambahan yang dicampur ke password sebelum diproses, supaya dua orang dengan password sama tetap menghasilkan kunci yang berbeda. Mencegah penyerang memakai tabel hasil hitung-hitungan siap pakai (*rainbow table*). |
| **PBKDF2 ("password stretching")** | Algoritma yang **sengaja dibuat lambat** saat mengubah password jadi kunci enkripsi (diulang 600.000 kali). Tujuannya: kalau data bocor, penyerang butuh waktu sangat lama untuk mencoba menebak-nebak password. |
| **HKDF** | Cara mengambil satu kunci rahasia dan "mencabangkannya" secara aman jadi beberapa kunci turunan dengan fungsi berbeda-beda, tanpa kunci-kunci itu saling bocor satu sama lain. |
| **AES-256-GCM** | Algoritma enkripsi simetris (kunci yang sama dipakai untuk mengunci maupun membuka) yang juga otomatis mendeteksi kalau ciphertext-nya diutak-atik/dirusak orang lain. |
| **RSA-OAEP** | Algoritma enkripsi asimetris — pakai **sepasang kunci berbeda**: public key untuk mengunci, private key (pasangannya) untuk membuka. |
| **Public key vs Private key** | *Public key* ibarat lubang kotak surat — siapa saja boleh tahu dan memasukkan surat (mengenkripsi data untukmu). *Private key* ibarat kunci rumahmu untuk membuka kotak surat itu dan membaca isinya (dekripsi) — hanya kamu yang boleh punya. |
| **IV (Initialization Vector)** | "Bumbu acak" tambahan yang dipakai setiap kali proses enkripsi berjalan, supaya data yang sama dienkripsi dua kali tetap menghasilkan ciphertext yang kelihatan berbeda. |
| **Bcrypt / hashing** | Proses pengacakan **satu arah** — tidak bisa dibalik ke bentuk asli, hanya bisa dicocokkan ("apakah input ini menghasilkan hash yang sama?"). Dipakai untuk menyimpan bukti login/PIN tanpa menyimpan nilai aslinya. |
| **HMAC** | Cara membuat "sidik jari" dari sebuah data memakai kunci rahasia. Dipakai untuk verifikasi data, atau untuk membuat indeks pencarian tanpa membocorkan data aslinya (lihat *Blind Index*). |
| **Blind Index** | "Sidik jari" dari data terenkripsi (mis. email) yang dipakai server untuk mencari data yang cocok di database — tanpa server pernah tahu isi aslinya. |
| **unlockKey** | Kunci utama yang hanya bisa dihasilkan kalau kamu tahu password **DAN** Secret Key sekaligus. Dipakai membuka private key kamu, dan **tidak pernah** dikirim ke server. |
| **authKey** | "Bukti" turunan dari unlockKey yang dikirim ke server saat login. Server bisa mengecek bukti ini valid atau tidak, tanpa pernah tahu bahan-bahan yang dipakai membuatnya. |
| **wrapped_private_key** | Private key kamu, tapi dalam kondisi terkunci/terenkripsi — aman disimpan di server karena tanpa unlockKey, data ini tidak berguna sama sekali. |
| **Hybrid encryption** | Gabungan dua teknik: enkripsi simetris yang cepat untuk mengunci data sebenarnya, plus enkripsi asimetris untuk mengunci kunci simetris tadi dengan aman. |
| **CSPRNG** | Generator angka acak yang kualitasnya cukup aman untuk kebutuhan kriptografi (bukan "acak" biasa yang bisa ditebak polanya). |
| **Threat model** | Daftar "kita melindungi dari siapa/apa saja" yang jadi dasar keputusan desain keamanan sistem. |
| **User enumeration** | Teknik penyerang mencoba menebak/memastikan email mana saja yang sudah terdaftar di sistem, biasanya lewat respons server yang berbeda-beda. Makanya endpoint `/auth/salt` sengaja memberi jawaban "seolah-olah normal" walau emailnya tidak terdaftar. |
| **Key rotation** | Mengganti kunci enkripsi lama dengan yang baru secara berkala, atau setelah ada indikasi kunci lama bocor. |
| **OTP (One-Time Password)** | Kode sekali pakai (biasanya dikirim ke email) untuk memastikan kamu benar-benar pemilik akun sebelum melakukan aksi sensitif seperti ganti password. |

---

## 1. Tujuan & Prinsip

Orata (dulu Uangku) bergerak dari model *server-assisted encryption* menuju **Zero-Knowledge (ZK) / End-to-End Encryption (E2EE)**
dengan **dua faktor** ala 1Password:

> Server hanya menyimpan **blob terenkripsi** dan memverifikasi bukti kepemilikan kredensial. Server **tidak pernah**
> memegang password, secret key, private key plaintext, atau data finansial yang bisa dibaca.

**Ciri khas produk dipertahankan:** setiap akun punya **Secret Key** berformat `ORATA-XXXXXX-XXXXXX-XXXXX-XXXXX-XXXXX`,
digenerate **di klien**. Data dienkripsi dengan kunci yang hanya bisa diturunkan dari **password DAN secret key
sekaligus** (Two-Secret-Key Derivation / 2SKD) — kehilangan salah satu faktor membuat data tidak bisa dibuka lagi.

**Prefix sejak rebrand Uangku → Orata (WAJIB, semua klien):**

- Ada dua prefix yang sah: `ORATA-` (key baru) dan `UANGKU-` (key yang sudah terbit). Grup sesudahnya sama.
- Prefix adalah bagian dari input HKDF. Key `UANGKU-` dipakai persis apa adanya: **jangan pernah** diubah jadi
  `ORATA-`, dinormalisasi, atau prefix-nya dibuang. Sekali berubah, akun dan data tidak bisa dibuka.
- Panjang string berbeda satu karakter (`ORATA` 5 huruf, `UANGKU` 6). Validasi panjang, termasuk blob tersegel
  berisi Secret Key, harus menerima keduanya.
- Semua klien harus bisa **membaca** `ORATA-` sebelum ada klien yang **membuatnya**.
- Label kripto berawalan `uangku-` (HKDF `info`, AAD, domain tanda tangan, `type` QR) **tidak ikut diganti**.
  Label itu sudah tertanam di data yang ada.
- Server tidak pernah menerima Secret Key, jadi tidak ada migrasi data. User yang ingin pindah ke key `ORATA-`
  memakai ganti kredensial (§7.1).

**Satu pengecualian eksplisit:** **email** dienkripsi dengan kunci milik sistem agar admin/customer-support dapat
membacanya. **Isi** field finansial dan kunci (nama wallet, saldo, jumlah & catatan transaksi, nama family,
private key, family key) bersifat ZK: server tidak bisa membacanya, dan sejak envelope v3 (§4.3) juga tidak bisa
memalsukan, menukar, atau memundurkannya tanpa ketahuan.

**Yang bukan ZK — metadata yang terlihat server** (disengaja; tidak dienkripsi):

- Kategori dan sub-kategori transaksi, tipe transaksi (pemasukan/pengeluaran).
- Timestamp (`created_at`/`updated_at`) dan `revision` setiap record.
- Relasi: wallet milik siapa, wallet di family mana, siapa member family/wallet, siapa penulis transaksi
  (`users`, dan `kid` di envelope).
- Nama user, avatar, status akun, jumlah record per wallet/family, ukuran ciphertext.
- Sesi login: nama dan jenis perangkat (dibaca dari user agent, mis. "Chrome on Windows"), waktu masuk, waktu terakhir
  aktif (presisi ±5 menit). User agent mentah dan alamat IP tidak disimpan.

Dengan metadata ini server bisa menyimpulkan pola (mis. "user X belanja kategori Kesehatan tiap tanggal 5"),
tapi tidak nominal, catatan, atau nama wallet-nya. Kalau suatu saat metadata harus ikut dirahasiakan, itu
perubahan kontrak tersendiri (kategori dienkripsi klien, filter dipindah ke klien).

### Perbandingan dengan referensi industri

| Aspek                 | Internxt                                | 1Password                        | Orata (implementasi)             |
|-----------------------|-----------------------------------------|----------------------------------|----------------------------------|
| Lokasi kripto         | Klien                                   | Klien                            | Klien                            |
| Faktor derivasi kunci | Password saja (+ mnemonic device-bound) | **Password + Secret Key (2SKD)** | **Password + Secret Key (2SKD)** |
| Login                 | Challenge-based                         | Challenge-based                  | Challenge-based (`authKey`)      |
| Cipher data           | AES-GCM (AEAD)                          | AES-GCM                          | AES-256-GCM (AEAD)               |
| Sharing               | Wrap ke public key penerima             | —                                | Per-recipient wrap (family)      |
| Integritas data       | AEAD                                    | AEAD                             | AEAD + AAD konteks + tanda tangan ECDSA penulis (§4.3) |
| Metadata              | Minimal di server                       | —                                | Email dikecualikan (by design); kategori, waktu, relasi terlihat (lihat di atas) |

---

## 2. Threat Model

**Yang dilindungi:** kompromi database, kompromi server aplikasi, admin/insider yang jahat, snapshot backup, network
sniffing.

**Asumsi:** device klien yang sudah login dianggap tepercaya (kunci ada di memori/keystore device). TLS tetap wajib
untuk transport.

**Kesimpulan:** bila server/DB bocor sepenuhnya, penyerang hanya mendapat: blob terenkripsi, `bcrypt(authKey)` (bukan
authKey itu sendiri, apalagi password/secret key), email (yang memang sengaja bisa dibuka sistem), dan metadata §1.
Tanpa **password DAN secret key** milik user, data finansial tak bisa dibuka — kompromi salah satu faktor saja tidak
cukup. Passkey adalah jalur ketiga: bungkus kuncinya hanya terbuka dengan rahasia yang dikeluarkan passkey itu sendiri
(§11.2), yang tidak pernah ada di server.

**Server aktif yang jahat** (penyerang mengendalikan server, bukan sekadar membaca DB):

| Serangan                                                     | Ditahan oleh                                                                 |
|--------------------------------------------------------------|------------------------------------------------------------------------------|
| Membuat/mengubah saldo atau transaksi                         | Tanda tangan penulis di envelope v3 (§4.3)                                   |
| Memindahkan ciphertext ke record/field lain                   | AAD konteks (`table`, `record_id`, `field`, `scope`) di GCM dan tanda tangan |
| Menyajikan versi lama ke perangkat yang sudah melihat versi baru | `revision` di AAD + klien menolak revisi yang turun                       |
| Menukar `public_key`/`sign_public_key` user lain (mis. saat grant family key) | Fingerprint dan pin lokal (§9); key berubah → `Changed`, grant diblokir |
| Menukar keypair milik user sendiri saat login                 | Klien membuktikan pasangan kunci (`KeyMismatch`, §6)                         |
| Menurunkan `iterations` PBKDF2                               | Klien menolak di bawah 600.000; server hanya menerima 600.000 (§11)          |

**Yang tetap bisa dilakukan server jahat** (batas yang diterima, bukan bug):

- Menahan atau menghapus data (DoS), dan menyajikan versi lama ke perangkat yang **belum pernah** melihat versi lebih
  baru (perangkat baru, cache lokal kosong).
- Membaca dan memanipulasi metadata §1 (mis. memindahkan transaksi ke kategori lain).
- **Klien web:** kode JS disajikan oleh server yang sama. Server yang dibobol bisa menyajikan JS yang membocorkan
  kunci saat user berikutnya login — batas bawaan semua E2EE di browser. Aplikasi mobile tidak punya batas ini karena
  kodenya ditandatangani dan didistribusikan lewat store.

---

## 3. Hierarki Kunci — Two-Secret-Key Derivation (2SKD)

```mermaid
flowchart TD
    PW["Password user"] --> PBKDF2["PBKDF2-HMAC-SHA256(password, salt, 600k iter, 32B)"]
    SALT["Salt acak per-user (16B RAW, disimpan server, dibagikan via /auth/salt)"] --> PBKDF2
    SALT --> HKDFSECRET
    PBKDF2 --> KDFPASS["kdfPass (32B)"]
    SECRET["Secret Key client-generated: ORATA-XXXXXX-XXXXXX-XXXXX-XXXXX-XXXXX<br/>(TIDAK PERNAH dikirim ke server)"] --> HKDFSECRET["HKDF-SHA256(secretKey, salt=SAME 16B raw salt, info=uangku-secretkey-v1)"]
    HKDFSECRET --> KDFSECRET["kdfSecret (32B)"]
    KDFPASS --> XOR["unlockKey = kdfPass XOR kdfSecret"]
    KDFSECRET --> XOR
    XOR --> UNLOCK["unlockKey — WAJIB password + secret key.<br/>TIDAK PERNAH keluar device."]
    UNLOCK --> HKDFAUTH["HKDF-SHA256(unlockKey, info=uangku-auth-v1)"]
    HKDFAUTH --> AUTHKEY["authKey → dikirim ke server (hanya dibuktikan via bcrypt, tak disimpan mentah)"]
    UNLOCK --> WRAP["AES-256-GCM wrap"]
    KEYPAIR["Keypair RSA-OAEP 4096 (digenerate di klien)"] --> PRIV["private_key"]
    KEYPAIR --> PUB["public_key — plaintext di server (memang publik)"]
    PRIV --> WRAP
    WRAP --> WPRIV["wrapped_private_key → disimpan server"]
    PUB --> DATA["Enkripsi data finansial (hybrid, client-side)"]
    PRIV --> DECRYPT["Dekripsi data finansial (client-side)"]
```

**Ringkas:**

- **`unlockKey`** hanya bisa diturunkan bila punya **password DAN secret key**. Ia membungkus `private_key` dan **tidak
  pernah** keluar dari device.
- **`authKey`** adalah bukti kepemilikan kedua faktor — server menyimpan **`bcrypt(authKey)`** di kolom
  `users.password` (kolom lama, direpurpose; lihat §7). Server tak pernah tahu itu berasal dari password+secretKey,
  hanya tahu ia adalah "sesuatu yang di-bcrypt-check".
- **Tidak ada `seed`/mnemonic terpisah** — secret key itu sendiri sudah berperan sebagai faktor high-entropy kedua;
  keypair digenerate langsung di klien saat registrasi.
- **Kehilangan salah satu faktor = data hilang permanen.** Ini konsisten dengan batasan nyata semua produk E2EE (
  Internxt, 1Password) — server tidak bisa membantu memulihkan kunci yang tidak pernah ia miliki.

---

## 4. Spesifikasi Primitif Kripto

| Fungsi              | Algoritma          | Parameter                                                                       | Dipakai di                                                                                                                |
|---------------------|--------------------|---------------------------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------|
| Password stretching | PBKDF2-HMAC-SHA256 | 600.000 iterasi (`EncryptionHelper::PBKDF2_ITERATIONS`; kolom per-user disiapkan untuk menaikkannya kelak, lihat §11), output 32B | Klien (menolak < 600.000)                                                      |
| Domain separation   | HKDF-SHA256        | `info` = `uangku-secretkey-v1` / `uangku-auth-v1` / `uangku-sign-wrap-v1` / `uangku-passkey-wrap-v1` / `uangku-passkey-sign-wrap-v1` (§11.2), output 32B | Klien (+ server: `EncryptionHelper::hkdf()` untuk test vectors)                                                     |
| Tanda tangan        | ECDSA P-256 + SHA-256 | raw `r‖s` 64 byte; public key SPKI DER, private key PKCS#8 DER (§4.3)        | Klien saja (server: `EncryptionHelper::ecdsaSign/ecdsaVerify()` untuk seeder dan test vectors)                            |
| Enkripsi simetris   | AES-256-GCM        | IV 12 byte acak, tag 16 byte                                                    | Klien (wrap private key, enkripsi data finansial) + Server (`EncryptionHelper::aesGcmEncrypt/Decrypt`, HANYA untuk email) |
| Enkripsi asimetris  | RSA-OAEP-SHA256    | modulus 4096-bit — **plaintext maks. 446 byte** (`512 − 2×32 − 2`); field yang lebih besar (mis. `wrapped_private_key`) WAJIB hybrid envelope §4.1, tidak bisa RSA langsung | Klien saja (server tidak lagi generate/encrypt/decrypt RSA sama sekali)                          |
| Blind index (email) | HMAC-SHA256        | kunci = `MAIN_BLIND_INDEX_KEY`                                                  | Server (`EncryptionHelper::blindIndex()`)                                                                                 |
| Verifier hash       | bcrypt atas HMAC-SHA256(secret, pepper) | pepper = `MAIN_SALT_KEY` (≥ 32 karakter, divalidasi saat boot)    | Server (`EncryptionHelper::hashSecret/validateSecret()` — authKey **dan** PIN, keduanya sama-sama peppered)              |
| Random              | CSPRNG             | —                                                                               | Klien & server (`random_bytes`)                                                                                           |

**Catatan `uangku-enc-v1`:** label ini pernah muncul di draft awal tabel `info` HKDF tapi **tidak
pernah dipakai di kontrak server** — tidak ada endpoint atau flow di §5–§10 yang menyebutnya, dan
tidak ada referensi di `app/`. Kalau klien butuh HKDF terpisah untuk enkripsi database lokal
(never touches the server), itu boleh dipakai **client-only** dengan salt/output yang klien tentukan
sendiri — tapi itu di luar kontrak §4.2 ini, jadi tidak didaftarkan sebagai primitif server-facing.

**Catatan verifier hash:** bcrypt memotong input di 72 byte secara diam-diam. `hashSecret()`/
`validateSecret()` men-HMAC-SHA256 secret dengan pepper dulu (output tetap 44 karakter base64)
sebelum masuk ke bcrypt, supaya truncation itu tidak pernah bisa terjadi — lihat implementasi di
`app/Helpers/EncryptionHelper.php`.

### 4.1 Format ciphertext AES-256-GCM (server-side, email only)

```
┌─────────┬──────────┬───────────────┬──────────┐
│ ver(1B) │ iv (12B) │ ciphertext(N) │ tag(16B) │
└─────────┴──────────┴───────────────┴──────────┘
ver = 0x02  (EncryptionHelper::CIPHER_VERSION_GCM)
```

Base64-encoded as a whole. Container yang sama dipakai klien untuk `wrapped_private_key`,
`wrapped_sign_private_key`, dan field `ct` di envelope §4.3.

### 4.3 Envelope v3: AAD + tanda tangan (WAJIB untuk semua data finansial & wrap family key)

Envelope v2 `{v, ek, ct}` hanya merahasiakan isi. Server yang dibobol masih bisa **menukar** ciphertext
antar record/field (mis. saldo wallet A dipasang di wallet B), **mengembalikan** versi lama, atau
**membuat** envelope baru karena siapa pun bisa mengenkripsi ke public key. v3 menutup ketiganya. Proyek
greenfield: **v2 ditolak**, tidak ada jalur kompatibilitas.

**Keypair tanda tangan per user** (dibuat klien saat register dan reset password, bersama keypair RSA):

| Item                        | Bentuk                                                                                       |
|-----------------------------|----------------------------------------------------------------------------------------------|
| Algoritma                   | **ECDSA P-256 + SHA-256**, tanda tangan **raw `r‖s` 64 byte** (big-endian, 32 byte masing-masing) |
| `sign_public_key`           | `base64(SPKI DER)` — disimpan plaintext di `user_keys.sign_public_key`                      |
| `wrapped_sign_private_key`  | `base64(container §4.1)` = AES-256-GCM(`signWrapKey`, PKCS#8 DER)                            |
| `signWrapKey`               | `HKDF-SHA256(ikm=unlockKey, salt=∅, info="uangku-sign-wrap-v1", L=32)`                       |

Kenapa bukan Ed25519: Android baru menyediakan Ed25519 di API 33, sedangkan klien mendukung `minSdk 24`.
ECDSA P-256 tersedia di JCA (semua API level), Apple Security/CryptoKit, WebCrypto, dan PHP openssl.
Algoritma ditetapkan **sekali** di sini; tidak ada negosiasi.

Ganti password me-rewrap private key yang sama (keypair tetap). Saat login klien membuka keduanya dan
membuktikan pasangan kuncinya (RSA: round-trip tantangan; ECDSA: tanda tangani lalu verifikasi tantangan)
sebelum memakainya — public key yang tidak cocok → `KeyMismatch`.

**Bentuk envelope:**

```json
{ "v": 3, "kid": "<user_id penanda tangan>", "ek": "base64(RSA-OAEP(dataKey))", "ct": "base64(container §4.1)", "sig": "base64(r‖s)" }
```

**Konteks (AAD) kanonik** — string UTF-8, satu-satunya implementasi PHP ada di
`EncryptionHelper::envelopeAad()`:

```
uangku-env-v3|<table>|<record_id>|<field>|<scope>|<revision>
```

| Bagian      | Aturan                                                                                          |
|-------------|--------------------------------------------------------------------------------------------------|
| `table`     | nama tabel, `^[a-z][a-z0-9_]*$`                                                                  |
| `record_id` | UUID lowercase kanonik (8-4-4-4-12) — id baris, **dibuat klien** sebelum POST                   |
| `field`     | nama kolom, `^[a-z][a-z0-9_]*$`                                                                  |
| `scope`     | UUID lowercase pemilik konteks (tabel di bawah)                                                  |
| `revision`  | bilangan bulat desimal ≥ 1 tanpa nol di depan; naik 1 setiap update baris                         |

Bagian yang melanggar aturannya ditolak (klien dan PHP) — karena itu `|` tidak pernah bisa muncul di
dalam bagian mana pun dan string-nya tidak ambigu.

| Tabel / field                                        | `record_id`          | `scope`                         | `revision`                    |
|------------------------------------------------------|----------------------|---------------------------------|-------------------------------|
| `wallets.name`, `wallets.amount`                     | id wallet            | id wallet                       | `wallets.revision`            |
| `transactions.amount`, `transactions.note`           | id transaksi         | id wallet transaksi itu         | `transactions.revision`       |
| `wallet_transactions.amount` (salinan `transactions.amount`) | **konteks `transactions`/id transaksi/`amount`** — envelope yang sama persis | | |
| `wallet_snapshots.balance`                           | **id wallet**        | id wallet                       | `wallet_snapshots.revision` = nomor urut snapshot per wallet (1, 2, …) |
| `families.name`                                      | id family            | id family                       | `families.revision`           |
| `family_member_keys.wrapped_private_key`             | **user_id member**   | id family                       | `family_keys.key_version`     |
| `family_keys.secret_kek` (§9.2)                      | id family            | id family                       | `family_keys.secret_generation` |
| `family_members.display_name` (§9.4)                 | **user_id member**   | id family                       | `family_members.display_name_revision` |

Id yang dibuat klien: `wallets` (`POST /wallet`: `id`), `transactions` (`transaction_id`), `families` (`id`).
Register tidak lagi membuat wallet default: sebelum register `kid` (user id) belum ada, jadi klien membuat
wallet pertamanya lewat `POST /wallet` setelah login. Snapshot tidak butuh id klien: urutannya sudah unik
per wallet, dan `snapshot_id` terakhir yang wajib dikirim saat menulis transaksi menjaga urutan itu
(optimistic concurrency). Saldo snapshot (`balance`) selalu dikirim sebagai envelope tersendiri — tidak
pernah lagi diambil dari `amount`, karena konteksnya berbeda.

**Seal** (penulis):

```
dataKey = random(32)
aad     = utf8(envelopeAad(table, record_id, field, scope, revision))
ct      = container(AES-256-GCM(dataKey, plaintext, AAD = aad))
ek      = RSA-OAEP-SHA256(recipientPublicKey, dataKey)
msg     = "uangku-sig-v3" ‖ 0x00 ‖ lp(aad) ‖ lp(utf8(kid)) ‖ lp(ek) ‖ lp(ct)     // ek, ct = byte mentah
sig     = ECDSA-P256-SHA256(signPrivateKey, msg)                                  // raw r‖s
lp(x)   = uint32_be(len(x)) ‖ x
```

**Open** (pembaca), urutannya wajib:

1. JSON valid, `v == 3`, kelima field ada; selain itu tolak (`UnsupportedVersion` / `InvalidCiphertextFormat`).
2. Ambil `sign_public_key` milik `kid` dari **pin lokal yang sudah diverifikasi** (fingerprint §9), bukan
   dari respons server yang sama. Signing key lama `kid` yang masih disimpan perangkat dari sebelum ia reset
   password juga boleh dipakai (§7.3). Kalau pembaca mengharapkan penulis tertentu (mis. data pribadi = dirinya
   sendiri), `kid` wajib sama.
3. Verifikasi `sig` atas `msg` yang dibangun ulang dari konteks **yang dihitung pembaca sendiri** (bukan
   konteks dari server). Gagal → `SignatureInvalid`, **berhenti sebelum dekripsi apa pun**.
4. `dataKey = RSA-OAEP-decrypt(ek)`, lalu AES-GCM-open dengan AAD yang sama.
5. **Anti-rollback:** klien menyimpan `revision` tertinggi yang pernah ia lihat per `(table, record_id, scope)` dan
   menolak revisi yang lebih rendah. Server tidak bisa menaikkan revisi tanpa tanda tangan baru dari
   penulis yang sah.

**Yang tetap bisa dilakukan server yang dibobol:** menahan, menghapus, atau menyajikan versi lama kepada
perangkat yang belum pernah melihat versi lebih baru. Ia tidak bisa membaca, membuat, mengubah, atau
memindahkan data.

**Peran server untuk v3** (tanpa kriptografi): menerima `id` dari klien saat create (UUID, unik), menjaga
`revision` (create = 1; update wajib mengirim `revision` = tersimpan + 1, selain itu `409`), memvalidasi
**struktur** envelope (`EncryptionHelper::isEnvelopeV3()`: JSON, `v == 3`, `kid` = user yang login, `ek`/`ct`/
`sig` base64, `sig` 64 byte), dan menyimpan apa adanya. Server tidak pernah memverifikasi tanda tangan.

**Test vector:** Set F (`setF_envelope_v3`) di output `php artisan uangku:kdf-vectors` — AAD kanonik dan
konteks yang wajib ditolak, layout `msg`, keypair tanda tangan + `wrapped_sign_private_key`-nya, envelope v3
bertanda tangan buatan PHP yang wajib lolos verifikasi dan terbuka dengan `dataKey` yang diberikan, dan tujuh
varian rusak (revisi mundur, record/field lain, `kid` lain, bit `ct`/`ek`/`sig` dibalik) yang wajib ditolak.
`ek` di Set F hanya byte pengisi: langkah RSA-OAEP-SHA256 belum di-vector-kan (sama seperti Set E). Sejak PHP 8.5
`openssl_public_encrypt()` menerima `digest_algo`, jadi PHP bisa menghasilkan `ek` OAEP-SHA256; menggantinya dengan
`ek` asli adalah pekerjaan terpisah (checklist §15). Core lib menyalin Set F ke `support/KdfVectors.kt` dan mengujinya di
`EnvelopeV3VectorTest` (Android host + JS).

### 4.2 Kontrak derivasi kunci (WAJIB identik di semua klien)

```
rawSalt   = base64_decode(salt)   // 16 byte MENTAH — lihat catatan di bawah
kdfPass   = PBKDF2-HMAC-SHA256(NFC(password), rawSalt, iterations, dkLen=32)
kdfSecret = HKDF-SHA256(ikm=secretKey, salt=rawSalt, info="uangku-secretkey-v1", L=32)
unlockKey = kdfPass XOR kdfSecret
authKey   = base64(HKDF-SHA256(ikm=unlockKey, info="uangku-auth-v1", L=32))
```

**HKDF salt = 16 byte MENTAH, bukan base64-nya.** `salt` datang dari `/auth/salt` sebagai base64;
klien harus `base64_decode()` dulu, lalu memakai hasilnya (16 byte raw) sebagai salt untuk **kedua**
operasi — PBKDF2 (kdfPass) dan HKDF (kdfSecret). Ini bukan literal `'user-salt'` — itu adalah salt
per-user yang sesungguhnya, sudah acak dan unik per akun sejak awal. Percobaan pertama kontrak ini
sempat menggunakan literal `'user-salt'` sebagai placeholder, yang namanya ambigu dan pernah memicu
implementasi keliru di seeder (menaruh email di situ, bukan salt) — lihat §15 dan riwayat proyek.
Kontrak final tidak punya string ambigu semacam itu lagi: `salt` selalu berarti 16 byte acak
per-user, titik.

`iterations` didapat dari `POST /auth/salt` — disimpan **per-user** (lihat §11) supaya nilainya bisa
dinaikkan kelak tanpa mengubah akun lama. Saat ini server hanya menerima tepat 600.000, sehingga respons
decoy untuk email tak dikenal selalu identik dengan user asli. Klien **wajib menolak** `iterations` di bawah
600.000 sebelum menderivasi (`KdfParameters.MIN_ITERATIONS` di core lib): server jahat yang menurunkannya
akan membuat `authKey` yang dikirim jauh lebih murah di-brute-force.

**Referensi implementasi PHP** (satu-satunya tempat langkah-langkah ini boleh ditulis — seeder dan
test WAJIB memanggil fungsi ini, bukan menuliskan ulang langkahnya; lihat
`app/Helpers/EncryptionHelper.php::deriveUnlockKey()`/`deriveAuthKey()`):

```php
$unlockKey = EncryptionHelper::deriveUnlockKey($password, $secretKey, $rawSalt, $iterations);
$authKey   = EncryptionHelper::deriveAuthKey($password, $secretKey, $rawSalt, $iterations);

// Internally:
// $kdfPass   = EncryptionHelper::pbkdf2($password, $rawSalt, $iterations, 32);
// $kdfSecret = EncryptionHelper::hkdf($secretKey, EncryptionHelper::INFO_SECRET_KEY, 32, $rawSalt);
// $unlockKey = $kdfPass ^ $kdfSecret;
// $authKey   = base64_encode(EncryptionHelper::hkdf($unlockKey, EncryptionHelper::INFO_AUTH, 32));
```

---

## 5. Alur Registrasi (Zero-Knowledge)

```mermaid
sequenceDiagram
    participant C as Klien (KMP/Vue)
    participant S as Server (Laravel)
    participant DB as Database
    C ->> S: POST /auth/pre-register { email }
    S ->> C: OTP dikirim via email
    Note over C: Generate SEMUA kunci lokal
    C ->> C: secretKey = generate ORATA-XXXXXX-...
    C ->> C: salt = random(16)
    C ->> C: unlockKey, authKey = deriveKeys(password, secretKey, salt)
    C ->> C: (pub, priv) = RSA-OAEP-4096 keypair
    C ->> C: wrapped_private_key = AES-GCM(unlockKey, priv)
    C ->> C: (signPub, signPriv) = ECDSA P-256 keypair
    C ->> C: wrapped_sign_private_key = AES-GCM(HKDF(unlockKey, "uangku-sign-wrap-v1"), signPriv)
    C ->> C: tampilkan secretKey SEKALI ke user (simpan/backup — opsional BIP39)
    C ->> S: POST /auth/register { name, email, otp, uuid,<br/>salt, iterations?, auth_key, public_key, wrapped_private_key,<br/>sign_public_key, wrapped_sign_private_key, start_date_month? }
    S ->> S: verifikasi OTP
    S ->> S: blind_index = HMAC(email)
    S ->> S: email_ciphertext = AES-GCM(system_key, email)
S->>S: users.password = bcrypt(auth_key)
S->>DB: simpan users + user_keys (blob apa adanya)
S->>C: { id, token, refresh_token }

Note over S: Server TIDAK PERNAH melihat password, secret key,<br/>unlockKey, atau private key plaintext.
```

**Implementasi:** `AuthServiceImplement::register()`, `AuthController::store()`.

Validasi bentuk (bukan isi) di server: `salt` base64 tepat 16 byte (`RawSalt`), `public_key` base64(PEM SPKI)
RSA 4096 (`RsaPublicKey`), `sign_public_key` base64(SPKI DER) EC P-256 (`EcPublicKey`), wrapped key maks.
16 KiB, `iterations` kosong atau tepat 600.000. Register tidak lagi menerima `wallet_name`/`wallet_amount`
(lihat §4.3).

---

## 6. Alur Login (Challenge-Based)

```mermaid
sequenceDiagram
    participant C as Klien
    participant S as Server
    participant DB as Database
    C ->> S: POST /auth/salt { email }
    alt email terdaftar
        S ->> DB: cari via blind_index(email)
        S ->> C: { salt (real), iterations (milik user itu) }
    else email tak dikenal
        S ->> S: salt = HMAC(MAIN_BLIND_INDEX_KEY, "decoy-salt:"+blind_index, raw bytes) — deterministik
        S ->> C: { salt (decoy), iterations (default global) }
    end

    C ->> C: unlockKey, authKey = deriveKeys(password, secretKey, salt)
    C ->> S: POST /auth/login { email, auth_key }
    S ->> DB: user = getUserByBlindIndex(email)
    S ->> S: Hash::check(auth_key, user.password)
    alt valid
        S ->> C: { token, refresh_token, public_key, wrapped_private_key,<br/>sign_public_key, wrapped_sign_private_key }
        C ->> C: priv = AES-GCM-decrypt(unlockKey, wrapped_private_key)
        C ->> C: signPriv = AES-GCM-decrypt(HKDF(unlockKey, "uangku-sign-wrap-v1"), wrapped_sign_private_key)
        C ->> C: buktikan priv↔public_key dan signPriv↔sign_public_key (gagal → KeyMismatch)
    else invalid
        S ->> C: 400 "Wrong email or credentials!"
    end

    Note over S: Server tak pernah menerima password atau secret key —<br/>hanya authKey (dibuktikan via bcrypt, tak disimpan mentah).
```

**Implementasi:** `AuthServiceImplement::login()` / `getSalt()`, `AuthController::login()` / `salt()`.

**Bukti pasangan kunci saat login.** `public_key` dan `sign_public_key` di respons login datang dari server,
yang bisa saja menukarnya dengan kunci milik penyerang (supaya data yang dienkripsi user untuk dirinya sendiri
bisa dibuka penyerang). Klien membuktikan bahwa private key yang baru dibuka cocok dengan public key yang
diterima — RSA lewat round-trip tantangan acak, ECDSA lewat tanda tangan lalu verifikasi — dan menolak dengan
`KeyMismatch` bila tidak. Setelah itu klien memakai public key yang sudah terbukti ini untuk data miliknya sendiri.

**Anti-enumerasi.** Login dengan email tak dikenal tetap menjalankan satu `bcrypt` terhadap hash dummy, supaya
waktunya setara dengan email terdaftar. `/auth/salt` membalas decoy deterministik dengan `iterations` yang sama
(600.000), dan `forgot-password` selalu membalas sukses (lihat §7.2).

**Catatan desain penting:** kolom `users.password` **direpurpose** untuk menyimpan `bcrypt(authKey)`, BUKAN
`bcrypt(password mentah)`. Ini memanfaatkan kembali mekanisme `Hash::check()` Laravel tanpa perlu menulis custom Auth
Provider — secara fungsional identik, karena `authKey` sudah membuktikan kepemilikan *kedua* faktor sebelum pernah
sampai ke server.

---

## 7. Ganti Kredensial & Pemulihan

Karena `authKey` = `f(password, secretKey)`, **mengganti password DAN mengganti secret key adalah operasi yang sama
persis** dari sudut pandang server (keduanya cuma menukar `salt` + `bcrypt(authKey)` + `wrapped_private_key`). Endpoint
terkonsolidasi:

### 7.1 Ganti kredensial (authenticated, tidak kehilangan data)

`POST /auth/pre-change-password` (mulai sesi OTP) → `POST /auth/change-password`:

```
{ old_auth_key, new_salt, new_iterations?, new_auth_key, new_wrapped_private_key, new_wrapped_sign_private_key, otp, uuid }
```

Klien **masih punya** `unlockKey` lama (sedang login) → bisa dekripsi `private_key` dan signing key lama & re-wrap
dengan `unlockKey` baru. Keypair tidak berubah, jadi fingerprint juga tidak. **Tidak ada data yang hilang.**

Setelah berhasil, **semua sesi user dicabut** (`UserSessionService::revokeAllSession()`) dan **semua access token
yang sudah terbit ikut mati saat itu juga**, bukan saat kedaluwarsa: setiap token membawa `token_version` user (claim
`tv`), penggantian kredensial menaikkannya, dan `token.access` menolak `tv` yang tidak sama (`401`). Setiap perangkat,
termasuk yang dipakai untuk mengganti, wajib login ulang dengan kredensial baru. Refresh token lama membalas `401`.
Refresh token juga membawa `tv`: `refresh-token` menolak (`401`) refresh token yang `tv`-nya lebih lama walaupun baris
sesinya masih ada, dan sesi baru hanya disimpan selama `tv` token sama dengan `users.token_version` (dicek di bawah
lock baris user). Login yang berbarengan dengan penggantian kredensial tidak bisa meninggalkan sesi yang masih hidup.
Refresh token yang `tv`-nya usang dicek sebelum deteksi reuse, jadi mengirim ulang token itu (retry klien) tidak
mencabut sesi yang terbit setelah penggantian. Penulisan kredensial baru dijalankan di bawah lock baris `user_keys`
yang sama dengan reset (§7.2), dan hanya selama `token_version` masih versi yang diotorisasi. Kalau reset sempat
commit lebih dulu, ganti password ditolak (`400`) dan key hasil reset tidak ditimpa.

### 7.2 Lupa password (`forgot-password` / `reset-password`)

```
{ email, otp, uuid, new_salt, new_iterations?, new_auth_key, new_public_key, new_wrapped_private_key,
  new_sign_public_key, new_wrapped_sign_private_key }
```

Karena klien **tidak bisa** membuka `wrapped_private_key` lama tanpa password lama, pemulihan ini **mengganti seluruh
keypair** (RSA dan signing) — data lama yang terenkripsi dengan kunci lama **tidak bisa dibaca lagi**. Ini bukan bug —
ini batasan jujur E2EE yang sama dengan Internxt/1Password: server tidak bisa memulihkan apa yang tidak pernah ia punya
kuncinya.

Akibat lain dari reset:

- **Semua sesi dicabut**, sama seperti §7.1.
- **Semua `family_member_keys` milik user dihapus** — wrap lama mengarah ke public key yang sudah tidak ada. User
  kembali ke daftar `pending-keys`, dan admin family harus me-wrap ulang untuk key baru. Karena fingerprint ikut
  berubah, klien admin melihat status `Changed` dan wajib memverifikasi ulang sebelum grant (§9).
- **Semua passkey dihapus** — bungkusnya berisi private key lama (§11.2).
- `POST /auth/forgot-password` **tidak lagi membocorkan** apakah email terdaftar: selalu sukses dengan pesan yang
  sama. Untuk email tak dikenal sesi dibuat dengan tanda `ghost` (tetap terbawa saat OTP dikirim ulang), dan
  `/otp/send/forgot-password` menjalankan alur yang sama tanpa mengirim email. Email OTP dikirim **setelah** respons
  (`defer`), jadi waktu respons juga tidak membedakan email terdaftar dari yang tidak.

- **Data family yang ditandatangani signing key lama** tetap bisa dibaca anggota lain, tapi hanya bisa diverifikasi
  dengan key lama itu. Perlakuannya diatur di §7.3.

**Implementasi:** `AuthServiceImplement::changeCredentials()` / `resetCredentials()`.

### 7.3 Data family yang ditandatangani sebelum reset (re-seal)

Reset (§7.2) mengganti `user_keys.sign_public_key`, dan server **tidak menyimpan** key yang lama. Envelope family yang
ditulis user itu sebelum reset (`kid` = dia) ditandatangani key lama. Isinya masih bisa dibuka anggota lain karena
family key tidak berubah, tapi tanda tangannya hanya bisa diverifikasi dengan key lama. Yang terkena: `transactions` dan
`wallets` milik wallet family, `families.name`, dan wrap `family_member_keys` yang ia berikan sebagai admin.

Aturan klien:

- **Simpan signing key yang pernah dipercaya, beserta tingkat kepercayaannya.** Setiap `sign_public_key` yang cocok
  dengan pin seseorang disimpan per user bersama trust pin itu (`Unverified` atau `Verified`) dan fingerprint-nya:
  `KeyPinStore.retainSignKey()` saat memeriksa key orang lain, dan `KeyPinStore.pinOwnKeys()` untuk key sendiri setelah
  login (selalu `Verified`). `completeLogin` sudah membuktikan key itu milik password yang diketik, jadi key sendiri
  yang berbeda dari pin adalah key lama sendiri, bukan tukaran server. Key yang disimpan saat `Unverified` naik ke
  `Verified` begitu fingerprint-nya diverifikasi (`markVerified`). Key yang `Changed` **tidak pernah** disimpan.
- **Tidak ada batas jumlah dan tidak ada eviction.** Key yang dibuang bisa jadi satu-satunya cara memverifikasi record
  yang belum disegel ulang. `forget()` menghapus key yang disimpan lebih dulu, baru pin-nya.
- **Membuka** memakai key saat ini plus key yang disimpan (`openWithAnyKey`). Perangkat yang menyimpan key lama penulis
  tetap bisa memverifikasi data lamanya. `KeyPinStore.retainedSignKeys()` defaultnya hanya mengembalikan key `Verified`.
  Key `Unverified` (`includeUnverified = true`) hanya boleh dipakai untuk membaca, sesuai kebijakan baca aplikasi, dan
  **tidak pernah** untuk re-seal.
- **Perangkat tanpa key lama** (mis. HP baru) tidak bisa memverifikasi. Perangkat itu **tidak boleh** mendekripsi atau
  menampilkan isinya sebagai data sah, dan menampilkannya sebagai "menunggu verifikasi ulang" sampai record itu
  disegel ulang. Key lama **tidak** diminta dari server, karena key dari server tidak bisa dibuktikan asli. Itu juga
  alasan riwayat signing key di server tidak dipakai.

**Re-seal** (`HybridEnvelopeCryptor.reseal`; web `resealEnvelope`):

1. Dilakukan perangkat yang **menyimpan key lama penulis** dan **berhak mengupdate** record itu. Utamanya penulis
   sendiri, di perangkat tempat ia pernah login sebelum reset (`pinOwnKeys` menyimpan key lamanya). Boleh juga anggota
   lain yang berhak: anggota wallet untuk transaksi, admin wallet untuk `wallets`, admin family untuk `families.name`.
2. Verifikasi envelope lama **hanya dengan key `Verified`** yang disimpan (default `retainedSignKeys()`). Key yang
   baru dikenal pertama kali tidak cukup, karena re-seal memberi tanda tangan baru pada isinya. Kalau gagal, **berhenti**
   dan jangan tanda tangani apa pun: menyegel ulang isi yang tidak terverifikasi sama dengan mengesahkan data buatan
   server.
3. Segel isi yang sama untuk **revisi berikutnya** dari record, field, dan scope yang sama. Pindah record/field/scope
   ditolak (`InvalidEnvelopeContext("reseal")`), revisi mundur juga ditolak (`"revision"`). Envelope barunya ditandatangani
   penyegel ulang (`kid` = penyegel ulang).
4. Kirim lewat endpoint update yang sudah ada, dengan `revision` = tersimpan + 1: `PUT /transaction/{id}`,
   `PUT /wallet/{id}`, `PUT /family/{id}`. **Tidak ada endpoint baru.** Server tetap hanya memeriksa bentuk envelope dan
   `kid` = pemanggil.
   Endpoint itu juga meminta field bertanda tangan lain yang ikut disegel ulang oleh penyegel ulang. Misalnya
   `PUT /transaction/{id}` meminta `balance` untuk snapshot baru, dan `PUT /wallet/{id}` meminta `amount` selain `name`.
   Nilai field itu **wajib** dibangun dari data yang sudah terverifikasi di perangkat ini, sama ketatnya dengan
   langkah 2. Untuk `balance`, itu berarti saldo **setelah snapshot dengan revisi terbaru** wallet itu, bukan setelah
   snapshot terverifikasi yang terakhir. Snapshot terbaru itu harus lolos verifikasi di perangkat ini. Karena isi
   transaksinya tidak berubah, `balance` yang disegel ulang = saldo di snapshot itu. Kalau snapshot revisi terbaru tidak
   bisa diverifikasi (misalnya ditandatangani orang lain yang key lamanya tidak disimpan), **jangan re-seal**. Itu
   berlaku walaupun ada snapshot lama yang terverifikasi: snapshot terbaru bisa mencatat perubahan yang tidak terlihat
   oleh perangkat ini, seperti transaksi yang dihapus, dan saldo dari snapshot lama akan menghapus perubahan itu. Record
   tetap "menunggu verifikasi ulang" sampai perangkat yang bisa memverifikasi snapshot terbaru melakukan re-seal.
   Untuk `PUT /wallet/{id}`, `amount` **tidak** diambil dari snapshot. Isinya adalah envelope `wallets.amount` yang
   tersimpan pada revisi saat ini, disegel ulang **tanpa diubah** seperti `name`. Server tidak mewajibkan nilainya sama
   dengan saldo snapshot dan tidak memeriksanya, jadi re-seal tidak boleh menyamakannya. Kedua envelope wajib lolos
   langkah 2. Kalau salah satunya gagal diverifikasi, wallet itu tidak disegel ulang.
   Jangan pernah menandatangani nilai yang hanya diambil dari server.
5. Sebaiknya otomatis di latar belakang: penulis setelah login ulang, anggota lain saat membuka family.

Pengecualian:

- **`wallet_snapshots`** tidak pernah diupdate. Snapshot dari transaksi berikutnya menggantikannya. Snapshot lama yang
  tidak terverifikasi diabaikan, dan saldo dihitung dari transaksi yang terverifikasi. Saldo hitungan itu hanya untuk
  ditampilkan, dan **tidak pernah** dipakai sebagai `balance` yang ditandatangani. Re-seal mengikuti langkah 4 di atas.
- **Wrap `family_member_keys` dari admin yang reset:** admin lain merotasi family key (§9.1), sehingga semua wrap baru
  ditandatangani pelaku rotasi. Kalau satu-satunya admin yang reset, wrap miliknya sudah dihapus (§7.2) dan ia tidak bisa
  merotasi. Anggota yang masih menyimpan key lama admin tetap bisa membuka wrap mereka, tapi admin itu baru bisa
  mendapat family key lagi dari admin lain. Family tanpa admin lain tidak bisa dipulihkan, sama seperti batasan E2EE di
  §7.2.

---

## 8. Enkripsi Data Finansial (hybrid AES-GCM, client-side)

```mermaid
flowchart LR
    subgraph Klien["Klien (tulis)"]
        PT["Plaintext: amount / note / wallet name"]
        CTX["konteks: table|record_id|field|scope|revision"]
        DK["dataKey = random(32)"]
        PT --> GCM["AES-256-GCM(dataKey, PT, AAD = konteks)"]
        CTX --> GCM
        DK --> GCM
        DK --> WRAP["RSA-OAEP(public_key, dataKey)"]
        GCM --> SIG["ECDSA(signPriv, konteks ‖ kid ‖ ek ‖ ct)"]
        WRAP --> SIG
        SIG --> BLOB["envelope v3 {v, kid, ek, ct, sig}"]
    end
    BLOB -->|kirim apa adanya| SRV["Server: cek bentuk, jaga revision, simpan"]
    SRV -->|kembalikan apa adanya| BLOB2["envelope v3"]
    subgraph Klien2["Klien (baca)"]
        BLOB2 --> VER["verifikasi sig dengan sign_public_key kid (pin lokal)"]
        VER --> UNWRAP["dataKey = RSA-OAEP-decrypt(private_key, ek)"]
        UNWRAP --> DEC["plaintext = AES-256-GCM-decrypt(dataKey, ct, AAD = konteks)"]
    end
```

Server **tidak melakukan enkripsi/dekripsi apa pun** di sini — `WalletServiceImplement::createWallet()`/`updateWallet()`
menerima `$name`/`$amount` sebagai envelope client dan menyimpannya apa adanya, setelah memeriksa bentuknya
(`App\Rules\EnvelopeV3`: `kid` wajib user yang login). Register tidak lagi membuat wallet default.

**Revision dan 409.** Create mengirim id buatan klien dan menulis `revision = 1`. Update (`PUT /wallet/{id}`,
`PUT /transaction/{id}`, `PUT /family/{id}`) wajib mengirim `revision` = yang tersimpan + 1, dengan envelope yang
disegel untuk revisi itu. Server memperbarui baris secara kondisional (`WHERE revision = revision - 1`); kalau
penulis lain sudah lebih dulu, balasannya **`409`** dengan `data.revision` = revisi tersimpan saat ini. Klien
mengambil ulang data, lalu menyegel ulang untuk revisi berikutnya. Semua field envelope yang terikat ke revisi
baris ikut disegel ulang: rename wallet wajib mengirim `name` **dan** `amount` untuk revisi baru (keduanya
terikat ke `wallets.revision`), supaya `amount` lama tidak gagal dibuka setelah revisinya naik.

**Snapshot saldo.** Setiap tulis transaksi (create/update/delete) wajib mengirim `balance` (envelope konteks
`wallet_snapshots`, revision = nomor snapshot berikutnya) dan `snapshot_id` terakhir yang dilihat klien (boleh
kosong hanya saat create pada wallet yang belum punya snapshot). Server
menambahkan snapshot dengan nomor terakhir + 1; `snapshot_id` yang bukan terakhir ditolak, dan indeks unik
`(wallet, revision)` menahan dua penulis yang balapan.

**Catatan transaksi.** Update transaksi selalu mengganti `note`: mengirim `description` kosong/null menghapus
catatan (dulu catatan lama dipertahankan, padahal ia disegel untuk revisi lama dan tidak akan lolos verifikasi).

**Transfer antar wallet.** Satu transfer adalah **dua transaksi** yang berbagi `transfer_id`: sisi `out` di wallet asal
dan sisi `in` di wallet tujuan. Setiap sisi punya id, `amount`, `note`, revisi, dan snapshot sendiri, dengan konteks §4.3
biasa untuk wallet-nya, dan disegel ke public key pemilik wallet itu. Karena itu transfer antara wallet personal dan
family memakai dua kunci. `amount` disegel positif di kedua sisi; arahnya dari `transfer_direction`. Klien wajib menyegel
nominal yang sama, karena server tidak bisa memeriksanya. Kedua sisi ditulis, diubah, dan dihapus bersamaan lewat
`/transaction/transfer`; `PUT`/`DELETE /transaction/{id}` menolak satu sisi saja (`400`). Revisi kedua sisi bisa berbeda,
karena rotasi family key hanya menyegel ulang sisi family. `transfer_id` dan `transfer_direction` disimpan plaintext dan
tidak ikut dalam konteks envelope.

**Tanggal transaksi.** `transactions.transaction_date` disimpan plaintext, seperti kategori dan `created_at`: server
memakainya untuk filter dan urutan `GET /transaction`. Tanggal ini tidak ikut dalam konteks envelope, jadi tanda tangan
penulis tidak melindunginya.

**Envelope wajib untuk SEMUA field finansial, tanpa pengecualian.** Setiap field yang masuk kategori
"data finansial" — `wallet.name`, `wallet.amount`, `transaction.amount`, `transaction.note`, saldo snapshot, dan
`families.name` — **wajib** memakai envelope v3 dari §4.3, tidak pernah RSA-OAEP langsung. Alasannya bukan cuma konsistensi: RSA-OAEP-4096
mentok di 446 byte plaintext (§4), dan nama wallet + emoji bisa mendekati batas itu. Aturan "semua field
finansial = envelope, tanpa pengecualian" jauh lebih sulit disalahimplementasikan daripada "envelope
kecuali field X" — klien tidak perlu mengingat daftar pengecualian.

**Bentuk kanonik plaintext numerik (sebelum dienkripsi).** Vue dan mobile harus setuju byte-for-byte
tentang bentuk plaintext sebelum enkripsi, karena hasil dekripsi di klien lain akan di-parse ulang dari
string itu:

- **String integer minor-unit** — tanpa titik/koma pemisah ribuan, tanpa simbol mata uang, tanpa desimal
  terpisah (rupiah tidak punya sen yang dipakai produk ini, jadi minor unit = rupiah itu sendiri).
- Nilai negatif diawali `-` (mis. pengeluaran yang disimpan sebagai negatif, kalau desain klien butuh itu).
- Muat di signed 64-bit integer (`Long`/`bigint`), tidak butuh presisi arbitrary.
- Contoh: Rp150.000,00 → plaintext `"15000000"` bila field-nya minor-unit sen; kalau produk ini
  memang tidak punya konsep sen dan `wallet_amount` adalah rupiah utuh, plaintext-nya `"150000"`.
  **Test vector di `docs/test-vectors/kdf-vectors.json` (Set A) menyertakan contoh literal — pakai itu
  sebagai acuan pasti**, teks di atas hanya menjelaskan aturan bentuknya.
- Field tanggal (`start_date_month`, dsb.) yang dienkripsi: ISO-8601 (`YYYY-MM-DD`), plaintext string,
  envelope yang sama seperti field finansial lain.

**Keterbatasan yang diketahui (didokumentasikan, bukan disembunyikan):**

- **Pencarian transaksi** (`note LIKE '%search%'`) tidak berfungsi atas ciphertext — hanya cocok bila klien
  mengimplementasikan pendekatan lain (mis. tag ter-hash).
- **Deteksi nama wallet duplikat** (`isNameExist`) hanya mendeteksi ciphertext yang byte-identik, bukan plaintext yang
  sama — konsekuensi inheren enkripsi non-deterministik di klien. Dengan v3 (`dataKey`, IV, dan tanda tangan selalu
  baru) praktis tidak pernah terpicu; deteksi duplikat adalah tugas klien.

---

## 9. Family Sharing (per-recipient) & Rotasi

```mermaid
sequenceDiagram
    participant O as Owner (klien)
    participant S as Server
    participant M as Member baru (klien)
    Note over O: Buat family — keypair digenerate KLIEN
    O ->> O: id = UUID v4, (famPub, famPriv) = keypair
    O ->> O: wrapped_own = EnvelopeV3(owner.pub, famPriv, ctx family_member_keys/owner/id/key_version 1)
    O ->> S: POST /family { id, name(envelope v3), public_key, wrapped_private_key }
    S ->> S: family_keys{public_key, key_version 1} + family_member_keys{owner, wrapped_own}
    Note over M: Join family — membership granted, key belum ada (pending)
    M ->> S: POST /family/join { invitation_id, family_id }
    S ->> S: undangan dihapus (sekali pakai)
    S ->> M: { public_key, key_status: "pending" }
    Note over O: Owner mem-fetch member yang belum punya kunci
    O ->> S: GET /family/{id}/pending-keys
    S ->> O: [{ user_id, public_key, sign_public_key }]
    O ->> O: fingerprint(member) — wajib Verified di KeyPinStore (Changed → blok)
    O ->> O: wrapped_for_member = EnvelopeV3(member.pub, famPriv, ctx member/id/key_version)
    O ->> S: POST /family/{id}/member-key { user_id, wrapped_private_key, key_version, recipient_public_key }
    S ->> S: key_version harus = tersimpan dan recipient_public_key = public key member saat ini (baris family_keys dan user_keys dikunci saat menulis; selain itu 409)
    M ->> S: GET /family/{id}/my-key (poll)
    S ->> M: { public_key, wrapped_private_key, key_version, key_status: "granted" }
    M ->> M: verifikasi sig dengan sign_public_key admin (kid) dari pin lokal
    Note over O, S: Revoke member
    O ->> S: POST /family/{id}/member/{userId}/revoke
    S ->> S: hapus family_member_keys row milik userId (akses fetch berikutnya diputus)
    Note over O, S: Rotasi penuh (opsional, direkomendasikan setelah revoke) — detail di §9.1
    O ->> S: POST /family/{id}/rotation { key_version } (data family terkunci tulis, 423)
    O ->> O: (famPub', famPriv') = keypair kandidat, re-wrap untuk tiap member tersisa
    O ->> S: GET /family/{id}/rotation/records
    O ->> O: rekey tiap record ke famPub' untuk revision + 1
    O ->> S: POST /family/{id}/rotation/records { rotation_id, records: [...] }
    O ->> S: POST /family/{id}/rotation/commit { rotation_id, public_key, key_version, member_keys: [...] }
    S ->> S: atomik: data family diganti hasil re-seal, lalu key dan wrap diganti
Note over M: Eks-member tak bisa lagi fetch kunci baru<br/>(salinan lama di device tetap ada — batasan E2EE inheren)
```

**Skema:** `family_keys(id, family, public_key, key_version)` — HANYA public key, tanpa private key/secret key
bersama. `family_member_keys(id, family, users, wrapped_private_key)` — **satu baris per member**, di-wrap ke public
key masing-masing. Tidak ada lagi konsep "family secret key" yang dibagikan manusia-ke-manusia.

**Verifikasi kunci (anti key-substitution).** `pending-keys` dan `GET /user/{id}/keys` datang dari server, yang bisa
menyelipkan public key milik penyerang supaya admin me-wrap `famPriv` untuknya. Karena itu klien:

- Menghitung **fingerprint** `SHA-512("uangku-fp-v1" ‖ 0x00 ‖ lp(SPKI DER dari public_key) ‖ lp(base64_decode(sign_public_key)))`
(keduanya SPKI DER, jadi format PEM/baris baru tidak mengubah hasil) dan
  menampilkannya sebagai safety number 12×5 digit atau QR (`KeyFingerprint` di core lib).
- Mem-pin fingerprint per user id di `KeyPinStore` (Keystore/Keychain): pertama kali terlihat `Unverified`,
  `Verified` setelah dibandingkan langsung dengan pemiliknya, `Changed` bila berbeda dari pin.
- **Wajib `Verified` sebelum me-wrap family key** untuk seseorang (`requireVerified`). `Changed` memblokir sampai
  dibandingkan ulang — bisa karena user itu reset password (§7.2), bisa karena server menukar kuncinya.
- Membuka envelope family (dan data family yang ditulis member lain) dengan `sign_public_key` penulis dari pin
  lokal, bukan dari respons yang membawa envelope itu. Data yang penulisnya sudah reset password mengikuti §7.3:
  diverifikasi dengan signing key lama yang masih disimpan perangkat, lalu disegel ulang. Perangkat tanpa key lama
  menampilkannya sebagai "menunggu verifikasi ulang".

`GET /user/{id}/keys` → `{ id, public_key, sign_public_key }` hanya untuk diri sendiri atau user yang berbagi family
atau wallet dengan pemanggil; selain itu `404` (sama seperti user yang tidak ada, supaya tidak bisa dienumerasi).

**Aturan server yang lain:**

- Undangan family **sekali pakai**: dihapus setelah join berhasil, id dibandingkan dengan `hash_equals`.
- Commit rotasi (§9.1) dijalankan dalam satu transaksi DB. `key_version` wajib tersimpan + 1 (`409` dengan
  `data.key_version` kalau tidak), dan `member_keys` wajib mencakup **setiap** member yang memegang kunci; ada yang
  terlewat → seluruh rotasi ditolak, tidak ada yang berubah.
- Semua `wrapped_private_key` dan `name` family diperiksa bentuknya sebagai envelope v3 dengan `kid` = pemanggil.

**Kenapa `HybridEnvelope`, bukan RSA-OAEP langsung:** `wrapped_own`/`wrapped_for_member` membungkus
`famPriv`, yaitu **private key RSA-4096** dalam bentuk PKCS#8 PEM — sekitar 3.200+ byte. RSA-OAEP-4096
hanya bisa mengenkripsi maksimum 446 byte plaintext (§4) — RSA-OAEP langsung atas private key ini
**mustahil secara matematis** di implementasi manapun, bukan keterbatasan bahasa/library tertentu.
`FamilyServiceImplement` menyimpan `wrapped_private_key` sepenuhnya opaque dan tidak pernah melakukan
RSA sendiri, jadi klien tinggal pakai envelope v3 §4.3 di sini — strukturnya sama dengan enkripsi
data finansial di §8, jadi helper-nya bisa dipakai ulang. Konteksnya `family_member_keys` / user_id member /
`wrapped_private_key` / id family / `key_version`, ditandatangani admin yang memberi kunci.

**Implementasi:** `FamilyServiceImplement` (`createFamily`, `responseInvitation`, `getPendingMembers`, `grantMemberKey`,
`getMyMemberKey`, `replaceFamilyKey`, `revokeMember`), `FamilyRotationServiceImplement`, `FamilyController`,
`FamilyRotationController`, middleware `family.writable` (`EnsureFamilyWritable`), endpoint di `routes/api.php`.

### 9.1 Rotasi: data family disegel ulang ke key baru

Server hanya menyimpan wrap family key versi terbaru. Karena itu rotasi tidak boleh hanya mengganti key: data family
yang masih tersegel ke public key lama tidak bisa dibuka lagi oleh perangkat baru, oleh web setelah reload, atau oleh
anggota yang login ulang. Rotasi **menyegel ulang semua data family yang hidup** ke key baru, lalu mengganti key secara
atomik. Sebelum commit, data asli tidak tersentuh sama sekali. Rotasi yang gagal, di-abort, atau kedaluwarsa tidak
meninggalkan jejak.

**Yang disegel ulang** (semuanya milik family itu):

| Record | Envelope | Setelah commit |
|---|---|---|
| `families` | `name` | `revision + 1`, diganti di tempat |
| `family_members` anggota `Active` yang punya nama (§9.4) | `display_name` (`record_id` = user id anggota, `scope` = id family) | `display_name_revision + 1` |
| `wallets` dengan `families` = id family | `name`, `amount` | `revision + 1` |
| `transactions` yang hidup di wallet family itu | `amount`, `note` (kalau ada) | `revision + 1`; `wallet_transactions.amount` diisi envelope `amount` yang sama |
| `wallet_snapshots` terbaru per wallet family | `balance` | baris **baru** dengan `revision` = terakhir + 1 dan `wallet_transaction` yang sama (snapshot tetap append-only) |

Transaksi yang sudah di-soft-delete dan snapshot yang lebih lama **tidak** disegel ulang. Klien tidak membacanya, dan
setelah rotasi keduanya memang tidak bisa dibuka lagi.

**Alur** (semua route butuh peran family admin):

1. **Mulai:** `POST /family/{id}/rotation` `{ key_version }` (tersimpan + 1). Membuat baris `family_key_rotations`
   yang berlaku 15 menit dan diperpanjang setiap kali admin pemulai mengambil manifest atau mengunggah batch.
   - Masih ada rotasi aktif → `409` dengan `data.expires_at` dan `data.started_by`.
   - `key_version` bukan tersimpan + 1 → `409` dengan `data.key_version`.
2. **Manifest:** `GET /family/{id}/rotation/records?page=N&per_page≤200`. Isinya semua envelope dari tabel di atas,
   masing-masing `{ table, record_id, field, scope, revision, envelope }`. Untuk snapshot, `record_id` dan `scope`
   adalah id wallet dan `revision` adalah revisi snapshot terbaru (konteks §4.3). Isinya mencakup semua wallet family,
   juga yang tidak bisa diakses admin itu, sedangkan `GET /transaction?family_id=` hanya wallet yang aksesnya ia punya.
3. **Klien:** `FamilyKeyring.rotate` menghasilkan key kandidat dan wrap anggota. Untuk setiap record, `rekey`
   memverifikasi tanda tangan penulis dengan pin lokal (atau signing key lama yang disimpan, §7.3), membuka dengan key
   lama, lalu menyegel ke key kandidat untuk `revision + 1` dengan tanda tangan admin. Satu record saja yang penulisnya
   tidak bisa diverifikasi menghentikan rotasi: abort, lalu record itu disegel ulang dulu lewat §7.3. Tidak ada data
   yang dibuang. Satu pengecualian: nama anggota yang penanda tangannya tidak berwenang (§9.4) disegel sebagai nama
   kosong dan tidak menghentikan rotasi.
4. **Unggah:** `POST /family/{id}/rotation/records` `{ rotation_id, records: [{ table, record_id, field, revision, envelope }] }`,
   maksimal 200 per batch. Batch ditolak seluruhnya kalau:
   - ada record yang bukan data hidup family ini (record family lain, data personal, transaksi terhapus) → `400`;
   - `revision` bukan tersimpan + 1 → `409` dengan record dan `data.revision` (tersimpan);
   - envelope bukan v3 dengan `kid` = pemanggil → `400`.

   `rotation_id` (`data.id` dari langkah 1) wajib di setiap batch dan di commit; tanpa itu → `400`. Permintaan terlambat dari
   percobaan yang sudah di-abort atau kedaluwarsa → `404` kalau tidak ada rotasi aktif, atau `409` dengan
   `data.reason = rotation_replaced` kalau admin yang sama sudah memulai rotasi lain, jadi ia tidak
   menimpa staging (mis. nama yang sudah dikosongkan, §9.4) atau menutup percobaan berikutnya.

   Record disimpan di `family_key_rotation_records`. Field yang diunggah ulang menggantikan versi sebelumnya.
5. **Commit:** `POST /family/{id}/rotation/commit` `{ rotation_id, public_key, key_version, member_keys }`. Bentuknya sama
   dengan `rotate-key` lama ditambah `rotation_id`, dan dijalankan dalam satu transaksi DB:
   - Setiap envelope di manifest saat itu wajib punya pasangan di staging untuk revisi tersimpan + 1. Kalau ada yang
     hilang atau revisinya sudah berubah → `409` dengan `data.missing` (jumlah). Rotasi tetap terbuka supaya klien
     bisa mengambil manifest lagi dan melengkapinya.
   - Semua envelope diterapkan secara kondisional pada revisi lama, `wallet_transactions.amount` disalin, dan
     snapshot baru ditambahkan.
   - Key family dan wrap anggota diganti dengan aturan §9 (cakupan wrap, `recipient_public_key`, kunci baris).
   - Family yang punya Family Secret Key (§9.2) juga wajib mengirim `secret_wrapped_private_key` dan `secret_kek`
     untuk key baru (`key_version` baru, `secret_generation` tetap), plus `secret_generation` yang dipakai untuk
     menyegel wrap itu. Tanpa keduanya → `409` dengan `data.reason = secret_wrap_required`; generation yang sudah
     berganti → `409` dengan `data.reason = secret_generation_changed` dan `data.secret_generation` (segel ulang
     dengan Secret Key terbaru); mengirimnya untuk family tanpa Secret Key → `409` dengan
     `data.reason = no_secret_key`.
   - `secret_change: true` (opsional) mengganti Family Secret Key dalam commit yang sama: ketiga field di atas dibuat
     dari Secret Key **baru** dengan `secret_generation` = tersimpan + 1 (boleh juga Secret Key pertama). Generasi lain →
     `409` `secret_generation_changed`. Niatnya harus eksplisit: kalau admin lain mengganti Secret Key di tengah jalan,
     angka generasinya saja tidak bisa membedakan "generasi sekarang" dari "generasi berikutnya".
   - `rotation_required_at` dikosongkan, kecuali commit membawa Secret Key lama ke key baru (tanpa `secret_change`):
     anggota yang keluar masih memegang Secret Key itu, jadi pengingatnya tetap ada sampai rotasi dengan `secret_change`
     selesai, juga bila pemulihan dua rotasi (§9.2) terputus di tengah.
   - Rotasi ditutup dan staging dihapus.
6. **Abort:** `DELETE /family/{id}/rotation` (admin mana pun). Staging dihapus dan kunci tulis lepas. Tidak ada
   rotasi yang aktif (tidak pernah dimulai, sudah kedaluwarsa, atau commit lebih dulu selesai) → `404`, jadi abort
   tidak pernah melaporkan berhasil untuk rotasi yang ternyata sudah di-commit. Rotasi yang kedaluwarsa dianggap sudah
   di-abort: manifest, unggah, dan commit menjawab `404` dan tidak memperpanjangnya lagi. Barisnya dibersihkan saat
   rotasi berikutnya dimulai atau saat abort.

Hanya admin yang memulai rotasi yang boleh mengambil manifest, mengunggah, dan commit (`403` untuk admin lain, `404`
kalau tidak ada rotasi yang aktif). `POST /family/{id}/rotate-key` **dihapus**, karena rotasi tanpa menyegel ulang
membuat data tidak terbaca.

**Kunci tulis.** Selama rotasi aktif, penulisan data family dijawab `423` dengan `data.expires_at`:

- `POST /transaction`, `PUT /transaction/{id}`, `DELETE /transaction/{id}` untuk wallet family;
- `POST /transaction/transfer` serta `PUT` dan `DELETE /transaction/transfer/{id}` kalau salah satu wallet-nya wallet family;
- `POST /wallet` dengan `family_id`, `PUT /wallet/{id}`, dan `POST /wallet/{id}/status` untuk wallet family;
- `PUT /family/{id}`, `PUT /family/{id}/profile`, `POST /family/{id}/invite`, `POST /family/{id}/member-key`,
  `POST /family/{id}/my-key`, dan `PUT /family/{id}/secret`;
- `POST /family/join`, hanya untuk undangan yang berlaku. Permintaan tanpa undangan yang berlaku dijawab `400` seperti
  biasa, jadi tidak ada yang tahu tentang rotasi family lain dari sini. `POST /wallet` dengan `family_id` milik family
  yang pemanggilnya bukan anggota `Active` dijawab `403` sebelum kunci tulis.

Revoke member dan admin serta `POST /family/{id}/leave` **tidak** ditolak. Ketiganya membatalkan rotasi yang sedang
berjalan (staging ikut dibuang) dan menerapkan perubahannya dalam satu transaksi yang memegang baris `family_keys`
`FOR UPDATE`, jadi tidak ada rotasi baru yang bisa menyelip di antaranya. Tanpa ini, admin (termasuk yang hendak
dicabut) bisa terus memulai rotasi supaya revoke atau leave tidak pernah lolos. Kalau perubahannya ditolak (bukan
2xx), transaksinya di-rollback dan rotasi tetap berjalan. Admin yang memulai rotasi melihatnya sebagai `404` saat
commit.

**`key_version` pada penulisan data family.** Semua route di atas yang mengirim envelope yang disegel ke family key
(transaksi dan wallet family, `PUT /family/{id}`, serta `PUT /family/{id}/profile`) **wajib** menyertakan `key_version`, yaitu versi family key
yang dipakai klien untuk menyegel. Kalau tidak dikirim → `400`. Kalau bukan versi tersimpan → `409` dengan
`data.key_version`: klien masih memegang key yang sudah dirotasi, jadi ia membuka `my-key` lagi lalu menyegel ulang.
Untuk setiap route di atas, pengecekan dan penulisannya berjalan dalam satu transaksi DB yang memegang baris
`family_keys`: mode share untuk penulisan ber-`key_version`, `FOR UPDATE` untuk yang lain (beberapa di antaranya,
seperti `member-key`, mengunci baris itu `FOR UPDATE` lagi, dan menaikkan kunci share bisa deadlock). Start dan commit
rotasi mengunci baris yang sama `FOR UPDATE`, jadi tidak ada penulisan yang bisa menyelip di antara pengecekan dan
penulisannya: rotasi baru bisa dimulai setelah penulisan yang sudah lolos selesai. Penulisan data personal tidak
terpengaruh.

**Batasan:**

- **Deploy.** Kunci tulis dan pengecekan `key_version` hanya berlaku di instance API versi ini. Selama rollout, jangan
  biarkan instance lama (yang masih menerima penulisan family tanpa pengecekan dan masih punya `rotate-key`) berbagi
  database dengan instance baru yang sudah menerima rotasi: penulisan lewat instance lama setelah commit tersimpan
  dengan key yang sudah pensiun, dan rotasi yang sudah selesai tidak bisa memperbaikinya. Jalankan migrasi, ganti
  **semua** instance (dan worker Octane) ke versi ini, baru izinkan klien memulai rotasi. Aturan yang sama berlaku untuk
  rollback: setelah ada rotasi yang di-commit, versi sebelum ini tidak boleh dijalankan lagi terhadap database yang
  sama, karena rute penulisan family-nya tidak punya kunci tulis maupun pengecekan `key_version` dan `rotate-key`-nya
  mengganti key tanpa menyegel ulang. Rollback seperti itu butuh rencana kompatibilitas tersendiri.
  `secret_change` mengikuti aturan yang sama: instance lama **mengabaikan** field itu dan bisa menerima commit-nya sebagai
  rotasi biasa, jadi klien baru boleh mengirimnya setelah semua instance diganti.
- Admin yang merotasi menandatangani ulang semua data family. Setelah rotasi, `kid` setiap record adalah admin itu,
  bukan penulis aslinya. Siapa penulis aslinya tidak bisa lagi dibuktikan secara kriptografis.
- **Satu kandidat per `key_version`.** Klien membuat kandidat sekali untuk satu versi dan menyimpannya sebelum
  mengunggah apa pun. Kandidat yang sama dipakai untuk setiap percobaan berikutnya pada versi itu, termasuk setelah
  abort atau kedaluwarsa. Aturan lengkapnya ada di `Uangku-Mobile-Core-Lib/docs/core_crypto.md`.
- **Mengeluarkan anggota: revoke dulu, baru rotasi** (urutan diagram §9). Revoke tidak perlu menunggu: ia
  membatalkan rotasi yang sedang berjalan (lihat kunci tulis di atas). Kalau belum ada kandidat yang wrap-nya
  pernah diunggah, admin langsung merotasi ke versi berikutnya tanpa anggota itu. Kalau sudah ada kandidat versi N
  yang pernah dikirim, admin meng-commit kandidat N yang tersimpan itu dengan `member_keys` tanpa anggota yang
  dikeluarkan, lalu langsung merotasi lagi ke N + 1 tanpa mereka (N + 1 menyegel ulang semua data). Kandidat N
  tidak boleh diganti, karena wrap-nya untuk anggota itu sudah ditandatangani dan pernah dikirim: server yang dibobol
  bisa saja menyimpannya dan memberikannya. Data yang ditulis di bawah N sampai N + 1 di-commit dianggap bisa dibaca
  anggota yang dikeluarkan.
- Klien menyimpan `key_version` tertinggi yang pernah ia buka per family dan menolak `my-key` yang lebih lama
  (anti-rollback, sama seperti revisi di §4.3). Perangkat yang belum pernah melihat versi yang lebih baru tetap bisa
  disajikan versi lama oleh server yang dibobol. Menutup celah ini butuh bukti tepercaya tentang key yang berlaku
  (log transparansi family key atau perbandingan fingerprint-nya antar anggota), dan itu pekerjaan terpisah.
- **Flag rotasi.** Saat anggota yang bisa membuka family key dicabut atau keluar (punya wrap, atau family punya
  Family Secret Key §9.2), server mengisi `family_keys.rotation_required_at`. Nilainya tampil di `GET /family/{id}`
  dan `my-key`, dan dikosongkan oleh commit rotasi berikutnya; untuk family dengan Secret Key, hanya oleh commit yang
  juga mengganti Secret Key (`secret_change`, §9.1). Server tidak memaksa rotasi; FE yang menagihnya.

### 9.2 Family Secret Key (anggota membuka family key sendiri)

Rahasia bersama yang dibuat klien saat family dibuat dan ditampilkan di Family Kit. Formatnya sama dengan Secret Key
pengguna (`ORATA-`, atau `UANGKU-` untuk yang dibuat sebelum rebrand, + grup 6-6-5-5-5 Crockford base32,
`UangkuSecretKey.generate`; aturan prefix di §1 berlaku juga di sini). Anggota yang memegangnya membuka
family private key tanpa menunggu admin. Server tidak pernah melihat Secret Key maupun kunci turunannya.

```
KEK  = HKDF-SHA256(ikm = Secret Key persis seperti diformat ("ORATA-…" atau "UANGKU-…", dengan tanda hubung),
                   salt = 16 byte mentah id family (UUID tanpa tanda hubung, hex → byte),
                   info = "uangku-family-secret-v1", L = 32)
AAD  = "uangku-fsk-v1|<family id>|<key_version>|<secret_generation>"
secret_wrapped_private_key = SealedData(AES-256-GCM, KEK, PKCS#8 DER family private key, AAD)
                           = base64(0x02 ‖ iv12 ‖ ct ‖ tag16)
secret_kek = envelope v3 (§4.3) berisi KEK, disegel ke family key <key_version>,
             konteks (family_keys, <family id>, secret_kek, <family id>, <secret_generation>)
```

`secret_kek` disegel ke family key sehingga admin bisa membuat wrap untuk `key_version` baru saat rotasi tanpa mengetik
Secret Key. Admin mengambilnya lewat `GET /family/{id}/secret-wrap` (field `secret_kek`, hanya untuk admin), dalam
satu snapshot dengan `key_version` dan `secret_generation`: buka family key lama (lewat `my-key`), buka `secret_kek`
dengan key itu, lalu segel wrap untuk key baru dengan KEK tersebut dan `secret_generation` yang sama. `secret_generation` dimulai dari 1 dan naik setiap kali Secret Key diganti; 0 berarti family belum punya
Secret Key. Referensi PHP: `EncryptionHelper::familySecretKek()`, `familySecretWrapAad()` dan `familySecretKekAad()`.

Revisi konteks `secret_kek` adalah `secret_generation`, bukan `key_version`. Setelah Ganti Secret Key, `secret_kek`
lama dan baru bisa disegel ke family key yang sama; dengan generasi di konteks, server yang dibobol tidak bisa
menyajikan KEK Secret Key lama sebagai yang sekarang (pembukaan gagal di AAD). `key_version` tetap terikat karena
envelope disegel ke public key versi itu dan hanya terbuka dengan private key-nya. Klien tetap menyimpan
`secret_generation` tertinggi yang pernah dilihat per family dan menolak yang lebih rendah. Rotasi menyegel
`secret_kek` baru ke key versi baru dengan generasi yang sama, atau generasi + 1 bila commit membawa
`secret_change` (§9.1); `PUT /family/{id}/secret` memakai generasi + 1.

| Endpoint | Siapa | Isi |
|---|---|---|
| `POST /family` | pembuat | `secret_wrapped_private_key` + `secret_kek` opsional (keduanya atau tidak sama sekali), untuk `key_version` 1 dan `secret_generation` 1 |
| `GET /family/{id}/secret-wrap` | anggota `Active` | `{ public_key, key_version, secret_generation, secret_wrapped_private_key, secret_kek (hanya admin) }`, selalu versi terbaru; keanggotaan dicek ulang di bawah kunci baris family key (`403` bila sudah keluar); `404` bila tidak ada Secret Key; throttle 5/menit dan 30/jam per user; tercatat di `family_audit_logs` |
| `POST /family/{id}/my-key` | anggota `Active` tanpa wrap | `{ wrapped_private_key (env, kid = diri sendiri, untuk public key sendiri), key_version, recipient_public_key }`; `409` `already_granted`, `no_secret_key`, `data.key_version`, `data.user_id` |
| `PUT /family/{id}/secret` | admin | `{ secret_wrapped_private_key, secret_kek, key_version, secret_generation (tersimpan + 1) }`; `409` + `data.secret_generation` |
| `POST /family/{id}/rotation/commit` | admin pemulai | wajib membawa wrap baru dan `secret_generation`-nya bila family punya Secret Key; `secret_change: true` sekaligus mengganti Secret Key (§9.1) |

Alur anggota baru: join (§9.3), `GET secret-wrap`, turunkan KEK dari Secret Key (dari QR, atau diketik di "Enter
Family Key"), buka wrap, cocokkan public key hasilnya dengan `public_key`, lalu simpan wrap pribadi lewat
`POST my-key` supaya perangkat berikutnya tidak butuh Secret Key lagi.

**Model ancaman.** Siapa pun yang memegang Secret Key dan berstatus anggota `Active` bisa membuka family key, jadi
safety number bukan lagi gerbang masuk. Yang masih dijaga safety number adalah **penulis data**: library tetap menolak
membuka record dari signing key yang belum `verified`, jadi anggota yang masuk lewat Secret Key bisa membaca nama
family, tapi data yang ditulis anggota lain baru terbuka setelah verifikasi. Secret Key hilang dan tidak ada
admin → tidak ada pemulihan.

**Anggota yang dicabut** masih memegang Secret Key dan mungkin family key lama. Yang menahannya adalah **guard server**:
`secret-wrap` dan data family hanya disajikan ke anggota `Active`, keanggotaan dicek ulang di bawah kunci baris, hanya
versi terbaru, dengan audit dan rate limit. Rotasi setelah revoke **opsional** (keputusan produk); tanpa rotasi, risiko
berikut diterima: kalau database, backup, atau server bocor ke mantan anggota itu, ia bisa membaca data family,
termasuk yang ditulis setelah ia dicabut. Orang luar tanpa kunci tetap tidak bisa membaca apa pun.

Untuk menahannya secara kriptografis, keluarkan anggota itu lalu **rotasi dengan `secret_change: true`**. Dua langkah
terpisah tidak cukup, urutan mana pun:

- `PUT secret` lalu rotasi: KEK baru sempat disegel ke family key lama (`secret_kek`), yang mungkin ia simpan.
- Rotasi lalu `PUT secret`: family key baru sempat disegel dengan Secret Key lama, yang ia pegang.

Dalam satu commit, family key baru tidak pernah disegel dengan Secret Key lama dan KEK baru tidak pernah disegel ke
family key lama. Kandidat yang wrap-nya pernah dikirim dengan Secret Key lama (mis. commit-nya ditolak `409`) dianggap
sudah bisa dibukanya: commit kandidat itu, lalu langsung rotasi lagi dengan `secret_change: true`, sama seperti aturan
kandidat di §9.1. Rotasi terakhir itu **selalu** memakai Secret Key yang baru dibuat untuknya. Secret Key yang dipasang
di commit kandidat N (kandidat yang mungkin sudah bisa dibuka anggota itu) tidak boleh dibawa ke N + 1, karena KEK-nya
tersegel ke N. Jadi commit N cukup membawa Secret Key yang sekarang, tanpa `secret_change`. `PUT secret` tetap dipakai untuk Secret Key pertama atau mengganti Secret Key yang bocor ke orang yang
tidak pernah memegang family key. Data yang sudah pernah bisa ia baca tidak bisa ditarik kembali.

Anggota lain yang sudah punya wrap pribadi tidak butuh Secret Key baru untuk membuka data, tapi Family Kit lama tidak
berlaku lagi. Anggota yang belum punya wrap memakai Secret Key baru atau menunggu admin (`member-key`).

### 9.3 Undangan berbasis waktu (QR dinamis + kode 8 karakter)

Klien pengundang membuat `invite_secret` (32 byte acak), `K_q` (32 byte acak), dan id undangan (UUID v4 huruf
kecil), lalu:

```
totp_seed = HKDF-SHA256(invite_secret, salt kosong, info = "uangku-invite-totp-v1",    L = 32)
K_p       = HKDF-SHA256(invite_secret, salt kosong, info = "uangku-invite-preview-v1", L = 32)
sealed_preview = SealedData(K_p, JSON {family, inviter}, AAD "uangku-invite-v1|preview|<id>")
sealed_secret  = SealedData(K_q, Family Secret Key,      AAD "uangku-invite-v1|secret|<id>")
code(step) = Crockford base32 (8 karakter) dari 5 byte HMAC-SHA256(totp_seed, step sebagai 8 byte big-endian),
             diambil mulai offset (byte terakhir & 0x0f), step = floor(unix / 30)
```

`POST /family/{id}/invite` `{ id, totp_seed, unseal_key (K_q), sealed_preview }` (base64). Server menyimpannya 300
detik dan menolak id yang sudah dipakai (`409` `invitation_id_taken`). Frame QR dibuat ulang tiap 30 detik oleh klien dan
tidak pernah dikirim utuh ke server. Kode manual adalah `code` yang sama.

**Frame QR** — isi QR adalah objek JSON UTF-8 (tanpa spasi, urutan kunci bebas):

```json
{ "type": "uangku-invite-v1", "id": "<uuid>", "code": "<8 karakter>", "preview_key": "<base64>", "sealed_secret": "<base64>", "family_key": "<base64>" }
```

| Kunci | Isi |
|---|---|
| `type` | selalu `uangku-invite-v1`; nilai lain bukan undangan versi ini dan ditolak |
| `id` | id undangan, UUID huruf kecil kanonik (sama dengan `invitation_id` di join dan `{id}` di preview) |
| `code` | `code(step)` saat frame dibuat; pembaca menormalisasi seperti kode yang diketik |
| `preview_key` | `K_p`, base64 standar dari 32 byte |
| `sealed_secret` | SealedData base64 berisi Secret Key persis seperti diformat; **tidak ada** bila family tanpa Secret Key |
| `family_key` | sidik jari family key: base64 standar dari SHA-256 atas `public_key` family sebagai SPKI DER (bukan PEM, supaya baris baru tidak mengubah hasil); wajib ada bila `sealed_secret` ada |

`totp_seed`, `invite_secret`, dan `K_q` tidak pernah masuk QR. Pembaca menolak frame yang bukan objek JSON, `type`
yang lain, `id` yang bukan UUID, `code` yang tidak valid, `preview_key` yang bukan 32 byte, `sealed_secret`
yang strukturnya bukan satu Secret Key tersegel, atau `sealed_secret` tanpa `family_key` 32 byte.
Frame `sealed_secret` tanpa `family_key` memang tidak punya jalur kompatibilitas: belum ada klien rilis yang membuatnya.

Alur penjoin: baca frame → `GET /family/invite/{id}/preview`, buka `sealed_preview` dengan `preview_key` → `POST /family/join { invitation_id: id, code }` → buka `sealed_secret` dengan `unseal_key` dari respons
join → turunkan KEK (§9.2), buka `secret-wrap`, **cocokkan `public_key`-nya dengan `family_key`**, lalu `POST my-key`.
Kalau tidak cocok, key itu tidak dipakai dan tidak disimpan: bisa jadi family baru dirotasi, bisa jadi
server menyajikan key buatan orang yang memegang Secret Key. Penjoin saat itu sudah menjadi anggota, jadi ia **tidak join
lagi** (akan ditolak). Ia memilih salah satu: memindai QR baru dari pengundang hanya untuk membaca `family_key` yang
sekarang lalu mengulang `secret-wrap` dengan Secret Key yang sudah ia punya, atau menunggu admin memberi key lewat
`POST /family/{id}/member-key`. Kalau rotasinya memakai `secret_change`, atau Secret Key diganti lewat `PUT secret`,
Secret Key dari QR lama tidak membuka wrap lagi: ia butuh Secret Key baru dari admin lewat jalur tepercaya (diketik),
atau `member-key`. Server tidak pernah melihat isi QR, jadi ia tidak bisa
mengganti sidik jarinya. Penjoin lewat kode 8 karakter tidak punya sidik jari ini; risikonya diterima, karena penyerang
butuh Secret Key **dan** kendali atas server. Referensi klien: `FamilyInvites.qrFrame` / `parseQrFrame` di
Uangku-Mobile-Core-Lib.

- `GET /family/invite/{id}/preview` → `{ id, family, sealed_preview, member_count, expires_at }`, dibuka dengan `K_p`.
- `POST /family/join` `{ invitation_id, code }` (QR) atau `{ code }` (diketik; I/L → 1, O → 0, spasi dan tanda
  hubung diabaikan). Server menerima kode dari langkah sekarang ±1. Setiap tebakan memakai satu slot; tebakan salah ke-5
  membakar undangan. Hanya penjoin yang berhasil yang menerima `unseal_key` (`K_q`) untuk membuka `sealed_secret` dari
  QR. Penjoin lewat kode manual tidak punya QR, jadi ia mengetik Secret Key.
- Undangan tanpa field di atas tetap berjalan seperti dulu (`{ invitation_id, family_id }`, tanpa kode).

Risiko: tangkapan layar QR plus menang balapan join dalam ~60 detik memberi akses penuh. Setelah ada yang join,
undangan hangus dan `K_q` tidak pernah dirilis lagi. Referensi PHP: `App\Helpers\InviteTotp` (diuji dengan vektor
SHA-256 RFC 6238).

### 9.4 Nama anggota tersegel

`family_members.display_name` adalah envelope v3 yang ditulis anggota itu sendiri dan disegel ke family key, konteks
(`family_members`, user id anggota, `display_name`, id family, `display_name_revision`). Diatur lewat
`PUT /family/{id}/profile` `{ display_name, revision (tersimpan + 1), key_version }`, tampil di daftar anggota, dihapus
saat anggota keluar atau dicabut (revisinya tetap, jadi envelope lama tidak pernah cocok lagi), dan disegel ulang oleh
rotasi (setelahnya `kid` adalah admin yang merotasi). Anggota yang belum memegang family key belum bisa menamai dirinya.

Pembaca dan admin yang merotasi hanya menerima nama yang `kid`-nya anggota itu sendiri atau admin family; tanda tangan
anggota lain ditolak walaupun key-nya sudah terverifikasi. Server menegakkan hal yang sama saat menulis (`kid` =
pemanggil, baris miliknya sendiri). Daftar admin berasal dari server, jadi cek di klien mempersempit celah server yang
dibobol, bukan menutupnya.

**Admin yang diturunkan.** Nama anggota lain yang pernah ia tanda tangani saat merotasi tidak lagi diterima, karena klien
tidak bisa membuktikan nama itu ditulis sebelum atau sesudah ia diturunkan. Supaya itu jarang terjadi dan tidak pernah
menghambat rotasi:

- **Anggota:** kalau `kid` namanya sendiri bukan dirinya dan penanda tangannya masih admin, kliennya menyegel ulang nama
  itu lewat `PUT /family/{id}/profile`. Kalau penanda tangannya sudah bukan admin, klien meminta anggota itu mengisi
  namanya lagi, bukan menandatangani nama lama secara otomatis.
- **Pembaca:** nama yang ditolak ditampilkan seperti anggota tanpa nama.
- **Admin yang merotasi:** nama yang ditolak disegel sebagai teks kosong untuk revisi berikutnya, dan pembaca
  memperlakukan teks kosong sebagai tanpa nama. Rotasi tetap jalan; anggota itu mengisi namanya lagi kapan saja.

---

## 10. Pengecualian Email (admin-decryptable)

Email adalah satu-satunya field yang boleh dibuka server (untuk customer support).

- **Blind index** untuk lookup & login: `blind_index = HMAC-SHA256(MAIN_BLIND_INDEX_KEY, normalize(email))` — kolom
  `users.blind_index` (unique, indexed). Deterministik → `WHERE blind_index = ?` cepat, tanpa IV statis pada kolom
  `email`.
- **Nilai tersimpan** untuk dibaca admin: `email = AES-256-GCM(MAIN_SYSTEM_KEY, email)` dengan **IV acak** setiap kali (
  `EncryptionHelper::encryptEmail`/`decryptEmail`) — ini memperbaiki kelemahan lama (static IV → equality leak).
- **Category/sub-category** juga memakai primitif yang sama (`encryptSystem`/`decryptSystem`) untuk field terkait yang
  boleh dibaca admin (lihat `SubCategoriesRelationManager`).

```mermaid
flowchart LR
    E["email"] --> N["normalize (lowercase/trim)"]
    N --> BI["HMAC-SHA256(MAIN_BLIND_INDEX_KEY) → users.blind_index (lookup)"]
    N --> ENC["AES-256-GCM(MAIN_SYSTEM_KEY, IV acak) → users.email (admin baca)"]
```

`MAIN_SYSTEM_KEY` dan `MAIN_BLIND_INDEX_KEY` adalah kunci server yang **berbeda** (domain separation) — lihat
`.env.example`.

---

## 11. API Contract

| Endpoint                                | Request                                                                                                                        | Response                                                                      |
|-----------------------------------------|--------------------------------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------|
| `POST /auth/pre-register`               | `{ email }`                                                                                                                    | OTP terkirim                                                                  |
| `POST /auth/register`                   | `{ name, email, otp, uuid, salt, iterations?, auth_key, public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key, start_date_month? }` (throttle OTP publik, lihat di bawah) | `{ id, token, refresh_token }`                                   |
| `POST /auth/salt`                       | `{ email }` (throttle 20/menit)                                                                                                | `{ salt, iterations }` (selalu 600.000, juga untuk decoy)                     |
| `POST /auth/login`                      | `{ email, auth_key }` (throttle 10/menit)                                                                                      | `{ id, name, avatar, token, refresh_token, public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key }` |
| `POST /auth/refresh-token`              | `{ refresh_token }`                                                                                                            | token baru                                                                    |
| `POST /auth/pre-change-password`        | (auth)                                                                                                                         | mulai sesi OTP                                                                |
| `POST /auth/change-password`            | `{ old_auth_key, new_salt, new_iterations?, new_auth_key, new_wrapped_private_key, new_wrapped_sign_private_key, otp, uuid }` (throttle 5/menit) | ok; semua sesi dicabut                                     |
| `POST /auth/forgot-password`            | `{ email }`                                                                                                                    | mulai sesi OTP (jawaban sama untuk email tak dikenal)                         |
| `POST /auth/reset-password`             | `{ email, otp, uuid, new_salt, new_iterations?, new_auth_key, new_public_key, new_wrapped_private_key, new_sign_public_key, new_wrapped_sign_private_key }` (throttle OTP publik) | ok; semua sesi dicabut, family key user dihapus |
| `GET /user/{id}/keys`                   | — (auth; diri sendiri atau berbagi family/wallet, selain itu `404`)                                                           | `{ id, public_key, sign_public_key }`                                         |
| `POST /family`                          | `{ id, name (env), public_key, wrapped_private_key (env), secret_wrapped_private_key?, secret_kek? (env) }`                    | HTTP `201`; family + `revision: 1`, `key_version: 1`, `has_secret_key`, `secret_generation` |
| `PUT /family/{id}` (admin)              | `{ name (env), revision, key_version }`                                                                                                     | `{ id, revision }`; `409` + `data.revision` bila revisi bukan tersimpan + 1   |
| `GET /family/{id}`                      | —                                                                                                                              | family + `public_key, key_version, rotation_required_at, has_secret_key, secret_generation, member_count, member[]` |
| `GET /family/{id}/member`, `/admin`     | —                                                                                                                              | `[{ id, avatar, role, status, key_status, display_name, display_name_revision, … }]` |
| `PUT /family/{id}/profile`              | `{ display_name (env), revision, key_version }` (§9.4)                                                                         | `{ revision }`; `409` + `data.revision`                                       |
| `POST /family/{id}/invite` (admin)      | — , atau `{ id, totp_seed, unseal_key, sealed_preview }` (§9.3); throttle 10/menit                                             | `{ id, family, inviter_id, time_based, expired_at_datetime, expired_at_timestamp }` |
| `GET /family/invite/{id}/preview`       | — (throttle 30/menit)                                                                                                          | `{ id, family, sealed_preview, member_count, expires_at }`                    |
| `POST /family/join`                     | `{ invitation_id, family_id }`, `{ invitation_id, code }` atau `{ code }` (undangan sekali pakai; throttle 10/menit)            | `{ id, family, role, public_key, key_version, key_status, has_secret_key, unseal_key? }` |
| `POST /family/{id}/leave`               | —                                                                                                                              | ok; `409` + `data.reason = last_admin` bila admin `Active` terakhir dan masih ada anggota lain |
| `GET /family/{id}/my-key`               | —                                                                                                                              | `{ public_key, wrapped_private_key?, key_version, key_status, rotation_required_at, has_secret_key, secret_generation }` |
| `GET /family/{id}/secret-wrap`          | — (§9.2)                                                                                                                       | `{ public_key, key_version, secret_generation, secret_wrapped_private_key, secret_kek (admin) }`  |
| `POST /family/{id}/my-key`              | `{ wrapped_private_key (env), key_version, recipient_public_key }` (§9.2)                                                      | ok; `409`                                                                      |
| `PUT /family/{id}/secret` (admin)       | `{ secret_wrapped_private_key, secret_kek (env), key_version, secret_generation }` (§9.2)                                      | `{ secret_generation }`; `409`                                                |
| `GET /family/{id}/pending-keys` (admin) | —                                                                                                                              | `[{ user_id, public_key, sign_public_key }]`                                  |
| `POST /family/{id}/member-key` (admin)  | `{ user_id, wrapped_private_key (env), key_version, recipient_public_key }` — versi dan public key member yang dipakai saat menyegel | ok; `409` + `data.key_version` bila bukan versi tersimpan; `409` + `data.user_id` bila member sudah mengganti key (reset); `409` + `data.reason = already_granted` bila member sudah memegang wrap |
| `POST /family/{id}/rotation` (admin)    | `{ key_version }` (tersimpan + 1)                                                                                              | `{ id, key_version, expires_at }`; `409` + `data.expires_at` bila sudah ada rotasi; `409` + `data.key_version` |
| `GET /family/{id}/rotation/records` (admin pemulai) | `?page, per_page ≤ 200`                                                                                             | `{ data: [{ table, record_id, field, scope, revision, envelope }], meta }`     |
| `POST /family/{id}/rotation/records` (admin pemulai) | `{ rotation_id, records: [{ table, record_id, field, revision, envelope (env) }] }` (≤ 200)                                    | `{ staged }`; `400` bila bukan data hidup family ini; `409` + `data.revision` bila record berubah; `409` `rotation_replaced` bila rotasi lain sudah dimulai |
| `POST /family/{id}/rotation/commit` (admin pemulai) | `{ rotation_id, public_key, key_version, member_keys: [{user_id, wrapped_private_key (env), recipient_public_key}], secret_wrapped_private_key?, secret_kek?, secret_generation?, secret_change? }` (wajib semua pemegang kunci; wrap Secret Key wajib bila family punya, §9.2) | `{ key_version }`; `409` + `data.missing` bila ada record yang belum disegel ulang; `409` + `data.key_version`; `409` + `data.user_id` bila member sudah mengganti key |
| `DELETE /family/{id}/rotation` (admin)  | —                                                                                                                              | ok; staging dihapus, kunci tulis lepas                                        |
| `POST /wallet`                          | `{ id, name (env), amount (env), family_id?, key_version? }`                                                                                 | wallet + `revision: 1`                                                        |
| `GET /wallet`                           | `?family_id=` (hanya wallet family itu; tanpa = wallet personal)                                                               | item + `family_id`, `key_version` (null untuk personal), `role`; `meta.total_page` = jumlah halaman |
| `PUT /wallet/{id}` (admin wallet)       | `{ name (env), amount (env), revision, key_version? }` — keduanya disegel untuk revisi baru                                                  | `{ id, revision }`; `409` + `data.revision`                                   |
| `GET /transaction`                      | `?start_date, end_date, family_id?, wallet_id?, per_page ≤ 100, page, ...` — tanpa `family_id` = yang dicatat pemanggil; dengan `family_id` = yang dicatat siapa pun di wallet family itu yang bisa diakses pemanggil | item + `recorded_by` (pencatat), `users` (yang terakhir membuat/mengubah; rotasi key tidak mengubahnya, jadi penanda tangan envelope dibaca dari `kid`), `sub_categories` (null juga bila pemanggil tidak punya akses ke subkategori itu), `wallet: { id, name, family_id, key_version }` (dua terakhir null untuk personal), `transfer` (null, atau `{ id, direction, counterpart: { transaction_id, wallet_id } }`; `counterpart` null bila pemanggil tidak punya akses ke wallet lawannya) |
| `POST /transaction`                     | `{ transaction_id, wallet, category, amount (env), description? (env), balance (env), snapshot_id, transaction_date?, ... }` — `transaction_date` (`YYYY-MM-DD`, default hari ini WIB); `snapshot_id` (snapshot terakhir wallet) boleh dikosongkan hanya bila wallet belum punya snapshot | transaksi + `revision: 1` + `snapshot: { id, revision }`                      |
| `PUT /transaction/{id}`                 | `{ wallet, category, amount (env), description? (env, kosong = hapus), balance (env), snapshot_id, revision, transaction_date? (kosong = tetap), sub_category_id? (tidak dikirim = tetap, `null` = hapus), ... }` | transaksi; `409` + `data.revision`                                            |
| `DELETE /transaction/{id}`              | `{ wallet, snapshot_id, balance (env) }`                                                                                       | ok                                                                            |
| `POST /transaction/transfer`            | `{ transfer_id, transaction_date?, key_version?, out, in }`, tiap sisi `{ transaction_id, wallet, amount (env), description? (env), snapshot_id, balance (env) }` | `{ transfer_id, transaction_date, out, in }`, tiap sisi `{ transaction_id, wallet, revision, snapshot: { id, revision } }`; `400` + `data.transfer_id` bila id sudah dipakai (belum tentu transfer ini yang tercatat; cek lewat `GET /transaction`) |
| `PUT /transaction/transfer/{id}`        | `{ transaction_date? (kosong = tetap), key_version?, out, in }`, tiap sisi `{ wallet, amount (env), description? (env, kosong = hapus), revision, snapshot_id, balance (env) }` — `revision` = tersimpan + 1 untuk sisi itu; wallet tidak bisa diganti | seperti `POST`; `409` + `data.revisions: { out, in }` |
| `DELETE /transaction/transfer/{id}`     | `{ key_version?, out, in }`, tiap sisi `{ wallet, revision, snapshot_id, balance (env) }` — `revision` = yang tersimpan, **bukan** + 1 | ok; `409` + `data.revisions: { out, in }` |
| `POST /auth/pin/init`                   | (auth)                                                                                                                         | mulai sesi OTP                                                                |
| `POST /auth/pin`                        | `{ pin, pin_confirmation, otp, uuid }` (throttle 5/menit)                                                                      | ok                                                                            |
| `POST /auth/pin/verify`                 | `{ pin }` (throttle 5/menit)                                                                                                   | ok                                                                            |
| `POST /auth/pin/forgot`                 | `{ auth_key }`                                                                                                                 | mulai sesi OTP                                                                |
| `POST /auth/pin/reset`                  | `{ pin, pin_confirmation, otp, uuid }` (throttle 5/menit)                                                                      | ok                                                                            |
| `DELETE /auth/pin`                      | `{ pin, otp, uuid }` (throttle 5/menit)                                                                                        | ok                                                                            |
| `POST /auth/pin/devices`                | `{ pin }` (throttle 10/menit, §11.1)                                                                                           | `{ id, secret, expires_at }`                                                  |
| `POST /auth/pin/devices/{id}/unlock`    | `{ pin }` (throttle 10/menit, §11.1)                                                                                           | `{ secret, public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key }`; `410` = pakai password |
| `DELETE /auth/pin/devices/{id}`         | — (§11.1)                                                                                                                      | ok, juga bila perangkat sudah tidak ada                                       |
| `POST /auth/passkey/login/options`      | — (publik, §11.2)                                                                                                              | `{ challenge_id, options }`                                                   |
| `POST /auth/passkey/login`              | `{ challenge_id, credential, can_unlock }` (publik)                                                                            | seperti login + `salt, iterations, passkey_wrapped_private_key, passkey_wrapped_sign_private_key`; `{ email }` bila `can_unlock` = `false` |
| `POST /auth/passkey/unlock/options`     | —                                                                                                                              | `{ challenge_id, options }`; `410` bila akun tidak punya passkey              |
| `POST /auth/passkey/unlock`             | `{ challenge_id, credential }`                                                                                                 | `{ public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key, salt, iterations, passkey_wrapped_private_key, passkey_wrapped_sign_private_key }` |
| `GET /user/passkeys`                    | —                                                                                                                              | `{ passkeys: [{ id, credential_id, name, created_at, last_used_at }], max }`  |
| `POST /user/passkeys/code`              | `{ auth_key }`                                                                                                                 | `{ email, uuid }`                                                             |
| `POST /user/passkeys/options`           | `{ otp, uuid }` atau `{ grant }`                                                                                               | `{ challenge_id, options, grant }`                                            |
| `POST /user/passkeys`                   | `{ challenge_id, credential, name (≤ 40), wrapped_private_key, wrapped_sign_private_key }`                                     | `{ id, credential_id, name, created_at, last_used_at }`                       |
| `PUT /user/passkeys/{id}`               | `{ name }`                                                                                                                     | seperti di atas                                                               |
| `POST /user/passkeys/{id}/code`         | —                                                                                                                              | `{ email, uuid }`                                                             |
| `DELETE /user/passkeys/{id}`            | `{ otp, uuid }`                                                                                                                | ok, juga bila passkey sudah tidak ada                                         |

**Membuat dan me-reset PIN** mewajibkan OTP email:

- Buat: `POST /auth/pin/init` → `POST /otp/send/pin` (mengembalikan `uuid`) → `POST /auth/pin`.
- Reset: `POST /auth/pin/forgot` → `POST /otp/send/forgot-pin` (mengembalikan `uuid`) → `POST /auth/pin/reset`.
- OTP salah, `uuid` salah, OTP belum dikirim, sesi kedaluwarsa (5 menit), atau field kosong → `400`, PIN tidak berubah.
  Sesi OTP baru dihapus setelah berhasil.
- Percobaan dibatasi 5 request/menit per user, dengan kuota **terpisah** untuk `POST /auth/pin` dan
  `POST /auth/pin/reset` (lebih dari itu → `429`). Semua request dihitung, termasuk yang gagal validasi.

**Menonaktifkan PIN** (`DELETE /auth/pin`) mewajibkan PIN saat ini **dan** OTP email; access token saja tidak cukup.
Urutannya: `POST /auth/pin/init` → `POST /otp/send/pin` (mengembalikan `uuid`) → `DELETE /auth/pin`.

- OTP salah, `uuid` salah, PIN salah, sesi kedaluwarsa (5 menit), atau field kosong → `400`, PIN tetap aktif.
- PIN baru diperiksa setelah OTP dan `uuid` valid. Sesi OTP baru dihapus setelah berhasil, jadi PIN yang salah ketik bisa
  dicoba ulang dengan OTP yang sama. Tebakan PIN punya batas sendiri per sesi OTP (5 kali; tebakan PIN salah ke-5 →
  sesi dihanguskan), dan OTP yang benar tidak memakan jatah tebakan OTP. Tebakan itu juga dihitung ke batas PIN akun di
  bawah.
- Batas 5 request/menit dihitung per user dan **berbagi kuota** dengan `POST /auth/pin/verify` (lebih dari itu → `429`).

**Batas PIN salah per akun.** Lima PIN salah berturut-turut memblokir PIN akun itu. Hitungannya
(`user_keys.pin_failed_attempts`) mencakup semua perangkat dan semua endpoint yang memeriksa PIN: `POST /auth/pin/verify`,
`DELETE /auth/pin`, dan `/auth/pin/devices*`. Tebakan satu akun diperiksa bergantian di bawah lock baris, jadi request
paralel tidak bisa melewati batas.

- PIN salah → `400 Invalid PIN` dengan `data: { reason: "invalid_pin", attempts_left }`.
- Diblokir → PIN tidak diperiksa lagi, walau benar: `data: { reason: "pin_blocked", attempts_left: 0 }`, status `400`
  (`410` pada unlock). Semua perangkat unlock PIN dihapus.
- PIN yang benar mengembalikan hitungan ke 0 selama belum diblokir. Blokir dilepas oleh login password, reset PIN oleh
  user (butuh `auth_key`), atau "Reset PIN" admin.

**"Reset PIN" dari admin panel** menghapus hash PIN dan menonaktifkan PIN (`is_pin_enabled = false`). User membuat PIN
baru lewat alur buat PIN di atas. Akun yang di-reset sebelum perilaku ini bisa tersisa berstatus aktif tanpa hash:
`verify` dan `DELETE` membalas `400 Invalid PIN`. Pulihkan dengan menjalankan "Reset PIN" sekali lagi, atau lewat alur
reset PIN oleh user.

**OTP email pada alur auth** (register, reset password, ganti password):

- `otp` wajib 6 digit dan `uuid` wajib string; keduanya dibandingkan persis (`hash_equals`).
- **Batas tebakan per OTP:** 5 kali OTP/`uuid` salah untuk satu OTP yang diterbitkan → sesi dihanguskan
  (`OtpAttempts`, pesan `Too many invalid OTP attempts, please request a new OTP!`; status `409` pada register, `400`
  pada reset/ganti password dan PIN) dan user harus meminta OTP baru.
  Penghitungnya atomik di Redis, jadi tebakan paralel tidak bisa lolos di bawah batas: setiap tebakan mengambil slot
  bernomor sebelum dibandingkan. Sesi hangus lewat dua jalan: tebakan salah di slot terakhir (ke-5), atau request ke-6
  yang datang selagi kelima slot sudah terpakai, walau tebakan ke-5 belum selesai dinilai; request ke-6 itu ditolak
  tanpa dibandingkan. Keduanya membalas pesan dan status di atas, dan klien harus meminta OTP baru. Kegagalan dari slot sebelumnya
  tidak pernah menghanguskan sesi. Penghitung terikat ke satu sesi yang diterbitkan (namanya memuat hash nilai sesi), jadi OTP baru
  langsung mendapat jatah baru, dan request yang membaca sesi lama tidak bisa menghitung atau menghanguskan penggantinya.
  Berlaku untuk OTP register, reset/ganti password, dan PIN. Throttle per route di bawah tetap berlaku di atasnya.
- Sesi yang belum pernah dikirimi OTP (`/otp/send/*` belum dipanggil) membalas `400 Invalid OTP!`. OTP salah pada
  register tetap `409`, pada reset dan ganti password `400`.
- Route publik (`/auth/register`, `/auth/reset-password`, `/otp/send/register`, `/otp/send/forgot-password`): 10
  request/menit per IP **dan** 5 request/menit per email, kuota terpisah per route.
- Route ber-login (`/auth/change-password` dan `/otp/send/{change-password,pin,forgot-pin}`): 5 request/menit per user,
  kuota terpisah per route.
- `email` pada `/otp/send/register` dan `/otp/send/forgot-password` wajib string.

**Wallet dan transaksi family** wajib menyertakan `key_version` (versi family key yang dipakai menyegel). Selama rotasi
family key, semua penulisan data family dijawab `423` dengan `data.expires_at` (§9.1).

Semua field kripto dikirim sebagai string base64, dengan dua pengecualian:

- **Wrap private key akun sendiri.** Server menerima string apa saja sampai 16384 karakter dan tidak memeriksa isinya.
  Ini hanya berlaku untuk `wrapped_private_key` dan `wrapped_sign_private_key` di `/auth/register`, serta
  `new_wrapped_private_key` dan `new_wrapped_sign_private_key` di `/auth/change-password` dan `/auth/reset-password`.
  Server memang tidak memvalidasi formatnya, tapi klien **wajib** memakai container yang ditetapkan §4.1. Kalau tidak,
  klien lain (mis. web vs mobile) yang menerima wrap itu saat login tidak bisa membukanya.
- **Data finansial, `families.name`, dan wrap family key** (`family_member_keys.wrapped_private_key`) **wajib** berupa
  envelope v3 JSON (§4.3), bukan base64 dan bukan format bebas. Server menolak bentuk lain.

---

### 11.1 Unlock dengan PIN di perangkat

Saat terkunci (sesi masih hidup, kunci tidak ada di memori), perangkat yang terdaftar bisa membuka `unlockKey` dengan PIN,
tanpa password dan Secret Key. PIN 6 digit hanya punya 1.000.000 kombinasi, jadi blob yang disegel dengan PIN saja bisa
ditebak offline. Karena itu kunci penyegelnya butuh dua bagian:

| Disimpan di | Isi                                                                                                    |
|-------------|--------------------------------------------------------------------------------------------------------|
| Perangkat   | `unlockKey` yang disegel dengan kunci turunan dari PIN + `secret`, dilapis lagi device key non-extractable |
| Server      | `secret`: 32 byte acak per perangkat, dienkripsi `MAIN_SYSTEM_KEY` di `pin_unlocks`                    |

Server tidak pernah menerima `unlockKey` atau blob perangkat, dan hanya memberikan `secret` untuk PIN yang benar.

1. **Daftar:** `POST /auth/pin/devices` → `{ id, secret, expires_at }`. Klien menyegel `unlockKey`, menyimpan blob dan `id`,
   lalu membuang `secret`; `secret` tidak boleh disimpan di perangkat.
2. **Unlock:** `POST /auth/pin/devices/{id}/unlock` → `secret` dan wrapped keys. Klien membuka blob, lalu membuktikan
   pasangan kunci seperti saat login (§6).
3. **Sign out:** `DELETE /auth/pin/devices/{id}` sebelum logout, lalu hapus blob.

Aturan:

- Pendaftaran berlaku **30 hari** dan tidak diperpanjang oleh unlock, supaya user tetap ingat password. Server tidak tahu
  dari mana pendaftaran datang, jadi klien **wajib** mendaftar hanya setelah login password atau setelah memasang PIN,
  bukan setelah unlock PIN.
- `410` (`data.reason`: `device_gone` atau `pin_blocked`) berarti hapus blob dan minta password. `device_gone` (tidak
  dikenal, kedaluwarsa, dicabut) tidak memakan jatah PIN.
- Semua perangkat dihapus saat PIN dibuat, di-reset, atau dimatikan (juga oleh admin), saat kredensial diganti atau
  di-reset, dan saat PIN diblokir.
- Pendaftaran terikat ke sesi yang terakhir memakainya (daftar atau unlock). Men-sign out perangkat itu dari daftar
  perangkat (`docs/web-auth.md` §4.4) menghapus pendaftarannya; "sign out semua perangkat lain" menghapus semua
  pendaftaran selain milik sesi ini.

Batas yang diterima:

- PIN dikirim ke server untuk dicocokkan, jadi UI tidak boleh mengklaim PIN tidak pernah dikirim.
- Yang memegang blob perangkat **dan** `secret` (mis. server yang dibobol ditambah salinan perangkat) bisa menebak PIN
  offline. Salah satunya saja tidak cukup.
- Yang memegang perangkat dengan sesi hidup dan tahu PIN bisa membuka data.

---

### 11.2 Passkey

Satu passkey memasukkan user **dan** membuka datanya, tanpa password dan Secret Key. Bukti identitas memakai WebAuthn
biasa; kunci pembukanya memakai ekstensi WebAuthn **PRF**: authenticator menghasilkan 32 byte rahasia yang tetap per
passkey, dan hanya setelah user diverifikasi (biometrik atau kunci layar).

```
prfInput  = utf8("uangku-passkey-prf-v1")                              // tetap, sama untuk semua user
prfOutput = PRF(passkey, prfInput)                                     // 32 byte, tidak pernah meninggalkan klien
wrapKey   = HKDF-SHA256(prfOutput, salt = ∅, "uangku-passkey-wrap-v1", 32)
signKey   = HKDF-SHA256(prfOutput, salt = ∅, "uangku-passkey-sign-wrap-v1", 32)

passkey_wrapped_private_key      = AES-256-GCM(wrapKey, private key RSA)       // container §4.1, tanpa AAD
passkey_wrapped_sign_private_key = AES-256-GCM(signKey, private key signing)   // container §4.1, tanpa AAD
```

Plaintext yang disegel sama persis dengan isi `wrapped_private_key` / `wrapped_sign_private_key` milik login.
Input PRF harus tetap karena saat login belum diketahui user mana yang datang; hasilnya tetap berbeda per passkey.
**Test vector:** Set G (`setG_passkey_unlock`).

**Wajib di klien:**

- `prfOutput` tidak pernah dikirim. `credential.toJSON()` ikut memuat `clientExtensionResults.prf.results`: buang dulu.
  Server menolak (`400`) request yang memuatnya.
- `options` dari server **tidak** memuat ekstensi PRF. Klien menambahkan
  `extensions: { prf: { eval: { first: prfInput } } }` saat membuat dan memakai.
- Kalau PRF tidak memberi hasil, juga setelah passkey dipakai sekali, jangan simpan passkey itu.
- Setelah login atau unlock, buktikan pasangan kunci seperti login biasa (`KeyMismatch`, §6).
- Sesi dari passkey tidak punya `unlockKey` dan Secret Key.

**Login:** `login/options` → `navigator.credentials.get()` → `login`. `can_unlock` = apakah klien mendapat hasil PRF. Bila
`false`, server memverifikasi passkey lalu hanya membalas `{ email }`: tanpa sesi, token, atau kunci. Klien lanjut dengan
login password. Klien web memakai `X-Client-Type: web` seperti login (`docs/web-auth.md`).

**Unlock** (sesi hidup, kunci tidak di memori): `unlock/options` → `unlock`. Token tidak berubah. Jawaban `401` dari
`/auth/passkey/unlock*` berarti access token kedaluwarsa, jadi klien boleh refresh lalu mengulang `unlock/options`.

**Menambah** butuh password dan kode email, karena access token yang dicuri tidak boleh bisa memasang pintu masuk
permanen:

1. `POST /user/passkeys/code` `{ auth_key }` → password diperiksa, kode 6 digit dikirim → `{ email, uuid }`. Panggil lagi
   untuk kirim ulang; kode sebelumnya tidak berlaku.
2. `POST /user/passkeys/options` `{ otp, uuid }` → kode habis terpakai → `{ challenge_id, options, grant }`.
3. `navigator.credentials.create()`, lalu segel kedua private key.
4. `POST /user/passkeys`. Pemilik akun mendapat email pemberitahuan.

Bila dialog passkey dibatalkan atau gagal, ulangi langkah 2 dengan `{ grant }`: tidak perlu kode baru selama 5 menit sejak
kode diperiksa. Satu `grant` menghasilkan paling banyak satu passkey. Kalau jawaban langkah 4 hilang, baca
`GET /user/passkeys` dan cari `credential_id`-nya sebelum mengulang.

**Menghapus** (juga yang terakhir) butuh kode email: `POST /user/passkeys/{id}/code` → `{ email, uuid }`, lalu
`DELETE /user/passkeys/{id}` `{ otp, uuid }`. Kode hanya berlaku untuk passkey itu, dan baru habis setelah passkey
terhapus. Perangkat yang sudah masuk tetap masuk. **Ganti nama** tidak butuh kode.

**Kode dan challenge.** Kode berlaku 5 menit dan hangus setelah 5 tebakan salah (`OtpAttempts`, sama seperti OTP lain).
Challenge berlaku 5 menit, sekali pakai (juga bila gagal), dan hanya untuk tujuannya. Kode, `grant`, dan challenge selain
login terikat ke user, sesi, dan `token_version`.

Email dikirim setelah respons, jadi `200` dari `/code` **tidak** menjamin email sampai.

**Error** (`data.reason`):

| `reason`              | Status | Arti                                                                                    |
|-----------------------|--------|-----------------------------------------------------------------------------------------|
| `passkey_unknown`     | `410`  | Bukan passkey akun mana pun, atau bukan milik akun ini. Bukan `401`, supaya klien tidak mengira access token kedaluwarsa |
| `passkey_invalid`     | `400`  | Challenge kedaluwarsa atau terpakai; tanda tangan, origin, atau counter ditolak          |
| `passkey_limit`       | `409`  | Sudah 10 passkey                                                                        |
| `passkey_exists`      | `409`  | Passkey ini sudah terdaftar                                                             |
| `passkey_unavailable` | `503`  | Passkey dimatikan di server (`PASSKEY_ALLOWED_ORIGINS` kosong)                          |
| `invalid_credentials` | `400`  | `auth_key` salah                                                                        |
| `code_invalid`        | `400`  | Kode salah                                                                              |
| `code_expired`        | `400`  | Kode atau `grant` kedaluwarsa, sudah terpakai, atau bukan untuk sesi/passkey ini         |
| `code_burned`         | `400`  | Lima tebakan salah; minta kode baru                                                     |

**Batas laju:** kirim kode 5/menit dan 20/jam per user, 20/menit per IP (tambah dan hapus berbagi kuota); login 10/menit
dan `login/options` 20/menit per IP.

**Kredensial berubah:** ganti password atau Secret Key **tidak** menghapus passkey, karena private key-nya sama. Reset
password menghapus semuanya dalam transaksi yang sama.

**Konfigurasi:** `PASSKEY_RP_ID` (produksi `orata.id`; mengubahnya mematikan semua passkey) dan `PASSKEY_ALLOWED_ORIGINS`
(harus di domain itu, HTTPS kecuali `localhost`). Diperiksa saat boot.

Batas yang diterima:

- Siapa pun yang bisa memakai passkey bisa membuka data. Passkey yang disinkronkan mengikuti keamanan akun Apple, Google,
  atau password manager-nya.
- Passkey yang ditambahkan penyusup bertahan setelah password diganti. Karena itu pemilik selalu diberi tahu lewat email.
- User yang kehilangan akses email tidak bisa menambah atau menghapus passkey.

---

## 12. Tanggung Jawab Server (state final)

| Data                                 | Bentuk di server                                        | Server bisa baca?                            |
|--------------------------------------|---------------------------------------------------------|----------------------------------------------|
| Password                             | — (tak pernah dikirim)                                  | ❌                                            |
| Secret Key (`ORATA-` / `UANGKU-`)    | — (tak pernah dikirim)                                  | ❌                                            |
| authKey                              | `bcrypt(authKey)` di `users.password`                   | ❌                                            |
| unlockKey                            | — (tak pernah keluar device)                            | ❌                                            |
| private_key                          | `wrapped_private_key` (AES-GCM client-side)             | ❌                                            |
| public_key                           | plaintext                                               | (publik)                                     |
| signing private key                  | `wrapped_sign_private_key` (AES-GCM client-side)        | ❌                                            |
| sign_public_key                      | plaintext                                               | (publik)                                     |
| wallet/txn/saldo/nama family         | envelope v3 client-side (AAD + tanda tangan)            | ❌ (dan tak bisa dipalsukan/dipindah)         |
| family private key                   | `wrapped_private_key` per-member (envelope v3)          | ❌                                            |
| `revision`, `key_version`            | integer plaintext                                       | ✅ (dijaga server, dikunci di AAD)            |
| kategori, tipe, waktu, relasi        | plaintext                                               | ✅ (metadata, lihat §1)                       |
| **email**                            | AES-256-GCM (`MAIN_SYSTEM_KEY`, IV acak) + blind_index  | ✅ **(satu-satunya pengecualian, by design)** |
| category/sub-category (admin-facing) | AES-256-GCM (`MAIN_SYSTEM_KEY`)                         | ✅ (non-finansial, admin-managed)             |
| refresh token                        | SHA-256 hash                                            | ❌                                            |
| PIN                                  | bcrypt (unlock lokal/gating aksi, bukan kunci enkripsi) | ❌ (hash only)                                |
| bungkus kunci passkey                | `wrapped_private_key`, `wrapped_sign_private_key` di `passkeys` (AES-GCM client-side) | ❌ (§11.2)                                    |
| passkey: public key, nama, waktu pakai | plaintext                                              | ✅                                            |
| `secret` unlock PIN                  | AES-256-GCM (`MAIN_SYSTEM_KEY`)                         | ✅ (setengah kunci; tak membuka apa pun tanpa blob perangkat, §11.1) |

---

## 13. Panduan Implementasi Klien

### 13.1 Kotlin Multiplatform (Android/iOS)

- **KDF/HKDF/HMAC/AES-GCM:** library kripto multiplatform (mis. `cryptography-kotlin`) → JCA di Android,
  CommonCrypto/Security.framework di iOS.
- **RSA-OAEP:** JCA (`RSA/ECB/OAEPWithSHA-256AndMGF1Padding`) / `SecKeyCreateEncryptedData` (`rsaEncryptionOAEPSHA256`).
- **Penyimpanan:** Android Keystore / iOS Keychain untuk cache `unlockKey` (dibuka via PIN/biometrik lokal — server
  tidak terlibat).
- **BIP39** opsional untuk menampilkan secret key sebagai frasa yang mudah dibackup.

### 13.2 Web (Vue JS)

- **WebCrypto (`crypto.subtle`)** untuk semua primitif: `deriveBits` (PBKDF2), HKDF, AES-GCM, RSA-OAEP.
- **600k iterasi PBKDF2** sebaiknya di **Web Worker** agar tidak blocking UI.
- **Penyimpanan:** IndexedDB untuk blob; hindari menyimpan `unlockKey` di storage biasa tanpa proteksi tambahan. Untuk
  unlock dengan PIN, pakai skema §11.1.

### 13.3 Kesamaan wajib

- Encoding password: **UTF-8 NFC** — WAJIB, semua klien. PHP (`hash_pbkdf2`) **tidak** menormalisasi
  apapun secara internal — byte password masuk apa adanya ke PBKDF2. Kalau satu klien mengirim NFD
  (mis. macOS keyboard untuk `café` menghasilkan `e` + combining acute) dan klien lain mengirim NFC
  (mis. Android keyboard menghasilkan U+00E9), `authKey` yang dihasilkan berbeda dan login gagal
  permanen untuk password non-ASCII — tidak akan pernah muncul di test, hanya kena user asli.
  Mobile (KMP) adalah klien pertama yang mengimplementasikan kontrak ini — normalisasi NFC wajib
  dilakukan di sisi klien sebelum PBKDF2, bukan diasumsikan atau dilakukan server. Test vector
  (`docs/test-vectors/kdf-vectors.json` Set A) menyertakan kasus NFC vs NFD eksplisit untuk
  memverifikasi ini, bukan hanya diasumsikan benar.
- Email normalize: lowercase + trim sebelum blind index (server melakukan ini di `EncryptionHelper::blindIndex`).
- Verifikasi hasil klien terhadap test vectors sebelum integrasi (§4.2) — pastikan `authKey` byte-identik dengan
  referensi PHP.

---

## 14. Catatan Migrasi & File Kritis

Greenfield → migrasi diedit langsung (tanpa dual-read/backward-compat shim).

- `app/Helpers/EncryptionHelper.php` — primitif final (§4).
- `app/Services/Auth/AuthService(Implement).php`, `app/Http/Controllers/Api/AuthController.php` —
  registrasi/login/ganti-kredensial ZK.
- `database/migrations/0001_01_01_000000_create_users_table.php` (+`blind_index`),
  `..._000004_create_user_keys_table.php` (`salt` ganti `hashed_key`),
  `2024_09_22_095203_create_family_keys_table.php` (hanya `public_key`),
  `2026_07_14_090000_create_family_member_keys_table.php` (baru).
- `app/Services/Family/FamilyService(Implement).php`, `app/Http/Controllers/Api/FamilyController.php` — per-recipient
  wrapping & rotasi.
- `app/Services/Wallet/WalletService(Implement).php` — berhenti enkripsi server-side.
- `app/Services/Pin/PinServiceImplement.php` — fix bug OTP-tidak-diverifikasi di `createPin`; `forgotPin` kini pakai
  `authKey`, di-peppered lewat `EncryptionHelper::hashSecret/validateSecret()` sama seperti authKey login.
- `app/Repositories/UserSession/UserSessionRepositoryImplement.php` — refresh token di-hash SHA-256.
- `app/Providers/AppServiceProvider.php::boot()` — guard startup: `MAIN_SALT_KEY`/`MAIN_SYSTEM_KEY`/
  `MAIN_BLIND_INDEX_KEY` harus ≥ 32 karakter kalau sudah di-set (tidak menolak yang kosong/unset, supaya
  tidak merusak `migrate --force` di CI yang jalan sebelum env var testing tersedia) — lihat §4 catatan
  verifier hash.
- `database/migrations/2026_07_17_150000_add_iterations_to_user_keys_table.php` — kolom
  `user_keys.iterations` (default 600.000), dasar §11 `iterations` per-user.
- `app/Console/Commands/GenerateKdfVectors.php` (`php artisan uangku:kdf-vectors`) — generator test
  vectors Set A-F; belum pernah dijalankan atas DB dev nyata & commit hasilnya (§15).
- **Envelope v3 & hardening (Desember 2026):**
  - `database/migrations/2026_12_03_000000_add_envelope_v3_columns.php` — `user_keys.sign_public_key`/
    `wrapped_sign_private_key`, `revision` di `wallets`/`transactions`/`families`/`wallet_snapshots`
    (unik per wallet), `family_keys.key_version`.
  - `app/Helpers/EncryptionHelper.php` — `envelopeAad()`, `envelopeSignedMessage()`, `sealEnvelope()`,
    `isEnvelopeV3()`, `isEcPublicKey()`, `ecdsaSign/ecdsaVerify()`, `generateSigningKeyPair()`, `wrapSigningKey()`.
  - `app/Rules/EnvelopeV3.php`, `EcPublicKey.php`, `RsaPublicKey.php`, `RawSalt.php` — validasi bentuk.
  - `app/Exceptions/RevisionConflictException.php` — dipetakan ke `409` oleh controller wallet/transaksi/family.
  - `app/Helpers/OtpAttempts.php` — batas 5 tebakan per OTP.
  - `config/uangku.php` — `MAIN_*` dibaca lewat `config()` (aman untuk `config:cache` dan Octane).
  - `UserService::getPublicKeys()` + `GET /user/{id}/keys`.
- `docs/faq-backend-response.md` — balasan terstruktur ke review tim Mobile yang memicu semua perubahan
  di [PR #188](https://github.com/uangkuid/Uangku-BE/pull/188); referensi berguna untuk histori keputusan (mis. kenapa
  literal `'user-salt'` diganti per-user raw salt di §4.2).
- `app/Http/Resources/BaseResponse.php`, `PaginationResponse.php` — enkripsi respons (`IS_NEED_ENCRYPT`) dihapus total.
- `.env.example` — `MAIN_SYSTEM_KEY`, `MAIN_BLIND_INDEX_KEY` baru; `MAIN_SECRET_KEY`/`MAIN_STATIC_IV` dihapus (
  obsolete).
- **Dihapus (superseded, bukan hilang fitur):** `UserService::preRegenerateSecretKey/generateSecretKey`,
  `OtpService::sendChangeSecretKey`, Console Commands `EncryptAsymmetricCommand`/`GenerateSecretKey` — lihat §7 untuk
  penggantinya.

---

## 15. Checklist Verifikasi

> **Catatan penting soal cara membaca checklist ini:** sebelum review tim Mobile
> (`faq-backend.md`, Juli 2026), item-item di bawah yang bercentang memberi rasa aman yang keliru —
> keduanya membuktikan **self-consistency** (kode konsisten dengan dirinya sendiri), bukan
> **konsistensi dengan kontrak** (kode konsisten dengan §4.2 yang didokumentasikan). Itulah persis
> kelas bug yang menyebabkan Blocker #1: seeder dan test sama-sama hijau selamanya sambil memuat dua
> derivasi yang tidak akan pernah bisa saling login. Checklist di bawah sudah ditandai ulang untuk
> membedakan dua hal itu secara eksplisit.

**Self-consistency (kode konsisten dengan dirinya sendiri — TIDAK membuktikan kontrak dipatuhi):**

- [x] Unit test `EncryptionHelper`: AES-GCM round-trip, tamper detection, PBKDF2/HKDF determinism, blind index, email
  round-trip.
- [x] Test "server tak pernah menerima password/secret key mentah" (`AuthControllerTest`).
- [x] Test dua-faktor: salah password saja ATAU salah secret key saja → login gagal (
  `test_login_fails_when_only_*_factor_is_wrong`) — ini membuktikan derivasi lokal di test konsisten
  dengan dirinya sendiri, **bukan** bahwa derivasi itu sama dengan yang dipakai seeder atau klien nyata.
- [x] `/auth/salt` mengembalikan salt **deterministik** untuk email tak dikenal — determinisme saja,
  **bukan** indistinguishability (lihat baris di bawah untuk properti yang sebenarnya dijanjikan).
- [x] Full suite (`php artisan test`, termasuk test family/wallet yang butuh koneksi DB nyata) dijalankan di CI
  (`.github/workflows/tests.yml`) pada [PR #187](https://github.com/uangkuid/Uangku-BE/pull/187), sudah merged ke
  `main`.
- [x] `./vendor/bin/pint` bersih di semua file yang disentuh oleh perubahan Blocker #1/Temuan A/Temuan B
  ([PR #188](https://github.com/uangkuid/Uangku-BE/pull/188), merged).

**Properti lintas-implementasi (yang benar-benar dijanjikan kontrak §4.2 & §6 — WAJIB sebelum dianggap selesai):**

- [x] Seeder dan test suite memanggil **satu** fungsi kanonik (`EncryptionHelper::deriveUnlockKey()`/
  `deriveAuthKey()`) untuk derivasi 2SKD, tidak menuliskan ulang langkahnya masing-masing — Blocker #1
  secara konstruksi tidak bisa terulang kalau ini dipenuhi. `UserSeeder.php` dan
  `AuthControllerTest::deriveAuthKey()` sudah memanggil fungsi kanonik ini per [PR #188](https://github.com/uangkuid/Uangku-BE/pull/188).
- [x] Test decoy salt mengecek **indistinguishability** (byte hasil `base64_decode` tidak melulu
  `[0-9a-f]`), bukan hanya determinisme — Temuan A. Lihat
  `AuthControllerTest::test_salt_decoy_is_indistinguishable_from_a_real_salt()`.
- [x] Test regresi: PIN/authKey salah tetap ditolak walau pepper (`MAIN_SALT_KEY`) panjang (88 karakter) —
  Temuan B. Lihat `EncryptionHelperTest::test_hash_secret_rejects_wrong_secret_even_with_long_pepper()`.
- [ ] Test vectors (`docs/test-vectors/kdf-vectors.json`) di-generate dari `EncryptionHelper` (via
  `php artisan uangku:kdf-vectors`, ditambahkan di [PR #188](https://github.com/uangkuid/Uangku-BE/pull/188))
  dan di-commit ke repo — command-nya sudah ada, tapi output belum di-generate dari DB dev nyata &
  di-commit (butuh Set D otentik, bukan fallback sintetik).
- [ ] **Test vectors byte-identik lintas KMP/Vue** — **JANGAN dicentang** sampai ada klien nyata (KMP
  atau Vue) yang benar-benar menjalankan vector itu dan melaporkan hasilnya cocok. Ini satu-satunya
  baris yang benar-benar menangkap kelas bug Blocker #1 — centang manual tanpa validasi klien nyata
  sama saja dengan checklist sebelumnya.

**Envelope v3 & hardening (Desember 2026):**

- [x] `EnvelopeV3Test` (PHP): AAD kanonik, bagian konteks yang ditolak, layout `msg`, ECDSA raw `r‖s` (32 tanda
  tangan supaya `r`/`s` berawalan nol ikut teruji), wrap signing key, ciphertext terikat ke konteks, cek bentuk.
- [x] `EnvelopeV3ApiTest` (PHP): id buatan klien, `kid` = penulis, revision + `409` untuk wallet/transaksi/family,
  nomor snapshot, catatan terhapus, `key_version`, `GET /user/{id}/keys` (orang asing = `404`).
- [x] OTP hangus setelah 5 tebakan, semua sesi mati setelah ganti/reset password, `forgot-password` tidak membedakan
  email, `iterations` ≠ 600.000 ditolak, undangan family sekali pakai, rotasi yang tidak lengkap ditolak.
- [x] Core lib `EnvelopeV3VectorTest` lulus Set F buatan PHP di Android host dan JS (Node): AAD, `msg`,
  verifikasi tanda tangan PHP, `wrapped_sign_private_key`, dan ketujuh varian rusak ditolak. Belum dijalankan di
  iOS simulator (butuh macOS).
- [ ] Langkah RSA-OAEP-SHA256 di `ek` belum di-vector-kan lintas PHP↔klien (Set E/F masih memakai `ek` pengisi;
  PHP 8.5 bisa membuatnya lewat `openssl_public_encrypt(..., digest_algo: 'sha256')`); round-trip-nya baru diuji
  di dalam core lib.
- [x] `FamilyKeyRotationTest` (PHP): rotasi penuh menyegel ulang family, wallet, transaksi (termasuk
  `wallet_transactions.amount`) dan snapshot terbaru (baris baru); `423` di setiap jalur tulis selama rotasi;
  `key_version` lama → `409`; cakupan kurang dan revisi yang berubah → `409` dan rotasi tetap terbuka; abort dan
  kedaluwarsa tidak mengubah data; admin lain → `403`; record family lain, personal, dan transaksi terhapus ditolak;
  `rotate-key` sudah tidak ada.
- [x] Core lib `FamilyKeyringTest.rekey_*` dan `UangkuCryptoTest` (JS): `rekey` memindahkan record ke key kandidat di
  revisi berikutnya, menolak penulis yang tidak terverifikasi tanpa tanda tangan baru, dan hanya ke versi berikutnya.
- [ ] End-to-end setelah aplikasi terintegrasi: grant family key dengan fingerprint ter-scan berhasil; server yang
  menukar `public_key` member berujung `Changed` dan grant diblokir.
- [x] Re-seal di core lib (§7.3): `HybridEnvelopeTest` (verifikasi dengan key yang disimpan, menolak isi yang tidak
  terverifikasi, tetap di record/field/scope yang sama, revisi tidak mundur), `KeyIdentityTest` (key disimpan hanya
  bila cocok dengan pin, key tukaran tidak pernah disimpan, key lama sendiri tetap ada setelah login ulang, key
  `Unverified` tidak ditawarkan untuk re-seal sampai diverifikasi, tidak ada eviction), dan
  `resealEnvelope` di `UangkuCryptoTest` (JS).
- [ ] End-to-end re-seal setelah aplikasi terintegrasi: anggota reset password, perangkat baru anggota lain menampilkan
  "menunggu verifikasi ulang", lalu penulis (atau anggota yang menyimpan key lamanya) menyegel ulang dan perangkat baru
  itu bisa memverifikasi.
