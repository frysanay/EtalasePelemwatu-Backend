<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

class VerifikasiEmailWarga extends Mailable
{
    use Queueable, SerializesModels;

    public string $verificationUrl;

    public function __construct(
        public User $user,
        ?string $verificationUrl = null,
    ) {
        $this->verificationUrl = $verificationUrl ?? URL::temporarySignedRoute(
            'warga.email.verify',
            now()->addHours(24),
            [
                'id' => $this->user->id,
                'hash' => sha1((string) $this->user->email),
            ]
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Konfirmasi Email Akun EtalasePelemwatu',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.verifikasi-email',
            with: [
                'name' => $this->user->name,
                'verificationUrl' => $this->verificationUrl,
            ],
        );
    }
}
