<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\ContentExport;
use App\Domain\Cms\Message;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\SiteSetting;
use Carbon\CarbonInterface;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Export contract v2 of one site, with every language of the site, for its build (docs/contract.md).
 *
 * `site`, then `locales` in the site's order (the default first) with the settings of each language (an empty field falls
 * back to the default language's value), then `pages`: per language the published pages of the site in that language,
 * ordered by their `sort` on the site and `id`. For every other language, each published default-language page that is
 * offered in other languages and has no published translation there is emitted again as a fallback entry: its content with
 * that language's `locale` and `fallback: {contentLocale, originalPath}`. A language without a home page of its own takes
 * the fallback of the default home page as its home.
 *
 * The handler owns the invariants of the contract: while it builds the payload it reports everything the Zod schema of the
 * frontend (frontend/src/lib/cms/schema.ts) would reject. A publish asks for `problems` and has no rules of its own; Zod
 * stays as the second check during the site build.
 */
#[HandlesQuery(ExportContentQuery::class)]
final class ExportContentQueryHandler implements QueryHandlerInterface
{
    /** sha256 of empty content: a failed upload must never reach the site. */
    private const string EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** @var list<Message> */
    private array $problems = [];

    /** @var array<string, array{path: string, sha256: string}> */
    private array $files = [];

    /** @var array<int, array<string, mixed>> the entry of each page in its own language, by page id */
    private array $entries = [];

    /** The default language of the site being exported; null when it has none. */
    private ?string $defaultLocale = null;

    public function __construct(private readonly PublicMediaStore $media) {}

    public function handle(QueryInterface $query): ContentExport
    {
        if ( ! $query instanceof ExportContentQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        $this->problems = [];
        $this->files = [];
        $this->entries = [];

        $site = Site::query()->findOrFail($query->siteId);
        $locales = $site->locales()->get();
        $default = $locales->first();
        $this->defaultLocale = $default instanceof SiteLocale ? $default->locale : null;

        if ( ! $default instanceof SiteLocale) {
            $this->problems[] = new Message('problems.export.noLanguage');
        }

        $pages = $site->pages()->published()->orderByPivot('sort')->orderBy('pages.id')->get();

        foreach ($pages->whereNotIn('locale', $locales->pluck('locale')) as $page) {
            $this->problems[] = new Message('problems.export.pageLanguageNotOnSite', ['locale' => $page->locale])
                ->at(new Message('problems.where.pageSlug', ['slug' => $page->slug]));
        }

        $byLocale = $pages->groupBy('locale');
        $defaultPages = $default instanceof SiteLocale ? $byLocale->get($default->locale, new Collection()) : new Collection();

        if ($defaultPages->isEmpty()) {
            $this->problems[] = new Message('problems.export.noDefaultPage');
        }

        // A language without its settings row reads as empty settings; the export writes nothing.
        $settings = $site->settings()->get()->keyBy('locale');
        $settingsOf = static fn (string $locale): SiteSetting => $settings->get($locale) ?? new SiteSetting(['locale' => $locale, 'site_name' => '']);
        $defaultSettings = $default instanceof SiteLocale ? $settingsOf($default->locale) : null;
        $payloadLocales = [];
        $entries = [];

        foreach ($locales as $siteLocale) {
            $payloadLocales[] = [
                'code' => $siteLocale->locale,
                'default' => $siteLocale->isDefault(),
                'settings' => $this->settings($settingsOf($siteLocale->locale), $siteLocale->isDefault() ? null : $defaultSettings, $siteLocale->locale),
            ];

            $entries = [...$entries, ...$this->localeEntries($siteLocale, $byLocale->get($siteLocale->locale, new Collection()), $siteLocale->isDefault() ? null : $default, $defaultPages)];
        }

        $payload = [
            'schemaVersion' => ContentExport::SCHEMA_VERSION,
            'site' => ['key' => $site->key, 'name' => $site->name, 'url' => $site->url],
            'locales' => $payloadLocales,
            'pages' => $entries,
        ];

        // The hash covers the content only, so two exports of the same content have the same hash.
        $hash = 'sha256:' . hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return new ContentExport(
            payload: ['schemaVersion' => ContentExport::SCHEMA_VERSION, 'generatedAt' => now()->toIso8601String(), 'contentHash' => $hash] + $payload,
            files: $this->files,
            problems: $this->problems,
        );
    }

    /** A non-empty trimmed string, else null. */
    private static function filled(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * The entries of one language: its own pages, and, for a language other than the default, the fallback entries of the
     * default-language pages it has no translation of. Checks that the language has exactly one home and unique slugs.
     *
     * @param  Collection<int, Page>  $own  the published pages of the language on the site, in order
     * @param  SiteLocale|null  $default  the default language, null when `$siteLocale` is the default
     * @param  Collection<int, Page>  $defaultPages
     * @return list<array<string, mixed>>
     */
    private function localeEntries(SiteLocale $siteLocale, Collection $own, ?SiteLocale $default, Collection $defaultPages): array
    {
        $code = $siteLocale->locale;
        $realHome = $siteLocale->home_page_id !== null && $own->contains('id', $siteLocale->home_page_id) ? $siteLocale->home_page_id : null;
        $entries = [];
        $homes = 0;
        /** @var list<string> $slugs */
        $slugs = [];

        foreach ($own as $page) {
            $isHome = $page->id === $realHome;
            $homes += (int) $isHome;
            $slugs[] = $page->slug;
            $entries[] = [...$this->entry($page), 'isHome' => $isHome];
        }

        if ($default !== null) {
            $translated = $own->pluck('translation_key')->flip();

            foreach ($defaultPages as $page) {
                if ( ! $page->offer_in_other_locales || $translated->has($page->translation_key)) {
                    continue;
                }

                $isDefaultHome = $page->id === $default->home_page_id;
                $isHome = $realHome === null && $isDefaultHome;
                $homes += (int) $isHome;
                $slugs[] = $page->slug;
                $entries[] = [
                    ...$this->entry($page),
                    'locale' => $code,
                    'isHome' => $isHome,
                    'fallback' => ['contentLocale' => $default->locale, 'originalPath' => $isDefaultHome ? '/' : "/{$page->slug}/"],
                ];
            }

            // The fallback entries take their place in the language's order.
            usort($entries, static fn (array $a, array $b): int => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);
        }

        if ($homes !== 1) {
            $this->problems[] = $default === null
                ? new Message('problems.export.defaultHomeMissing')
                : new Message('problems.export.homeMissing', ['locale' => $code]);
        }

        foreach (array_keys(array_filter(array_count_values($slugs), static fn (int $count): bool => $count > 1)) as $slug) {
            $this->problems[] = new Message('problems.export.slugDuplicate', ['slug' => (string) $slug])
                ->at(new Message('problems.where.language', ['locale' => $code]));
        }

        return $entries;
    }

    /**
     * @param  SiteSetting|null  $base  the default language's settings, whose values fill the empty fields; null for the default itself
     * @return array<string, mixed>
     */
    private function settings(SiteSetting $settings, ?SiteSetting $base, string $locale): array
    {
        $where = new Message('problems.where.siteSettings', ['locale' => $locale]);
        $value = static fn (string $field): ?string => self::filled($settings->getAttribute($field)) ?? ($base === null ? null : self::filled($base->getAttribute($field)));
        $siteName = $value('site_name');
        $contactEmail = $value('contact_email');

        if ($siteName === null) {
            $this->problems[] = new Message('problems.export.siteNameEmpty')->at($where);
        }

        if ($contactEmail !== null && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
            $this->problems[] = new Message('problems.export.contactEmailInvalid')->at($where);
        }

        return [
            'siteName' => $siteName ?? '',
            'description' => $value('description'),
            'contactEmail' => $contactEmail,
            'footerText' => $value('footer_text'),
            'ogImage' => $this->image($value('og_image'), new Message('problems.where.socialImage', ['at' => $where])),
        ];
    }

    /**
     * The entry of a page in its own language; built once, so a page that falls back reports its problems once.
     *
     * @return array<string, mixed>
     */
    private function entry(Page $page): array
    {
        return $this->entries[$page->id] ??= $this->page($page);
    }

    /** @return array<string, mixed> */
    private function page(Page $page): array
    {
        $where = new Message('problems.where.page', ['slug' => $page->slug, 'locale' => $page->locale]);

        if (preg_match(ContentExport::SLUG_PATTERN, $page->slug) !== 1) {
            $this->problems[] = new Message('problems.export.slugShape')->at($where);
        }

        if (trim($page->title) === '') {
            $this->problems[] = new Message('problems.export.titleEmpty')->at($where);
        }

        $blocks = [];
        $updatedAt = $page->updated_at;

        foreach (array_values($page->blocks ?? []) as $index => $block) {
            $blockWhere = new Message('problems.where.pageBlock', ['at' => $where, 'index' => $index + 1]);

            if (is_array($block) && ($block['type'] ?? null) === BlockCatalogue::SHARED) {
                $shared = $this->sharedBlock($block, $page->locale, $blockWhere);

                if ($shared !== null) {
                    array_push($blocks, ...$shared['blocks']);
                    $updatedAt = $updatedAt === null || ($shared['updatedAt'] !== null && $shared['updatedAt']->greaterThan($updatedAt)) ? $shared['updatedAt'] : $updatedAt;
                }

                continue;
            }

            $exported = is_array($block) ? $this->block($block, $blockWhere) : null;

            if ($exported !== null) {
                $blocks[] = $exported;
            }
        }

        return [
            'id' => $page->id,
            'locale' => $page->locale,
            'translationKey' => $page->translation_key,
            'slug' => $page->slug,
            'isHome' => false,
            'inMenu' => $page->placementInMenu(),
            'sort' => $page->placementSort(),
            'title' => $page->title,
            'description' => $this->nullable($page->description),
            'blocks' => $blocks,
            // Optional fields: when the content last changed (sitemap lastmod; a shared block it includes counts), noindex,
            // own Open Graph image.
            'updatedAt' => $updatedAt?->toIso8601String(),
            'noindex' => $page->noindex,
            'ogImage' => $this->image($page->og_image, new Message('problems.where.socialImage', ['at' => $where])),
            'fallback' => null,
        ];
    }

    /**
     * The blocks of a shared block, inlined in place of the `shared` block: the variant in the page's language, else the
     * default language's variant, whose blocks then carry `lang` (ADR-0012 Decision 4).
     *
     * @param  array<array-key, mixed>  $block
     * @return array{blocks: list<array<string, mixed>>, updatedAt: CarbonInterface|null}|null
     */
    private function sharedBlock(array $block, string $locale, Message $where): ?array
    {
        $key = is_array($block['data'] ?? null) ? ($block['data']['shared_block'] ?? null) : null;
        $variant = is_string($key) ? SharedBlock::query()->variantOf($key, $locale)->first() : null;
        $lang = null;

        if ($variant === null && is_string($key) && $this->defaultLocale !== null && $this->defaultLocale !== $locale) {
            $variant = SharedBlock::query()->variantOf($key, $this->defaultLocale)->first();
            $lang = $this->defaultLocale;
        }

        if ($variant === null) {
            $this->problems[] = ($this->defaultLocale === null || $this->defaultLocale === $locale
                ? new Message('problems.export.sharedBlockMissing', ['locale' => $locale])
                : new Message('problems.export.sharedBlockMissingFallback', ['locale' => $locale, 'fallback' => $this->defaultLocale]))->at($where);

            return null;
        }

        $blocks = [];

        foreach (array_values($variant->blocks ?? []) as $index => $inner) {
            $exported = is_array($inner) ? $this->block($inner, new Message('problems.where.sharedBlockBlock', ['at' => $where, 'name' => $variant->name, 'index' => $index + 1])) : null;

            if ($exported !== null) {
                $blocks[] = $lang === null ? $exported : [...$exported, 'lang' => $lang];
            }
        }

        return ['blocks' => $blocks, 'updatedAt' => $variant->updated_at];
    }

    /**
     * @param  array<array-key, mixed>  $block  `{type, data}` item of the Builder field
     * @return array<string, mixed>|null
     */
    private function block(array $block, Message $where): ?array
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        switch ($block['type'] ?? null) {
            case 'heading':
                $text = $this->text($data['text'] ?? null);
                $level = (int) (is_scalar($data['level'] ?? null) ? $data['level'] : 2);

                if ($text === null) {
                    $this->problems[] = new Message('problems.export.headingEmpty')->at($where);
                }

                return $text === null ? null : ['type' => 'heading', 'level' => $level === 3 ? 3 : 2, 'text' => $text];

            case 'text':
                $body = $this->text($data['body'] ?? null);

                if ($body === null) {
                    $this->problems[] = new Message('problems.export.textEmpty')->at($where);
                }

                return $body === null ? null : ['type' => 'text', 'body' => $body];

            case 'image':
                $path = is_string($data['image'] ?? null) ? $data['image'] : null;
                $image = $this->image($path, new Message('problems.where.image', ['at' => $where]));
                $alt = $this->text($data['alt'] ?? null);

                if ($path === null || $path === '') {
                    $this->problems[] = new Message('problems.export.imageMissing')->at($where);
                }

                if ($alt === null) {
                    $this->problems[] = new Message('problems.export.imageNoAlt')->at($where);
                }

                return $image === null || $alt === null
                    ? null
                    : ['type' => 'image', 'image' => $image, 'alt' => $alt, 'caption' => $this->text($data['caption'] ?? null)];

            default:
                $this->problems[] = new Message('problems.export.blockTypeUnknown')->at($where);

                return null;
        }
    }

    /**
     * Image on the media disk -> file object of the contract. The file is copied to the public disk by
     * {@see PublicMediaStore::store()} when the export is served.
     *
     * @return array{url: string, mime: string, bytes: int, sha256: string, width: int|null, height: int|null}|null
     */
    private function image(?string $path, Message $where): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = Storage::disk(PublicMediaStore::MEDIA_DISK);

        // fileExists(): a directory is not a file the export could hash.
        if ( ! $disk->fileExists($path)) {
            $this->problems[] = new Message('problems.export.fileMissing', ['path' => $path])->at($where);

            return null;
        }

        $absolute = $disk->path($path);
        $sha256 = hash_file('sha256', $absolute);
        $mime = mime_content_type($absolute);
        $bytes = filesize($absolute);

        if ($sha256 === false || $mime === false || $bytes === false || $sha256 === self::EMPTY_SHA256) {
            $this->problems[] = new Message('problems.export.fileUnreadable', ['path' => $path])->at($where);

            return null;
        }

        $name = $this->media->name($sha256, $mime);

        if ($name === null) {
            $this->problems[] = new Message('problems.export.fileTypeNotAllowed', ['mime' => $mime])->at($where);

            return null;
        }

        $this->files[$name] = ['path' => $absolute, 'sha256' => $sha256];
        $size = getimagesize($absolute);

        return [
            'url' => PublicMediaStore::URL_PREFIX . $name,
            'mime' => $mime,
            'bytes' => $bytes,
            'sha256' => $sha256,
            'width' => $size === false ? null : $size[0],
            'height' => $size === false ? null : $size[1],
        ];
    }

    private function nullable(?string $value): ?string
    {
        return $this->text($value);
    }

    private function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
