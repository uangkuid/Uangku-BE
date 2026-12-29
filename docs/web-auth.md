# Kontrak Autentikasi untuk Web Client (Vue SPA)

Dokumen ini adalah kontrak antara backend dan web client. Client mobile (KMP) tidak
perlu mengubah apa pun: tanpa header `X-Client-Type`, perilaku API sama seperti
sebelumnya.

## 1. Ringkasan

| | Mobile | Web |
|---|---|---|
| Header `X-Client-Type: web` | tidak dikirim | **wajib** di `register`, `login`, `refresh-token`, `logout` |
| Access token | body response, dikirim sebagai `Bearer` | sama, disimpan **di memori saja** |
| Refresh token | body request & response, disimpan di Keystore/Keychain | **HttpOnly cookie**, tidak pernah terbaca JavaScript |
| Header `Origin` | tidak diperlukan | wajib di `login`, `refresh-token` & `logout` (dikirim otomatis oleh browser) |

**Topologi:** same-origin. SPA di `https://app.uangku.id`, dan `/api` di origin yang
sama di-reverse-proxy ke Laravel. Cross-origin dengan cookie **tidak didukung**.

`X-Client-Type` hanya memilih cara refresh token dikirim. Header ini tidak memberi
hak akses apa pun.

## 2. Header

| Header | Kapan | Nilai |
|---|---|---|
| `X-Client-Type` | `register`, `login`, `refresh-token`, `logout` | `web` |
| `Authorization` | endpoint terproteksi, termasuk `logout` | `Bearer <access token>` |
| `Accept` | semua request | `application/json` |
| `Origin` | `login`, `refresh-token`, `logout` | diisi browser; harus ada di `AUTH_WEB_ALLOWED_ORIGINS` |

Kalau web client satu origin dengan API (`/api` di-reverse-proxy), `credentials:
'same-origin'` sudah cukup. Kalau web client ada di origin lain dari site yang sama
(`app.uangku.id` → `uangku.id/api`), pakai `credentials: 'include'` dan isi
`CORS_ALLOWED_ORIGINS` (§7).

## 3. Cookie refresh token

| Atribut | Nilai |
|---|---|
| Nama | `AUTH_WEB_COOKIE_NAME`, default `__Host-uangku_rt` |
| `HttpOnly` | selalu |
| `Secure` | `AUTH_WEB_COOKIE_SECURE`, default `true` |
| `SameSite` | `Strict` |
| `Path` | `/` |
| `Domain` | tidak diset |
| `Max-Age` | `JWT_REFRESH_TOKEN_TTL_DAYS` dalam detik (default 604800), diperbarui setiap rotasi |

Client tidak perlu, dan tidak bisa, membaca atau menulis cookie ini.

## 4. Endpoint

Semua response memakai amplop `{ "status", "message", "data" }`. Semua response di
bawah `/api/auth` diberi `Cache-Control: no-store`.

### 4.1 `POST /api/auth/register` dan `POST /api/auth/login`

Body request sama untuk kedua mode (lihat `docs/encryption.md`). `register` tidak membaca cookie.

`login` mode web **membaca** cookie refresh yang dibawa browser: kalau itu token sesi
aktif milik akun yang sama, sesi tersebut diteruskan (perangkat yang sama tidak muncul
dua kali di daftar perangkat, §4.4) dan token lamanya diganti. Seperti setelah rotasi
(§6.2), token lama itu masih diterima `refresh-token` selama
`JWT_REFRESH_TOKEN_GRACE_SECONDS` (60) selama sesi penerusnya belum dipakai, dan
pemakaiannya menggantikan token yang baru. Karena itu jalankan login di dalam lock yang
sama dengan refresh (§6.2). Cookie milik akun lain, sudah dicabut, atau kedaluwarsa
diabaikan. Karena membaca cookie, `login`
web wajib membawa `Origin` yang ada di allowlist; selain itu `403` (§7).

Response sukses mode **web** (`201` register, `200` login) ditambah header
`Set-Cookie`:

```jsonc
// login
{
  "status": 200,
  "message": "Login successful",
  "data": {
    "id": "…",
    "name": "…",
    "avatar": null,
    "token": "<access token>",
    "public_key": "…",
    "wrapped_private_key": "…"
  }
}
```

```jsonc
// register
{ "status": 201, "message": "Account created successfully", "data": { "id": "…", "token": "<access token>" } }
```

Mode **mobile**: sama, ditambah `data.refresh_token`, tanpa `Set-Cookie`.

Kode error tidak berubah dan tidak menyentuh cookie.

### 4.2 `POST /api/auth/refresh-token`

**Web:** tanpa body. Refresh token dibaca dari cookie. `Authorization` tidak
diperlukan; kalau access token milik user yang sama ikut dikirim, token itu
di-blacklist.

```jsonc
// 200 + Set-Cookie (refresh token hasil rotasi)
{ "status": 200, "message": "Refresh token successful", "data": { "token": "<access token baru>" } }
```

**Mobile:** body `{ "refresh_token": "…" }`, response `data.token` dan
`data.refresh_token`.

| Status (web) | Arti | Cookie | Yang dilakukan client |
|---|---|---|---|
| `200` | Berhasil | dirotasi | Simpan `data.token` di memori |
| `400` | `refresh_token` ikut dikirim di body | tetap | Bug di client, perbaiki |
| `401` | Cookie tidak ada, expired, tidak valid, sudah dicabut, atau dipakai ulang | **dihapus** | Tampilkan login |
| `403` (akun) | Akun suspended/banned | **dihapus** | Tampilkan login beserta `message` |
| `403` `Origin not allowed` | `Origin` tidak ada di allowlist | tetap | Salah konfigurasi server/proxy |
| `429` | Rate limit (20/menit) | tetap | Tunggu sesuai `Retry-After`, **jangan** logout |
| `5xx` / jaringan | Gangguan | tetap | Coba lagi nanti, **jangan** logout |

### 4.3 `POST /api/auth/logout`

Butuh access token yang masih valid. Sesinya berakhir saat itu juga, termasuk access
tokennya. Refresh token yang sudah logout dan dipakai lagi hanya dijawab `401`;
perangkat lain tidak terpengaruh.

**Web:** tanpa body. Refresh token dibaca dari cookie dan harus milik user yang sama
dengan access token.

| Status (web) | Arti | Cookie | Yang dilakukan client |
|---|---|---|---|
| `200` | Sesi dicabut | **dihapus** | Buang state lokal |
| `400` | `refresh_token` ikut dikirim di body | tetap | Bug di client |
| `401` | Access token expired/tidak ada, atau cookie tidak ada / tidak valid | tetap | Refresh, lalu ulangi sekali. Kalau refresh juga `401`, anggap sudah logout |
| `403` | Cookie milik user lain (login ulang di tab lain), origin ditolak, atau akun diblokir | tetap | Buang state lokal tab ini, jangan ulangi |

**Mobile:** body `{ "refresh_token": "…" }`, tidak berubah.

### 4.4 Perangkat yang sedang login

Butuh access token (`Authorization: Bearer`). Tidak membaca cookie, jadi sama untuk web
dan mobile.

| Endpoint | Hasil |
|---|---|
| `GET /api/user/sessions` | `data`: daftar sesi aktif, perangkat ini paling atas, lalu yang paling baru dipakai |
| `DELETE /api/user/sessions/{id}` | Sign out satu perangkat. `200` juga kalau sudah tidak ada; `400` kalau `id` perangkat ini (pakai `logout`). 20/menit |
| `DELETE /api/user/sessions` | Sign out semua perangkat lain, `data.revoked` = jumlahnya. 10/menit |

```jsonc
// GET /api/user/sessions
{
  "status": 200,
  "message": "Success get sessions",
  "data": [
    {
      "id": "…",                      // tetap sama walau token dirotasi
      "device_name": "Chrome on Windows", // bisa null (user agent tak dikenali, atau sesi lama)
      "device_type": "computer",      // "phone" | "tablet" | "computer" | null
      "is_current": true,
      "signed_in_at": "2026-12-29T09:00:00+07:00",
      "last_active_at": "2026-12-29T10:15:00+07:00" // presisi ±5 menit
    }
  ]
}
```

Perangkat yang di-sign out langsung kehilangan access token (`401`) dan refresh token,
dan tidak bisa lagi unlock dengan PIN. Perangkat lain tidak terpengaruh.

## 5. Penyimpanan token dan kunci di client

- **Access token hanya di memori**: state Pinia yang *tidak* dipersist. Jangan
  taruh di `localStorage`, `sessionStorage`, IndexedDB, atau cookie.
- Refresh token tidak pernah dipegang JavaScript.
- **Kunci enkripsi Zero-Knowledge** (`unlockKey`, private key yang sudah dibuka,
  Secret Key, password) **tidak pernah** disimpan dalam bentuk plaintext di cookie,
  `localStorage`, atau IndexedDB. Yang boleh dipersist hanya blob terenkripsi.
- Konsekuensinya: setelah reload, refresh hanya mengembalikan access token. Private
  key harus dibuka lagi (user memasukkan password) sebelum data bisa didekripsi.

## 6. Alur wajib

### 6.1 Saat app load atau reload

Panggil `POST /api/auth/refresh-token` sekali sebelum merender halaman terproteksi.
`200` berarti masih login. `401` berarti tampilkan login.

### 6.2 Refresh single-flight (juga antar tab)

Setiap refresh token hanya berlaku **satu kali**. Dua refresh yang membawa cookie
yang sama dianggap pencurian token: server mencabut **semua** sesi user, termasuk
sesi di HP-nya.

Satu pengecualian, untuk response yang hilang di jalan: selama 60 detik setelah rotasi,
dan selama token penggantinya belum pernah dipakai, cookie lama masih diterima. Server
menerbitkan token baru lagi dan membuang pengganti yang tidak sampai itu. Ini jaring
pengaman untuk mengulang refresh yang gagal, bukan izin menjalankan refresh paralel:
kalau browser akhirnya menyimpan token yang sudah dibuang, refresh berikutnya tetap
dianggap pencurian.

Karena itu:

1. Di dalam satu tab, banyak request yang kena `401` berbarengan harus menunggu
   satu refresh yang sama.
2. Semua tab berbagi satu cookie, jadi refresh juga harus diserialkan **antar tab**,
   misalnya dengan [Web Locks API](https://developer.mozilla.org/en-US/docs/Web/API/Web_Locks_API)
   (butuh secure context: HTTPS atau `localhost`).
3. `login` dan `logout` memakai lock yang sama, supaya tidak balapan dengan refresh.

```ts
const AUTH_LOCK = 'uangku-auth'
const WEB = { 'X-Client-Type': 'web', Accept: 'application/json' }

let accessToken: string | null = null // di app nyata: state Pinia tanpa persist
let inFlight: Promise<boolean> | null = null

/** true = punya access token baru, false = harus login. Error = coba lagi nanti. */
export function refresh(): Promise<boolean> {
  inFlight ??= navigator.locks
    .request(AUTH_LOCK, async () => {
      const res = await fetch('/api/auth/refresh-token', {
        method: 'POST',
        credentials: 'same-origin',
        headers: WEB,
      })

      if (res.status === 401 || res.status === 403) {
        accessToken = null
        return false
      }
      if (!res.ok) throw new Error(`refresh failed: ${res.status}`)

      accessToken = (await res.json()).data.token
      return true
    })
    .finally(() => {
      inFlight = null
    })

  return inFlight
}

export async function api(path: string, init: RequestInit = {}): Promise<Response> {
  const send = () => {
    const headers = new Headers(init.headers)
    headers.set('Accept', 'application/json')
    if (accessToken) headers.set('Authorization', `Bearer ${accessToken}`)

    return fetch(`/api${path}`, { ...init, headers, credentials: 'same-origin' })
  }

  const used = accessToken
  const res = await send()
  if (res.status !== 401) return res

  // Token mungkin sudah diganti request lain selagi request ini berjalan.
  if (used === accessToken && !(await refresh())) return res

  return send() // ulangi sekali saja
}
```

Untuk logout, panggil endpoint-nya di dalam `navigator.locks.request(AUTH_LOCK, …)`.
Jika hasilnya `401`, lepaskan lock dulu, panggil `refresh()`, lalu ulangi. Jangan
memanggil `refresh()` selagi memegang lock (deadlock).

### 6.3 Sinkronisasi antar tab

Siarkan `login` dan `logout` (misalnya dengan `BroadcastChannel`) supaya tab lain
membuang access token dan data user lama. Tanpa itu, setelah user berganti akun di
satu tab, tab lain masih menampilkan akun lama dan refresh berikutnya memberinya
token akun yang baru.

### 6.4 Setelah ganti atau reset password

`change-password` dan `reset-password` mencabut semua sesi. Buang access token dan
arahkan langsung ke login.

Jika request membawa cookie refresh, response sukses keduanya juga **menghapus
cookie** (`Max-Age=0`), dengan atau tanpa `X-Client-Type`. Tanpa itu, refresh
berikutnya dengan cookie lama (misalnya saat app di-reload) akan terdeteksi sebagai
pemakaian ulang dan ikut mencabut sesi yang dibuka user sesudahnya, termasuk di HP.
Response gagal tidak menyentuh cookie.

Tab lain tetap perlu diberi tahu lewat siaran `logout` (§6.3) supaya tidak menyimpan
access token lama di memori.

### 6.5 Perangkat di-sign out dari jarak jauh

Tidak ada notifikasi. Request berikutnya menjawab `401`, refresh juga `401` (cookie
dihapus): tampilkan login, sama seperti sesi yang berakhir.

## 7. Proteksi CSRF

Berlaku untuk jalur yang membaca cookie (`login`, `refresh-token` dan `logout` mode
web), berlapis:

1. Cookie `SameSite=Strict`.
2. Cookie hanya dibaca jika ada `X-Client-Type: web`. Header kustom memaksa browser
   melakukan preflight untuk request lintas origin. Tanpa `CORS_ALLOWED_ORIGINS`,
   CORS adalah default Laravel (`Access-Control-Allow-Origin: *` **tanpa**
   credentials), sehingga preflight tidak pernah mengizinkan request yang membawa
   cookie. Dengan `CORS_ALLOWED_ORIGINS` (`config/cors.php`), credentials diizinkan
   **hanya** untuk origin yang tercantum persis, dan origin lain tetap ditolak.
3. `Origin` wajib ada dan cocok persis dengan `AUTH_WEB_ALLOWED_ORIGINS`. Jika
   tidak, `403` tanpa menyentuh sesi maupun cookie.

> Isi `CORS_ALLOWED_ORIGINS` hanya untuk web client di origin lain **dari site yang
> sama** (domain terdaftar sama, misalnya `app.uangku.id` → `uangku.id`), dan hanya
> dengan origin yang juga ada di `AUTH_WEB_ALLOWED_ORIGINS`. Jangan pernah `*`. Kalau
> web client bisa satu origin dengan API lewat reverse proxy, biarkan kosong: lapisan
> 2 lalu berlaku penuh.

Access token tetap hanya dibaca dari `Authorization: Bearer`, jadi endpoint lain
tidak bisa dipicu hanya dengan cookie.

## 8. Konfigurasi server

| Env | Default | Keterangan |
|---|---|---|
| `AUTH_WEB_COOKIE_NAME` | `__Host-uangku_rt` | Huruf, angka, `_`, `-` |
| `AUTH_WEB_COOKIE_SECURE` | `true` | Hanya `false`/`0` yang mematikannya |
| `AUTH_WEB_ALLOWED_ORIGINS` | kosong | CSV `scheme://host[:port]`, tanpa wildcard. Kosong = semua login/refresh/logout web ditolak |
| `CORS_ALLOWED_ORIGINS` | kosong | CSV origin web client di origin lain dari site yang sama, yang boleh mengirim cookie (§7). Kosong = CORS default Laravel, tanpa credentials |

Aplikasi menolak boot jika nama berawalan `__Host-` tetapi `Secure` mati (atau
`Path`/`Domain` diubah), nama berawalan `__Secure-` tanpa `Secure`, atau allowlist
berisi nilai yang bukan origin.

Produksi:

```env
AUTH_WEB_ALLOWED_ORIGINS=https://app.uangku.id
```

## 9. Development lokal

Pakai proxy Vite supaya tetap same-origin. Browser mengirim
`Origin: http://localhost:5173` dan proxy meneruskannya apa adanya.

```ts
// vite.config.ts (repo web client)
export default defineConfig({
  server: {
    port: 5173,
    strictPort: true,
    proxy: { '/api': { target: 'http://localhost:8000', changeOrigin: true } },
  },
})
```

```env
# .env backend lokal
AUTH_WEB_COOKIE_NAME=uangku_rt
AUTH_WEB_COOKIE_SECURE=false
AUTH_WEB_ALLOWED_ORIGINS=http://localhost:5173
```

Kalau FE memanggil `http://localhost:8000/api` langsung (`VITE_API_BASE_URL`), tanpa
proxy, tambahkan juga `CORS_ALLOWED_ORIGINS=http://localhost:5173`.

## 10. Keterbatasan yang perlu diketahui

- **Access token harus punya sesi.** Token yang terbit sebelum fitur daftar perangkat
  (tanpa claim `sid`) dijawab `401` sekali; refresh biasa menghasilkan token baru.
- **Response refresh yang hilang** (reload atau koneksi putus setelah server
  merotasi token, sebelum browser menerima cookie baru) masih bisa diulang dengan
  cookie lama selama 60 detik (`JWT_REFRESH_TOKEN_GRACE_SECONDS`, §6.2). Lewat dari
  itu, refresh berikutnya terdeteksi sebagai pemakaian ulang dan semua sesi dicabut.
  Jangan membatalkan request refresh yang sedang berjalan.
- Rate limit refresh dihitung per IP (per user jika access token ikut dikirim).
  Banyak user di balik satu NAT bisa mendapat `429`.
- Cookie tidak melindungi dari XSS yang sedang aktif: script tersebut tidak bisa
  mencuri refresh token, tetapi masih bisa memanggil API atas nama user. CSP tetap
  diperlukan di sisi SPA.
