<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\InvalidSiteLocales;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\RestorePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Command\Cms\SaveSiteLocalesCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Models\Site;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PageFixtures;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** The languages of a site: creating a site, changing its languages, a page's language, and the fallback of the export. */
final class SiteLocalesTest extends TestCase
{
    #[Test]
    public function a_new_site_gets_its_default_language_and_settings(): void
    {
        $this->artisan('cms:site:create', ['key' => 'shadow-garden', '--url' => 'https://shadow-garden.test/', '--locale' => 'cs', '--name' => 'Shadow Garden'])
            ->expectsOutputToContain('CMS_SITE_SHADOW_GARDEN_EXPORT_TOKEN')
            ->assertSuccessful();

        $site = Site::query()->where('key', 'shadow-garden')->sole();
        self::assertSame('https://shadow-garden.test', $site->url);
        self::assertSame('cs', $site->defaultLocale()->locale);
        self::assertSame('Shadow Garden', $site->settingsFor('cs')->site_name);
    }

    #[Test]
    public function a_site_key_must_be_usable_in_env_names(): void
    {
        $this->artisan('cms:site:create', ['key' => 'Shadow_Garden', '--url' => 'https://shadow-garden.test'])->assertFailed();
        $this->artisan('cms:site:create', ['key' => 'garden', '--url' => 'ftp://shadow-garden.test'])->assertFailed();

        self::assertSame(0, Site::query()->count());
    }

    #[Test]
    public function the_languages_are_reordered_and_the_first_is_the_default(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $czech = PageFixtures::page('uvod', 'Úvod', site: $site, locale: 'cs');

        CommandBus::dispatch(new SaveSiteLocalesCommand($site->id, [['locale' => 'cs', 'home_page_id' => $czech->id], ['locale' => 'en'], ['locale' => 'de']]));

        self::assertSame(['cs', 'en', 'de'], $site->locales()->pluck('locale')->all());
        self::assertSame($czech->id, $site->defaultLocale()->home_page_id);
        // A new language gets its settings row.
        self::assertSame('de', $site->settingsFor('de')->locale);
    }

    #[Test]
    public function a_language_with_published_pages_cannot_be_removed(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        PageFixtures::page('uvod', 'Úvod', site: $site, locale: 'cs');

        try {
            CommandBus::dispatch(new SaveSiteLocalesCommand($site->id, [['locale' => 'en']]));
            self::fail('The language was removed.');
        } catch (InvalidSiteLocales $invalid) {
            self::assertSame(['The language cs still has published pages on this site: unpublish them first.'], $invalid->problems);
        }

        self::assertSame(['en', 'cs'], $site->locales()->pluck('locale')->all());
    }

    #[Test]
    public function a_published_revision_in_a_removed_language_is_not_restored(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $page = PageFixtures::page('uvod', 'Úvod', site: $site, locale: 'cs');
        $published = $page->revisions()->sole();
        CommandBus::dispatch(new SavePageCommand($page->id, ['is_published' => false], RevisionSource::Admin, null));
        CommandBus::dispatch(new SaveSiteLocalesCommand($site->id, [['locale' => 'en']]));

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage('The language cs is not a language of the site main.');

        CommandBus::dispatch(new RestorePageRevisionCommand($published->id, RevisionSource::Admin, null));
    }

    #[Test]
    public function a_page_in_another_language_is_no_longer_the_home_page_of_the_former_one(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $page = PageFixtures::page('home', 'Home', home: true, site: $site);

        CommandBus::dispatch(new SavePageCommand($page->id, ['locale' => 'cs'], RevisionSource::Admin, null));

        self::assertNull($site->defaultLocale()->value('home_page_id'));
        self::assertSame('cs', $page->refresh()->locale);
    }

    #[Test]
    public function a_revision_whose_slug_another_language_uses_is_restored(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $page = PageFixtures::page('contact', 'Contact', site: $site);
        PageFixtures::page('contact', 'Kontakt', site: $site, locale: 'cs');
        $first = $page->revisions()->sole();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'Contact us'], RevisionSource::Admin, null));

        CommandBus::dispatch(new RestorePageRevisionCommand($first->id, RevisionSource::Admin, null));

        self::assertSame('Contact', $page->refresh()->title);
    }

    #[Test]
    public function the_languages_must_be_codes_listed_once_with_home_pages_of_their_language(): void
    {
        $site = Sites::create('main', ['en']);
        $english = PageFixtures::page('home', 'Home', site: $site);

        try {
            CommandBus::dispatch(new SaveSiteLocalesCommand($site->id, [['locale' => 'en'], ['locale' => 'EN'], ['locale' => 'czech'], ['locale' => 'cs', 'home_page_id' => $english->id]]));
            self::fail('Invalid languages were saved.');
        } catch (InvalidSiteLocales $invalid) {
            self::assertSame([
                'The language en is listed twice.',
                '"czech" is not a language code (cs, en, de-at).',
                'The home page of cs must be a page in cs on this site.',
            ], $invalid->problems);
        }
    }

    #[Test]
    public function a_page_is_in_a_language_of_each_of_its_sites(): void
    {
        $site = Sites::create('main', ['en']);

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage('The language de is not a language of the site main.');

        CommandBus::dispatch(new SavePageCommand(null, ['title' => 'Hallo', 'slug' => 'hallo', 'locale' => 'de', 'sites' => [['site_id' => $site->id]]], RevisionSource::Admin, null));
    }

    #[Test]
    public function a_page_has_at_most_one_translation_per_language(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $home = PageFixtures::page('home', 'Home', site: $site);
        $attributes = ['title' => 'Úvod', 'locale' => 'cs', 'translation_key' => $home->translation_key, 'sites' => [['site_id' => $site->id]]];
        CommandBus::dispatch(new SavePageCommand(null, ['slug' => 'uvod', ...$attributes], RevisionSource::Admin, null));

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage('The page already has a translation in cs.');

        CommandBus::dispatch(new SavePageCommand(null, ['slug' => 'uvod-2', ...$attributes], RevisionSource::Admin, null));
    }

    #[Test]
    public function a_language_without_its_own_home_falls_back_to_the_default_home_page(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        // Czech has no home and no published translation of the English home page.
        $site->locales()->where('locale', 'cs')->update(['home_page_id' => null]);
        $site->pages()->where('slug', 'uvod')->update(['is_published' => false]);

        $export = QueryBus::execute(new ExportContentQuery($site->id));
        $czechHomes = array_values(array_filter($export->payload['pages'], static fn (array $page): bool => $page['locale'] === 'cs' && $page['isHome']));

        self::assertSame([], $export->problems);
        self::assertCount(1, $czechHomes);
        self::assertSame(['contentLocale' => 'en', 'originalPath' => '/'], $czechHomes[0]['fallback']);
    }

    #[Test]
    public function a_default_home_page_that_is_not_offered_leaves_the_other_language_without_a_home(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        $site->locales()->where('locale', 'cs')->update(['home_page_id' => null]);
        $site->pages()->where('slug', 'home')->update(['offer_in_other_locales' => false]);

        $problems = QueryBus::execute(new ExportContentQuery($site->id))->problems;

        self::assertContains('The language cs has no home page: publish its home page, or offer the default home page in other languages.', $problems);
    }

    #[Test]
    public function a_fallback_page_may_not_take_the_slug_of_a_page_of_the_language(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        // A Czech page with the slug of the English page that falls back to Czech.
        PageFixtures::page('thanks', 'Díky', site: $site, locale: 'cs', sort: 40);

        $problems = QueryBus::execute(new ExportContentQuery($site->id))->problems;

        self::assertContains('Language cs: two pages have the slug "thanks" (a page of the default language falls back with its slug).', $problems);
    }
}
