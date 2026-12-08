<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\PublishOutcome;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * The result the site's build reports: the publisher's callback, or the `post {}` block of the Jenkins pipeline.
 *
 * @implements CommandInterface<PublishOutcome>
 */
final readonly class FinishPublishCommand implements CommandInterface
{
    /**
     * @param  string|null  $buildUrl  the Jenkins build
     * @param  string|null  $release  the release the publisher installed
     * @param  bool  $unstable  the build finished unstable but the site was deployed
     */
    public function __construct(
        public int $publishId,
        public bool $success,
        public ?string $buildUrl,
        public ?string $contentHash,
        public ?string $message,
        public ?string $release = null,
        public bool $unstable = false,
    ) {}
}
