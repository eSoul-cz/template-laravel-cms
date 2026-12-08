<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A language of a site. `position` 0 is the default language, at the root of the site; the others live under their code
 * (`/en/`). Each language has its home page, a page of that language on the site.
 *
 * @property int $id
 * @property int $site_id
 * @property string $locale cs, en, de-at
 * @property int $position
 * @property int|null $home_page_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Site $site
 * @property-read Page|null $homePage
 */
#[Fillable(['site_id', 'locale', 'position', 'home_page_id'])]
class SiteLocale extends Model
{
    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Page, $this> */
    public function homePage(): BelongsTo
    {
        return $this->belongsTo(Page::class, 'home_page_id')->withTrashed();
    }

    public function isDefault(): bool
    {
        return $this->position === 0;
    }

    protected static function booted(): void
    {
        // The languages, their order and their home pages are part of the export.
        static::saved(static fn (self $locale) => ContentChanges::touch($locale->site_id));
        static::deleted(static fn (self $locale) => ContentChanges::touch($locale->site_id));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }
}
