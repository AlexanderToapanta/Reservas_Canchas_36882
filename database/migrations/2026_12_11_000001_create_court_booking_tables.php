<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 20)->default('client')->index();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('venues', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('address');
            $table->string('timezone', 64)->default('America/Guayaquil');
            $table->timestamps();
        });

        Schema::create('courts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('sport', 40);
            $table->unsignedSmallInteger('capacity');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['venue_id', 'name']);
        });

        Schema::create('operating_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('court_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday'); // ISO: lunes=1, domingo=7.
            $table->time('opens_at');
            $table->time('closes_at');
            $table->timestamps();
            $table->index(['court_id', 'weekday']);
        });

        Schema::create('tariffs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('court_id')->constrained()->cascadeOnDelete();
            $table->decimal('price_per_hour', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->timestamps();
            $table->index(['court_id', 'effective_from']);
        });

        Schema::create('court_blocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('court_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('reason');
            $table->timestamps();
            $table->index(['court_id', 'starts_at', 'ends_at']);
        });

        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('code')->unique();
            $table->foreignId('court_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('status', 20)->default('confirmed');
            $table->decimal('price_snapshot', 10, 2);
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();
            $table->index(['court_id', 'starts_at', 'ends_at']);
            $table->index(['user_id', 'status', 'starts_at']);
            $table->unique(['user_id', 'idempotency_key']);
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('message');
            $table->timestampTz('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->string('entity_type', 80)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('result', 30);
            $table->json('context')->nullable();
            $table->timestamps();
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'notifications', 'reservations', 'court_blocks', 'tariffs', 'operating_hours', 'courts', 'venues'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['role', 'is_active']);
        });
    }
};
