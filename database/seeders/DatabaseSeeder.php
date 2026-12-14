<?php

namespace Database\Seeders;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::create(['name' => 'Administración Demo', 'email' => 'admin@demo.test', 'password' => 'Demo36882!', 'role' => 'admin']);
        $client = User::create(['name' => 'Cliente Demo', 'email' => 'cliente@demo.test', 'password' => 'Demo36882!', 'role' => 'client']);
        User::create(['name' => 'Segundo Cliente', 'email' => 'cliente2@demo.test', 'password' => 'Demo36882!', 'role' => 'client']);

        $venueId = DB::table('venues')->insertGetId([
            'name' => 'Complejo Deportivo Demo', 'address' => 'Sangolquí, Ecuador',
            'timezone' => 'America/Guayaquil', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([
            ['name' => 'Cancha de fútbol 1', 'sport' => 'futbol', 'capacity' => 10, 'price' => 25],
            ['name' => 'Cancha de pádel 1', 'sport' => 'padel', 'capacity' => 4, 'price' => 18],
            ['name' => 'Cancha de básquet 1', 'sport' => 'basket', 'capacity' => 10, 'price' => 20],
            ['name' => 'Cancha de básquet 2', 'sport' => 'basket', 'capacity' => 10, 'price' => 20],
        ] as $data) {
            $courtId = DB::table('courts')->insertGetId([
                'venue_id' => $venueId, 'name' => $data['name'], 'sport' => $data['sport'],
                'capacity' => $data['capacity'], 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            for ($weekday = 1; $weekday <= 7; $weekday++) {
                DB::table('operating_hours')->insert([
                    'court_id' => $courtId, 'weekday' => $weekday,
                    'opens_at' => '08:00:00', 'closes_at' => '22:00:00',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('tariffs')->insert([
                'court_id' => $courtId, 'price_per_hour' => $data['price'],
                'currency' => 'USD', 'effective_from' => now()->subDay()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($data['sport'] === 'futbol') {
                $bookedCourtId = $courtId;
            }
        }

        $start = CarbonImmutable::now('America/Guayaquil')->startOfWeek()->addWeek()->setTime(18, 0);
        DB::table('reservations')->insert([
            'code' => (string) Str::uuid(), 'court_id' => $bookedCourtId, 'user_id' => $client->id,
            'starts_at' => $start->utc(), 'ends_at' => $start->addHour()->utc(),
            'status' => 'confirmed', 'price_snapshot' => 25,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('audit_events')->insert([
            'actor_id' => $admin->id, 'action' => 'demo.seeded', 'result' => 'success',
            'context' => json_encode(['purpose' => 'development']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
