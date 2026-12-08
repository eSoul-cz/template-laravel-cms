<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\SiteMode;
use App\Infrastructure\Filament\Resources\Pages\Pages\CreatePage;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Filament\Resources\Sites\Pages\CreateSite;
use App\Infrastructure\Filament\Resources\Sites\Pages\EditSite;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\InSiteMode;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/** The admin of several sites in the `shared` mode: the Sites resource and a page on more than one site. */
final class SiteAdminTest extends TestCase
{
    use InSiteMode;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_an_administrator_creates_a_site_with_its_languages(): void
    {
        Livewire::test(CreateSite::class)
            ->fillForm([
                'key' => 'shadow-garden',
                'name' => 'Shadow Garden',
                'url' => 'https://shadow-garden.test',
                'locales' => [['locale' => 'cs', 'home_page_id' => null], ['locale' => 'en', 'home_page_id' => null]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $site = Site::query()->where('key', 'shadow-garden')->sole();
        self::assertSame(['cs', 'en'], $site->locales()->pluck('locale')->all());
        self::assertSame(2, $site->settings()->count());
    }

    public function test_an_origin_of_another_site_is_refused(): void
    {
        Sites::create('main', url: 'https://main.test');

        Livewire::test(CreateSite::class)
            ->fillForm([
                'key' => 'other',
                'name' => 'Other',
                'url' => 'https://other.test',
                'extra_origins' => ['https://MAIN.test/contact'],
                'locales' => [['locale' => 'en', 'home_page_id' => null]],
            ])
            ->call('create')
            ->assertHasFormErrors(['extra_origins']);

        $this->artisan('cms:site:create other --url=https://main.test')
            ->expectsOutputToContain('The origin of https://main.test belongs to the site main')
            ->assertFailed();
        self::assertSame(1, Site::query()->count());
    }

    public function test_an_administrator_sets_the_home_page_and_order_of_the_languages(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $czech = PageFixtures::page('uvod', 'Úvod', site: $site, locale: 'cs');

        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->assertSet('data.locales', static fn (array $locales): bool => array_column(array_values($locales), 'locale') === ['en', 'cs'])
            ->fillForm(['locales' => [['locale' => 'cs', 'home_page_id' => $czech->id], ['locale' => 'en', 'home_page_id' => null]]])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertSame('cs', $site->defaultLocale()->locale);
        self::assertSame($czech->id, $site->defaultLocale()->home_page_id);
    }

    public function test_an_editor_who_is_not_an_administrator_has_no_sites_screen(): void
    {
        $editor = User::factory()->create();
        $editor->sites()->attach(Sites::main());

        $this->actingAs($editor)->get('/admin/pages')->assertOk();
        $this->actingAs($editor)->get('/admin/sites')->assertForbidden();
    }

    public function test_a_page_appears_on_several_sites_with_its_own_order_on_each(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');

        Livewire::test(CreatePage::class)
            ->fillForm([
                'title' => 'Contact',
                'slug' => 'contact',
                'is_published' => true,
                'sites' => [
                    ['site_id' => $alpha->id, 'sort' => 10, 'in_menu' => true, 'is_home' => false],
                    ['site_id' => $beta->id, 'sort' => 30, 'in_menu' => false, 'is_home' => true],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $page = Page::query()->where('slug', 'contact')->sole();
        self::assertSame([10, 30], $page->sites()->orderBy('sites.id')->get()->map->placementSort()->all());
        self::assertSame([true, false], $page->sites()->orderBy('sites.id')->get()->map->placementInMenu()->all());
        self::assertSame($page->id, $beta->defaultLocale()->home_page_id);
        self::assertNull($alpha->defaultLocale()->home_page_id);

        // Leaving a site ends being its home page there.
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['sites' => [['site_id' => $alpha->id, 'sort' => 10, 'in_menu' => true, 'is_home' => false]]])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertSame([$alpha->id], $page->siteIds());
        self::assertNull($beta->defaultLocale()->home_page_id);
    }

    protected static function siteMode(): SiteMode
    {
        return SiteMode::Shared;
    }
}
