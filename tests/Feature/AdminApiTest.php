<?php

namespace Tests\Feature;

use App\Models\Court;
use App\Models\User;
use App\Models\Venue;
use App\Services\JwtTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_court_and_client_is_forbidden(): void
    {
        $venue = Venue::create(['name' => 'Centro Demo', 'address' => 'Sangolquí', 'timezone' => 'America/Guayaquil']);
        $admin = User::factory()->create(['role' => 'admin']);
        $client = User::factory()->create(['role' => 'client']);
        $tokens = app(JwtTokenService::class);
        $payload = ['venue_id' => $venue->id, 'name' => 'Cancha nueva', 'sport' => 'futbol', 'capacity' => 12];

        $this->withToken($tokens->issue($client)['access_token'])->postJson('/api/admin/courts', $payload)->assertForbidden();
        $this->withToken($tokens->issue($admin)['access_token'])->postJson('/api/admin/courts', $payload)->assertCreated()->assertJsonPath('data.name', 'Cancha nueva');
        $this->assertDatabaseHas('audit_events', ['action' => 'court.created', 'result' => 'success']);
    }

    public function test_block_rejects_overlap_with_confirmed_reservation(): void
    {
        $this->seed();
        $admin = User::where('role', 'admin')->firstOrFail();
        $court = Court::firstOrFail();
        $reservation = \App\Models\Reservation::firstOrFail();
        $this->withToken(app(JwtTokenService::class)->issue($admin)['access_token'])
            ->postJson("/api/admin/courts/{$court->id}/blocks", [
                'starts_at' => $reservation->starts_at->subMinutes(30)->toIso8601String(),
                'ends_at' => $reservation->ends_at->addMinutes(30)->toIso8601String(), 'reason' => 'Mantenimiento',
            ])->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
        $this->assertDatabaseCount('court_blocks', 0);
    }

    public function test_public_catalog_lists_active_courts_only(): void
    {
        $this->seed();
        Court::firstOrFail()->update(['is_active' => false]);
        $this->getJson('/api/courts')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_basketball_courts_are_listed_in_public_catalog(): void
    {
        $this->seed();
        $response = $this->getJson('/api/courts')->assertOk();
        $basketCourts = collect($response->json('data'))->where('sport', 'basket');
        $this->assertCount(2, $basketCourts);
        $this->assertTrue($basketCourts->contains('name', 'Cancha de básquet 1'));
        $this->assertTrue($basketCourts->contains('name', 'Cancha de básquet 2'));
    }

    public function test_tariff_cannot_take_effect_before_today(): void
    {
        $this->seed();
        $admin = User::where('role', 'admin')->firstOrFail();
        $court = Court::firstOrFail();
        $token = app(JwtTokenService::class)->issue($admin)['access_token'];
        $payload = ['price_per_hour' => 30, 'effective_from' => now()->subDay()->toDateString()];

        $this->withToken($token)->postJson("/api/admin/courts/{$court->id}/tariffs", $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $payload['effective_from'] = now()->toDateString();
        $this->withToken($token)->postJson("/api/admin/courts/{$court->id}/tariffs", $payload)
            ->assertCreated();
    }
}
