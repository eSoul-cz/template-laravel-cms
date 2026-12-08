<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rolling a site back from the admin (ADR-0010 Decision 7): a rollback is a row of the history (`publishes.trigger` =
 * `rollback`, `release` the release it switched to, `previous_release` the one it left), and it pauses automatic publishing
 * of its site until an administrator resumes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->string('previous_release', 64)->nullable()->after('release');
        });

        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('auto_publish_paused')->default(false)->after('extra_origins');
        });
    }

    public function down(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->dropColumn('previous_release');
        });

        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('auto_publish_paused');
        });
    }
};
