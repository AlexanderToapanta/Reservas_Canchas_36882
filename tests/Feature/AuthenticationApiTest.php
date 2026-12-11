<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_and_me_use_identity_from_token(): void
    {
        $user = User::factory()->create(['email' => 'client@example.test', 'password' => 'StrongPass123', 'role' => 'client']);
        $other = User::factory()->create();

        $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'StrongPass123'])
            ->assertOk()->assertJsonStructure(['access_token', 'token_type', 'expires_in'])->json('access_token');

        $this->withToken($token)->getJson('/api/me?user_id='.$other->id)
            ->assertOk()->assertJsonPath('id', $user->id)->assertJsonPath('role', 'client');
    }

    public function test_missing_tampered_and_expired_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        $this->getJson('/api/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

        $token = app(\App\Services\JwtTokenService::class)->issue($user)['access_token'];
        $this->withToken($token.'x')->getJson('/api/me')->assertStatus(401);

        $this->travel(61)->minutes();
        $this->withToken($token)->getJson('/api/me')->assertStatus(401);
    }

    public function test_client_cannot_enter_admin_route_but_admin_can(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $admin = User::factory()->create(['role' => 'admin']);
        $tokens = app(\App\Services\JwtTokenService::class);

        $this->withToken($tokens->issue($client)['access_token'])->getJson('/api/admin/ping')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->withToken($tokens->issue($admin)['access_token'])->getJson('/api/admin/ping')
            ->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_inactive_account_cannot_login_or_continue_using_token(): void
    {
        $user = User::factory()->create(['email' => 'inactive@example.test', 'password' => 'StrongPass123']);
        $token = app(\App\Services\JwtTokenService::class)->issue($user)['access_token'];
        $user->update(['is_active' => false]);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'StrongPass123'])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->withToken($token)->getJson('/api/me')->assertStatus(401);
    }

    public function test_registration_never_accepts_admin_role_from_request(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Nuevo Cliente', 'email' => 'new@example.test',
            'password' => 'StrongPass123', 'password_confirmation' => 'StrongPass123',
            'role' => 'admin',
        ])->assertCreated()->assertJsonPath('role', 'client');

        $this->assertDatabaseHas('users', ['email' => 'new@example.test', 'role' => 'client']);
    }

    public function test_registration_normalizes_email_before_unique_validation(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);
        $this->postJson('/api/register', [
            'name' => 'Duplicado', 'email' => ' Existing@Example.Test ',
            'password' => 'StrongPass123', 'password_confirmation' => 'StrongPass123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_invalid_credentials_do_not_expose_account_existence(): void
    {
        $this->postJson('/api/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }
}
