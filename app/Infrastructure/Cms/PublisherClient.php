<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\SiteSecrets;
use App\Application\Contract\Cms\CoalescingBuildTrigger;
use App\Application\Contract\Cms\SiteRollback;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\Cms\SiteVariable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * `CMS_BUILD_TRIGGER=publisher`, the default of ADR-0010 Decision 4: the site's publisher, a listener in the frontend's
 * stack that builds the site from the export and installs it as a new release, reached over the project network at
 * `cms.publisher.url` (`{site}` = the site key) with the bearer `CMS_SITE_<KEY>_PUBLISHER_TOKEN`.
 *
 * - `POST /publishes {publishId, trigger}` answers `202 {publishId, state: "queued"}`; any other answer means the build was
 *   not accepted. A publish that arrives during a build joins the next build, so a publish may start while another runs.
 * - `GET /publishes/{id}` answers `{publishId, state, release, message}`; `404` means the publisher does not know it.
 * - `POST /rollbacks {to}` switches the site back to a release it keeps: `200 {previous, current}`, `409` while a build runs or
 *   a publish waits, `422` for a release it does not have (ADR-0010 Decision 7, docs/contract.md §7).
 * - The result arrives at the callback `POST /cms-api/v1/publishes/{id}/status` as `{result, message, contentHash, release}`.
 *
 * The token goes only to the site's publisher address.
 */
final readonly class PublisherClient implements CoalescingBuildTrigger, SiteRollback
{
    private const array STATES = ['queued', 'running', 'success', 'failed'];

    public function __construct(private SiteSecrets $secrets) {}

    public function missingConfiguration(string $siteKey): array
    {
        return $this->secrets->missing($siteKey, [SiteVariable::PublisherToken]);
    }

    /** @return string the publisher's address of the publish */
    public function triggerBuild(string $siteKey, int $publishId, PublishTrigger $trigger): string
    {
        $base = $this->baseUrl($siteKey);
        $response = $this->send(fn (): Response => $this->request($siteKey)->post("{$base}/publishes", ['publishId' => $publishId, 'trigger' => $trigger->value]), $base);

        if ($response->status() !== 202) {
            throw new RuntimeException("The publisher responded with HTTP {$response->status()}.");
        }

        return "{$base}/publishes/{$publishId}";
    }

    /**
     * @return array{state: 'queued'|'running'|'success'|'failed', build_url: null, release: string|null, message: string|null}
     *
     * @throws RuntimeException the publisher cannot be reached or answered differently from its API
     */
    public function buildStatus(string $siteKey, string $buildRef, ?string $buildUrl): array
    {
        $base = $this->baseUrl($siteKey);

        if (preg_match('#^' . preg_quote($base, '#') . '/publishes/\d+$#', $buildRef) !== 1) {
            throw $this->unexpected('a publish of another address');
        }

        $response = $this->send(fn (): Response => $this->request($siteKey)->get($buildRef), $base);

        if ($response->status() === 404) {
            return ['state' => 'failed', 'build_url' => null, 'release' => null, 'message' => 'The publisher does not know this publish.'];
        }

        if ($response->status() !== 200) {
            throw new RuntimeException("The publisher responded with HTTP {$response->status()}.");
        }

        $body = $response->json();
        $state = is_array($body) ? ($body['state'] ?? null) : null;
        $release = is_array($body) ? ($body['release'] ?? null) : null;
        $message = is_array($body) ? ($body['message'] ?? null) : null;

        if ( ! in_array($state, self::STATES, true) || ($release !== null && ! is_string($release)) || ($message !== null && ! is_string($message))) {
            throw $this->unexpected('state/release/message');
        }

        return [
            'state' => $state,
            'build_url' => null,
            'release' => $release === '' ? null : $release,
            'message' => $message === '' ? null : $message,
        ];
    }

    /**
     * @return array{previous: string, current: string}
     *
     * @throws RollbackRefused
     */
    public function rollBack(string $siteKey, string $release): array
    {
        $base = $this->baseUrl($siteKey);

        try {
            // A switch takes a moment; the publisher answers once the site serves the release.
            $response = $this->request($siteKey)->timeout(60)->post("{$base}/rollbacks", ['to' => $release]);
        } catch (ConnectionException) {
            throw new RollbackRefused(RollbackRefusal::Failed, "The publisher cannot be reached at {$base}.");
        }

        $body = $response->json();
        $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : "HTTP {$response->status()}";

        if ($response->status() === 409) {
            throw new RollbackRefused(RollbackRefusal::Busy, $message);
        }

        if ($response->status() === 422) {
            throw new RollbackRefused(RollbackRefusal::UnknownRelease, $message);
        }

        $previous = is_array($body) ? ($body['previous'] ?? null) : null;
        $current = is_array($body) ? ($body['current'] ?? null) : null;

        if ($response->status() !== 200) {
            throw new RollbackRefused(RollbackRefusal::Failed, "The publisher responded with HTTP {$response->status()}: {$message}");
        }

        if ( ! is_string($previous) || $previous === '' || ! is_string($current) || $current === '') {
            throw new RollbackRefused(RollbackRefusal::Failed, 'Unexpected publisher response (previous/current).');
        }

        return ['previous' => $previous, 'current' => $current];
    }

    public function servedRelease(string $siteKey): ?string
    {
        try {
            $response = $this->request($siteKey)->get($this->baseUrl($siteKey) . '/release');
        } catch (ConnectionException) {
            return null;
        }

        $body = $response->json();
        $release = is_array($body) ? ($body['current'] ?? null) : null;

        return $response->status() === 200 && is_string($release) && $release !== '' ? $release : null;
    }

    /** `cms.publisher.url` with `{site}` replaced by the site key, without a trailing slash. */
    private function baseUrl(string $siteKey): string
    {
        $template = config('cms.publisher.url');

        return rtrim(str_replace('{site}', $siteKey, is_string($template) && $template !== '' ? $template : 'http://publisher-{site}:8787'), '/');
    }

    /** @param  callable(): Response  $send */
    private function send(callable $send, string $base): Response
    {
        try {
            return $send();
        } catch (ConnectionException) {
            throw new RuntimeException("The publisher cannot be reached at {$base}.");
        }
    }

    /** No response body: the message goes to the admin. */
    private function unexpected(string $detail): RuntimeException
    {
        return new RuntimeException("Unexpected publisher response ({$detail}).");
    }

    /** Redirects are not followed, so the token reaches only the publisher's address. */
    private function request(string $siteKey): PendingRequest
    {
        return Http::withToken($this->secrets->value($siteKey, SiteVariable::PublisherToken) ?? '')
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->timeout(10);
    }
}
