<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class LoginIdentifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_without_dashboard_permission_signs_in_to_an_accessible_page(): void
    {
        $owner = $this->makeUser();
        $staff = User::factory()->create([
            'company_id' => $owner->company_id, 'email' => 'staff-login@example.test',
            'role' => 'cashier', 'password' => Hash::make('Password123'), 'allow_login' => 1,
            'permissions_override' => ['inventory.products.view'],
        ]);

        $this->post(route('saas-login.post'), [
            'login' => $staff->email, 'password' => 'Password123',
        ])->assertRedirect(route('inventory.Products'))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertAuthenticatedAs($staff);
    }

    public function test_owner_without_primary_company_link_can_login_to_verified_owned_workspace(): void
    {
        $user = $this->makeUser();
        $companyId = $user->company_id;
        $user->update(['company_id' => null]);

        $this->withSession(['current_tenant_id' => 999999])->post(route('saas-login.post'), [
            'login' => $user->email, 'password' => 'Password123',
        ])->assertRedirect(route('home'))->assertSessionHasNoErrors()
            ->assertSessionHas('current_tenant_id', $companyId);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'company_id' => null]);

        \Illuminate\Support\Facades\Route::middleware(['web', 'auth'])->get('/test-owner-workspace',
            fn () => response()->json(['company_id' => auth()->user()->company_id]));
        $this->getJson('/test-owner-workspace')->assertOk()->assertJson(['company_id' => $companyId]);
    }

    public function test_conflicting_ownership_does_not_restore_an_unassigned_admin_login(): void
    {
        $user = $this->makeUser();
        $company = $user->company;
        $other = User::factory()->create();
        $company->update(['owner_id' => $other->id]);
        $user->update(['company_id' => null]);

        $this->post(route('saas-login.post'), [
            'login' => $user->email, 'password' => 'Password123',
        ])->assertRedirect(route('saas-login'))->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_owned_workspace_recovery_never_reenables_a_disabled_login(): void
    {
        $user = $this->makeUser();
        $user->update(['company_id' => null, 'allow_login' => 0]);
        $this->post(route('saas-login.post'), [
            'login' => $user->email, 'password' => 'Password123',
        ])->assertRedirect(route('saas-login'))->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_user_can_login_with_email_or_formatted_phone_number(): void
    {
        $user = $this->makeUser();

        $this->post(route('saas-login.post'), [
            'login' => 'owner@example.test',
            'password' => 'Password123',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        $this->get(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post(route('saas-login.post'), [
            'login' => '+234 801-234-5678',
            'password' => 'Password123',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_authentication_pages_present_clear_email_phone_and_logout_states(): void
    {
        $this->get(route('saas-login'))
            ->assertOk()
            ->assertSee('Email or Phone Number')
            ->assertSee('Sign In')
            ->assertSee('LinkedIn');

        $this->get(route('saas-register'))
            ->assertOk()
            ->assertSee('Email Address (or use phone)')
            ->assertSee('Phone Number (or use email)')
            ->assertSee('Create Account')
            ->assertSee('LinkedIn');

        $user = $this->makeUser();
        $this->actingAs($user)
            ->get(route('logout'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('success', 'Logout successful.');
        $this->assertGuest();
    }

    public function test_saas_login_uses_the_lightweight_auth_shell(): void
    {
        $this->get(route('saas-login'))
            ->assertOk()
            ->assertSee('Email or Phone Number')
            ->assertSee('response-feedback.js')
            ->assertSee('pos-offline-auth.js')
            ->assertSee('assets/plugins/fontawesome/css/all.min.css')
            ->assertDontSee('assets/plugins/fontawesome/css/fontawesome.min.css')
            ->assertDontSee('jquery-3.7.1.min.js')
            ->assertDontSee('livewire/livewire.js')
            ->assertDontSee('enableInternalNavigation')
            ->assertDontSee('wire:navigate');
    }

    public function test_desktop_launcher_prepares_offline_pos_during_login(): void
    {
        $this->get(route('desktop.launch'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('desktop_offline_login', true);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('id="prepare-offline-pos" checked', false);
    }

    public function test_combined_icon_stylesheet_contains_the_core_styles(): void
    {
        $core = file_get_contents(public_path('assets/plugins/fontawesome/css/fontawesome.min.css'));
        $combined = file_get_contents(public_path('assets/plugins/fontawesome/css/all.min.css'));

        $this->assertIsString($core);
        $this->assertIsString($combined);
        $this->assertStringContainsString(trim($core), $combined);
    }

    public function test_login_csrf_refresh_does_not_rotate_tokens_for_other_open_login_pages(): void
    {
        $token = str_repeat('a', 40);

        $this->withSession(['_token' => $token])
            ->getJson(route('session.csrf-token'))
            ->assertOk()
            ->assertJson(['token' => $token]);
    }

    public function test_linkedin_openid_can_sign_in_to_a_linked_account(): void
    {
        Config::set('services.linkedin-openid', [
            'client_id' => 'linkedin-client-id',
            'client_secret' => 'linkedin-client-secret',
            'redirect' => 'http://localhost/auth/linkedin/callback',
        ]);

        $socialUser = (new SocialiteUser())->map([
            'id' => 'linkedin-member-123',
            'name' => 'LinkedIn Member',
            'email' => 'linkedin.member@example.test',
            'avatar' => null,
        ]);
        Socialite::fake('linkedin-openid', $socialUser);
        $user = $this->makeUser();
        $user->update(['linkedin_id' => 'linkedin-member-123']);

        $this->get(route('social.login', ['provider' => 'linkedin']))
            ->assertRedirect('https://socialite.fake/linkedin-openid/authorize');

        $this->get(route('social.callback', ['provider' => 'linkedin']))
            ->assertRedirect(route('home'));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'linkedin_id' => 'linkedin-member-123',
        ]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_installed_app_uses_an_adaptive_non_blue_titlebar(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('#ffffff', $manifest['theme_color']);

        $this->get(route('membership-plans'))
            ->assertOk()
            ->assertSee('spbAdaptiveThemeColor', false)
            ->assertSee('windowControlsOverlay', false);
    }

    private function makeUser(): User
    {
        $company = Company::create([
            'name' => 'Identifier Test Company',
            'email' => 'company@example.test',
            'status' => 'active',
            'country' => 'Nigeria',
            'currency_code' => 'NGN',
        ]);

        $user = User::factory()->create([
            'name' => 'Business Owner',
            'email' => 'owner@example.test',
            'phone' => '+2348012345678',
            'password' => Hash::make('Password123'),
            'role' => 'admin',
            'company_id' => $company->id,
            'allow_login' => 1,
        ]);

        $company->forceFill(['user_id' => $user->id, 'owner_id' => $user->id])->save();
        return $user;
    }
}
