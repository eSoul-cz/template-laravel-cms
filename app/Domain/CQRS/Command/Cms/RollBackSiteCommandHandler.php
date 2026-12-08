<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\SitePublishLock;
use App\Application\Cms\SiteSecrets;
use App\Application\Contract\Cms\SiteRollback;
use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\Message;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\Cms\SiteVariable;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use Carbon\CarbonInterface;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(RollBackSiteCommand::class)]
final readonly class RollBackSiteCommandHandler implements CommandHandlerInterface
{
    /** Held over the publisher's answer (at most 60 s) and the record; an automatic publish waits for it meanwhile. */
    private const int LOCK_SECONDS = 90;

    /** How long a rollback waits for an automatic publish that is being started. */
    private const int LOCK_WAIT_SECONDS = 15;

    public function __construct(
        private SiteRollback $rollback,
        private CurrentPublish $publishes,
        private SiteSecrets $secrets,
        private ConnectionInterface $db,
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
            throw new RollbackRefused(RollbackRefusal::Unsupported, detail: new Message('problems.rollback.publisherOnly'));
        }

        $missing = $this->secrets->missing($site->key, [SiteVariable::PublisherToken]);

        if ($missing !== []) {
            throw new RollbackRefused(RollbackRefusal::Unsupported, detail: new Message('problems.publish.notConfigured', ['variables' => implode(', ', $missing)]));
        }

        // An automatic publish checks the pause and starts under the same lock, so none starts between the switch and the pause.
        $lock = SitePublishLock::of($site->id, self::LOCK_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw new RollbackRefused(RollbackRefusal::Busy, detail: new Message('problems.rollback.autoPublishStarting'));
        }

        try {
            return $this->rollBack($site, $command);
        } finally {
            $lock->release();
        }
    }

    /** @throws RollbackRefused */
    private function rollBack(Site $site, RollBackSiteCommand $command): int
    {
        $from = $this->publishes->live($site->id)?->release;
        $startedAt = now();

        try {
            $switched = $this->rollback->rollBack($site->key, $command->release);
        } catch (RollbackRefused $refused) {
            // A lost answer (a timeout, a dropped connection, a proxy error) says nothing of the switch: the publisher is asked
            // which release the site serves, and a switch that happened is recorded as one.
            $served = $refused->reason === RollbackRefusal::Failed ? $this->rollback->servedRelease($site->key) : null;

            // Nobody can say whether the site switched: the attempt holds automatic publishing like a rollback, since a
            // publish could undo a switch that did happen, until an administrator checks the site and resumes.
            if ($refused->reason === RollbackRefusal::Failed && $served === null) {
                $note = new Message('admin.labels.publish.rollbackUnknown', ['message' => $refused->getMessage()]);

                $this->db->transaction(function () use ($site, $command, $from, $refused, $note, $startedAt): void {
                    $this->record($site, $command, PublishStatus::Unknown, $command->release, $from, $refused->getMessage(), $note, $startedAt);
                    $this->pause($site);
                });

                throw new RollbackRefused(RollbackRefusal::Unknown, detail: $note);
            }

            if ($served !== $command->release) {
                $note = $served === null ? null : new Message('admin.labels.publish.rollbackServes', ['message' => $refused->getMessage(), 'release' => $served]);
                $this->record($site, $command, PublishStatus::Failed, $command->release, $from, $refused->getMessage(), $note, $startedAt);

                throw $refused;
            }

            $switched = ['previous' => $from, 'current' => $served];
        }

        // The record and the pause hold together: a rollback in the history always holds automatic publishing.
        return $this->db->transaction(function () use ($site, $command, $switched, $startedAt): int {
            $note = new Message('admin.labels.publish.rolledBack', [
                'from' => $switched['previous'] ?? new Message('admin.labels.publish.unknownRelease'),
                'to' => $switched['current'],
            ]);
            $id = $this->record($site, $command, PublishStatus::Success, $switched['current'], $switched['previous'], null, $note, $startedAt);
            // Owner's decision (2026-12-08): the next automatic publish would undo the rollback, so it waits for an administrator.
            $this->pause($site);

            return $id;
        });
    }

    /**
     * Always written, never compared with the site as read before the lock: a resume meanwhile may have cleared it, and
     * the model, still `true`, would write nothing.
     */
    private function pause(Site $site): void
    {
        Site::query()->whereKey($site->id)->update(['auto_publish_paused' => true]);
    }

    private function record(Site $site, RollBackSiteCommand $command, PublishStatus $status, string $release, ?string $previous, ?string $message, ?Message $note, CarbonInterface $startedAt): int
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
            ...Publish::noteColumns($note),
            'started_at' => $startedAt,
            'finished_at' => now(),
        ])->id;
    }
}
