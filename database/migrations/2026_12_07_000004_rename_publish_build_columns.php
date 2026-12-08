<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The build of a publish is either the publisher's or a Jenkins job's (ADR-0010 Decision 4), so its columns are named for
 * both: `build_ref` (the publisher's address of the publish, or the Jenkins queue item) and `build_url` (the Jenkins build).
 * `release` is the release the publisher installed (`r<UTC timestamp>-<short sha>`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->renameColumn('jenkins_queue_url', 'build_ref');
            $table->renameColumn('jenkins_build_url', 'build_url');
        });

        Schema::table('publishes', function (Blueprint $table): void {
            $table->string('release', 100)->nullable()->after('build_url');
        });
    }

    public function down(): void
    {
        Schema::table('publishes', function (Blueprint $table): void {
            $table->dropColumn('release');
        });

        Schema::table('publishes', function (Blueprint $table): void {
            $table->renameColumn('build_ref', 'jenkins_queue_url');
            $table->renameColumn('build_url', 'jenkins_build_url');
        });
    }
};
