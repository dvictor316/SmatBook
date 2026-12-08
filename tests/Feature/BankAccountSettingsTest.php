<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\Company;
use App\Models\User;
use App\Http\Middleware\CheckPlanAccess;
use App\Http\Middleware\EnforceDeviceSessionLimit;
use App\Http\Middleware\ForceLogoutExpiredSession;
use App\Http\Middleware\RequireActiveBranch;
use App\Http\Middleware\SubscriptionActive;
use App\Http\Middleware\VerifyTenantSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankAccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bank_name_is_the_only_required_field_when_creating_a_bank_account(): void
    {
        [$user, $company] = $this->createBusiness();
        $this->withoutBankAccessMiddleware()->actingAs($user)->withSession([
            'current_tenant_id' => $company->id,
        ]);

        $this->post(route('settings.bank-account.store'), ['bank_name' => 'New Bank'])
            ->assertRedirect(route('bank-account'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('banks', [
            'company_id' => $company->id,
            'name' => 'New Bank',
            'account_number' => null,
            'branch' => null,
            'balance' => 0,
        ]);

        $this->get(route('bank-account'))
            ->assertOk()
            ->assertSee('name="bank_name" class="form-control js-bank-code-source" data-bank-code-part="bank" placeholder="Enter Bank Name" required', false)
            ->assertSee('name="account_number" class="form-control js-bank-code-source" data-bank-code-part="account" placeholder="Enter Account Number"', false)
            ->assertDontSee('name="account_number" class="form-control js-bank-code-source" data-bank-code-part="account" placeholder="Enter Account Number" required', false);
    }

    public function test_account_numbers_are_unique_within_a_company_not_across_companies(): void
    {
        [$firstOwner, $firstCompany] = $this->createBusiness('First Bank Workspace');
        [$secondOwner, $secondCompany] = $this->createBusiness('Second Bank Workspace');
        Bank::withoutGlobalScopes()->create([
            'company_id' => $firstCompany->id,
            'user_id' => $firstOwner->id,
            'name' => 'First Company Bank',
            'account_number' => '0123456789',
            'balance' => 0,
        ]);

        $this->withoutBankAccessMiddleware()->actingAs($secondOwner)->withSession([
            'current_tenant_id' => $secondCompany->id,
        ]);
        $this->post(route('settings.bank-account.store'), [
            'bank_name' => 'Second Company Bank',
            'account_number' => '0123456789',
        ])->assertRedirect(route('bank-account'))->assertSessionHas('success');

        $this->assertSame(
            2,
            Bank::withoutGlobalScopes()->where('account_number', '0123456789')->count()
        );

        $this->post(route('settings.bank-account.store'), [
            'bank_name' => 'Duplicate in Same Company',
            'account_number' => '0123456789',
        ])->assertSessionHasErrors('account_number');
    }

    private function createBusiness(string $name = 'Bank Workspace'): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => $name,
            'user_id' => $user->id,
            'owner_id' => $user->id,
            'plan' => 'Enterprise',
        ]);
        $user->forceFill(['company_id' => $company->id])->save();

        return [$user, $company];
    }

    private function withoutBankAccessMiddleware(): self
    {
        return $this->withoutMiddleware([
            SubscriptionActive::class,
            RequireActiveBranch::class,
            CheckPlanAccess::class,
            ForceLogoutExpiredSession::class,
            EnforceDeviceSessionLimit::class,
            VerifyTenantSession::class,
        ]);
    }
}
