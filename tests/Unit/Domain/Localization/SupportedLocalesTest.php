<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Localization;

use App\Domain\Localization\SupportedLocales;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportedLocalesTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<mixed>}> */
    public static function invalidLists(): iterable
    {
        yield 'no locales' => ['cs_CZ', 'cs_CZ', []];
        yield 'source not listed' => ['de_DE', 'cs_CZ', ['cs_CZ']];
        yield 'default not listed' => ['cs_CZ', 'de_DE', ['cs_CZ']];
        yield 'not language_COUNTRY' => ['cs', 'cs', ['cs']];
        yield 'not a string' => ['cs_CZ', 'cs_CZ', ['cs_CZ', 5]];
        yield 'listed twice' => ['cs_CZ', 'cs_CZ', ['cs_CZ', 'cs_CZ']];
        yield 'two countries of one language' => ['en_US', 'en_US', ['en_US', 'en_GB']];
    }

    public function test_a_locale_has_three_spellings(): void
    {
        $locales = new SupportedLocales('cs_CZ', 'en_US', ['cs_CZ', 'en_US']);

        self::assertSame(['cs_CZ', 'en_US'], $locales->codes());
        self::assertSame('cs_CZ', $locales->source->code);
        self::assertSame('en-US', $locales->default->bcp47);
        self::assertSame('en', $locales->default->segment);
        self::assertSame($locales->default, $locales->findBySegment('en'));
        self::assertNull($locales->find('de_DE'));
        self::assertFalse($locales->isDefault($locales->source));
    }

    public function test_the_list_is_read_from_a_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'locales');
        file_put_contents($path, '{"source": "de_DE", "default": "de_DE", "locales": ["de_DE", "fr_FR"]}');

        try {
            self::assertSame(['de_DE', 'fr_FR'], SupportedLocales::fromFile($path)->codes());
        } finally {
            unlink($path);
        }
    }

    /** @param  list<mixed>  $locales */
    #[DataProvider('invalidLists')]
    public function test_an_invalid_list_is_refused(string $source, string $default, array $locales): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SupportedLocales($source, $default, $locales);
    }

    public function test_a_file_without_the_keys_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'locales');
        file_put_contents($path, '{"locales": ["cs_CZ"]}');

        try {
            $this->expectException(InvalidArgumentException::class);

            SupportedLocales::fromFile($path);
        } finally {
            unlink($path);
        }
    }
}
