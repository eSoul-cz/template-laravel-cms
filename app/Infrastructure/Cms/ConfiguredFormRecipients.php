<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Contract\Cms\FormRecipients;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\SiteSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;

/**
 * Recipients of a site's submissions: the site's form recipients, else its contact e-mail, else `cms.forms.recipients`
 * (CMS_FORMS_RECIPIENTS), the fallback for a post whose site is not known.
 */
final readonly class ConfiguredFormRecipients implements FormRecipients
{
    public function all(?int $siteId): array
    {
        $settings = $this->settings($siteId);
        $recipients = $settings?->formRecipients() ?? [];

        if ($recipients !== []) {
            return $recipients;
        }

        $contact = $this->contactOf($settings);

        return $contact === null ? $this->configured() : [$contact];
    }

    public function contact(?int $siteId, ?string $locale = null): ?string
    {
        $own = $locale === null ? null : $this->contactOf($this->settings($siteId, $locale));

        return $own ?? $this->contactOf($this->settings($siteId)) ?? $this->configured()[0] ?? null;
    }

    /** @return list<string> */
    private function configured(): array
    {
        $recipients = [];

        foreach (config()->array('cms.forms.recipients') as $recipient) {
            if (is_string($recipient) && $recipient !== '') {
                $recipients[] = $recipient;
            }
        }

        return $recipients;
    }

    private function contactOf(?SiteSetting $settings): ?string
    {
        $contact = $settings?->contact_email;

        return is_string($contact) && $contact !== '' ? $contact : null;
    }

    /**
     * The settings of the site's language `$locale` (one the site has), the default language when null; the default language's hold the recipients.
     * The form must keep working when the database is down, so a failed read is "no settings".
     */
    private function settings(?int $siteId, ?string $locale = null): ?SiteSetting
    {
        if ($siteId === null) {
            return null;
        }

        try {
            return SiteSetting::query()
                ->where('site_id', $siteId)
                ->when(
                    $locale === null,
                    static fn (Builder $settings): Builder => $settings->whereIn('locale', SiteLocale::query()->select('locale')->where('site_id', $siteId)->where('position', 0)),
                    // A language the site no longer has keeps its settings row, but it is not the site's.
                    static fn (Builder $settings): Builder => $settings->where('locale', $locale)
                        ->whereIn('locale', SiteLocale::query()->select('locale')->where('site_id', $siteId)),
                )
                ->first();
        } catch (QueryException) {
            return null;
        }
    }
}
