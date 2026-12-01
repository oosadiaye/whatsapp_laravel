<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_groups', function (Blueprint $table): void {
            // Marks a group the Tenants sync owns ("{Platform} · all", "{Platform} · trial", ...), so the sync only ever
            // rewrites groups it created and never adopts or empties a group a person made by hand. Found by platform id
            // + key, not by name, so renaming or duplicating a platform name cannot make two syncs fight over one group.
            $table->foreignId('managed_platform_id')->nullable()->after('user_id')->constrained('platforms')->nullOnDelete();
            $table->string('managed_key', 40)->nullable()->after('managed_platform_id');
            $table->index(['managed_platform_id', 'managed_key']);
        });
    }

    public function down(): void
    {
        Schema::table('contact_groups', function (Blueprint $table): void {
            $table->dropIndex(['managed_platform_id', 'managed_key']);
            $table->dropConstrainedForeignId('managed_platform_id');
            $table->dropColumn('managed_key');
        });
    }
};
