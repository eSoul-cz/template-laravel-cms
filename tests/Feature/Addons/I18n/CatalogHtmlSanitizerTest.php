<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use App\Infrastructure\Localization\CatalogHtmlSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CatalogHtmlSanitizerTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> a link target and whether it stays: what the compiler accepts in a literal `href` */
    public static function linkTargets(): iterable
    {
        yield 'site path' => ['/kontakt', true];
        yield 'fragment' => ['#sekce', true];
        yield 'query' => ['?tab=1', true];
        yield 'https' => ['https://example.com/x', true];
        yield 'mailto' => ['mailto:me@example.com', true];
        yield 'path relative to the page' => ['kontakt', false];
        yield 'parent path' => ['../x', false];
        yield 'protocol-relative' => ['//evil.example', false];
        yield 'protocol-relative with a backslash' => ['/\\evil.example', false];
        yield 'protocol-relative behind a tab' => ["/\t/evil.example", false];
        yield 'http' => ['http://example.com', false];
    }

    public function test_the_markup_the_compiler_accepts_in_html_copy_stays(): void
    {
        $html = $this->sanitize(
            '<strong>a</strong> <em>b</em> <code>c</code> <small>d</small> <span>e</span> <i>f</i> <sub>g</sub><sup>h</sup><br>'
            . '<abbr title="Title">i</abbr> <a href="https://example.com/x" rel="nofollow" target="_blank" title="j">k</a> <a href="/page#b">l</a>'
            . ' <a href="mailto:me@example.com">m</a> <a href="tel:+420123456789">n</a>',
        );

        foreach ([
            '<strong>a</strong>', '<em>b</em>', '<code>c</code>', '<small>d</small>', '<span>e</span>', '<i>f</i>', '<sub>g</sub><sup>h</sup><br',
            '<abbr title="Title">i</abbr>', 'href="https://example.com/x" rel="nofollow" target="_blank" title="j">k</a>', 'href="/page#b">l</a>',
            'href="mailto:', '>m</a>', 'href="tel:', '>n</a>',
        ] as $kept) {
            self::assertStringContainsString($kept, $html);
        }
    }

    public function test_other_markup_and_attributes_are_removed(): void
    {
        $html = $this->sanitize(
            '<p style="color: red" onclick="a()">x</p><img src="x" onerror="b()"><script>c()</script><iframe src="https://example.com"></iframe>'
            . '<strong class="big" onmouseover="d()">y</strong><a href="javascript:e()">z</a><a href="data:text/html;base64,AAAA">w</a>',
        );

        foreach (['<p', '<img', '<script', '<iframe', 'style=', 'class=', 'onclick', 'onerror', 'onmouseover', 'javascript:', 'data:', 'c()'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html);
        }
        self::assertStringContainsString('<strong>y</strong>', $html);
    }

    #[DataProvider('linkTargets')]
    public function test_a_link_target_stays_only_in_a_form_the_compiler_accepts(string $target, bool $stays): void
    {
        $html = $this->sanitize('<a href="' . htmlspecialchars($target) . '">x</a>');

        self::assertSame($stays, str_contains($html, 'href='), $html);
    }

    private function sanitize(string $html): string
    {
        return $this->app->make(CatalogHtmlSanitizer::class)($html);
    }
}
