<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic publishing (ADR-0010 Decision 9): what started a publish (`auto`, `manual`, `start`), and Laravel's
 * `notifications` table for the admin's database notifications ("Live", "Failed", content that cannot be published).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->string('trigger', 10)->default('manual')->after('status');
        });

        if ( ! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // `notifications` stays: it may have existed before, and other notifications of the application may use it.
        Schema::table('publishes', function (Blueprint $table): void {
            $table->dropColumn('trigger');
        });
    }
};
