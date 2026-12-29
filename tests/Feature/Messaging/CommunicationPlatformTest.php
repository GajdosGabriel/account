<?php

namespace Tests\Feature\Messaging;

use App\Enums\ConversationStatus;
use App\Enums\InvoiceType;
use App\Enums\MessageStatus;
use App\Mail\InboxMessageNotificationMail;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\InvoiceNumberSeries;
use App\Models\Mailbox;
use App\Models\MailingCampaign;
use App\Models\MailingContact;
use App\Models\MailingDelivery;
use App\Models\MailSuppression;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ServiceClient;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Invoicing\InvoiceMailer;
use App\Services\Invoicing\InvoiceService;
use App\Services\Mailing\MailingSender;
use App\Services\Messaging\ConversationService;
use App\Services\Messaging\InboundProcessor;
use App\Services\Messaging\MailboxDnsChecker;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CommunicationPlatformTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private Mailbox $mailbox;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::fake();

        $this->product = Product::factory()->create(['key' => 'zastavy', 'name' => 'Zástavy']);
        $this->mailbox = Mailbox::create([
            'product_id' => $this->product->id,
            'name' => 'Obchod',
            'from_address' => 'obchod@zastavy.test',
            'from_name' => 'Zástavy',
            'signature' => "S pozdravom,\nTím Zástavy",
            'is_default' => true,
        ]);
        $this->operator = User::factory()->create(['name' => 'Anna Operátorka', 'email' => 'anna@account.test']);
    }

    public function test_priradenie_operatora_automaticke_priradenie_pri_odpovedi_a_filter_moje(): void
    {
        $colleague = User::factory()->create(['name' => 'Peter Kolega']);
        $c1 = $this->createConversation('a@firma.test', '1');
        $c2 = $this->createConversation('b@firma.test', '2');

        // Odpoveď automaticky priradí operátora, ak ešte nebol určený.
        $this->actingAs($this->operator)
            ->post("/inbox/{$c1->uuid}/reply", ['text' => 'Vyriešim to.'])
            ->assertRedirect();

        $this->assertSame($this->operator->id, $c1->fresh()->assigned_user_id);

        // Ručné priradenie kolegovi.
        $this->actingAs($this->operator)
            ->post("/inbox/{$c2->uuid}/assign", ['user_id' => $colleague->id])
            ->assertRedirect();

        $this->assertSame($colleague->id, $c2->fresh()->assigned_user_id);

        // Záložka „Moje“ vráti len konverzáciu Anny.
        $this->actingAs($this->operator)
            ->get('/inbox?status=mine')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('counts.mine', 1)
                ->has('conversations.data', 1)
                ->where('conversations.data.0.id', $c1->uuid));
    }

    public function test_interna_poznamka_neodide_mailom_ani_webhookom_a_nie_je_v_api(): void
    {
        WebhookEndpoint::create(['product_id' => $this->product->id, 'url' => 'https://zastavy.test/hook']);
        [, $token] = ServiceClient::issue($this->product, 'api');
        $conversation = $this->createConversation('klient@firma.test', '10');
        $beforeEmails = count($this->sentEmails());
        $beforeWebhooks = WebhookDelivery::where('event', 'message.sent')->count();

        $this->actingAs($this->operator)
            ->post("/inbox/{$conversation->uuid}/note", ['text' => 'Volal som s pánom Novákom, uhradí v piatok.'])
            ->assertRedirect();

        $note = ConversationMessage::where('source', ConversationMessage::SOURCE_NOTE)->sole();
        $this->assertSame(ConversationMessage::INTERNAL, $note->direction);
        $this->assertSame(MessageStatus::Note, $note->status);
        $this->assertSame($beforeEmails, count($this->sentEmails()));
        $this->assertSame($beforeWebhooks, WebhookDelivery::where('event', 'message.sent')->count());

        // API pre projekt interné poznámky nevracia.
        $this->withToken($token)
            ->getJson("/api/v1/conversations/{$conversation->uuid}")
            ->assertOk()
            ->assertJsonCount(1, 'data.messages');
    }

    public function test_notifikacie_operatorov_podla_nastaveni_a_fallback_pre_prveho_pouzivatela(): void
    {
        Mail::fake();
        $otherProduct = Product::factory()->create(['key' => 'event', 'name' => 'Event']);

        // Prvý používateľ bez nastavenia = spätne kompatibilný fallback.
        $first = $this->operator;
        $assignedOnly = User::factory()->create([
            'email' => 'len-moje@account.test',
            'inbox_notifications' => ['mode' => 'assigned', 'products' => []],
        ]);
        $productOnly = User::factory()->create([
            'email' => 'len-event@account.test',
            'inbox_notifications' => ['mode' => 'all', 'products' => ['event']],
        ]);
        $allZastavy = User::factory()->create([
            'email' => 'zastavy@account.test',
            'inbox_notifications' => ['mode' => 'all', 'products' => ['zastavy']],
        ]);

        $conversation = $this->createConversation('klient@firma.test', '20');
        $conversation->forceFill(['assigned_user_id' => $assignedOnly->id])->save();
        $outbound = $conversation->messages()->first();

        app(InboundProcessor::class)->process(
            $this->mailbox,
            $this->rawReply('klient@firma.test', $outbound->message_id, 'Dobrý deň, mám otázku.'),
        );

        Mail::assertSent(InboxMessageNotificationMail::class, fn ($m) => $m->hasTo($first->email));
        Mail::assertSent(InboxMessageNotificationMail::class, fn ($m) => $m->hasTo($assignedOnly->email));
        Mail::assertSent(InboxMessageNotificationMail::class, fn ($m) => $m->hasTo($allZastavy->email));
        Mail::assertNotSent(InboxMessageNotificationMail::class, fn ($m) => $m->hasTo($productOnly->email));

        // Uloženie nastavení cez HTTP.
        $this->actingAs($first)
            ->patch('/settings/notifications', ['mode' => 'none', 'products' => [$otherProduct->key]])
            ->assertRedirect();

        $this->assertSame(['mode' => 'none', 'products' => ['event']], $first->fresh()->inbox_notifications);
    }

    public function test_ochrana_pred_koliziou_pri_odpovedi_a_vynutene_odoslanie(): void
    {
        $conversation = $this->createConversation('klient@firma.test', '30');
        $initialUuid = $conversation->messages()->sole()->uuid;

        // Medzitým príde nová správa.
        $conversation->messages()->create([
            'mailbox_id' => $this->mailbox->id,
            'direction' => ConversationMessage::IN,
            'source' => ConversationMessage::SOURCE_IMAP,
            'status' => MessageStatus::Received,
            'from_email' => 'klient@firma.test',
            'to_email' => $this->mailbox->from_address,
            'subject' => 'Ešte niečo',
            'body_text' => 'Prosím zmeňte počet na 3 ks.',
        ]);

        // Bez `force` sa odpoveď zablokuje s chybou conflict.
        $this->actingAs($this->operator)
            ->post("/inbox/{$conversation->uuid}/reply", [
                'text' => 'Posielam 2 ks.',
                'last_seen_message_id' => $initialUuid,
            ])
            ->assertSessionHasErrors('conflict');

        $this->assertSame(0, $conversation->messages()->where('source', ConversationMessage::SOURCE_INBOX)->count());

        // S `force = true` sa odpoveď odošle.
        $this->actingAs($this->operator)
            ->post("/inbox/{$conversation->uuid}/reply", [
                'text' => 'Posielam 3 ks.',
                'last_seen_message_id' => $initialUuid,
                'force' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $conversation->messages()->where('source', ConversationMessage::SOURCE_INBOX)->count());
    }

    public function test_odpoved_s_prilohou_html_a_podpisom_schranky(): void
    {
        $conversation = $this->createConversation('klient@firma.test', '40');
        $file = UploadedFile::fake()->createWithContent('ponuka.pdf', '%PDF-1.4-test');

        $this->actingAs($this->operator)
            ->post("/inbox/{$conversation->uuid}/reply", [
                'html' => '<p>Posielame <strong>ponuku</strong>.</p><script>alert(1)</script>',
                'attachments' => [$file],
                'append_signature' => true,
            ])
            ->assertSessionHasNoErrors();

        $reply = ConversationMessage::where('source', ConversationMessage::SOURCE_INBOX)->sole();
        $this->assertStringContainsString('Tím Zástavy', (string) $reply->body_text);
        $this->assertStringContainsString('<strong>ponuku</strong>', (string) $reply->body_html);
        $this->assertStringNotContainsString('<script>', (string) $reply->body_html);
        $this->assertCount(1, $reply->attachments);
        $this->assertSame('ponuka.pdf', $reply->attachments->first()->filename);
    }

    public function test_nova_konverzacia_z_inboxu_a_vyhladavanie_v_texte_sprav(): void
    {
        $org = Organization::factory()->create(['name' => 'Test s.r.o.']);

        $this->actingAs($this->operator)
            ->post('/inbox', [
                'product_key' => $this->product->key,
                'organization_id' => $org->uuid,
                'to' => 'novy@klient.test',
                'to_name' => 'Nový Klient',
                'subject' => 'Úvodná ponuka',
                'text' => 'Špecifické kľúčové slovo: MODROZELENÁ-VLAJKA-77.',
            ])
            ->assertRedirect();

        $conversation = Conversation::sole();
        $this->assertSame($org->id, $conversation->organization_id);
        $this->assertSame($this->operator->id, $conversation->assigned_user_id);

        $this->actingAs($this->operator)
            ->get('/inbox?search=MODROZELENÁ-VLAJKA-77')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('conversations.data', 1)
                ->where('conversations.data.0.id', $conversation->uuid));
    }

    public function test_uzavreta_vseobecna_konverzacia_zalozi_nove_vlakno_a_sprava_sa_da_oddelit(): void
    {
        $processor = app(InboundProcessor::class);
        $processor->process($this->mailbox, $this->rawReply('jan@firma.test', null, 'Prvá otázka'));

        $first = Conversation::unassigned()->sole();
        $first->forceFill(['status' => ConversationStatus::Closed])->save();

        $processor->process($this->mailbox, $this->rawReply('jan@firma.test', null, 'Nová téma po pol roku'));
        $this->assertSame(2, Conversation::unassigned()->count());

        // Do otvorenej nepriradenej pridáme druhú správu a oddelíme ju.
        $open = Conversation::unassigned()->where('status', ConversationStatus::Open)->sole();
        $secondMsg = $open->messages()->create([
            'mailbox_id' => $this->mailbox->id,
            'direction' => ConversationMessage::IN,
            'source' => ConversationMessage::SOURCE_IMAP,
            'status' => MessageStatus::Received,
            'from_email' => 'jan@firma.test',
            'to_email' => $this->mailbox->from_address,
            'subject' => 'Iná téma',
            'body_text' => 'Oddelený text',
        ]);

        $this->actingAs($this->operator)
            ->post("/inbox/{$open->uuid}/messages/{$secondMsg->uuid}/split")
            ->assertRedirect();

        $this->assertSame(3, Conversation::unassigned()->count());
        $this->assertNotSame($open->id, $secondMsg->fresh()->conversation_id);
    }

    public function test_prijate_html_sa_v_detaile_vracia_sanitizovane(): void
    {
        $conversation = $this->createConversation('klient@firma.test', '50');
        $conversation->messages()->create([
            'mailbox_id' => $this->mailbox->id,
            'direction' => ConversationMessage::IN,
            'source' => ConversationMessage::SOURCE_IMAP,
            'status' => MessageStatus::Received,
            'from_email' => 'klient@firma.test',
            'to_email' => $this->mailbox->from_address,
            'subject' => 'Tabuľka',
            'body_text' => 'Obsah',
            'body_html' => '<p>Dobrý deň</p><script>evil()</script><img src="https://tracker.test/p.gif">',
        ]);

        $this->actingAs($this->operator)
            ->get("/inbox/{$conversation->uuid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('conversation.messages.1.html', '<p>Dobrý deň</p>')
                ->where('conversation.messages.1.html_sanitized', true));
    }

    public function test_dns_kontrola_schranky(): void
    {
        $checker = new MailboxDnsChecker(function (string $host): array {
            return match ($host) {
                'zastavy.test' => [['txt' => 'v=spf1 include:_spf.websupport.sk ~all']],
                '_dmarc.zastavy.test' => [['txt' => 'v=DMARC1; p=quarantine; rua=mailto:dmarc@zastavy.test']],
                'default._domainkey.zastavy.test' => [['txt' => 'v=DKIM1; k=rsa; p=MIGfMA0']],
                default => [],
            };
        });

        $this->app->instance(MailboxDnsChecker::class, $checker);

        $this->actingAs($this->operator)
            ->postJson("/inbox/mailboxes/{$this->mailbox->id}/dns")
            ->assertOk()
            ->assertJsonPath('spf.status', 'ok')
            ->assertJsonPath('dmarc.status', 'ok')
            ->assertJsonPath('dmarc.policy', 'quarantine')
            ->assertJsonPath('dkim.status', 'ok')
            ->assertJsonPath('dkim.selector', 'default');
    }

    public function test_automatizacia_stop_on_reply_preskoci_dorucenie_po_odpovedi_klienta(): void
    {
        $contact = MailingContact::create([
            'product_id' => $this->product->id,
            'email' => 'klient@firma.test',
            'permission_note' => 'objednávka',
            'permission_at' => now(),
        ]);

        $campaign = MailingCampaign::create([
            'product_id' => $this->product->id,
            'name' => 'Follow-up',
            'subject' => 'Pripomienka',
            'body' => 'Ozvite sa prosím.',
            'status' => MailingCampaign::QUEUED,
            'trigger_event' => 'order_created',
            'stop_on_reply' => true,
            'delay_hours' => 24,
        ]);

        $delivery = MailingDelivery::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'email' => 'klient@firma.test',
            'status' => MailingDelivery::PENDING,
            'ref_type' => 'order',
            'ref_id' => '99',
            'dedupe_key' => 'order:99',
            'event_at' => now()->subDay(),
            'due_at' => now()->subMinute(),
        ]);

        $conversation = $this->createConversation('klient@firma.test', '99');
        $conversation->messages()->create([
            'mailbox_id' => $this->mailbox->id,
            'direction' => ConversationMessage::IN,
            'source' => ConversationMessage::SOURCE_IMAP,
            'status' => MessageStatus::Received,
            'from_email' => 'klient@firma.test',
            'to_email' => $this->mailbox->from_address,
            'subject' => 'Re: Objednávka',
            'body_text' => 'Ďakujem, už mám.',
        ]);

        app(MailingSender::class)->runBatch();

        $this->assertSame(MailingDelivery::SKIPPED, $delivery->fresh()->status);
        $this->assertSame(__('mailing.errors.replied'), $delivery->fresh()->error);
    }

    public function test_invoice_mailer_blokuje_hard_bounce_a_zapisuje_odoslanu_fakturu_do_inboxu(): void
    {
        Mail::fake();
        config(['invoicing.sending.mode' => 'live']);

        $organization = Organization::factory()->create([
            'billing_email' => 'fakturacia@firma.test',
            'street' => 'Hlavná',
            'street_no' => '1',
            'city' => 'Bratislava',
            'postal_code' => '81101',
            'country' => 'SK',
        ]);
        $organization->linkTo($this->product);

        InvoiceNumberSeries::create([
            'key' => 'invoices',
            'name' => 'Faktúry',
            'document_type' => InvoiceType::Invoice,
            'pattern' => '{YYYY}{SEQ}',
            'sequence_length' => 4,
            'reset_period' => 'year',
            'is_default' => true,
        ]);

        $invoices = app(InvoiceService::class);
        $draft = $invoices->draft($organization);
        $invoices->addItem($draft, [
            'description' => 'Mesačný plán',
            'quantity' => 1,
            'unit' => 'mesiac',
            'unit_price' => 100_000,
            'vat_rate' => 23,
        ]);
        $invoice = $invoices->issue($draft->fresh());

        app(InvoiceMailer::class)->send($invoice);

        $conversation = Conversation::where('ref_type', 'invoice')->where('ref_id', (string) $invoice->id)->sole();
        $this->assertSame($organization->id, $conversation->organization_id);
        $this->assertSame('invoice.sent', $conversation->messages()->sole()->kind);

        // Karta organizácie zobrazuje konverzácie firmy.
        $this->actingAs($this->operator)
            ->get("/organizations/{$organization->uuid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('conversations', 1)
                ->where('conversations.0.id', $conversation->uuid));

        // Po hard bounce sa ďalšie odoslanie faktúry odmietne.
        MailSuppression::create([
            'product_id' => $this->product->id,
            'email' => 'fakturacia@firma.test',
            'reason' => MailSuppression::HARD_BOUNCE,
        ]);

        $this->expectException(DomainException::class);
        app(InvoiceMailer::class)->send($invoice);
    }

    private function createConversation(string $email, string $refId): Conversation
    {
        return app(ConversationService::class)->sendFromProject($this->product, [
            'to' => $email,
            'subject' => "Objednávka {$refId}",
            'html' => '<p>Potvrdenie objednávky</p>',
            'ref' => ['type' => 'order', 'id' => $refId, 'label' => "Objednávka {$refId}"],
        ])->conversation;
    }

    private function rawReply(string $from, ?string $inReplyTo, string $body): string
    {
        return "From: {$from}\r\nTo: obchod@zastavy.test\r\nSubject: Re: Objednávka\r\n"
            .'Message-ID: <msg-'.uniqid()."@firma.test>\r\n"
            .($inReplyTo ? "In-Reply-To: <{$inReplyTo}>\r\nReferences: <{$inReplyTo}>\r\n" : '')
            ."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$body}\r\n";
    }

    /** @return array<int, Email> */
    private function sentEmails(): array
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->values()
            ->all();
    }
}
