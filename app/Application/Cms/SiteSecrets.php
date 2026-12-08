<?php

declare(strict_types=1);

namespace App\Application\Cms;

use App\Domain\Cms\SiteVariable;
use RuntimeException;

/**
 * The per-site secrets `CMS_SITE_<KEY>_*` (`cms.site_env`, collected from the environment by config/cms.php). They live in
 * env as the stack's secrets, never in the database.
 */
final readonly class SiteSecrets
{
    /** The value of a site's variable; null when it is not set. */
    public function value(string $siteKey, SiteVariable $variable): ?string
    {
        $value = config('cms.site_env.' . SiteVariable::envKey($siteKey) . '.' . $variable->value);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The key of the site whose `$variable` equals `$given`, compared in constant time; null when none does, and when more
     * than one does: a token two sites share cannot say which site asks.
     *
     * @param  iterable<string>  $siteKeys
     */
    public function siteKeyFor(SiteVariable $variable, string $given, iterable $siteKeys): ?string
    {
        $matches = [];

        // Every site is compared, so the time does not tell which site matched.
        foreach ($siteKeys as $siteKey) {
            $expected = $this->value($siteKey, $variable);

            if ($expected !== null && hash_equals($expected, $given)) {
                $matches[] = $siteKey;
            }
        }

        if (count($matches) > 1) {
            report(new RuntimeException('Sites ' . implode(', ', $matches) . " share one {$variable->value}: it is refused for every one of them."));

            return null;
        }

        return $matches[0] ?? null;
    }

    /**
     * The names of the variables a site misses, for the admin.
     *
     * @param  list<SiteVariable>  $variables
     * @return list<string>
     */
    public function missing(string $siteKey, array $variables): array
    {
        return array_values(array_map(
            static fn (SiteVariable $variable): string => $variable->envName($siteKey),
            array_filter($variables, fn (SiteVariable $variable): bool => $this->value($siteKey, $variable) === null),
        ));
    }
}
