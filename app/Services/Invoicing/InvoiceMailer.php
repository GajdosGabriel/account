<?php

namespace App\Services\Invoicing;

use App\Enums\ConversationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\MessageStatus;
use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Invoice;
use App\Models\Mailbox;
use App\Models\MailSuppression;
use DomainException;
use Illuminate\Support\Facades\Mail;

/**
 * Odosielanie dokladov zákazníkom.
 *
 * Každé odoslanie sa zapisuje do histórie dokladu – vrátane adresy.
 * Keď zákazník o mesiac tvrdí, že nič nedostal, je to čierne na bielom.
 */
class InvoiceMailer
{
    public function __construct(private readonly InvoiceRenderer $renderer) {}

    /**
     * Pošle faktúru zákazníkovi.
     *
     * @param  string|null  $to  Prepíše adresu zo snapshotu (napr. jednorazové preposlanie).
     */
    public function send(Invoice $invoice, ?string $to = null, ?string $message = null): Invoice
    {
        if ($invoice->isDraft()) {
            throw new DomainException(__('flash.invoice_errors.draft_not_sent'));
        }

        $this->ensureDeliverable($invoice);

        $recipient = $to ?: $invoice->recipientEmail();

        if ($this->testing()) {
            return $this->sendTest($invoice, $recipient, new InvoiceMail($invoice, $message), 'Doklad skúšobne odoslaný');
        }

        if (blank($recipient)) {
            throw new DomainException(__('flash.organization.no_billing_email'));
        }

        $this->ensureNotHardBounced($invoice, $recipient);

        $verified = $this->recipientIsVerified($invoice, $recipient);

        if (! $verified && config('invoicing.require_verified_billing_email')) {
            throw new DomainException(
                "Adresa {$recipient} nie je potvrdená. Pošli firme overovací e-mail alebo doklad odovzdaj inak.",
            );
        }

        // PDF si vygenerujeme a uložíme teraz, nie až vo fronte –
        // ak niečo padne, dozvieme sa to hneď a nie z logu.
        if ($this->renderer->pdfAvailable()) {
            $this->renderer->store($invoice);
        }

        $mail = Mail::to($recipient);

        // Skrytá kópia pre účtovníka / archív (Faktúry → Nastavenia).
        if (filled($bcc = config('invoicing.sending.bcc'))) {
            $mail->bcc($bcc);
        }

        $mail->send(new InvoiceMail($invoice, $message));

        $invoice->forceFill([
            'status' => $invoice->status === InvoiceStatus::Issued ? InvoiceStatus::Sent : $invoice->status,
            'sent_at' => now(),
            'sent_to' => $recipient,
            'sent_count' => $invoice->sent_count + 1,
        ])->save();

        $invoice->recordEvent(
            'sent',
            $verified
                ? "Odoslané na {$recipient}."
                : "Odoslané na {$recipient} – adresa nie je potvrdená.",
            [
                'email' => $recipient,
                'attempt' => $invoice->sent_count,
                // Keď zákazník o mesiac tvrdí, že nič nedostal, toto je prvá
                // vec, ktorú treba vedieť: išlo to na overenú adresu?
                'recipient_verified' => $verified,
            ],
        );

        $this->logToInbox(
            $invoice,
            $recipient,
            'invoice.sent',
            "{$invoice->type->label()} {$invoice->number}",
            $message ?: "Doklad {$invoice->number} bol odoslaný na {$recipient}.",
        );

        return $invoice->refresh();
    }

    /**
     * Bola adresa príjemcu potvrdená?
     *
     * Ručne zadaná adresa (jednorazové preposlanie) je potvrdená len vtedy,
     * keď sa zhoduje s tou overenou – inak by sa dala kontrola obísť
     * prepísaním políčka.
     */
    protected function recipientIsVerified(Invoice $invoice, string $recipient): bool
    {
        $organization = $invoice->organization;

        return $organization !== null
            && $organization->hasVerifiedBillingEmail()
            && $organization->emailsMatch($organization->billing_email_verified_address, $recipient);
    }

    /**
     * Upomienka. `tone` je friendly|firm|final.
     */
    public function remind(Invoice $invoice, string $tone = 'friendly'): Invoice
    {
        if (! $invoice->isOverdue()) {
            throw new DomainException(__('flash.invoice_errors.not_overdue'));
        }

        $this->ensureDeliverable($invoice);

        $recipient = $invoice->recipientEmail();

        // Testovacia upomienka nezvyšuje počítadlo – po prepnutí naostro
        // musí zákazník dostať aj prvú úroveň.
        if ($this->testing()) {
            return $this->sendTest($invoice, $recipient, new InvoiceReminderMail($invoice, $tone), "Upomienka ({$tone}) skúšobne odoslaná");
        }

        if (blank($recipient)) {
            throw new DomainException(__('flash.organization.no_billing_email'));
        }

        $this->ensureNotHardBounced($invoice, $recipient);

        $mailer = Mail::to($recipient);

        if (config('invoicing.reminders.copy_to_supplier') && filled($supplier = config('invoicing.supplier.email'))) {
            $mailer->bcc($supplier);
        }

        $mailer->send(new InvoiceReminderMail($invoice, $tone));

        $invoice->forceFill([
            'last_reminder_at' => now(),
            'reminder_count' => $invoice->reminder_count + 1,
        ])->save();

        $invoice->recordEvent('reminded', "Upomienka ({$tone}) odoslaná na {$recipient}.", [
            'tone' => $tone,
            'days_overdue' => $invoice->daysOverdue(),
        ]);

        $this->logToInbox(
            $invoice,
            $recipient,
            'invoice.reminded',
            "Upomienka: {$invoice->type->label()} {$invoice->number}",
            "Odoslaná upomienka ({$tone}, {$invoice->daysOverdue()} dní po splatnosti) na {$recipient}.",
        );

        return $invoice->refresh();
    }

    /* ---------------------------------------------------------------
     | Režim odosielania (Faktúry → Nastavenia → Odosielanie)
     |---------------------------------------------------------------*/

    /** live | redirect | off – neznáma hodnota sa berie ako naostro. */
    public function mode(): string
    {
        $mode = config('invoicing.sending.mode', 'live');

        return in_array($mode, InvoiceSettings::SENDING_MODES, true) ? $mode : 'live';
    }

    /** Všetko ide na testovaciu adresu namiesto zákazníka. */
    public function testing(): bool
    {
        return $this->mode() === 'redirect';
    }

    /**
     * Prečo sa doklad nedá poslať – null = dá sa.
     *
     * Jedno miesto pre ručné odoslanie, fakturačný beh, upomienky aj
     * InvoicePolicy, aby sa tlačidlo neukázalo tam, kde by odoslanie zlyhalo.
     */
    public function blockedReason(Invoice $invoice): ?string
    {
        return match (true) {
            $this->mode() === 'off' => __('flash.invoice.sending_off'),
            $this->testing() && blank(config('invoicing.sending.redirect_to')) => __('flash.invoice.sending_no_redirect'),
            // V testovacom režime ide všetko nám, takže aj testovaciu firmu sa dá vyskúšať.
            ! $this->testing() && ! $invoice->organization?->receivesInvoices() => __('flash.invoice_errors.do_not_send'),
            default => null,
        };
    }

    protected function ensureDeliverable(Invoice $invoice): void
    {
        if ($reason = $this->blockedReason($invoice)) {
            throw new DomainException($reason);
        }
    }

    /**
     * Testovacie odoslanie: mail ide na testovaciu adresu, bez skrytých
     * kópií, a doklad sa nijako nezmení (stav, počítadlá). Ostane len
     * záznam v histórii.
     */
    protected function sendTest(Invoice $invoice, ?string $customer, InvoiceMail|InvoiceReminderMail $mail, string $what): Invoice
    {
        $to = config('invoicing.sending.redirect_to');
        $mail->testFor = $customer ?: 'bez e-mailu';

        Mail::to($to)->send($mail);

        $invoice->recordEvent('test_sent', "{$what} na {$to} (zákazník {$mail->testFor} nič nedostal).", [
            'email' => $to,
            'customer_email' => $customer,
            'mail' => $mail::class,
        ]);

        return $invoice->refresh();
    }

    /** Odoslanie faktúry na trvalo nedoručiteľnú adresu by len znova vyvolalo bounce. */
    protected function ensureNotHardBounced(Invoice $invoice, string $recipient): void
    {
        $productIds = $invoice->subscription?->product_id
            ? [$invoice->subscription->product_id]
            : ($invoice->organization?->products()->pluck('products.id')->all() ?? []);

        if ($productIds === []) {
            return;
        }

        $bounced = MailSuppression::query()
            ->whereIn('product_id', $productIds)
            ->where('email', strtolower(trim($recipient)))
            ->where('reason', MailSuppression::HARD_BOUNCE)
            ->exists();

        if ($bounced) {
            throw new DomainException(__('flash.invoice_errors.email_bounced', ['email' => $recipient]));
        }
    }

    /** Zapíše odoslanú faktúru alebo upomienku do konverzácie v Inboxe. */
    protected function logToInbox(Invoice $invoice, string $recipient, string $kind, string $subject, string $bodyText): void
    {
        try {
            $product = $invoice->subscription?->product ?? $invoice->organization?->products()->first();
            $mailbox = $product ? Mailbox::defaultFor($product) : null;

            if (! $product || ! $mailbox) {
                return;
            }

            $email = strtolower(trim($recipient));
            $conversation = Conversation::query()->firstOrNew([
                'product_id' => $product->id,
                'ref_type' => 'invoice',
                'ref_id' => (string) $invoice->id,
                'contact_email' => $email,
            ]);

            $conversation->fill([
                'organization_id' => $invoice->organization_id,
                'ref_label' => $invoice->type->label().' '.$invoice->number,
                'ref_url' => route('invoices.show', $invoice),
                'subject' => $conversation->subject ?? $subject,
            ]);
            $conversation->mailbox_id ??= $mailbox->id;
            $conversation->status ??= ConversationStatus::Waiting;
            $conversation->last_outbound_at = now();
            $conversation->last_message_at = now();
            $conversation->save();

            $conversation->messages()->create([
                'mailbox_id' => $mailbox->id,
                'direction' => ConversationMessage::OUT,
                'source' => ConversationMessage::SOURCE_PROJECT,
                'kind' => $kind,
                'status' => MessageStatus::Sent,
                'from_email' => $mailbox->from_address,
                'from_name' => $mailbox->from_name,
                'to_email' => $email,
                'subject' => $subject,
                'body_text' => $bodyText,
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
