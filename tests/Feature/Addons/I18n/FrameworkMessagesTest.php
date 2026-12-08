<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Laravel's own messages come from the gettext domain `laravel` (`lsr-translations.laravel`), read from the catalog the pipeline compiled
 * (`php artisan translations:compile`). The test states no wording: the message of the default locale is not the English one and not the key.
 */
final class FrameworkMessagesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'native' => ['native'];
        yield 'php' => ['php'];
    }

    #[DataProvider('drivers')]
    public function test_a_validation_message_renders_in_the_default_locale(string $driver): void
    {
        config(['lsr-translations.driver' => $driver]);
        $this->app->forgetScopedInstances();
        foreach (['translator', 'translation.loader', 'validator'] as $service) {
            $this->app->forgetInstance($service);
        }
        Validator::clearResolvedInstance('validator');

        App::setLocale('cs');
        $czech = Validator::make([], ['email' => 'required'])->errors()->first('email');
        App::setLocale('en');
        $english = Validator::make([], ['email' => 'required'])->errors()->first('email');

        self::assertNotSame('', $czech);
        self::assertNotSame($english, $czech);
        self::assertStringNotContainsString('validation.required', $czech);
    }
}
