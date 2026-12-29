<?php

namespace App\Services\Messaging;

use App\Enums\ConversationStatus;
use App\Enums\MessageStatus;
use App\Jobs\SendConversationMessage;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\InboundBlock;
use App\Models\Mailbox;
use App\Models\MailSuppression;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\Mailing\HtmlSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Konverzácie a odchádzajúce správy.
 *
 * Jediné miesto, ktoré zakladá konverzácie a mení ich stav – API, inbox
 * aj príjem pošty idú cez neho, takže pravidlá „kto je na ťahu“ sú
 * na jednom mieste.
 */
class ConversationService
{
    public function __construct(private MessagingWebhooks $webhooks) {}

    /**
     * Správa z projektu (API).
     *
     * @param  array{
     *     to: string, to_name?: ?string, subject: string, html?: ?string, text?: ?string,
     *     ref: array{type: string, id: string|int, label?: ?string, url?: ?string},
     *     kind?: ?string, organization?: ?Organization, mailbox?: ?string,
     *     conversation?: ?string, thread_id?: ?string, meta?: ?array<string, mixed>,
     *     attachments?: array<int, array{filename: string, mime?: ?string, content: string}>,
     *     mailing?: bool
     * }  $data  `mailing` = e-mail kampane: ide do vlákna, ale stav ani
     *           poradie konverzácie v inboxe nemení
     */
    public function sendFromProject(Product $product, array $data): ConversationMessage
    {
        $email = strtolower(trim($data['to']));

        if (MailSuppression::blocks($product, $email)) {
            throw MessagingException::suppressed($email);
        }

        $mailbox = $this->resolveMailbox($product, $data['mailbox'] ?? null);
        $mailing = (bool) ($data['mailing'] ?? false);

        return DB::transaction(function () use ($product, $data, $email, $mailbox, $mailing) {
            $conversation = $this->findOrOpen($product, $mailbox, $email, $data);

            $message = $this->queue($conversation, $mailbox, [
                'source' => $mailing ? ConversationMessage::SOURCE_MAILING : ConversationMessage::SOURCE_PROJECT,
                'kind' => $data['kind'] ?? null,
                'to_email' => $email,
                'subject' => $data['subject'],
                'body_html' => $data['html'] ?? null,
                'body_text' => $data['text'] ?? ReplyExtractor::htmlToText($data['html'] ?? null),
                'meta' => $data['meta'] ?? null,
            ], $data['attachments'] ?? [], touch: ! $mailing);

            $conversation->forceFill(array_filter([
                'status' => $mailing ? null : ConversationStatus::Waiting,
                'subject' => $conversation->subject ?? $data['subject'],
            ]))->save();

            return $message;
        });
    }

    /**
     * Odpoveď operátora z inboxu. Píše sa obyčajný text alebo HTML.
     *
     * @param  array<int, array{filename: string, mime?: ?string, content: string}>  $attachments
     */
    public function reply(
        Conversation $conversation,
        User $operator,
        string $text = '',
        ?string $subject = null,
        ?string $html = null,
        array $attachments = [],
        bool $appendSignature = true,
    ): ConversationMessage {
        $mailbox = $conversation->mailbox ?? $this->resolveMailbox($conversation->product, null);

        if (MailSuppression::blocks($conversation->product, $conversation->contact_email)) {
            throw MessagingException::suppressed($conversation->contact_email);
        }

        [$finalText, $finalHtml] = $this->formatOutboundBody($text, $html, $mailbox, $appendSignature);

        return DB::transaction(function () use ($conversation, $operator, $finalText, $finalHtml, $subject, $mailbox, $attachments) {
            $message = $this->queue($conversation, $mailbox, [
                'source' => ConversationMessage::SOURCE_INBOX,
                'kind' => 'inbox.reply',
                'to_email' => $conversation->contact_email,
                'subject' => $subject ?: $this->replySubject($conversation),
                'body_html' => $finalHtml,
                'body_text' => $finalText,
                'sent_by_user_id' => $operator->id,
            ], $attachments);

            $conversation->forceFill([
                'status' => ConversationStatus::Answered,
                'unread_count' => 0,
                'assigned_user_id' => $conversation->assigned_user_id ?? $operator->id,
            ])->save();

            $conversation->messages()->where('direction', ConversationMessage::IN)->whereNull('read_at')
                ->update(['read_at' => now()]);

            return $message;
        });
    }

    /** Interná poznámka vo vlákne – nikam sa neposiela a projekt ju nevidí. */
    public function addNote(Conversation $conversation, User $operator, string $text): ConversationMessage
    {
        return DB::transaction(function () use ($conversation, $operator, $text) {
            /** @var ConversationMessage $message */
            $message = $conversation->messages()->create([
                'mailbox_id' => $conversation->mailbox_id,
                'direction' => ConversationMessage::INTERNAL,
                'source' => ConversationMessage::SOURCE_NOTE,
                'kind' => 'inbox.note',
                'status' => MessageStatus::Note,
                'from_email' => $operator->email,
                'from_name' => $operator->name,
                'body_text' => $text,
                'sent_by_user_id' => $operator->id,
                'sent_at' => now(),
            ]);

            if ($conversation->last_message_at === null || $conversation->last_message_at->lt(now())) {
                $conversation->forceFill(['last_message_at' => now()])->save();
            }

            return $message;
        });
    }

    /** Priradenie (alebo uvoľnenie) zodpovedného operátora. */
    public function assign(Conversation $conversation, ?User $operator): void
    {
        $conversation->forceFill(['assigned_user_id' => $operator?->id])->save();
    }

    /**
     * Nová konverzácia začatá operátorom priamo z inboxu.
     *
     * @param  array{
     *     to: string, to_name?: ?string, subject: string, text?: ?string, html?: ?string,
     *     mailbox_id?: ?int, organization?: ?Organization, append_signature?: bool,
     *     attachments?: array<int, array{filename: string, mime?: ?string, content: string}>
     * }  $data
     */
    public function startFromInbox(Product $product, User $operator, array $data): ConversationMessage
    {
        $email = strtolower(trim($data['to']));

        if (MailSuppression::blocks($product, $email)) {
            throw MessagingException::suppressed($email);
        }

        $mailbox = ! empty($data['mailbox_id'])
            ? Mailbox::query()->where('product_id', $product->id)->active()->find($data['mailbox_id'])
            : null;
        $mailbox ??= Mailbox::defaultFor($product) ?? throw MessagingException::noMailbox();

        [$finalText, $finalHtml] = $this->formatOutboundBody(
            (string) ($data['text'] ?? ''),
            $data['html'] ?? null,
            $mailbox,
            (bool) ($data['append_signature'] ?? true),
        );

        return DB::transaction(function () use ($product, $operator, $data, $email, $mailbox, $finalText, $finalHtml) {
            $conversation = Conversation::create([
                'product_id' => $product->id,
                'mailbox_id' => $mailbox->id,
                'organization_id' => ($data['organization'] ?? null)?->id,
                'assigned_user_id' => $operator->id,
                'contact_email' => $email,
                'contact_name' => $data['to_name'] ?? null,
                'subject' => $data['subject'],
                'status' => ConversationStatus::Answered,
            ]);

            return $this->queue($conversation, $mailbox, [
                'source' => ConversationMessage::SOURCE_INBOX,
                'kind' => 'inbox.compose',
                'to_email' => $email,
                'subject' => $data['subject'],
                'body_html' => $finalHtml,
                'body_text' => $finalText,
                'sent_by_user_id' => $operator->id,
            ], $data['attachments'] ?? []);
        });
    }

    /**
     * Oddelí jednu správu z nepriradenej konverzácie do novej všeobecnej konverzácie.
     */
    public function splitMessage(Conversation $conversation, ConversationMessage $message): Conversation
    {
        abort_if($conversation->isAssigned(), 422);
        abort_unless($message->conversation_id === $conversation->id, 404);
        abort_if($conversation->messages()->count() < 2, 422);

        return DB::transaction(function () use ($conversation, $message) {
            $split = Conversation::create([
                'product_id' => $conversation->product_id,
                'mailbox_id' => $conversation->mailbox_id,
                'organization_id' => $conversation->organization_id,
                'assigned_user_id' => $conversation->assigned_user_id,
                'contact_email' => $conversation->contact_email,
                'contact_name' => $conversation->contact_name,
                'subject' => $message->subject ?? $conversation->subject,
                'status' => $message->isInbound() ? ConversationStatus::Open : ConversationStatus::Answered,
            ]);

            $message->forceFill(['conversation_id' => $split->id])->save();

            $this->recalculateTimestamps($conversation);
            $this->recalculateTimestamps($split);

            return $split;
        });
    }

    /**
     * Konverzácia k veci v projekte. Ak projekt pošle `conversation`,
     * pokračuje sa v nej (napr. po zmene adresy klienta).
     *
     * @param  array<string, mixed>  $data
     */
    public function findOrOpen(Product $product, Mailbox $mailbox, string $email, array $data): Conversation
    {
        $ref = $data['ref'];
        $attributes = array_filter([
            'ref_label' => $ref['label'] ?? null,
            'ref_url' => $ref['url'] ?? null,
            'thread_ref' => MessageIds::normalize($data['thread_id'] ?? null),
            'contact_name' => $data['to_name'] ?? null,
            'organization_id' => ($data['organization'] ?? null)?->id,
        ], fn ($value) => $value !== null);

        $conversation = null;

        if (! empty($data['conversation'])) {
            $conversation = Conversation::query()
                ->where('product_id', $product->id)
                ->where('uuid', $data['conversation'])
                ->first();

            // Odpoveďou na nepriradený mail si ho projekt priradí k svojej
            // veci (objednávka z e-mailu) – ďalšie odpovede klienta už dostane.
            if ($conversation && ! $conversation->isAssigned()) {
                // Ak s kontaktom už vlákno k tej veci je (potvrdenie objednávky
                // odišlo skôr než priradenie), druhé vzniknúť nemôže – nepriradené
                // sa doň zlúči. Staré správy sa projektu neposielajú, rovnako
                // ako pri priradení bez zlúčenia.
                $existing = Conversation::query()
                    ->where('product_id', $product->id)
                    ->where('ref_type', (string) $ref['type'])
                    ->where('ref_id', (string) $ref['id'])
                    ->where('contact_email', $conversation->contact_email)
                    ->first();

                if ($existing) {
                    $conversation = $this->mergeInto($conversation, $existing, notify: false);
                } else {
                    $conversation->forceFill(['ref_type' => (string) $ref['type'], 'ref_id' => (string) $ref['id']]);
                }
            }
        }

        $conversation ??= Conversation::query()->firstOrNew([
            'product_id' => $product->id,
            'ref_type' => (string) $ref['type'],
            'ref_id' => (string) $ref['id'],
            'contact_email' => $email,
        ]);

        $conversation->fill($attributes);
        $conversation->mailbox_id ??= $mailbox->id;
        $conversation->status ??= ConversationStatus::Waiting;
        $conversation->save();

        return $conversation;
    }

    /**
     * Uloží odchádzajúcu správu a zaradí ju na odoslanie.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{filename: string, mime?: ?string, content: string}>  $attachments
     * @param  bool  $touch  posunúť konverzáciu v inboxe (e-mail kampane nie)
     */
    public function queue(Conversation $conversation, Mailbox $mailbox, array $attributes, array $attachments = [], bool $touch = true): ConversationMessage
    {
        $threadIds = $conversation->exists ? $conversation->threadMessageIds() : [];

        /** @var ConversationMessage $message */
        $message = $conversation->messages()->create([
            ...$attributes,
            'mailbox_id' => $mailbox->id,
            'direction' => ConversationMessage::OUT,
            'status' => MessageStatus::Queued,
            'message_id' => MessageIds::generate($mailbox),
            'in_reply_to' => $threadIds === [] ? null : end($threadIds),
            'references' => $threadIds === [] ? null : implode(' ', array_slice($threadIds, -20)),
            'from_email' => $mailbox->from_address,
            'from_name' => $mailbox->from_name,
            'next_attempt_at' => now(),
        ]);

        foreach ($attachments as $file) {
            $this->storeAttachment($message, $file['filename'], $file['mime'] ?? null, $file['content']);
        }

        if ($touch) {
            $conversation->forceFill([
                'last_outbound_at' => now(),
                'last_message_at' => now(),
            ])->save();
        }

        SendConversationMessage::dispatch($message->id)->afterCommit();

        return $message;
    }

    public function storeAttachment(ConversationMessage $message, string $filename, ?string $mime, string $contents): ConversationAttachment
    {
        $disk = (string) config('accounts.messaging.attachments_disk');
        $uuid = (string) Str::uuid();
        $safe = Str::limit(preg_replace('/[^\w.\-]+/u', '_', $filename) ?: 'priloha', 150, '');
        $path = 'messaging/'.$message->conversation->uuid.'/'.$uuid.'/'.$safe;

        Storage::disk($disk)->put($path, $contents);

        return $message->attachments()->create([
            'uuid' => $uuid,
            'filename' => $filename,
            'mime' => $mime,
            'size' => strlen($contents),
            'disk' => $disk,
            'path' => $path,
        ]);
    }

    public function changeStatus(Conversation $conversation, ConversationStatus $status): void
    {
        $conversation->forceFill(['status' => $status])->save();
    }

    public function markRead(Conversation $conversation): void
    {
        if ($conversation->unread_count === 0) {
            return;
        }

        $conversation->messages()->where('direction', ConversationMessage::IN)->whereNull('read_at')
            ->update(['read_at' => now()]);
        $conversation->forceFill(['unread_count' => 0])->save();
    }

    /**
     * Nepriradenú konverzáciu presunie do Spamu a odosielateľa zablokuje –
     * jeho ďalšie maily pôjdu rovno do Spamu.
     */
    public function markSpam(Conversation $conversation, ?User $operator = null): void
    {
        abort_if($conversation->isAssigned(), 422);

        DB::transaction(function () use ($conversation, $operator) {
            $this->markRead($conversation);
            $conversation->forceFill(['status' => ConversationStatus::Spam])->save();

            InboundBlock::query()->firstOrCreate(
                ['product_id' => $conversation->product_id, 'email' => $conversation->contact_email],
                ['created_by_user_id' => $operator?->id],
            );
        });
    }

    /**
     * Omyl – konverzácia sa vráti do inboxu a blok sa zruší. Maily, ktoré
     * medzitým prišli do Spamu, projekt dostane dodatočne.
     */
    public function notSpam(Conversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            $conversation->forceFill(['status' => ConversationStatus::Open])->save();

            InboundBlock::query()
                ->where('product_id', $conversation->product_id)
                ->where('email', $conversation->contact_email)
                ->delete();
        });

        $conversation->messages()
            ->where('direction', ConversationMessage::IN)
            ->where('meta->spam', true)
            ->get()
            ->each(function (ConversationMessage $message) use ($conversation) {
                $meta = $message->meta ?? [];
                unset($meta['spam']);
                $message->forceFill(['meta' => $meta ?: null])->save();
                $this->webhooks->dispatchUnassigned($message->setRelation('conversation', $conversation));
            });
    }

    /** Zmaže konverzáciu aj so súbormi príloh (DB cascade by ich nechal na disku). */
    public function destroy(Conversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            ConversationAttachment::query()
                ->whereIn('conversation_message_id', $conversation->messages()->select('id'))
                ->get()
                ->each->delete();

            $conversation->delete();
        });
    }

    /**
     * Nepriradenú konverzáciu zlúči do konverzácie k veci v projekte.
     * Projekt potom dostane prijaté správy ako `message.received`.
     * Presúvajú sa aj odpovede operátora – na všeobecnú správu sa dá
     * odpovedať ešte pred priradením.
     *
     * @param  bool  $notify  poslať projektu prijaté správy dodatočne
     */
    public function mergeInto(Conversation $source, Conversation $target, bool $notify = true): Conversation
    {
        abort_if($source->is($target), 422);
        abort_unless($source->product_id === $target->product_id, 422);

        DB::transaction(function () use ($source, $target, $notify) {
            $source->messages()->update(['conversation_id' => $target->id]);

            $target->forceFill([
                'unread_count' => $target->unread_count + $source->unread_count,
                'last_inbound_at' => max($target->last_inbound_at, $source->last_inbound_at),
                'last_message_at' => max($target->last_message_at, $source->last_message_at),
                'status' => ($source->unread_count > 0 || ($notify && $source->status === ConversationStatus::Open))
                    ? ConversationStatus::Open
                    : $target->status,
            ])->save();

            $source->delete();
        });

        $target->refresh();

        if (! $notify) {
            return $target;
        }

        $target->messages()
            ->where('direction', ConversationMessage::IN)
            ->where('status', MessageStatus::Received)
            ->where(fn ($q) => $q->whereNull('meta->notified')->orWhere('meta->notified', false))
            ->get()
            ->each(function (ConversationMessage $message) {
                $message->forceFill(['meta' => [...($message->meta ?? []), 'notified' => true]])->save();
                $this->webhooks->dispatch('message.received', $message);
            });

        return $target;
    }

    private function resolveMailbox(Product $product, ?string $address): Mailbox
    {
        $mailbox = $address
            ? Mailbox::query()->where('product_id', $product->id)->active()
                ->where('from_address', strtolower(trim($address)))->first()
            : null;

        $mailbox ??= Mailbox::defaultFor($product);

        return $mailbox ?? throw MessagingException::noMailbox();
    }

    private function replySubject(Conversation $conversation): string
    {
        $subject = (string) ($conversation->messages()->latest('id')->value('subject') ?? $conversation->subject);

        return preg_match('/^(re|aw|odp|odpoveď)\s*:/iu', $subject) ? $subject : 'Re: '.$subject;
    }

    private function textToHtml(string $text): string
    {
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5">'
            .nl2br(e($text))
            .'</div>';
    }

    /** @return array{0: string, 1: string} */
    private function formatOutboundBody(string $text, ?string $html, Mailbox $mailbox, bool $appendSignature): array
    {
        $cleanHtml = filled($html) ? HtmlSanitizer::sanitize($html) : null;
        $finalText = trim($text);

        if ($finalText === '' && $cleanHtml !== null) {
            $finalText = ReplyExtractor::htmlToText($cleanHtml);
        }

        if ($appendSignature && filled($mailbox->signature)) {
            $signature = trim((string) $mailbox->signature);
            $finalText = $finalText !== '' ? $finalText."\n\n".$signature : $signature;

            if ($cleanHtml !== null) {
                $cleanHtml .= '<div style="margin-top:16px;color:#475569">'.nl2br(e($signature)).'</div>';
            }
        }

        return [$finalText, $cleanHtml ?? $this->textToHtml($finalText)];
    }

    private function recalculateTimestamps(Conversation $conversation): void
    {
        $messages = $conversation->messages()->get();

        $conversation->forceFill([
            'last_inbound_at' => $messages->where('direction', ConversationMessage::IN)->max('created_at'),
            'last_outbound_at' => $messages->where('direction', ConversationMessage::OUT)->max('created_at'),
            'last_message_at' => $messages->max('created_at'),
            'unread_count' => $messages->where('direction', ConversationMessage::IN)
                ->where('status', '!=', MessageStatus::AutoReply)
                ->whereNull('read_at')
                ->count(),
        ])->save();
    }
}
