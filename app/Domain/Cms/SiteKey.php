<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** The key of a site: what env names, the publisher's alias, admin URLs and logs use. */
final class SiteKey
{
    public const string PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    public const int MAX_LENGTH = 40;

    public static function isValid(string $key): bool
    {
        return strlen($key) <= self::MAX_LENGTH && preg_match(self::PATTERN, $key) === 1;
    }
}
