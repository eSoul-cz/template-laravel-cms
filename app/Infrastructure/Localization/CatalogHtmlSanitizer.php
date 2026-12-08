<?php

declare(strict_types=1);

namespace App\Infrastructure\Localization;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * The sanitizer of `@langHtmlText` and `TextTranslator::langHtmlText()` (`text-catalog.sanitizer`). It runs on the final output, after the
 * translation and the interpolation, so markup that arrives through an interpolated value is removed too.
 *
 * The allow-list is what the compiler accepts in an `html` leaf of the NEON copy (`TextCatalogLoader`): the elements a, abbr, br, code, em,
 * i, small, span, strong, sub and sup, with the attributes the compiler allows on them, and links that are relative to the site (`/`, `#`,
 * `?`, never `//host` or `/\host`) or use https, mailto or tel. A path relative to the page (`kontakt`, `../x`) is refused like in the
 * compiler, so an interpolated value cannot point the link elsewhere depending on the page. The frontend's `sanitize.ts` carries the same
 * list; change both together.
 */
final readonly class CatalogHtmlSanitizer
{
    /** The link targets the compiler accepts, checked like DOMPurify does: without whitespace and control characters. */
    public const string LINK_TARGET = '/^(?:https:|mailto:|tel:|\/(?![\/\\\\])|#|\?)/i';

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
            ->allowRelativeLinks()
            ->withAttributeSanitizer(new class implements AttributeSanitizerInterface
            {
                public function getSupportedElements(): array
                {
                    return ['a'];
                }

                public function getSupportedAttributes(): array
                {
                    return ['href'];
                }

                public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
                {
                    return preg_match(CatalogHtmlSanitizer::LINK_TARGET, (string) preg_replace('/[\x00-\x20]+/', '', $value)) === 1 ? $value : null;
                }
            });

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function __invoke(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }
}
