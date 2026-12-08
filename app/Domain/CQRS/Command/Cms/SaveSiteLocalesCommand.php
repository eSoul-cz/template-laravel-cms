<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\InvalidSiteLocales;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Sets the languages of a site, in order (the first is the default language, at the root of the site), each with its home
 * page. A new language gets its settings; a removed one keeps them. Throws {@see InvalidSiteLocales} and changes nothing
 * when a code is not a language code or is listed twice, the list is empty, a home page is not a page of that language on
 * the site, or a removed language still has published pages on the site.
 *
 * @implements CommandInterface<null>
 */
final readonly class SaveSiteLocalesCommand implements CommandInterface
{
    /** @param  list<array{locale: string, home_page_id?: int|null}>  $locales */
    public function __construct(
        public int $siteId,
        public array $locales,
    ) {}
}
