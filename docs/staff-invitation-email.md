# Undangan email petugas eMPK DEV

Kontrak ini menambah pengiriman pada API P1. Semua endpoint memakai prefix Railway `/api/staff`. Browser memanggil BFF same-origin `/api/portal`. BFF hanya menerima path yang diizinkan dan meneruskan bearer, Origin, CSRF, serta `Idempotency-Key` ke Laravel di server. Operasi supervisor membutuhkan sesi Aga atau Benito. Akun TU dan LPK mendapat `403` jika mencoba melakukan operasi ini.

| Metode dan path | Fungsi |
| --- | --- |
| `GET /supervisor/statuses?kind=school` atau `kind=foundation` | Pilihan lembaga per jenis. Pilih satu `data[].id` dari hasil berhalaman. |
| `GET /supervisor/invitations` | Daftar berhalaman dengan identitas penerima dan lembaga, status penerimaan, dan hasil SMTP terakhir. Respons bersifat privat dan no-store. |
| `POST /supervisor/invitations` | Body `{"kind":"school","id":488,"name":"Petugas Uji","email":"tu@example.test","send":true}`. Dengan `send: true`, siapkan atau gunakan ulang undangan pending pada email dan scope yang sama, lalu coba kirim. `201` untuk undangan baru dan `200` jika digunakan ulang. Tanpa `send`, buat pending seperti implementasi awal. |
| `POST /supervisor/invitations/{uuid}/send` | Body `{}` untuk kirim awal atau coba lagi setelah gagal. Body `{"resend":true}` untuk menerbitkan kode baru setelah pengiriman sebelumnya diterima SMTP. `202` selama pengiriman berjalan. `200` berisi hasil percobaan yang sudah selesai. |
| `DELETE /supervisor/invitations/{uuid}` | Mencabut undangan pending dan kode aktif. `204`. Penugasan yang sudah diterima dikelola melalui endpoint pencabutan penugasan yang terpisah. |
| `POST /invitations/accept` | Akun baru mengirim `token`, `password`, dan `password_confirmation` dari sesi tamu. Akun lama login dengan email yang sama, lalu mengirim `token` dari sesi akun itu. Alur BFF dan CSRF P1 tetap berlaku. |

Untuk pengiriman, buat `Idempotency-Key` unik 16–80 karakter ASCII (huruf, angka, tanda hubung, garis bawah). Gunakan kembali key yang sama bila respons jaringan hilang. Buat key baru saat pengguna menekan Coba Lagi atau Kirim Ulang. Backend membatasi lima percobaan per undangan per 30 menit dan memberi jeda 30 detik antar pengiriman yang sudah diterima SMTP. Gunakan `Retry-After` pada `429`.

Laravel menentukan `school_admin` atau `foundation_admin` dari `kind`. Body FE cukup mengirim jenis dan ID. Akun lama mempertahankan password, verifikasi email, dan penugasan sebelumnya. Kode baru berlaku 30 menit dan menggantikan kode lama. Kedaluwarsa, pencabutan, dan replay kode ditolak. Email berisi nama lembaga, label peran, tautan `/portal/undangan`, tanggal kedaluwarsa dan kode untuk disalin ke formulir. URL tidak membawa kode.

Setelah percobaan email pertama tercatat, kode untuk undangan tersebut hanya dapat diterbitkan lewat pengiriman email. Operator tidak dapat menerbitkannya lewat perintah handoff terminal.

Contoh respons supervisor setelah diterima SMTP.

~~~json
{
  "id": "01900000-0000-7000-8000-000000000001",
  "kind": "school",
  "scope_id": 488,
  "role": "school_admin",
  "name": "Petugas Uji",
  "email": "tu@example.test",
  "status": "pending",
  "expires_at": "2026-12-10T05:30:00.000000Z",
  "consumed_at": null,
  "revoked_at": null,
  "email_delivery": {
    "status": "provider_accepted",
    "error": null,
    "attempted_at": "2026-12-10T05:00:00.000000Z",
    "provider_accepted_at": "2026-12-10T05:00:01.000000Z"
  }
}
~~~

`status` undangan adalah `pending`, `expired`, `accepted`, atau `revoked`. Status email adalah `not_sent`, `sending`, `provider_accepted`, atau `failed`. Status `provider_accepted` berarti SMTP menerima pengiriman. Petugas baru mendapat status `accepted` setelah menyelesaikan penerimaan. Bila email gagal, undangan tetap muncul agar Benito bisa mencoba lagi atau mencabutnya. Error yang stabil adalah `smtp_unavailable`, `transport_error`, dan `delivery_interrupted`. Pengiriman yang terputus selama tiga menit dapat dicoba lagi dengan key baru. Simpan Key saat retry jaringan dan jangan menampilkan respons SMTP mentah.

DEV membutuhkan `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME` (smtp dengan STARTTLS wajib atau smtps), `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` yang diotorisasi, dan opsional `MAIL_FROM_NAME`. Gunakan field terpisah dan biarkan `MAIL_URL` kosong untuk pengiriman undangan. Pengirim undangan memakai verifikasi sertifikat dan TLS wajib. Tanpa konfigurasi SMTP yang lengkap, pengiriman gagal dengan `smtp_unavailable` sebelum membuat kode. Mail fake dan respons SMTP tidak membuktikan email masuk inbox. Verifikasi inbox hanya dilakukan terhadap alamat uji yang dikuasai tim.
