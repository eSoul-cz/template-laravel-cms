<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A named list of blocks that pages of any site include with the block type `shared` (`data.shared_block` = the translation
 * key). One row per language; the export inlines the variant in the page's language, else the default language's variant.
 * `blocks` holds the same block catalogue as pages, without `shared` itself. Written through `SaveSharedBlockCommand`,
 * which records a revision; soft deleted, and never deleted while a page uses it.
 *
 * @property int $id
 * @property string $locale
 * @property string $translation_key uuid, shared by the language variants
 * @property string $name
 * @property array<array-key, mixed>|null $blocks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, SharedBlockRevision> $revisions
 */
#[Fillable(['locale', 'translation_key', 'name', 'blocks'])]
class SharedBlock extends Model
{
    use SoftDeletes;

    /**
     * The pages (not deleted) whose blocks include the shared block with this translation key.
     *
     * @return Collection<int, Page>
     */
    public static function pagesUsing(string $translationKey): Collection
    {
        return Page::query()
            // A cheap pre-filter on the JSON text; the blocks decide.
            ->where('blocks', 'like', '%' . $translationKey . '%')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Page $page): bool => in_array($translationKey, self::keysIn($page->blocks), true))
            ->values();
    }

    /**
     * The translation keys of the `shared` blocks in a list of blocks.
     *
     * @param  array<array-key, mixed>|null  $blocks
     * @return list<string>
     */
    public static function keysIn(?array $blocks): array
    {
        $keys = [];

        foreach ($blocks ?? [] as $block) {
            $key = is_array($block) && ($block['type'] ?? null) === 'shared' && is_array($block['data'] ?? null) ? ($block['data']['shared_block'] ?? null) : null;

            if (is_string($key)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return HasMany<SharedBlockRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(SharedBlockRevision::class)->latest('id');
    }

    /**
     * The pages (not deleted) whose blocks include this shared block, in any language.
     *
     * @return Collection<int, Page>
     */
    public function usingPages(): Collection
    {
        return self::pagesUsing($this->translation_key);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVariantOf(Builder $query, string $translationKey, string $locale): Builder
    {
        return $query->where('translation_key', $translationKey)->where('locale', $locale);
    }

    protected static function booted(): void
    {
        // A shared block without translations has a key of its own.
        static::creating(static function (self $block): void {
            if (($block->getAttributes()['translation_key'] ?? null) === null) {
                $block->translation_key = (string) Str::uuid();
            }
        });

        // Every site whose published pages include the block may show it differently now (ADR-0011 Decision 5).
        $touch = static function (self $block): void {
            $sites = self::pagesUsing($block->translation_key)->where('is_published', true)->flatMap(static fn (Page $page): array => $page->siteIds());
            ContentChanges::touch(...$sites->unique()->values()->all());
        };
        static::saved($touch);
        static::deleted($touch);
        static::restored($touch);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'blocks' => 'array',
        ];
    }
}
