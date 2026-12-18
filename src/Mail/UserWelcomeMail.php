<?php

namespace WildFoundry\CodeWeaver\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Credentials e-mail for a newly created account, or for an
 * administrator-generated temporary password.
 */
class UserWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $email,
        public string $password,
        public string $loginUrl,
        public bool $temporary = false,
    ) {
    }

    public function envelope(): \Illuminate\Mail\Mailables\Envelope
    {
        return new \Illuminate\Mail\Mailables\Envelope(
            subject: $this->temporary
                ? __('Your temporary CodeWeaver Studio password')
                : __('Your new CodeWeaver Studio account'),
        );
    }

    public function content(): \Illuminate\Mail\Mailables\Content
    {
        return new \Illuminate\Mail\Mailables\Content(
            view: 'codeweaver::emails.user-welcome',
        );
    }
}
