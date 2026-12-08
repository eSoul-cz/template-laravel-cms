<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The site model (ADR-0011 of esoul-infrastructure) and its languages (ADR-0012): a CMS publishes one or more sites, each in
 * one or more languages; one site in one language is the N=1 case. The next migration moves the content of an installation
 * from before the site model onto its site and language.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            // [a-z0-9-], used in env names (CMS_SITE_<KEY>_*), the publisher's alias, admin URLs and logs.
            $table->string('key', 40)->unique();
            $table->string('name');
            // The canonical origin (https://example.com): links, the export's `site.url`, the origins of the form endpoint.
            $table->string('url', 255);
            // Further origins of the site (www, an old domain), a JSON list.
            $table->json('extra_origins')->nullable();
            $table->timestamps();
        });

        // The languages of a site, in order: position 0 is the default language, at the root of the site; each has its home page.
        Schema::create('site_locales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // cs, en, de-at: ^[a-z]{2}(-[a-z]{2})?$
            $table->string('locale', 12);
            $table->unsignedSmallInteger('position');
            $table->foreignId('home_page_id')->nullable()->constrained('pages')->nullOnDelete();
            $table->timestamps();
            $table->unique(['site_id', 'locale']);
            $table->unique(['site_id', 'position']);
        });

        // Who edits which site in the `scoped` site mode (administrators edit every site).
        Schema::create('site_user', function (Blueprint $table): void {
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['site_id', 'user_id']);
        });

        // The sites a page appears on: exactly one row in the `scoped` mode, one per site in the `shared` mode.
        Schema::create('page_site', function (Blueprint $table): void {
            $table->foreignId('page_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('in_menu')->default(true);
            $table->primary(['page_id', 'site_id']);
            $table->index(['site_id', 'sort']);
        });

        Schema::table('pages', function (Blueprint $table): void {
            // Nullable until the next migration has filled them.
            $table->string('locale', 12)->nullable()->after('id');
            // Shared by the translations of one page (one page per language); a page without translations has its own.
            $table->uuid('translation_key')->nullable()->after('locale');
            // False: the page is left out of the other languages instead of falling back to this one (thank-you pages).
            $table->boolean('offer_in_other_locales')->default(true)->after('noindex');
        });

        Schema::table('site_settings', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->string('locale', 12)->nullable()->after('site_id');
            // Recipients of the site's form submissions (comma separated); empty = the contact e-mail, then CMS_FORMS_RECIPIENTS.
            $table->text('form_recipients')->nullable()->after('contact_email');
        });

        Schema::table('publishes', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // A submission outlives its site: it is personal data with its own retention period (docs/forms.md).
        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->after('id')->constrained()->nullOnDelete();
            // The language of the page the form was on.
            $table->string('locale', 12)->nullable()->after('site_id');
        });
    }

    public function down(): void
    {
        Schema::table('form_submissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_id');
            $table->dropColumn('locale');
        });

        Schema::table('publishes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_id');
        });

        Schema::table('site_settings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_id');
            $table->dropColumn(['locale', 'form_recipients']);
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn(['locale', 'translation_key', 'offer_in_other_locales']);
        });

        Schema::dropIfExists('page_site');
        Schema::dropIfExists('site_user');
        Schema::dropIfExists('site_locales');
        Schema::dropIfExists('sites');
    }
};
