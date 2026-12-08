<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the domain writes about a publish (a rollback, a timeout, who ended it) is stored as a text catalog key with its values,
 * so it reads in the language of the reader. `message` keeps the output text of the publisher or of the build.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->string('message_key')->nullable()->after('message');
            $table->json('message_values')->nullable()->after('message_key');
        });
    }

    public function down(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->dropColumn(['message_key', 'message_values']);
        });
    }
};
