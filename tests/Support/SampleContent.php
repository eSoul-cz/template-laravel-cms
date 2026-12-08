<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Deterministic content of one site in two languages for the golden export and the endpoint tests. Needs
 * `Storage::fake(PublicMediaStore::MEDIA_DISK)`.
 *
 * English is the default language, Czech the second one. The pages have different `updated_at` dates (the `updatedAt` of the
 * export, the `lastmod` of the sitemap) and cover the optional contract fields and every language case: translated pages
 * (home and about), an English page without a translation that falls back to Czech (`thanks`, also `noindex`), one that is not
 * offered in other languages (`terms`), a page hidden from the menu, and an unpublished draft that is not exported. A shared
 * block exists in English only: the English about page includes it (and its `updatedAt` is the block's, which is newer), and the
 * Czech about page includes the English variant, whose blocks carry `lang: "en"`.
 */
final class SampleContent
{
    public const string SITE_KEY = 'example';

    /** The translation key of the shared block "Contact strip". */
    public const string CONTACT_STRIP = '00000000-0000-4000-8000-000000000010';

    public static function create(): Site
    {
        Storage::disk(PublicMediaStore::MEDIA_DISK)->put('images/pixel.png', (string) file_get_contents(__DIR__ . '/../Fixtures/pixel.png'));

        $site = Site::query()->create(['key' => self::SITE_KEY, 'name' => 'Example Site', 'url' => 'https://example.com']);
        $english = $site->addLocale('en');
        $czech = $site->addLocale('cs');

        $contact = new SharedBlock([
            'locale' => 'en',
            'translation_key' => self::CONTACT_STRIP,
            'name' => 'Contact strip',
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Write to hello@example.com, we answer within a day.']]],
        ]);
        $contact->created_at = $contact->updated_at = Carbon::parse('2026-11-14 08:00:00');
        $contact->save();

        $site->settingsFor('en')->update([
            'site_name' => 'Example Site',
            'description' => 'Example Site is a sample website built from the headless CMS export: pages in two languages, settings per language and a verified static build.',
            'contact_email' => 'hello@example.com',
            'footer_text' => 'Example Site s.r.o.',
            'og_image' => 'images/pixel.png',
        ]);
        // Empty fields fall back to the English values.
        $site->settingsFor('cs')->update([
            'site_name' => 'Ukázkový web',
            'description' => 'Ukázkový web je vzorový web postavený z exportu headless CMS: stránky ve dvou jazycích a ověřený statický build.',
            'footer_text' => null,
        ]);

        $home = self::page($site, '2026-11-10 09:00:00', 10, [
            'locale' => 'en',
            'translation_key' => '00000000-0000-4000-8000-000000000001',
            'slug' => 'home',
            'title' => 'Welcome',
            'description' => 'The home page of the example site, rendered from the CMS export with a heading, two paragraphs of text and a sample image.',
            'blocks' => [
                ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'What we do']],
                ['type' => 'text', 'data' => ['body' => "First paragraph.\n\nSecond paragraph."]],
                ['type' => 'image', 'data' => ['image' => 'images/pixel.png', 'alt' => 'A blue gradient', 'caption' => 'A tiny sample image']],
            ],
        ]);

        self::page($site, '2026-11-12 10:30:00', 20, [
            'locale' => 'en',
            'translation_key' => '00000000-0000-4000-8000-000000000002',
            'slug' => 'about',
            'title' => 'About us',
            'og_image' => 'images/pixel.png',
            'blocks' => [
                ['type' => 'heading', 'data' => ['level' => '3', 'text' => 'Our story']],
                ['type' => 'text', 'data' => ['body' => 'We write small, boring, reliable software.']],
                ['type' => 'shared', 'data' => ['shared_block' => self::CONTACT_STRIP]],
            ],
        ]);

        // Exported, but kept out of the sitemap, llms.txt and the Markdown versions; not in the menu; no Czech translation, so
        // the Czech site falls back to it.
        self::page($site, '2026-11-15 12:00:00', 25, [
            'locale' => 'en',
            'translation_key' => '00000000-0000-4000-8000-000000000003',
            'slug' => 'thanks',
            'title' => 'Thank you',
            'noindex' => true,
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Your message was sent.']]],
        ], inMenu: false);

        // Not offered in other languages: no Czech fallback.
        self::page($site, '2026-11-15 13:00:00', 28, [
            'locale' => 'en',
            'translation_key' => '00000000-0000-4000-8000-000000000004',
            'slug' => 'terms',
            'title' => 'Terms',
            'offer_in_other_locales' => false,
            'blocks' => [['type' => 'text', 'data' => ['body' => 'These terms apply to the English version only.']]],
        ]);

        // Not exported: unpublished.
        self::page($site, '2026-11-16 08:00:00', 30, [
            'locale' => 'en',
            'translation_key' => '00000000-0000-4000-8000-000000000005',
            'slug' => 'draft',
            'title' => 'Draft',
            'is_published' => false,
            'blocks' => [],
        ]);

        $domov = self::page($site, '2026-11-17 09:00:00', 10, [
            'locale' => 'cs',
            'translation_key' => '00000000-0000-4000-8000-000000000001',
            'slug' => 'uvod',
            'title' => 'Vítejte',
            'description' => 'Úvodní stránka ukázkového webu, vykreslená z exportu headless CMS: nadpis a odstavec textu ve statickém buildu, ověřeném před nasazením.',
            'blocks' => [
                ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Co děláme']],
                ['type' => 'text', 'data' => ['body' => 'Píšeme malý, nudný a spolehlivý software.']],
            ],
        ]);

        self::page($site, '2026-11-17 10:00:00', 20, [
            'locale' => 'cs',
            'translation_key' => '00000000-0000-4000-8000-000000000002',
            'slug' => 'o-nas',
            'title' => 'O nás',
            'blocks' => [
                ['type' => 'text', 'data' => ['body' => 'Náš příběh.']],
                ['type' => 'shared', 'data' => ['shared_block' => self::CONTACT_STRIP]],
            ],
        ]);

        $english->update(['home_page_id' => $home->id]);
        $czech->update(['home_page_id' => $domov->id]);

        return $site->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    private static function page(Site $site, string $updatedAt, int $sort, array $attributes, bool $inMenu = true): Page
    {
        // A date set by hand survives the save (Eloquent only fills `updated_at` when it is not dirty).
        $page = new Page($attributes);
        $page->updated_at = Carbon::parse($updatedAt);
        $page->save();
        $page->sites()->attach($site->id, ['sort' => $sort, 'in_menu' => $inMenu]);

        return $page;
    }
}
