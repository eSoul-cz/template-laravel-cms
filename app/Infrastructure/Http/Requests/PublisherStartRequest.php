<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Requests;

use App\Domain\CQRS\Command\Cms\RecordStartPublishCommand;
use App\Infrastructure\Cms\JenkinsClient;
use App\Infrastructure\Models\Site;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /cms-api/v1/publishes: the build a publisher ran when it started.
 *
 * Body: {"trigger": "start", "result": "SUCCESS"|"FAILURE", "message": "…", "contentHash": "sha256:…", "release": "r…"}
 */
final class PublisherStartRequest extends FormRequest
{
    /** The caller is authenticated by the `AuthenticateCmsToken` middleware of the route, there is no user. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'trigger' => ['required', 'string', 'in:start'],
            'result' => ['required', 'string', 'max:20'],
            'contentHash' => ['nullable', 'string', 'max:80'],
            'release' => ['nullable', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function toCommand(Site $site): RecordStartPublishCommand
    {
        return new RecordStartPublishCommand(
            siteId: $site->id,
            success: in_array($this->string('result')->toString(), JenkinsClient::DEPLOYED_RESULTS, true),
            contentHash: $this->filled('contentHash') ? $this->string('contentHash')->toString() : null,
            release: $this->filled('release') ? $this->string('release')->toString() : null,
            message: $this->filled('message') ? $this->string('message')->toString() : null,
        );
    }
}
