<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpSandiWarga extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $otp,
        public string $purpose = 'reset',
        public int $expiresInMinutes = 10,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->purpose === 'ubah'
            ? 'Kode OTP Ubah Sandi Akun EtalasePelemwatu'
            : 'Kode OTP Atur Ulang Sandi Akun EtalasePelemwatu';

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.otp-sandi',
            with: [
                'name' => $this->user->name,
                'otp' => $this->otp,
                'purpose' => $this->purpose,
                'expiresInMinutes' => $this->expiresInMinutes,
            ],
        );
    }
}
