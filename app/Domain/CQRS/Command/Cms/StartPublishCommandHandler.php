<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\SiteSecrets;
use App\Application\Contract\Cms\BuildTrigger;
use App\Application\Contract\Cms\CoalescingBuildTrigger;
use App\Application\Dto\Cms\PublishOutcome;
use App\Domain\Cms\Message;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\SiteVariable;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Esoul\Cqrs\Contracts\QueryBusInterface;
use LogicException;
use Throwable;

#[HandlesCommand(StartPublishCommand::class)]
final readonly class StartPublishCommandHandler implements CommandHandlerInterface
{
    /** The site's build reads the export and reports the result with these. */
    public const array SITE_VARIABLES = [SiteVariable::ExportToken, SiteVariable::CallbackToken];

    public function __construct(
        private CurrentPublish $publishes,
        private BuildTrigger $builds,
        private QueryBusInterface $queryBus,
        private SiteSecrets $secrets,
    ) {}

    /** @throws PublishBlocked */
    public function handle(CommandInterface $command): PublishOutcome
    {
        if ( ! $command instanceof StartPublishCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $site = Site::query()->findOrFail($command->siteId);

        // The publisher takes a publish during a build into the next one; a Jenkins job builds one at a time.
        if ( ! $this->builds instanceof CoalescingBuildTrigger && $this->publishes->get($site->id) instanceof Publish) {
            throw new PublishBlocked([new Message('problems.publish.alreadyRunning')]);
        }

        $missing = [...$this->secrets->missing($site->key, self::SITE_VARIABLES), ...$this->builds->missingConfiguration($site->key)];

        if ($missing !== []) {
            throw new PublishBlocked([new Message('problems.publish.notConfigured', ['variables' => implode(', ', $missing)])]);
        }

        $export = $this->queryBus->execute(new ExportContentQuery($site->id));

        if ($export->problems !== []) {
            throw new PublishBlocked($export->problems);
        }

        $publish = Publish::query()->create([
            'site_id' => $site->id,
            'user_id' => $command->user?->id,
            'status' => PublishStatus::Queued,
            'trigger' => $command->trigger,
            // The content as it is now; the build reports the hash it really built.
            'content_hash' => $export->payload['contentHash'] ?? null,
            'started_at' => now(),
        ]);

        try {
            $publish->update(['build_ref' => $this->builds->triggerBuild($site->key, $publish->id, $command->trigger)]);
        } catch (Throwable $exception) {
            report($exception);

            $publish->update([
                'status' => PublishStatus::Failed,
                'message' => $exception->getMessage(),
                'finished_at' => now(),
            ]);
        }

        return new PublishOutcome($publish->id, $publish->status, $publish->messageText(), $publish->build_ref);
    }
}
