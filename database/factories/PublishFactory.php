<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\Publish;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A finished, successful manual publish; `site_id` is given by the test.
 *
 * @extends Factory<Publish>
 */
class PublishFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'status' => PublishStatus::Success,
            'trigger' => PublishTrigger::Manual,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }

    /** A successful build that installed `$release`, with the hash of the content it built. */
    public function release(string $release, ?string $contentHash = null): static
    {
        return $this->state(['release' => $release, 'content_hash' => $contentHash]);
    }

    public function failed(): static
    {
        return $this->state(['status' => PublishStatus::Failed, 'message' => 'The build failed.']);
    }
}
