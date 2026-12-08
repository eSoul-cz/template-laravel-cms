<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The migration that moves an installation from before the site model onto its site. It runs the real migrations, outside a
 * transaction as `php artisan migrate` does on SQLite: back to the schema of a single-site CMS, rows written as that CMS wrote
 * them, then forward again. It has a database of its own: no test transaction, and the shared test database is not touched.
 */
final class SiteDataMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh');
    }

    #[Test]
    public function the_content_of_a_single_site_cms_moves_onto_site_one(): void
    {
        config(['cms.site_key' => 'Shadow Garden', 'cms.content_locale' => 'cs', 'cms.forms.allowed_origins' => ['https://shadow-garden.test', 'https://www.shadow-garden.test']]);
        $this->rollBackTheSiteModel();

        $now = now();
        $adminId = DB::table('users')->insertGetId(['name' => 'Alpha', 'email' => 'alpha@shadow-garden.test', 'password' => 'x', 'is_admin' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('users')->insert(['name' => 'Delta', 'email' => 'delta@shadow-garden.test', 'password' => 'x', 'is_admin' => false, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('site_settings')->insert(['site_name' => 'Shadow Garden', 'contact_email' => 'alpha@shadow-garden.test', 'created_at' => $now, 'updated_at' => $now]);
        $home = DB::table('pages')->insertGetId(['slug' => 'home', 'title' => 'Home', 'is_home' => true, 'is_published' => true, 'sort' => 1, 'blocks' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        $about = DB::table('pages')->insertGetId(['slug' => 'about', 'title' => 'About', 'is_home' => false, 'is_published' => true, 'sort' => 5, 'blocks' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        // A page's history refuses its deletion: the table changes of the migration must not delete pages.
        DB::table('page_revisions')->insert(['page_id' => $home, 'title' => 'Home', 'slug' => 'home', 'blocks' => '[]', 'is_published' => true, 'source' => 'admin', 'status' => 'applied', 'created_at' => $now]);
        DB::table('publishes')->insert(['status' => 'success', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('form_submissions')->insert(['name' => 'Beta', 'email' => 'beta@shadow-garden.test', 'message' => 'Hi', 'client_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);

        Artisan::call('migrate');

        $site = Site::query()->sole();
        self::assertSame('shadow-garden', $site->key);
        self::assertSame('Shadow Garden', $site->name);
        self::assertSame('https://shadow-garden.test', $site->url);
        self::assertSame(['https://www.shadow-garden.test'], $site->extra_origins);

        $locale = SiteLocale::query()->sole();
        self::assertSame(['cs', 0, $home], [$locale->locale, $locale->position, $locale->home_page_id]);

        self::assertSame(['cs'], DB::table('site_settings')->where('site_id', $site->id)->pluck('locale')->all());
        self::assertSame([1, 5], $site->pages()->orderBy('pages.id')->get()->map->placementSort()->all());
        self::assertSame(['cs', 'cs'], Page::query()->orderBy('id')->pluck('locale')->all());
        $keys = Page::query()->pluck('translation_key')->all();
        self::assertCount(2, array_unique($keys));
        self::assertTrue(Str::isUuid($keys[0]));
        self::assertSame([$site->id], DB::table('publishes')->distinct()->pluck('site_id')->all());
        self::assertSame([$site->id], DB::table('form_submissions')->distinct()->pluck('site_id')->all());
        // Only administrators become members: a member may open the admin.
        self::assertSame([$adminId], DB::table('site_user')->pluck('user_id')->all());
        self::assertNotNull($about);
    }

    #[Test]
    public function a_clean_database_gets_no_site(): void
    {
        $this->rollBackTheSiteModel();
        Artisan::call('migrate');

        self::assertSame(0, Site::query()->count());
    }

    #[Test]
    public function rolling_back_restores_the_single_site_columns(): void
    {
        $site = Site::query()->create(['key' => 'main', 'name' => 'Main', 'url' => 'https://main.example.com']);
        $site->addLocale('en');
        $page = new Page(['locale' => 'en', 'slug' => 'home', 'title' => 'Home', 'blocks' => []]);
        $page->save();
        $page->sites()->attach($site->id, ['sort' => 3]);
        $site->defaultLocale()->update(['home_page_id' => $page->id]);

        $this->rollBackTheSiteModel();

        $row = DB::table('pages')->where('id', $page->id)->first();
        self::assertNotNull($row);
        self::assertSame([3, 1], [(int) $row->sort, (int) $row->is_home]);
    }

    #[Test]
    public function the_data_migration_runs_again_after_rolling_back_only_itself(): void
    {
        config(['cms.site_key' => 'main', 'cms.content_locale' => 'en']);
        $site = Site::query()->create(['key' => 'main', 'name' => 'Main', 'url' => 'https://main.example.com']);
        $site->addLocale('en');
        $other = Site::query()->create(['key' => 'other', 'name' => 'Other', 'url' => 'https://other.example.com']);
        $page = new Page(['locale' => 'en', 'slug' => 'home', 'title' => 'Home', 'blocks' => []]);
        $page->save();
        $page->sites()->attach($site->id, ['sort' => 3]);
        $site->defaultLocale()->update(['home_page_id' => $page->id]);
        $key = $page->translation_key;
        DB::table('publishes')->insert(['site_id' => $other->id, 'status' => 'success', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $migrations = DB::table('migrations')->where('migration', '>=', '2026_12_07_000002_move_content_onto_sites')->count();
        Artisan::call('migrate:rollback', ['--step' => $migrations]);
        self::assertSame(0, Artisan::call('migrate'));

        self::assertSame(['main', 'other'], Site::query()->orderBy('id')->pluck('key')->all());
        self::assertSame($page->id, $site->defaultLocale()->value('home_page_id'));
        self::assertSame([$site->id], $page->refresh()->siteIds());
        self::assertSame($key, $page->translation_key);
        self::assertSame([$other->id], DB::table('publishes')->pluck('site_id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    #[Test]
    public function running_again_keeps_what_belonged_to_a_deleted_site_away_from_the_migrated_one(): void
    {
        config(['cms.site_key' => 'main', 'cms.content_locale' => 'en']);
        $main = Site::query()->create(['key' => 'main', 'name' => 'Main', 'url' => 'https://main.example.com']);
        $main->addLocale('en');
        $gone = Site::query()->create(['key' => 'gone', 'name' => 'Gone', 'url' => 'https://gone.example.com']);
        $gone->addLocale('en');
        $now = now();
        $kept = DB::table('form_submissions')->insertGetId(['site_id' => $main->id, 'name' => 'Beta', 'email' => 'beta@main.test', 'message' => 'Hi', 'client_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
        $orphaned = DB::table('form_submissions')->insertGetId(['site_id' => $gone->id, 'name' => 'Gamma', 'email' => 'gamma@gone.test', 'message' => 'Hi', 'client_hash' => str_repeat('b', 64), 'created_at' => $now, 'updated_at' => $now]);
        $page = new Page(['locale' => 'en', 'slug' => 'gone-page', 'title' => 'Gone', 'blocks' => []]);
        $page->save();
        $page->sites()->attach($gone->id);
        $gone->delete();
        // A submission outlives its site, a page its placement.
        $this->assertDatabaseHas('form_submissions', ['id' => $orphaned, 'site_id' => null]);
        self::assertSame([], $page->refresh()->siteIds());

        $migrations = DB::table('migrations')->where('migration', '>=', '2026_12_07_000002_move_content_onto_sites')->count();
        Artisan::call('migrate:rollback', ['--step' => $migrations]);
        self::assertSame(0, Artisan::call('migrate'));

        self::assertSame($main->id, (int) DB::table('form_submissions')->where('id', $kept)->value('site_id'));
        $this->assertDatabaseHas('form_submissions', ['id' => $orphaned, 'site_id' => null]);
        self::assertSame([], $page->refresh()->siteIds());
    }

    #[Test]
    public function running_again_uses_the_stored_default_language_of_the_site(): void
    {
        // The site was created in Czech; the configuration says English now.
        config(['cms.site_key' => 'main', 'cms.content_locale' => 'en']);
        $main = Site::query()->create(['key' => 'main', 'name' => 'Main', 'url' => 'https://main.example.com']);
        $main->addLocale('cs');
        $page = new Page(['locale' => 'cs', 'slug' => 'home', 'title' => 'Domů', 'blocks' => []]);
        $page->save();
        $page->sites()->attach($main->id);

        $migrations = DB::table('migrations')->where('migration', '>=', '2026_12_07_000002_move_content_onto_sites')->count();
        Artisan::call('migrate:rollback', ['--step' => $migrations]);
        // Written by the single-site CMS after the rollback: no language yet.
        $now = now();
        $legacy = DB::table('pages')->insertGetId(['slug' => 'about', 'title' => 'About', 'is_home' => false, 'is_published' => true, 'sort' => 2, 'blocks' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        self::assertSame(0, Artisan::call('migrate'));

        self::assertSame(['cs'], SiteLocale::query()->where('site_id', $main->id)->orderBy('position')->pluck('locale')->all());
        self::assertSame('cs', DB::table('pages')->where('id', $legacy)->value('locale'));
        // The single-site CMS put it on its one site, in its place.
        self::assertSame([2], DB::table('page_site')->where('site_id', $main->id)->where('page_id', $legacy)->pluck('sort')->map(static fn (mixed $sort): int => (int) $sort)->all());
    }

    #[Test]
    public function rolling_back_refuses_slugs_the_single_site_schema_cannot_hold(): void
    {
        $site = Site::query()->create(['key' => 'main', 'name' => 'Main', 'url' => 'https://main.example.com']);
        $site->addLocale('en');
        $site->addLocale('cs');

        foreach (['en', 'cs'] as $locale) {
            $page = new Page(['locale' => $locale, 'slug' => 'contact', 'title' => 'Contact', 'blocks' => []]);
            $page->save();
            $page->sites()->attach($site->id);
        }

        try {
            $this->rollBackTheSiteModel();
            self::fail('The rollback merged two pages into one slug.');
        } catch (RuntimeException $refused) {
            self::assertStringContainsString('rename or delete the pages with the slugs contact first', $refused->getMessage());
        }

        // Nothing was changed: the site model is still in place.
        self::assertTrue(Schema::hasColumn('pages', 'locale'));
        self::assertFalse(Schema::hasColumn('pages', 'is_home'));
    }

    /**
     * No connection is refreshed or wrapped in a transaction: the in-memory database of this test is a new one.
     *
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    /** Back to the schema of a single-site CMS: the site model's migrations and every later one. */
    private function rollBackTheSiteModel(): void
    {
        Artisan::call('migrate:rollback', ['--step' => DB::table('migrations')->where('migration', '>=', '2026_12_07_000001_create_sites_tables')->count()]);
    }
}
