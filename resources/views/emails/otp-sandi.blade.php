<x-mail::message>
# Halo, {{ $name }}!

@if($purpose === 'ubah')
Kami menerima permintaan untuk mengubah kata sandi akun **EtalasePelemwatu** Anda. Masukkan kode OTP berikut untuk melanjutkan:
@else
Kami menerima permintaan untuk mengatur ulang kata sandi akun **EtalasePelemwatu** Anda. Masukkan kode OTP berikut untuk melanjutkan:
@endif

<x-mail::panel>
<div style="text-align:center;font-size:28px;font-weight:800;letter-spacing:8px;font-family:monospace;color:#1E3B2C;">{{ $otp }}</div>
</x-mail::panel>

Kode OTP berlaku selama **{{ $expiresInMinutes }} menit** dan hanya dapat digunakan **satu kali**.

Demi keamanan akun, jangan bagikan kode ini kepada siapa pun termasuk pihak pengelola atau admin desa. Jika Anda tidak merasa meminta perubahan sandi, abaikan email ini.

Salam,<br>
{{ config('app.name') }}
</x-mail::message>
