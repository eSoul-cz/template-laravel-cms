<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\SiteSecrets;
use App\Application\Contract\Cms\SiteRollback;
use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\Cms\SiteVariable;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

#[HandlesCommand(RollBackSiteCommand::class)]
final readonly class RollBackSiteCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private SiteRollback $rollback,
        private CurrentPublish $publishes,
        private SiteSecrets $secrets,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws RollbackRefused
     */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RollBackSiteCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ( ! $command->user->is_admin) {
            throw new AuthorizationException('Only an administrator rolls a site back.');
        }

        $site = Site::query()->findOrFail($command->siteId);

        if (CmsSettings::buildTrigger() !== BuildTriggerKind::Publisher) {
            throw new RollbackRefused(RollbackRefusal::Unsupported, 'Only a site built by its publisher is rolled back from the admin.');
        }

        $missing = $this->secrets->missing($site->key, [SiteVariable::PublisherToken]);

        if ($missing !== []) {
            throw new RollbackRefused(RollbackRefusal::Unsupported, 'The site is not configured, set ' . implode(', ', $missing) . '.');
        }

        $from = $this->publishes->live($site->id)?->release;
        $startedAt = now();

        try {
            $switched = $this->rollback->rollBack($site->key, $command->release);
        } catch (RollbackRefused $refused) {
            $this->record($site, $command, PublishStatus::Failed, $command->release, $from, $refused->getMessage(), $startedAt);

            throw $refused;
        }

        $id = $this->record($site, $command, PublishStatus::Success, $switched['current'], $switched['previous'], "Rolled back from {$switched['previous']} to {$switched['current']}.", $startedAt);
        // Owner's decision (2026-12-08): the next automatic publish would undo the rollback, so it waits for an administrator.
        $site->update(['auto_publish_paused' => true]);

        return $id;
    }

    private function record(Site $site, RollBackSiteCommand $command, PublishStatus $status, string $release, ?string $previous, string $message, mixed $startedAt): int
    {
        // The live site has the content of the build that made the release: the export hash of that build.
        $built = $status === PublishStatus::Success
            ? Publish::query()->where('site_id', $site->id)->where('release', $release)->where('trigger', '!=', PublishTrigger::Rollback)->latest('id')->first()
            : null;

        return Publish::query()->create([
            'site_id' => $site->id,
            'user_id' => $command->user->id,
            'status' => $status,
            'trigger' => PublishTrigger::Rollback,
            'content_hash' => $built?->content_hash,
            'release' => $release,
            'previous_release' => $previous,
            'message' => $message,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ])->id;
    }
}
