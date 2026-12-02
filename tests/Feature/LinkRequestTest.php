<?php

namespace Tests\Feature;

use App\Mail\LinkRequestDecisionMail;
use App\Mail\LinkRequestMail;
use App\Models\LinkRequest;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ServiceClient;
use App\Models\User;
use App\Services\Linking\LinkRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Samospráva nedostane firmu z iného projektu len preto, že niekto zadal jej IČO.
 */
class LinkRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ICO = '31333532';

    private Organization $organization;

    private Product $samosprava;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $event = Product::factory()->create(['key' => 'event']);
        $this->samosprava = Product::factory()->create(['key' => 'samosprava']);
        [, $this->token] = ServiceClient::issue($this->samosprava, 'test');

        $this->organization = Organization::factory()->create([
            'name' => 'Obec Pôvodná',
            'ico' => self::ICO,
            'billing_email' => 'uctaren@obec.test',
        ]);
        $this->organization->linkTo($event);
    }

    public function test_cudzia_firma_sa_nenapoji_a_majitel_dostane_ziadost(): void
    {
        $response = $this->link('7')
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.delivery', 'owner')
            ->assertJsonPath('data.organization_id', null)
            ->assertJsonMissingPath('data.identifiers');

        $this->assertFalse($this->organization->fresh()->isLinkedTo($this->samosprava));
        $this->assertSame('Obec Pôvodná', $this->organization->fresh()->name);
        Mail::assertQueued(LinkRequestMail::class, fn ($mail) => $mail->hasTo('uctaren@obec.test'));

        $this->withToken($this->token)
            ->getJson("/api/v1/organizations/{$this->organization->uuid}")
            ->assertNotFound();
        $this->withToken($this->token)
            ->getJson('/api/v1/link-requests/'.$response->json('data.request_id'))
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_opakovany_pokus_nezalozi_druhu_ziadost_ani_druhy_email(): void
    {
        $this->link('7')->assertStatus(202);
        $this->link('7')->assertStatus(202);

        $this->assertSame(1, LinkRequest::count());
        Mail::assertQueuedCount(1);
    }

    public function test_bez_emailu_firmy_ide_ziadost_prevadzkovatelovi(): void
    {
        $operator = User::factory()->create();
        $this->organization->update(['billing_email' => null, 'email' => null]);

        $this->link('7')->assertStatus(202)->assertJsonPath('data.delivery', 'operator');

        Mail::assertQueued(LinkRequestMail::class, fn ($mail) => $mail->hasTo($operator->email));
    }

    public function test_otvorenie_odkazu_nic_nemeni_a_schvalenie_napoji(): void
    {
        $this->link('7');
        $request = LinkRequest::firstOrFail();
        $url = app(LinkRequestService::class)->reviewUrl($request);

        $this->get($url)->assertOk();
        $this->assertTrue($request->fresh()->isPending());

        $this->post($url, ['decision' => 'approve'])->assertRedirect();

        $this->assertTrue($this->organization->fresh()->isLinkedTo($this->samosprava));
        Mail::assertQueued(LinkRequestDecisionMail::class, fn ($mail) => $mail->hasTo('jana@skola.test'));
        $this->withToken($this->token)
            ->getJson("/api/v1/link-requests/{$request->uuid}")
            ->assertJsonPath('data.organization_id', $this->organization->uuid);
        $this->link('7')->assertOk()->assertJsonPath('data.id', $this->organization->uuid);
    }

    public function test_schvalenie_jedneho_zaznamu_neplati_pre_iny(): void
    {
        $this->link('7');
        app(LinkRequestService::class)->approve(LinkRequest::firstOrFail());

        $this->link('8')->assertStatus(202);
    }

    public function test_po_zamietnuti_sa_ziadost_hned_neposiela_znova(): void
    {
        $this->link('7');
        app(LinkRequestService::class)->reject(LinkRequest::firstOrFail());

        $this->link('7')->assertStatus(202)->assertJsonPath('data.status', 'rejected');

        $this->assertSame(1, LinkRequest::count());
        $this->assertFalse($this->organization->fresh()->isLinkedTo($this->samosprava));
    }

    public function test_odkaz_bez_podpisu_neprejde(): void
    {
        $this->link('7');
        $request = LinkRequest::firstOrFail();

        $this->post("/link-requests/{$request->uuid}", ['decision' => 'approve'])->assertForbidden();
        $this->assertTrue($request->fresh()->isPending());
    }

    public function test_prevadzkovatel_rozhodne_v_back_office(): void
    {
        $this->link('7');
        $request = LinkRequest::firstOrFail();

        $this->actingAs(User::factory()->create())
            ->post("/organizations/{$this->organization->uuid}/link-requests/{$request->uuid}", ['decision' => 'approve'])
            ->assertRedirect();

        $this->assertTrue($this->organization->fresh()->isLinkedTo($this->samosprava));
    }

    public function test_iny_projekt_stav_ziadosti_nevidi(): void
    {
        $this->link('7');
        [, $other] = ServiceClient::issue(Product::factory()->create(['key' => 'anonymizer']), 'test');

        $this->withToken($other)
            ->getJson('/api/v1/link-requests/'.LinkRequest::firstOrFail()->uuid)
            ->assertNotFound();
    }

    private function link(string $externalRef): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/v1/organizations', [
            'name' => 'Cudzí názov',
            'ico' => self::ICO,
            'external_ref' => $externalRef,
            'requester_name' => 'Jana',
            'requester_email' => 'jana@skola.test',
        ]);
    }

    public function test_zmena_planu_v_back_office_nezmaze_external_ref(): void
    {
        $this->organization->linkTo($this->samosprava, '7');

        // Back-office naväzuje bez `external_ref`.
        $this->organization->linkTo($this->samosprava);

        $this->assertSame('7', $this->organization->products()->whereKey($this->samosprava->id)->first()->pivot->external_ref);
        $this->link('8')->assertStatus(202);
    }
}
