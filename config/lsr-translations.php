<?php

declare(strict_types=1);

use App\Domain\Localization\SupportedLocales;

/*
 * The gettext runtime (lsr/translations). Laravel owns the locale (`App::setLocale()`, applied by the SetLocale middleware); the
 * package mirrors it into the driver. The locales come from lang/locales.json, the one place that names them.
 */

$locales = SupportedLocales::fromFile(base_path('lang/locales.json'));

return [
    // How the compiled catalog is read: `native` (ext-gettext and the MO files) or `php` (compiled PHP catalogs). Not detected: an unknown
    // value, or `native` without ext-gettext, fails at boot.
    'driver' => env('TRANSLATIONS_DRIVER', 'native'),

    // Language directory with `<locale>/LC_MESSAGES/<domain>.{po,mo,php}` files, kept apart from Laravel's own lang/*.php and lang/*.json.
    'directory' => lang_path('gettext'),

    // Domain of translate() calls without an explicit one. The catalog binds its own domain `catalog`.
    'default_domain' => 'messages',

    // Additional text domains: domain => language directory, or null to use `directory`.
    'domains' => [],

    // Language used when Laravel's locale is not supported: the default locale.
    'default_language' => $locales->default->code,

    // Supported `language_COUNTRY` locales; Laravel's `cs` resolves to `cs_CZ`.
    'supported_languages' => $locales->codes(),

    // Laravel's own messages (validation, auth, passwords, pagination) through the gettext domain `laravel`: lang/gettext/<locale>/LC_MESSAGES/laravel.po,
    // context = the dotted Laravel key, msgid = the English text. A key missing there keeps Laravel's file value.
    'laravel' => [
        'enabled' => true,
        'domain' => 'laravel',
        'groups' => ['validation', 'auth', 'passwords', 'pagination'],
        'source_locale' => 'en',
    ],
];
