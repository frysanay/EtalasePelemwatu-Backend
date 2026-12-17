<x-mail::message>
# Halo, {{ $name }}!

Terima kasih telah mendaftar akun warga di **EtalasePelemwatu**. Silakan klik tombol di bawah ini untuk mengonfirmasi alamat email Anda agar seluruh fitur akun dapat digunakan.

<x-mail::button :url="$verificationUrl">
Verifikasi Email
</x-mail::button>

Tautan berlaku 24 jam sejak email ini dikirim.

Jika Anda tidak merasa mendaftar, abaikan email ini.

Salam,<br>
{{ config('app.name') }}
</x-mail::message>
