<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The settings of one language of a site (one row per site and language, `Site::settingsFor()`), exported as the language's
 * `settings`. An empty field of another language falls back to the default language's value.
 *
 * @property int $id
 * @property int $site_id
 * @property string $locale
 * @property string $site_name
 * @property string|null $description
 * @property string|null $contact_email
 * @property string|null $form_recipients comma separated; empty = the contact e-mail, then CMS_FORMS_RECIPIENTS
 * @property string|null $footer_text
 * @property string|null $og_image path on the cms-media disk
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Site $site
 */
#[Fillable(['site_id', 'locale', 'site_name', 'description', 'contact_email', 'form_recipients', 'footer_text', 'og_image'])]
class SiteSetting extends Model
{
    /** The fields the export carries. */
    public const array EXPORTED = ['site_name', 'description', 'contact_email', 'footer_text', 'og_image'];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * The form recipients of this row, without the fallbacks.
     *
     * @return list<string>
     */
    public function formRecipients(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', (string) $this->form_recipients)), static fn (string $address): bool => $address !== ''));
    }

    protected static function booted(): void
    {
        // The form recipients are not part of the export.
        static::saved(static function (self $settings): void {
            if ($settings->wasRecentlyCreated || $settings->wasChanged(self::EXPORTED)) {
                ContentChanges::touch($settings->site_id);
            }
        });
    }
}
