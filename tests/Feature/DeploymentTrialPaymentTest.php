<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeploymentTrialPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_active_trial_can_be_paid_without_losing_access_before_confirmation(): void
    {
        config(['services.paystack.secretKey' => 'sk_test_12345678901234567890']);
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://paystack.test/checkout'],
            ]),
        ]);

        [$manager, $company, $subscription] = $this->createManagedTrial();
        $this->withoutMiddleware()->actingAs($manager);

        $this->get(route('deployment.companies.index'))
            ->assertOk()
            ->assertSee('Pay Now');
        $this->get(route('deployment.companies.view', $company->id))
            ->assertOk()
            ->assertSee('Pay Now');
        $this->post(route('deployment.companies.pay-trial', $company->id))
            ->assertRedirect(route('saas.checkout', $subscription->id));
        $this->get(route('saas.checkout', $subscription->id))->assertOk();

        $this->post(route('saas.payment.process.checkout', $subscription->id), ['gateway' => 'paystack'])
            ->assertRedirect('https://paystack.test/checkout');

        $this->assertSame('trial', strtolower((string) $subscription->fresh()->status));
        $this->assertSame('free', strtolower((string) $subscription->fresh()->payment_status));
        $this->assertTrue($subscription->fresh()->isValid());

        $subscription->refresh();
        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => (string) $subscription->transaction_reference,
                    'status' => 'success',
                    'amount' => 2000000,
                    'currency' => 'NGN',
                    'metadata' => [
                        'subscription_id' => (string) $subscription->id,
                        'product' => 'smartprobook',
                    ],
                ],
            ]),
        ]);

        $this->get(route('saas.payment.callback', [
            'sub_id' => $subscription->id,
            'gateway' => 'paystack',
            'reference' => $subscription->transaction_reference,
        ]))->assertRedirect(route('deployment.dashboard'));

        $this->assertSame('active', strtolower((string) $subscription->fresh()->status));
        $this->assertSame('paid', strtolower((string) $subscription->fresh()->payment_status));
        $this->assertTrue($subscription->fresh()->end_date->isAfter(now()->addMonths(11)));
        $this->assertSame('active', strtolower((string) $company->fresh()->status));
    }

    public function test_trial_checkout_is_blocked_without_the_manager_payment_handoff(): void
    {
        [$manager, , $subscription] = $this->createManagedTrial();
        $this->withoutMiddleware()->actingAs($manager);

        $this->get(route('saas.checkout', $subscription->id))
            ->assertRedirect(route('home'));
        $this->post(route('saas.payment.process.checkout', $subscription->id), ['gateway' => 'paystack'])
            ->assertRedirect(route('home'));
        $this->assertSame('trial', strtolower((string) $subscription->fresh()->status));
        $this->assertSame('free', strtolower((string) $subscription->fresh()->payment_status));
    }

    public function test_manager_cannot_start_payment_for_an_unmanaged_trial_company(): void
    {
        [, $company, $subscription] = $this->createManagedTrial();
        $otherManager = User::factory()->create(['role' => 'agent', 'is_verified' => 1, 'status' => 'active']);
        $this->withoutMiddleware()->actingAs($otherManager);

        $response = $this->post(route('deployment.companies.pay-trial', $company->id));
        $this->assertNotSame(
            route('saas.checkout', $subscription->id),
            $response->headers->get('Location'),
            'An unrelated manager must not be sent to a client trial checkout.'
        );
        $response->assertSessionMissing('trial_payment_subscription_id');
    }

    public function test_agent_upsell_center_can_start_payment_for_an_active_trial_early(): void
    {
        [$agent, $company, $subscription] = $this->createManagedTrial();
        $this->withoutMiddleware()->actingAs($agent);

        $this->get(route('agent.upsell-center'))
            ->assertOk()
            ->assertSee($company->name)
            ->assertSee('Pay now');
        $this->post(route('agent.subscriptions.pay-trial', $subscription->id))
            ->assertRedirect(route('saas.checkout', $subscription->id))
            ->assertSessionHas('trial_payment_subscription_id', $subscription->id);
    }

    public function test_agent_dashboard_shows_registration_trial_payment_and_paid_history(): void
    {
        [$agent, $company, $subscription] = $this->createManagedTrial();
        Subscription::create([
            'user_id' => $subscription->user_id,
            'company_id' => $company->id,
            'deployed_by' => $agent->id,
            'plan' => 'Starter',
            'subscriber_name' => 'Trial Payment Business',
            'amount' => 20000,
            'billing_cycle' => 'yearly',
            'status' => 'Active',
            'payment_status' => 'paid',
            'transaction_reference' => 'AGENT-HISTORY-REF',
            'paid_at' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);
        $this->withoutMiddleware()->actingAs($agent);

        $this->get(route('agent.dashboard'))
            ->assertOk()
            ->assertSee('Register Customer')
            ->assertSee('Pay now')
            ->assertSee('Recent Customer Transactions')
            ->assertSee('AGENT-HISTORY-REF')
            ->assertSee($company->name);
    }

    public function test_state_manager_crm_shows_and_starts_early_payment_for_managed_agent_trial(): void
    {
        [$agent, $company, $subscription] = $this->createManagedTrial();
        $stateManager = User::factory()->create([
            'role' => 'state_manager',
            'is_verified' => 1,
            'status' => 'active',
        ]);
        $agent->forceFill(['state_manager_id' => $stateManager->id])->save();

        $this->withoutMiddleware()->actingAs($stateManager);
        $this->get(route('deployment.crm.overview'))
            ->assertOk()
            ->assertSee($company->name)
            ->assertSee('Pay now');
        $this->post(route('deployment.subscription.pay-trial', $subscription->id))
            ->assertRedirect(route('saas.checkout', $subscription->id))
            ->assertSessionHas('trial_payment_subscription_id', $subscription->id);
    }

    public function test_manager_trial_payment_targets_the_selected_trial_not_the_latest_company_subscription(): void
    {
        [$manager, $company, $trial] = $this->createManagedTrial();
        $latestActiveSubscription = Subscription::create([
            'user_id' => $trial->user_id,
            'company_id' => $company->id,
            'deployed_by' => $manager->id,
            'plan' => 'Pro Solo Yearly',
            'subscriber_name' => 'Trial Payment Business',
            'amount' => 50000,
            'billing_cycle' => 'yearly',
            'status' => 'Active',
            'payment_status' => 'paid',
            'end_date' => now()->addYear(),
        ]);
        $this->assertGreaterThan($trial->id, $latestActiveSubscription->id);
        $this->withoutMiddleware()->actingAs($manager);

        $this->post(route('deployment.subscription.pay-trial', $trial->id))
            ->assertRedirect(route('saas.checkout', $trial->id))
            ->assertSessionHas('trial_payment_subscription_id', $trial->id);
    }

    public function test_state_manager_dashboard_restores_direct_paid_subscription_history(): void
    {
        [$agent] = $this->createManagedTrial();
        $stateManager = User::factory()->create([
            'role' => 'state_manager',
            'is_verified' => 1,
            'status' => 'active',
        ]);
        $agent->forceFill(['state_manager_id' => $stateManager->id])->save();
        $owner = User::factory()->create(['role' => 'admin', 'is_verified' => 1, 'status' => 'active']);
        $company = Company::create([
            'user_id' => $owner->id,
            'owner_id' => $owner->id,
            'deployed_by' => $stateManager->id,
            'name' => 'Manager Direct Customer',
            'email' => $owner->email,
            'status' => 'active',
            'plan' => 'Starter',
            'domain_prefix' => 'manager-direct-customer',
        ]);
        Subscription::create([
            'user_id' => $owner->id,
            'company_id' => $company->id,
            'deployed_by' => $stateManager->id,
            'plan' => 'Starter',
            'subscriber_name' => $owner->name,
            'amount' => 20000,
            'billing_cycle' => 'yearly',
            'status' => 'Active',
            'payment_status' => 'paid',
            'transaction_reference' => 'MANAGER-HISTORY-REF',
            'paid_at' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);
        $this->withoutMiddleware()->actingAs($stateManager);

        $this->get(route('deployment.dashboard'))
            ->assertOk()
            ->assertSee('Register Customer')
            ->assertSee('Recent Customer Transactions')
            ->assertSee('MANAGER-HISTORY-REF')
            ->assertSee($company->name)
            ->assertSee('20,000');
    }

    private function createManagedTrial(): array
    {
        $manager = User::factory()->create(['role' => 'agent', 'is_verified' => 1, 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'admin', 'is_verified' => 1, 'status' => 'active']);
        $company = Company::create([
            'user_id' => $owner->id,
            'owner_id' => $owner->id,
            'name' => 'Trial Payment Business',
            'email' => $owner->email,
            'status' => 'active',
            'plan' => 'Starter',
            'domain_prefix' => 'trial-payment-business',
        ]);
        $owner->forceFill(['company_id' => $company->id])->save();
        DB::table('deployment_companies')->insert([
            'manager_id' => $manager->id,
            'company_id' => $company->id,
            'deployment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $subscription = Subscription::create([
            'user_id' => $owner->id,
            'company_id' => $company->id,
            'deployed_by' => $manager->id,
            'plan' => 'Starter',
            'subscriber_name' => $owner->name,
            'domain_prefix' => 'trial-payment-business',
            'amount' => 20000,
            'billing_cycle' => 'yearly',
            'status' => 'Trial',
            'payment_status' => 'free',
            'start_date' => now()->subDays(5),
            'end_date' => now()->addDays(25),
        ]);

        return [$manager, $company, $subscription];
    }
}
