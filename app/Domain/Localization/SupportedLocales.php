<?php

declare(strict_types=1);

namespace App\Domain\Localization;

use InvalidArgumentException;
use JsonException;

/**
 * The locales of the application, read from `lang/locales.json` (the one place that names a locale): the language the copy is written in
 * (`source`), the language a visitor gets without a choice (`default`), and every listed locale in order.
 *
 * Two locales of one language (`en_US`, `en_GB`) are not supported: the URL segment, Laravel's locale and the gettext runtime all identify a
 * locale by its language.
 */
final readonly class SupportedLocales
{
    public Locale $source;

    public Locale $default;

    /** @var non-empty-list<Locale> */
    public array $all;

    /** @param  array<array-key, mixed>  $locales  catalog codes, in order */
    public function __construct(string $source, string $default, array $locales)
    {
        $all = [];
        $segments = [];

        foreach ($locales as $code) {
            if ( ! is_string($code)) {
                throw new InvalidArgumentException('Every entry of "locales" must be a string.');
            }

            $locale = new Locale($code);

            if (isset($all[$locale->code]) || isset($segments[$locale->segment])) {
                throw new InvalidArgumentException(sprintf('The locale "%s" is listed twice or shares its language with another locale.', $code));
            }

            $all[$locale->code] = $locale;
            $segments[$locale->segment] = true;
        }

        if ($all === []) {
            throw new InvalidArgumentException('"locales" must list at least one locale.');
        }

        foreach (['source' => $source, 'default' => $default] as $name => $code) {
            if ( ! isset($all[$code])) {
                throw new InvalidArgumentException(sprintf('The %s locale "%s" must be one of the listed locales.', $name, $code));
            }
        }

        $this->all = array_values($all);
        $this->source = $all[$source];
        $this->default = $all[$default];
    }

    public static function fromFile(string $path): self
    {
        try {
            $contents = file_get_contents($path);
            $data = $contents === false ? null : json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(sprintf('%s is not valid JSON: %s', $path, $exception->getMessage()), 0, $exception);
        }

        if ( ! is_array($data) || ! is_string($data['source'] ?? null) || ! is_string($data['default'] ?? null) || ! is_array($data['locales'] ?? null)) {
            throw new InvalidArgumentException(sprintf('%s must hold "source" and "default" (locale codes) and "locales" (a list of codes).', $path));
        }

        return new self($data['source'], $data['default'], $data['locales']);
    }

    /** @return non-empty-list<string> */
    public function codes(): array
    {
        return array_map(static fn (Locale $locale): string => $locale->code, $this->all);
    }

    public function find(string $code): ?Locale
    {
        foreach ($this->all as $locale) {
            if ($locale->code === $code) {
                return $locale;
            }
        }

        return null;
    }

    public function findBySegment(string $segment): ?Locale
    {
        foreach ($this->all as $locale) {
            if ($locale->segment === $segment) {
                return $locale;
            }
        }

        return null;
    }

    public function isDefault(Locale $locale): bool
    {
        return $locale->code === $this->default->code;
    }
}
