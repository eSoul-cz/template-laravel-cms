<?php

declare(strict_types=1);

namespace App\Application\Contract\Cms;

/** Who receives the form submissions of a site and which address a visitor can use instead of its form. */
interface FormRecipients
{
    /**
     * @param  int|null  $siteId  the site the post came from; null when it is not known
     * @return list<string> e-mail addresses; empty when nothing is configured
     */
    public function all(?int $siteId): array;

    /**
     * Public contact address of the site, shown when the form cannot be used; null when unknown.
     *
     * @param  string|null  $locale  the language of the page the visitor posted from: its contact address comes first, the default language's follows
     */
    public function contact(?int $siteId, ?string $locale = null): ?string;
}
