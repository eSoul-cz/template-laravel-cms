<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The catalog reads the same through both drivers: `native` (ext-gettext and the MO files) and `php` (the compiled PHP catalogs).
 */
final class CatalogRenderingTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'native' => ['native'];
        yield 'php' => ['php'];
    }

    #[DataProvider('drivers')]
    public function test_a_key_renders_in_the_source_locale_and_in_another_locale(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);

        App::setLocale('cs');
        self::assertSame('Zkušební nadpis', Blade::render("@langText('fixture.title')"));

        App::setLocale('en');
        self::assertSame('Test heading', Blade::render("@langText('fixture.title')"));
    }

    #[DataProvider('drivers')]
    public function test_a_placeholder_is_filled_and_the_value_is_escaped(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);
        App::setLocale('en');

        self::assertSame('Hello Ada', Blade::render("@langText('fixture.hello', format: ['name' => \$name])", ['name' => 'Ada']));
        self::assertSame('Hello &lt;b&gt;Ada&lt;/b&gt;', Blade::render("@langText('fixture.hello', format: ['name' => \$name])", ['name' => '<b>Ada</b>']));
    }

    #[DataProvider('drivers')]
    public function test_a_plural_follows_the_count(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);
        $directive = "@langText('fixture.items.one', 'fixture.items.plural', \$count, ['count' => \$count])";

        App::setLocale('en');
        self::assertSame('1 item', Blade::render($directive, ['count' => 1]));
        self::assertSame('3 items', Blade::render($directive, ['count' => 3]));

        App::setLocale('cs');
        self::assertSame('1 položka', Blade::render($directive, ['count' => 1]));
        self::assertSame('3 položky', Blade::render($directive, ['count' => 3]));
        self::assertSame('5 položek', Blade::render($directive, ['count' => 5]));
    }

    #[DataProvider('drivers')]
    public function test_html_copy_keeps_its_markup(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);
        App::setLocale('en');

        self::assertSame('Hello <strong>Ada</strong>', Blade::render("@langHtmlText('fixture.rich', ['name' => 'Ada'])"));
    }

    #[DataProvider('drivers')]
    public function test_markup_that_arrives_through_an_interpolated_value_is_removed(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);
        App::setLocale('en');

        $hostile = '</strong><img src="x" onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)" onclick="alert(4)">';
        $html = Blade::render("@langHtmlText('fixture.rich', ['name' => \$name])", ['name' => $hostile]);

        self::assertStringContainsString('Hello <strong>', $html);
        foreach (['<img', '<script', 'onerror', 'onclick', 'javascript:', 'alert'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html);
        }
    }

    #[DataProvider('drivers')]
    public function test_a_link_target_that_arrives_through_an_interpolated_value_is_checked(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);
        App::setLocale('en');
        $directive = "@langHtmlText('fixture.link', ['url' => \$url])";

        self::assertSame('<a href="https://example.com/docs">Documentation</a>', Blade::render($directive, ['url' => 'https://example.com/docs']));
        self::assertStringNotContainsString('javascript:', Blade::render($directive, ['url' => 'javascript:alert(1)']));
    }

    #[DataProvider('drivers')]
    public function test_the_php_helpers_render_like_the_directives(string $driver): void
    {
        FixtureCatalog::install($this->app, $driver);

        App::setLocale('cs');
        self::assertSame('5 položek', langText('fixture.items.one', 'fixture.items.plural', 5, ['count' => 5]));

        App::setLocale('en');
        self::assertSame('Hello Ada', langText('fixture.hello', format: ['name' => 'Ada']));
        // HTML copy is Htmlable, so `{{ }}` does not escape the sanitized markup again.
        self::assertSame('Hello <strong>Ada</strong>', Blade::render("{{ langHtmlText('fixture.rich', ['name' => 'Ada']) }}"));
    }
}
