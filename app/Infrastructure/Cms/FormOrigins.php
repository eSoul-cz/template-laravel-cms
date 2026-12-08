<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Infrastructure\Models\Site;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * The sites that may post to the form endpoint, and which site a post came from: the origins of the sites (`sites.url` and
 * `extra_origins`) and the extra origins of `cms.forms.allowed_origins`, which belong to the first site. When the database
 * is down only the configured origins are known, so the form keeps working there. No origin at all rejects every post,
 * except in a local environment where any origin is allowed (the first site's), so the form works against a dev server.
 */
final class FormOrigins
{
    /** @var array<string, int|null>|null origin => site id (null: a configured origin while the database is down or has no site) */
    private ?array $origins = null;

    /** @var list<Site>|null */
    private ?array $sites = null;

    /**
     * The allowed origins as `scheme://host[:port]`, lower case, without a trailing slash.
     *
     * @return list<string>
     */
    public function allowed(): array
    {
        return array_keys($this->origins());
    }

    /**
     * Host names of the allowed origins, for the hostname the reCAPTCHA answer reports.
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        return array_values(array_unique(array_map(
            static fn (string $origin): string => (string) parse_url($origin, PHP_URL_HOST),
            $this->allowed(),
        )));
    }

    /** Whether a request from `$origin` may use the endpoint; `$origin` is an origin or any URL on it. */
    public function permits(?string $origin): bool
    {
        if ($this->allowed() === []) {
            return app()->isLocal();
        }

        $origin = $origin === null ? null : $this->originOf($origin);

        return $origin !== null && array_key_exists($origin, $this->origins());
    }

    /** The site a permitted post from `$origin` belongs to; null when it is not known (no site, the database down). */
    public function siteIdFor(?string $origin): ?int
    {
        $origin = $origin === null ? null : $this->originOf($origin);
        $siteId = $origin === null ? null : ($this->origins()[$origin] ?? null);

        return $siteId ?? $this->firstSiteId();
    }

    /** `scheme://host[:port]` of an absolute http(s) URL, null for anything else (relative URLs, `null`, other schemes). */
    public function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        // The default port is not part of the origin a browser sends (`https://b.example:443` is `https://b.example`).
        $port = $parts['port'] ?? null;
        $port = $port === ($scheme === 'https' ? 443 : 80) ? null : $port;

        return $scheme . '://' . strtolower($parts['host']) . ($port === null ? '' : ':' . $port);
    }

    /** Another site than `$exceptSiteId` that has `$origin` (any URL on it) as its URL or another origin; for the site forms. */
    public function claimedBy(string $origin, ?int $exceptSiteId = null): ?Site
    {
        $origin = $this->originOf($origin);

        foreach ($this->sites() as $site) {
            if ($site->id !== $exceptSiteId && $origin !== null && in_array($origin, array_map($this->originOf(...), $site->origins()), true)) {
                return $site;
            }
        }

        return null;
    }

    /**
     * An origin two sites claim is refused: it cannot say which site a post belongs to (whose recipients, whose record).
     *
     * @return array<string, int|null>
     */
    private function origins(): array
    {
        if ($this->origins !== null) {
            return $this->origins;
        }

        $origins = [];
        $ambiguous = [];

        foreach ($this->sites() as $site) {
            foreach ($site->origins() as $configured) {
                $origin = $this->originOf($configured);

                if ($origin === null) {
                    continue;
                }

                if (array_key_exists($origin, $origins) && $origins[$origin] !== $site->id) {
                    $ambiguous[$origin] = true;
                }

                $origins[$origin] ??= $site->id;
            }
        }

        foreach (array_keys($ambiguous) as $origin) {
            unset($origins[$origin]);
            report(new RuntimeException("The origin {$origin} belongs to more than one site: its form posts are refused until one site keeps it."));
        }

        foreach (config()->array('cms.forms.allowed_origins') as $configured) {
            $origin = is_string($configured) ? $this->originOf($configured) : null;

            if ($origin !== null && ! array_key_exists($origin, $origins) && ! array_key_exists($origin, $ambiguous)) {
                $origins[$origin] = null;
            }
        }

        return $this->origins = $origins;
    }

    private function firstSiteId(): ?int
    {
        return $this->sites()[0]->id ?? null;
    }

    /** @return list<Site> */
    private function sites(): array
    {
        try {
            return $this->sites ??= array_values(Site::query()->orderBy('id')->get()->all());
        } catch (QueryException) {
            return $this->sites = [];
        }
    }
}
