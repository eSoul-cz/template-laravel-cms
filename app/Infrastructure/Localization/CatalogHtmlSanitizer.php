<?php

declare(strict_types=1);

namespace App\Infrastructure\Localization;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The sanitizer of `@langHtmlText` and `TextTranslator::langHtmlText()` (`text-catalog.sanitizer`). It runs on the final output, after the
 * translation and the interpolation, so markup that arrives through an interpolated value is removed too.
 *
 * The allow-list is what the compiler accepts in an `html` leaf of the NEON copy (`TextCatalogLoader`): the elements a, abbr, br, code, em,
 * i, small, span, strong, sub and sup, with the attributes the compiler allows on them, and links that are relative (`/`, `#`, `?`) or
 * use https, mailto or tel. The frontend's `sanitize.ts` carries the same list; change both together.
 */
final readonly class CatalogHtmlSanitizer
{
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = new HtmlSanitizerConfig()
            ->allowElement('a', ['href', 'rel', 'target', 'title'])
            ->allowElement('abbr', ['title'])
            ->allowElement('br')
            ->allowElement('code')
            ->allowElement('em')
            ->allowElement('i')
            ->allowElement('small')
            ->allowElement('span')
            ->allowElement('strong')
            ->allowElement('sub')
            ->allowElement('sup')
            ->allowLinkSchemes(['https', 'mailto', 'tel'])
            ->allowRelativeLinks();

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function __invoke(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }
}
