<?php

declare(strict_types=1);

namespace App\Application\Contract\Cms;

use App\Domain\Cms\PublishTrigger;
use RuntimeException;

/**
 * Starts and watches the build that turns the saved content of a site into its static site: the site's publisher
 * (`CMS_BUILD_TRIGGER=publisher`, the default) or its Jenkins job (`jenkins`), ADR-0010 Decision 4.
 */
interface BuildTrigger
{
    /**
     * What the trigger misses to build the site (the names of env variables); empty when it can build it.
     *
     * @return list<string>
     */
    public function missingConfiguration(string $siteKey): array;

    /**
     * Asks for a build of the site for the publish; any refusal throws.
     *
     * @return string the reference of the build (`build_ref`) that {@see buildStatus()} reads
     *
     * @throws RuntimeException the build was not accepted
     */
    public function triggerBuild(string $siteKey, int $publishId, PublishTrigger $trigger): string;

    /**
     * Poll fallback for when the callback of the build did not arrive.
     *
     * @return array{state: 'queued'|'running'|'success'|'failed', build_url: string|null, release: string|null, message: string|null}
     *
     * @throws RuntimeException the build service answered differently from what its API describes
     */
    public function buildStatus(string $siteKey, string $buildRef, ?string $buildUrl): array;
}
