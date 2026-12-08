<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use App\Domain\Localization\SupportedLocales;
use App\Infrastructure\Localization\LocalizedRoutes;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use Lsr\TextCatalog\CatalogConfig;
use Lsr\TextCatalog\TextCatalog;
use Lsr\TextCatalog\TextCatalogCompiler;
use Lsr\TextCatalog\TextCatalogLoader;
use Lsr\Translations\Php\PhpCatalogLoader;
use Lsr\Translations\SupportedLanguages;

/**
 * A small catalog in two locales for the tests that need a locale besides the project's own (docs/i18n.md): the source copy in `cs_CZ` and
 * the translation in `en_US`, compiled by the package's compiler into a temporary directory that is removed when the run ends. The tests
 * state their expectations as the fixture's text, so rewording the project's copy or listing another locale breaks none of them, and they
 * never touch `lang/locales.json`, the NEON files or the PO files of the project.
 */
final class FixtureCatalog
{
    public const string SOURCE = 'cs_CZ';

    public const string TARGET = 'en_US';

    private const string COPY = <<<'NEON'
        fixture:
            title: 'Zkušební nadpis'
            hello: 'Ahoj %{name}'
            items:
                one: '%{count} položka'
                few: '%{count} položky'
                plural: '%{count} položek'
            rich:
                html: 'Ahoj <strong>%{name}</strong>'
            link:
                html: '<a href="%{url}">Dokumentace</a>'
        NEON;

    private const string TARGET_PO = <<<'PO'
        msgid ""
        msgstr ""
        "Language: en_US\n"
        "Plural-Forms: nplurals=2; plural=(n != 1);\n"
        "X-Domain: catalog\n"

        msgctxt "fixture.title"
        msgid "Zkušební nadpis"
        msgstr "Test heading"

        msgctxt "fixture.hello"
        msgid "Ahoj %{name}"
        msgstr "Hello %{name}"

        msgctxt "fixture.items"
        msgid "%{count} položka"
        msgid_plural "%{count} položek"
        msgstr[0] "%{count} item"
        msgstr[1] "%{count} items"

        msgctxt "fixture.rich"
        msgid "Ahoj <strong>%{name}</strong>"
        msgstr "Hello <strong>%{name}</strong>"

        msgctxt "fixture.link"
        msgid "<a href=\"%{url}\">Dokumentace</a>"
        msgstr "<a href=\"%{url}\">Documentation</a>"
        PO;

    private static ?string $directory = null;

    /**
     * Points the application at the fixture catalog and the two fixture locales; call it before the first translation of the test.
     * The driver is the configured one (`TRANSLATIONS_DRIVER`) unless the test names it.
     */
    public static function install(Application $app, ?string $driver = null): void
    {
        $directory = self::directory();
        $locales = [self::SOURCE, self::TARGET];

        config([
            'lsr-translations.driver' => $driver ?? config('lsr-translations.driver'),
            'text-catalog.source_directory' => $directory . '/copy',
            'text-catalog.cache_file' => $directory . '/catalog.php',
            'text-catalog.language_directory' => $directory . '/languages',
            'text-catalog.source_root' => $directory,
            'text-catalog.locales' => $locales,
            'text-catalog.frontend_directory' => null,
            'lsr-translations.directory' => $directory . '/languages',
            'lsr-translations.supported_languages' => $locales,
        ]);

        foreach ([
            SupportedLocales::class,
            LocalizedRoutes::class,
            CatalogConfig::class,
            TextCatalogLoader::class,
            TextCatalog::class,
            SupportedLanguages::class,
            PhpCatalogLoader::class,
        ] as $service) {
            $app->forgetInstance($service);
        }

        // The localization, the driver's environment and both translators are scoped bindings.
        $app->forgetScopedInstances();
    }

    private static function directory(): string
    {
        if (self::$directory !== null) {
            return self::$directory;
        }

        $directory = sys_get_temp_dir() . '/i18n-fixture-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($directory . '/copy');
        File::ensureDirectoryExists($directory . '/languages/' . self::TARGET . '/LC_MESSAGES');
        File::put($directory . '/copy/fixture.neon', self::COPY . "\n");
        File::put($directory . '/languages/' . self::TARGET . '/LC_MESSAGES/catalog.po', self::TARGET_PO . "\n");

        $config = new CatalogConfig(
            sourceDirectory: $directory . '/copy',
            cacheFile: $directory . '/catalog.php',
            languageDirectory: $directory . '/languages',
            sourceRoot: $directory,
            domain: 'catalog',
            locales: [self::SOURCE, self::TARGET],
            sourceLocale: self::SOURCE,
        );
        new TextCatalogCompiler(new TextCatalogLoader($config->sourceDirectory), $config)->compile();

        register_shutdown_function(static fn (): bool => File::deleteDirectory($directory));

        return self::$directory = $directory;
    }
}
