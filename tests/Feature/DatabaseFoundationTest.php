<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_create_reproducible_demo_data(): void
    {
        $this->seed();

        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('venues', 1);
        $this->assertDatabaseCount('courts', 2);
        $this->assertDatabaseCount('operating_hours', 14);
        $this->assertDatabaseCount('tariffs', 2);
        $this->assertDatabaseCount('reservations', 1);
        $this->assertEquals('confirmed', DB::table('reservations')->value('status'));
    }

    public function test_health_checks_database_connection(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJson(['status' => 'ok', 'database' => 'ok']);
    }
}
