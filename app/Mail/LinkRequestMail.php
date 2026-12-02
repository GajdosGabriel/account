<?php

namespace App\Mail;

use App\Models\LinkRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * „Niekto žiada sprístupniť vašu firmu v ďalšom projekte.“
 *
 * Chodí na fakturačný e-mail firmy s podpísaným odkazom na rozhodnutie,
 * alebo prevádzkovateľovi s odkazom do back-office.
 */
class LinkRequestMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly LinkRequest $linkRequest,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        $supplier = config('invoicing.supplier');

        return new Envelope(
            subject: 'Žiadosť o prístup k organizácii '.$this->linkRequest->organization->name,
            replyTo: filled($supplier['email'] ?? null) ? [$supplier['email']] : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.link-request', with: [
            'linkRequest' => $this->linkRequest,
            'supplier' => config('invoicing.supplier'),
            'url' => $this->url,
        ]);
    }
}
