<?php

namespace App\Mail;

use App\Models\LinkRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Odpoveď tomu, kto o napojenie v projekte žiadal. */
class LinkRequestDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly LinkRequest $linkRequest) {}

    public function envelope(): Envelope
    {
        $supplier = config('invoicing.supplier');
        $approved = $this->linkRequest->status === LinkRequest::APPROVED;

        return new Envelope(
            subject: ($approved ? 'Prístup schválený: ' : 'Prístup zamietnutý: ').$this->linkRequest->organization->name,
            replyTo: filled($supplier['email'] ?? null) ? [$supplier['email']] : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.link-request-decision', with: [
            'linkRequest' => $this->linkRequest,
            'supplier' => config('invoicing.supplier'),
        ]);
    }
}
