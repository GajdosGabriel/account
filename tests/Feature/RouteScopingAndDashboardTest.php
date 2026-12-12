<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Models\EntitlementOverride;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductFeature;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouteScopingAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_sa_nezruti_ked_je_firma_s_past_due_predplatnym_v_kosi(): void
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create();
        $product = Product::factory()->create();
        $plan = Plan::factory()->for($product)->create();

        Subscription::create([
            'organization_id' => $organization->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::PastDue,
            'grace_ends_at' => now()->addDays(5),
        ]);

        $organization->delete();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk();
    }

    public function test_override_inej_firmy_sa_neda_zmazat_cez_cudzie_url(): void
    {
        $user = User::factory()->create();
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $product = Product::factory()->create();

        $overrideB = EntitlementOverride::create([
            'organization_id' => $orgB->id,
            'product_id' => $product->id,
            'feature' => 'max_records',
            'value' => EntitlementOverride::wrap(999),
        ]);

        $this->actingAs($user)
            ->delete("/organizations/{$orgA->uuid}/overrides/{$overrideB->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('entitlement_overrides', [
            'id' => $overrideB->id,
            'deleted_at' => null,
        ]);
    }

    public function test_funkcia_a_plan_ineho_projektu_sa_nedaju_menit_cez_cudzie_url(): void
    {
        $user = User::factory()->create();
        $productA = Product::factory()->create(['key' => 'projekt-a']);
        $productB = Product::factory()->create(['key' => 'projekt-b']);

        $featureB = ProductFeature::create([
            'product_id' => $productB->id,
            'key' => 'max_users',
            'name' => 'Používatelia',
            'type' => 'limit',
            'default_value' => ['value' => 10],
        ]);

        $planB = Plan::factory()->for($productB)->create(['key' => 'pro', 'name' => 'Pro']);

        $this->actingAs($user)
            ->delete("/products/{$productA->key}/features/{$featureB->id}")
            ->assertNotFound();

        $this->actingAs($user)
            ->delete("/products/{$productA->key}/plans/{$planB->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('product_features', ['id' => $featureB->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('plans', ['id' => $planB->id, 'deleted_at' => null]);
    }
}
