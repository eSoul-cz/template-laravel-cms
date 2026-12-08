<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Problems;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class ContentExporterTest extends TestCase
{
    public function test_an_empty_site_cannot_be_exported(): void
    {
        $problems = QueryBus::execute(new ExportContentQuery(Sites::main()->id))->problems;

        self::assertContains('problems.export.noDefaultPage', Problems::flatten($problems));
        self::assertContains('problems.export.defaultHomeMissing', Problems::flatten($problems));
    }

    public function test_only_published_pages_are_exported_in_order(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $export = QueryBus::execute(new ExportContentQuery($site->id));
        $pages = $export->payload['pages'];

        self::assertIsArray($pages);
        self::assertSame([], $export->problems);
        // The default language in its order, then the Czech pages, then the English page Czech falls back to; the draft and the
        // page that is not offered in other languages are not among the fallbacks.
        self::assertSame(['home', 'about', 'thanks', 'terms', 'uvod', 'o-nas', 'thanks'], array_column($pages, 'slug'));
        self::assertSame(['en', 'en', 'en', 'en', 'cs', 'cs', 'cs'], array_column($pages, 'locale'));
        self::assertNotContains('draft', array_column($pages, 'slug'));
    }

    public function test_the_export_is_the_contract_of_the_requested_site_only(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        $other = Sites::create('other');
        $other->settingsFor('en')->update(['site_name' => 'Other']);
        $page = Page::query()->create(['locale' => 'en', 'slug' => 'start', 'title' => 'Start', 'is_published' => true, 'blocks' => []]);
        $page->sites()->attach($other->id, ['sort' => 0, 'in_menu' => true]);
        $other->locales()->firstOrFail()->update(['home_page_id' => $page->id]);

        $export = QueryBus::execute(new ExportContentQuery($other->id));

        self::assertSame([], $export->problems);
        self::assertSame('other', $export->payload['site']['key']);
        self::assertSame(['start'], array_column($export->payload['pages'], 'slug'));
        self::assertNotSame(
            QueryBus::execute(new ExportContentQuery($site->id))->payload['contentHash'],
            $export->payload['contentHash'],
        );
    }

    public function test_pages_carry_the_optional_contract_fields(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $pages = QueryBus::execute(new ExportContentQuery($site->id))->payload['pages'];

        self::assertIsArray($pages);
        self::assertSame(
            [
                '2026-11-10T09:00:00+00:00',
                // The shared block it includes was saved later than the page.
                '2026-11-14T08:00:00+00:00',
                '2026-11-15T12:00:00+00:00',
                '2026-11-15T13:00:00+00:00',
                '2026-11-17T09:00:00+00:00',
                '2026-11-17T10:00:00+00:00',
                '2026-11-15T12:00:00+00:00',
            ],
            array_column($pages, 'updatedAt'),
            'updatedAt is the date the page or a shared block it includes was saved, not the time of the export',
        );
        self::assertSame([false, false, true, false, false, false, true], array_column($pages, 'noindex'));
        self::assertSame([true, true, false, true, true, true, false], array_column($pages, 'inMenu'));
        self::assertNull($pages[0]['ogImage'], 'a page without an image of its own has none: the frontend falls back to the site image');
        self::assertIsArray($pages[1]['ogImage']);
        self::assertMatchesRegularExpression('#^/_cms/[a-f0-9]{20}\.png$#', (string) $pages[1]['ogImage']['url']);
    }

    public function test_saving_a_page_moves_only_its_own_updated_at(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $this->travelTo('2026-12-01 07:00:00');
        Page::query()->where('slug', 'about')->firstOrFail()->update(['title' => 'About the company']);

        $pages = QueryBus::execute(new ExportContentQuery($site->id))->payload['pages'];

        self::assertIsArray($pages);
        self::assertSame(
            ['2026-11-10T09:00:00+00:00', '2026-12-01T07:00:00+00:00', '2026-11-15T12:00:00+00:00'],
            array_slice(array_column($pages, 'updatedAt'), 0, 3),
        );
    }

    public function test_a_language_has_exactly_one_home_and_moving_it_unsets_the_previous_one(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $site->locales()->where('locale', 'en')->firstOrFail()->update(['home_page_id' => Page::query()->where('slug', 'about')->firstOrFail()->id]);

        $export = QueryBus::execute(new ExportContentQuery($site->id));
        $homes = [];

        foreach ($export->payload['pages'] as $page) {
            if ($page['isHome']) {
                $homes[] = "{$page['locale']}:{$page['slug']}";
            }
        }

        self::assertSame([], $export->problems);
        self::assertSame(['en:about', 'cs:uvod'], $homes);
    }

    public function test_a_home_page_that_is_not_published_is_a_problem(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $site->locales()->where('locale', 'en')->firstOrFail()->update(['home_page_id' => Page::query()->where('slug', 'draft')->firstOrFail()->id]);

        self::assertContains(
            'problems.export.defaultHomeMissing',
            Problems::flatten(QueryBus::execute(new ExportContentQuery($site->id))->problems),
        );
    }

    public function test_a_translated_language_without_a_home_reports_it(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();

        $site->locales()->where('locale', 'cs')->firstOrFail()->update(['home_page_id' => null]);

        self::assertContains(
            'problems.export.homeMissing{locale=cs}',
            Problems::flatten(QueryBus::execute(new ExportContentQuery($site->id))->problems),
        );
    }

    public function test_every_contract_violation_is_reported(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        Storage::disk(PublicMediaStore::MEDIA_DISK)->put('images/page.html', '<script>alert(1)</script>');

        $site = Sites::main();
        $site->settingsFor('en')->update(['site_name' => 'Example', 'contact_email' => 'not-an-email', 'og_image' => 'images/missing.png']);
        $this->brokenHome($site, [
            ['type' => 'heading', 'data' => ['level' => '2', 'text' => '']],
            ['type' => 'image', 'data' => ['image' => 'images/page.html', 'alt' => '']],
            ['type' => 'carousel', 'data' => []],
        ], ['slug' => 'Bad Slug', 'title' => 'Broken']);

        $problems = implode("\n", Problems::flatten(QueryBus::execute(new ExportContentQuery($site->id))->problems));

        foreach (['problems.where.siteSettings{locale=en}', 'problems.export.contactEmailInvalid', 'problems.export.fileMissing{path=images/missing.png}', 'problems.where.page{slug=Bad Slug,locale=en}', 'problems.export.slugShape', 'problems.export.headingEmpty', 'problems.export.fileTypeNotAllowed{mime=text/', 'problems.export.imageNoAlt', 'problems.export.blockTypeUnknown'] as $expected) {
            self::assertStringContainsString($expected, $problems);
        }
    }

    public function test_a_site_name_missing_in_the_settings_is_a_problem_of_its_language(): void
    {
        $site = Sites::main();
        $site->settingsFor('en')->update(['site_name' => '']);

        self::assertContains('problems.where.siteSettings{locale=en} » problems.export.siteNameEmpty', Problems::flatten(QueryBus::execute(new ExportContentQuery($site->id))->problems));
    }

    public function test_a_directory_as_an_image_is_a_problem_not_a_crash(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        Storage::disk(PublicMediaStore::MEDIA_DISK)->put('images/real.txt', 'x');

        $site = Sites::main();
        $site->settingsFor('en')->update(['site_name' => 'Example']);
        $this->brokenHome($site, [
            ['type' => 'image', 'data' => ['image' => 'images', 'alt' => 'A']],
        ], ['slug' => 'home', 'title' => 'Home', 'og_image' => 'images']);

        $problems = implode("\n", Problems::flatten(QueryBus::execute(new ExportContentQuery($site->id))->problems));

        self::assertStringContainsString('problems.export.fileMissing{path=images}', $problems);
    }

    /**
     * A published page that skips the admin's validation, as the home page of the site's default language.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>  $attributes
     */
    private function brokenHome(Site $site, array $blocks, array $attributes): Page
    {
        $page = Page::query()->create([...$attributes, 'locale' => 'en', 'is_published' => true, 'blocks' => $blocks]);
        $page->sites()->attach($site->id, ['sort' => 0, 'in_menu' => true]);
        $site->locales()->where('locale', 'en')->firstOrFail()->update(['home_page_id' => $page->id]);

        return $page;
    }
}
