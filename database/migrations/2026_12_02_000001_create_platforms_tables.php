<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platforms', function (Blueprint $table): void {
            $table->id();
            // Who connected it. Also the owner of the Contacts the module creates from this platform's tenants.
            // Null if that person is later deleted: the platform, its token and its tenant mirror must survive a staff
            // change (the screen lets the next person take it over).
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('slug', 120)->unique();
            $table->string('base_url', 255);
            // Encrypted at rest (the model's `encrypted` cast); never serialised or logged.
            $table->text('token');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sync_interval_minutes')->default(15);
            $table->boolean('sync_contacts')->default(false);
            $table->dateTime('last_sync_started_at')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('last_full_sync_at')->nullable();
            // When owners were last pushed into Contacts; lets a quiet pass skip that (large) step.
            $table->dateTime('last_contacts_synced_at')->nullable();
            // Watermark: only tenants changed after this are requested on a normal pass.
            $table->string('sync_cursor', 64)->nullable();
            $table->string('last_error', 300)->nullable();
            $table->unsignedInteger('tenant_count')->default(0);
            $table->string('platform_version', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('platform_tenants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('platform_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 120);
            $table->string('name', 190);
            $table->string('slug', 120)->nullable();
            $table->string('domain', 190)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('status', 16)->default('unknown');
            $table->string('plan', 120)->nullable();
            $table->string('owner_name', 190)->nullable();
            $table->string('owner_email', 190)->nullable();
            $table->string('owner_phone', 32)->nullable();
            $table->dateTime('remote_created_at')->nullable();
            $table->dateTime('trial_ends_at')->nullable();
            $table->dateTime('last_active_at')->nullable();
            $table->unsignedInteger('users_count')->nullable();
            $table->json('extra')->nullable();
            $table->dateTime('synced_at')->nullable();
            // Set by the nightly full pass when the platform no longer returns the tenant. History is kept.
            $table->dateTime('removed_remote_at')->nullable();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['platform_id', 'external_id']);
            $table->index(['platform_id', 'status']);
            $table->index(['status', 'trial_ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_tenants');
        Schema::dropIfExists('platforms');
    }
};
