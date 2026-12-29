<?php

namespace App\Http\Controllers;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\Mailbox;
use App\Models\MailingCampaign;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReplyTemplate;
use App\Models\User;
use App\Services\Mailing\HtmlSanitizer;
use App\Services\Messaging\ConversationService;
use App\Services\Messaging\MessagingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spoločný inbox – konverzácie zo všetkých projektov na jednom mieste.
 *
 * Projekt sa o odpovedi operátora dozvie webhookom `message.sent`
 * (source = inbox), takže história u neho ostáva úplná.
 */
class InboxController extends Controller
{
    public function __construct(private readonly ConversationService $conversations) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'product' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'assignee' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:120'],
            'automatic' => ['nullable', 'boolean'],
        ]);

        $status = $filters['status'] ?? null;
        $assignee = $filters['assignee'] ?? null;
        $user = $request->user();
        $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        $conversations = Conversation::query()
            ->with(['product', 'organization', 'assignedUser'])
            // Vlákna len s automatickými mailmi (potvrdenie, kampaň) na požiadanie.
            ->when(! $request->boolean('automatic'), fn ($q) => $q->visibleInInbox())
            ->when($filters['product'] ?? null, fn ($q, $key) => $q->whereHas('product', fn ($p) => $p->where('key', $key)))
            // Spam je len vo svojej záložke.
            ->when($status !== ConversationStatus::Spam->value, fn ($q) => $q->notSpam())
            ->when($status, function ($q, $status) use ($user) {
                match ($status) {
                    'mine' => $q->where('assigned_user_id', $user->id)
                        ->where('status', '!=', ConversationStatus::Closed->value),
                    'unread' => $q->where('unread_count', '>', 0),
                    'unassigned' => $q->unassigned(),
                    'active' => $q->where('status', '!=', ConversationStatus::Closed->value),
                    default => $q->where('status', $status),
                };
            })
            ->when($assignee, function ($q, $assignee) use ($user) {
                match ($assignee) {
                    'mine' => $q->where('assigned_user_id', $user->id),
                    'unassigned' => $q->whereNull('assigned_user_id'),
                    default => ctype_digit($assignee) ? $q->where('assigned_user_id', (int) $assignee) : $q,
                };
            })
            ->when($filters['search'] ?? null, function ($q, $search) use ($isMysql) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(fn ($w) => $w->where('contact_email', 'like', $like)
                    ->orWhere('contact_name', 'like', $like)
                    ->orWhere('subject', 'like', $like)
                    ->orWhere('ref_label', 'like', $like)
                    ->orWhereHas('messages', fn ($m) => $isMysql
                        ? $m->whereFullText(['subject', 'body_text'], $search)
                        : $m->where(fn ($s) => $s->where('subject', 'like', $like)->orWhere('body_text', 'like', $like))));
            })
            ->orderByRaw('case when unread_count > 0 then 0 else 1 end')
            ->orderByDesc('last_message_at')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Conversation $c) => $this->row($c));

        return Inertia::render('Inbox/Index', [
            'conversations' => $conversations,
            'filters' => $filters,
            'products' => Product::query()->orderBy('name')->get(['key', 'name']),
            'operators' => User::query()->orderBy('name')->get(['id', 'name']),
            'mailboxes' => Mailbox::query()->with('product:id,key')->active()->orderByDesc('is_default')->orderBy('id')->get()
                ->map(fn (Mailbox $m) => [
                    'id' => $m->id,
                    'product_key' => $m->product?->key,
                    'label' => $m->from_name ? "{$m->from_name} <{$m->from_address}>" : $m->from_address,
                    'signature' => $m->signature,
                ]),
            'statuses' => $this->statusOptions(),
            'counts' => [
                'mine' => Conversation::notSpam()
                    ->visibleInInbox()
                    ->where('assigned_user_id', $user->id)
                    ->where('status', '!=', ConversationStatus::Closed->value)
                    ->count(),
                'unread' => Conversation::notSpam()->where('unread_count', '>', 0)->count(),
                'unassigned' => Conversation::notSpam()->unassigned()
                    ->when(! $request->boolean('automatic'), fn ($q) => $q->visibleInInbox())
                    ->count(),
                'spam' => Conversation::where('status', ConversationStatus::Spam)->count(),
            ],
            'compose' => $request->boolean('compose') ? [
                'email' => (string) $request->query('email', ''),
                'name' => (string) $request->query('name', ''),
                'organization_id' => $request->query('organization_id'),
                'product' => $request->query('product'),
            ] : null,
            'spamRetentionDays' => (int) config('accounts.messaging.spam_retention_days'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $maxKb = max(1, (int) (config('accounts.messaging.max_attachment_size') / 1024));

        $data = $request->validate([
            'product_key' => ['required', 'exists:products,key'],
            'mailbox_id' => ['nullable', 'integer', 'exists:mailboxes,id'],
            'organization_id' => ['nullable', 'uuid', 'exists:organizations,uuid'],
            'to' => ['required', 'email:rfc', 'max:255'],
            'to_name' => ['nullable', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'text' => ['nullable', 'string', 'max:20000', 'required_without:html'],
            'html' => ['nullable', 'string', 'max:40000'],
            'append_signature' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', "max:{$maxKb}"],
        ]);

        $product = Product::where('key', $data['product_key'])->firstOrFail();
        $organization = ! empty($data['organization_id'])
            ? Organization::where('uuid', $data['organization_id'])->first()
            : null;

        try {
            $message = $this->conversations->startFromInbox($product, $request->user(), [
                ...$data,
                'organization' => $organization,
                'append_signature' => $request->boolean('append_signature', true),
                'attachments' => $this->uploadedAttachments($request),
            ]);
        } catch (MessagingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('inbox.show', $message->conversation)
            ->with('success', __('messaging.inbox.compose_queued'));
    }

    public function show(Request $request, Conversation $conversation): Response
    {
        $conversation->load(['product', 'organization', 'mailbox', 'assignedUser', 'messages.attachments', 'messages.sender']);
        $this->conversations->markRead($conversation);

        // Tá istá adresa alebo firma inde – len na informáciu, nič sa nezlučuje.
        $related = Conversation::query()
            ->with(['product', 'assignedUser'])
            ->whereKeyNot($conversation->id)
            ->whereNotNull('last_message_at')
            ->where(fn ($q) => $q->where('contact_email', $conversation->contact_email)
                ->when($conversation->organization_id, fn ($w, $id) => $w->orWhere('organization_id', $id)))
            ->orderByDesc('last_message_at')
            ->limit(15)
            ->get()
            ->map(fn (Conversation $c) => $this->row($c));

        // Kam sa dá nepriradená konverzácia zlúčiť
        $targets = $conversation->isAssigned() ? [] : Conversation::query()
            ->where('product_id', $conversation->product_id)
            ->whereNotNull('ref_type')
            ->orderByRaw('case when contact_email = ? then 0 else 1 end', [$conversation->contact_email])
            ->orderByDesc('last_message_at')
            ->limit(50)
            ->get()
            ->map(fn (Conversation $c) => [
                'id' => $c->uuid,
                'label' => trim(($c->ref_label ?? $c->ref_type.':'.$c->ref_id).' · '.$c->contact_email),
            ]);

        $campaigns = MailingCampaign::query()
            ->whereIn('id', $conversation->messages->filter->isFromMailing()->pluck('meta.campaign')->filter()->unique())
            ->pluck('name', 'id');

        return Inertia::render('Inbox/Show', [
            'conversation' => [
                ...$this->row($conversation),
                'mailbox' => $conversation->mailbox?->from_address,
                'messages' => $conversation->messages->map(fn (ConversationMessage $m) => [
                    'id' => $m->uuid,
                    'direction' => $m->direction,
                    'source' => $m->source,
                    'kind' => $m->kind,
                    'is_note' => $m->isNote(),
                    'mailing' => $m->isFromMailing(),
                    'campaign' => $campaigns[$m->meta['campaign'] ?? 0] ?? null,
                    'status' => $m->status->value,
                    'status_label' => $m->status->label(),
                    'status_tone' => $m->status->color(),
                    'from' => $m->from_name ? "{$m->from_name} <{$m->from_email}>" : $m->from_email,
                    'to' => $m->to_email,
                    'subject' => $m->subject,
                    'reply_text' => $m->reply_text,
                    'text' => $m->body_text,
                    // Prijaté HTML je sanitizované a v UI sa otvára s CSP bez vzdialených obrázkov.
                    'html' => match ($m->direction) {
                        ConversationMessage::OUT => $m->body_html,
                        ConversationMessage::IN => filled($m->body_html) ? HtmlSanitizer::sanitize($m->body_html) : null,
                        default => null,
                    },
                    'html_sanitized' => $m->direction === ConversationMessage::IN,
                    'error' => $m->error,
                    'sent_by' => $m->sender?->name,
                    'created_at' => $m->created_at?->toIso8601String(),
                    'attachments' => $m->attachments->map(fn (ConversationAttachment $a) => [
                        'filename' => $a->filename,
                        'size' => $a->size,
                        'url' => $a->temporaryUrl(1),
                    ]),
                ]),
            ],
            'related' => $related,
            'targets' => $targets,
            'operators' => User::query()->orderBy('name')->get(['id', 'name']),
            'mailbox_signature' => $conversation->mailbox?->signature,
            'latest_message_id' => $conversation->messages->last()?->uuid,
            'statuses' => $this->statusOptions(),
            'templates' => $this->templates($request, $conversation),
            'templateContext' => $this->templateContext($request, $conversation),
        ]);
    }

    public function reply(Request $request, Conversation $conversation): RedirectResponse
    {
        $maxKb = max(1, (int) (config('accounts.messaging.max_attachment_size') / 1024));

        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:20000', 'required_without:html'],
            'html' => ['nullable', 'string', 'max:40000'],
            'subject' => ['nullable', 'string', 'max:255'],
            'template_ids' => ['nullable', 'array', 'max:10'],
            'template_ids.*' => ['integer'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', "max:{$maxKb}"],
            'append_signature' => ['nullable', 'boolean'],
            'last_seen_message_id' => ['nullable', 'uuid'],
            'force' => ['nullable', 'boolean'],
        ]);

        if (filled($data['last_seen_message_id'] ?? null) && ! $request->boolean('force')) {
            $latest = $conversation->messages()->reorder('id', 'desc')->value('uuid');

            if ($latest && $latest !== $data['last_seen_message_id']) {
                return back()
                    ->withInput()
                    ->withErrors(['conflict' => __('messaging.inbox.reply_conflict')])
                    ->with('error', __('messaging.inbox.reply_conflict'));
            }
        }

        try {
            $this->conversations->reply(
                $conversation,
                $request->user(),
                (string) ($data['text'] ?? ''),
                $data['subject'] ?? null,
                $data['html'] ?? null,
                $this->uploadedAttachments($request),
                $request->boolean('append_signature', true),
            );
        } catch (MessagingException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Štatistika použitia – najpoužívanejšie šablóny sú vo výbere navrchu.
        ReplyTemplate::query()
            ->visibleTo($request->user())
            ->whereIn('id', array_unique($data['template_ids'] ?? []))
            ->each(fn (ReplyTemplate $t) => $t->markUsed());

        return back()->with('success', __('messaging.inbox.reply_queued'));
    }

    public function note(Request $request, Conversation $conversation): RedirectResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:10000'],
        ]);

        $this->conversations->addNote($conversation, $request->user(), $data['text']);

        return back()->with('success', __('messaging.inbox.note_saved'));
    }

    public function assign(Request $request, Conversation $conversation): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $operator = ! empty($data['user_id']) ? User::find($data['user_id']) : null;
        $this->conversations->assign($conversation, $operator);

        return back()->with('success', __('messaging.inbox.assigned_updated'));
    }

    public function split(Conversation $conversation, string $message): RedirectResponse
    {
        $msg = ConversationMessage::query()->where('uuid', $message)->firstOrFail();
        $split = $this->conversations->splitMessage($conversation, $msg);

        return redirect()->route('inbox.show', $split)->with('success', __('messaging.inbox.split_done'));
    }

    public function status(Request $request, Conversation $conversation): RedirectResponse
    {
        $data = $request->validate([
            // Do Spamu a späť len cez vlastné akcie – blokujú odosielateľa.
            'status' => ['required', Rule::enum(ConversationStatus::class)->except(ConversationStatus::Spam)],
            'return_to' => ['nullable', 'string', 'max:2000'],
        ]);

        abort_if($conversation->isSpam(), 422);

        $this->conversations->changeStatus($conversation, ConversationStatus::from($data['status']));

        // Len cesta v rámci aplikácie – žiadne presmerovanie na cudziu doménu.
        $returnTo = $data['return_to'] ?? null;
        $redirect = is_string($returnTo) && preg_match('#^/(?![/\\\\])#', $returnTo)
            ? redirect($returnTo)
            : back();

        return $redirect->with('success', __('messaging.inbox.status_changed'));
    }

    public function spam(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_if($conversation->isAssigned(), 422);

        $this->conversations->markSpam($conversation, $request->user());

        return redirect()->route('inbox.index')->with('success', __('messaging.inbox.spam_marked'));
    }

    /** Hromadne – na odpratanie toho, čo sa už nahromadilo. */
    public function spamMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['uuid'],
        ]);

        $conversations = Conversation::query()->unassigned()->whereIn('uuid', $data['ids'])->get();
        $conversations->each(fn (Conversation $c) => $this->conversations->markSpam($c, $request->user()));

        return back()->with('success', __('messaging.inbox.spam_marked_many', ['count' => $conversations->count()]));
    }

    public function notSpam(Conversation $conversation): RedirectResponse
    {
        abort_unless($conversation->isSpam(), 422);

        $this->conversations->notSpam($conversation);

        return back()->with('success', __('messaging.inbox.spam_restored'));
    }

    /** Zmazať sa dá len nepriradená konverzácia – priradená patrí k veci v projekte. */
    public function destroy(Conversation $conversation): RedirectResponse
    {
        abort_if($conversation->isAssigned(), 422);

        $wasSpam = $conversation->isSpam();
        $this->conversations->destroy($conversation);

        return redirect()->route('inbox.index', $wasSpam ? ['status' => ConversationStatus::Spam->value] : [])
            ->with('success', __('messaging.inbox.spam_deleted'));
    }

    public function emptySpam(): RedirectResponse
    {
        Conversation::query()
            ->where('status', ConversationStatus::Spam)
            ->each(fn (Conversation $c) => $this->conversations->destroy($c));

        return back()->with('success', __('messaging.inbox.spam_emptied'));
    }

    public function merge(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_if($conversation->isAssigned(), 422);

        $data = $request->validate(['target' => ['required', 'uuid']]);

        $target = Conversation::query()
            ->where('uuid', $data['target'])
            ->where('product_id', $conversation->product_id)
            ->whereNotNull('ref_type')
            ->firstOrFail();

        $this->conversations->mergeInto($conversation, $target);

        return redirect()->route('inbox.show', $target)->with('success', __('messaging.inbox.merged'));
    }

    /** Príloha – podpísaný odkaz, aby ho mohol použiť aj projekt z webhooku. */
    public function attachment(ConversationAttachment $attachment): StreamedResponse
    {
        $contents = $attachment->contents();
        abort_if($contents === null, 404);

        return response()->streamDownload(
            fn () => print ($contents),
            $attachment->filename,
            array_filter(['Content-Type' => $attachment->mime]),
        );
    }

    /** @return array<string, mixed> */
    private function row(Conversation $c): array
    {
        return [
            'id' => $c->uuid,
            'product' => $c->product?->name,
            'product_key' => $c->product?->key,
            'ref_type' => $c->ref_type,
            'ref_id' => $c->ref_id,
            'ref_label' => $c->ref_label,
            'ref_url' => $c->ref_url,
            'assigned' => $c->isAssigned(),
            'contact_email' => $c->contact_email,
            'contact_name' => $c->contact_name,
            'organization' => $c->organization?->name,
            'organization_id' => $c->organization?->uuid,
            'assigned_user' => $c->assignedUser?->name,
            'assigned_user_id' => $c->assigned_user_id,
            'subject' => $c->subject,
            'status' => $c->status->value,
            'status_label' => $c->status->label(),
            'status_tone' => $c->status->color(),
            'unread' => $c->unread_count,
            'last_message_at' => $c->last_message_at?->toIso8601String(),
        ];
    }

    /**
     * Šablóny pre výber v odpovedi: projektové pred spoločnými,
     * potom najpoužívanejšie.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function templates(Request $request, Conversation $conversation)
    {
        return ReplyTemplate::query()
            ->with('product')
            ->visibleTo($request->user())
            ->forProduct($conversation->product_id)
            ->orderByRaw('case when product_id is null then 1 else 0 end')
            ->orderByDesc('uses_count')
            ->orderBy('name')
            ->get()
            ->map(fn (ReplyTemplate $t) => ReplyTemplateController::row($t));
    }

    /**
     * Hodnoty premenných šablón pre túto konverzáciu.
     *
     * @return array<string, string>
     */
    private function templateContext(Request $request, Conversation $conversation): array
    {
        $name = trim((string) $conversation->contact_name);
        $agent = trim((string) $request->user()->name);

        return [
            'first_name' => $name !== '' ? (string) strtok($name, ' ') : '',
            'name' => $name,
            'email' => (string) $conversation->contact_email,
            'organization' => (string) $conversation->organization?->name,
            'product' => (string) $conversation->product?->name,
            'subject' => (string) $conversation->subject,
            'ref' => (string) $conversation->ref_label,
            'agent' => $agent,
            'agent_first_name' => $agent !== '' ? (string) strtok($agent, ' ') : '',
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    private function statusOptions(): array
    {
        $statuses = array_filter(ConversationStatus::cases(), fn (ConversationStatus $s) => $s !== ConversationStatus::Spam);

        return array_values(array_map(fn (ConversationStatus $s) => [
            'value' => $s->value,
            'label' => $s->label(),
        ], $statuses));
    }

    /** @return array<int, array{filename: string, mime: ?string, content: string}> */
    private function uploadedAttachments(Request $request): array
    {
        $attachments = [];

        foreach ($request->file('attachments', []) as $file) {
            if (! $file) {
                continue;
            }

            $attachments[] = [
                'filename' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
                'content' => (string) file_get_contents($file->getRealPath()),
            ];
        }

        return $attachments;
    }
}
