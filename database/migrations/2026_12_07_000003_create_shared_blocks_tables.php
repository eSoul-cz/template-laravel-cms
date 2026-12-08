<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared blocks (ADR-0011 Decision 6, ADR-0012 Decision 2): a named list of blocks that pages of any site include with the
 * block type `shared`; one row per language, the variants linked by a translation key, which the `shared` block references.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_blocks', function (Blueprint $table): void {
            $table->id();
            $table->string('locale', 12);
            $table->uuid('translation_key');
            $table->string('name');
            $table->json('blocks')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['translation_key', 'locale']);
        });

        Schema::create('shared_block_revisions', function (Blueprint $table): void {
            $table->id();
            // Shared blocks are soft deleted; restrict makes sure nothing hard-deletes one and takes its history with it.
            $table->foreignId('shared_block_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->json('blocks')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['shared_block_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_block_revisions');
        Schema::dropIfExists('shared_blocks');
    }
};
