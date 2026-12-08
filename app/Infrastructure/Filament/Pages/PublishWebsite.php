<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Pages;

use App\Application\Cms\CmsSettings;
use App\Application\Dto\Cms\PageChange;
use App\Application\Dto\Cms\PendingRevision;
use App\Application\Dto\Cms\PublishOverview;
use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\Message;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\MarkPublishFailedCommand;
use App\Domain\CQRS\Command\Cms\RefreshPublishCommand;
use App\Domain\CQRS\Command\Cms\ResumeAutoPublishCommand;
use App\Domain\CQRS\Command\Cms\RollBackSiteCommand;
use App\Domain\CQRS\Command\Cms\StartPublishCommand;
use App\Domain\CQRS\Query\Cms\GetChangesSincePublishQuery;
use App\Domain\CQRS\Query\Cms\GetPendingRevisionsQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\RollbackNotice;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use BackedEnum;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Publish": changes from the admin reach a public site only through a new build of that site. In the `shared` site mode
 * the page shows every site and publishes one, several or all of them; in the `scoped` mode it shows the current site, and
 * administrators can publish every site at once. With `DEPLOY_SCHEME=auto` changes publish themselves: the page shows whether
 * each site is live, publishing or failed, and administrators get Rebuild now.
 */
final class PublishWebsite extends Page implements HasTable
{
    use InteractsWithTable;

    private const int CHANGES_SHOWN = 25;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 50;

    /** @var array<int, string|null> site id => the release it serves, for this request ({@see self::liveRelease()}) */
    private array $liveReleases = [];

    public static function getNavigationLabel(): string
    {
        return langText('admin.publish.navigationLabel');
    }

    public static function getNavigationBadge(): ?string
    {
        foreach (CmsAdmin::sites() as $site) {
            if (self::overview($site->id)->hasUnpublishedChanges) {
                return '!';
            }
        }

        return null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'publish';
    }

    public function getTitle(): string
    {
        return langText('admin.publish.title');
    }

    public function content(Schema $schema): Schema
    {
        $sites = CmsAdmin::sites();

        if ($sites->isEmpty()) {
            return $schema->components([
                Text::make(langText('admin.publish.noSite'))->color('warning'),
            ]);
        }

        $pending = QueryBus::execute(new GetPendingRevisionsQuery(CmsAdmin::tenant()?->id));

        return $schema->components([
            ...$sites->map(fn (Site $site): Section => $this->siteSection(self::overview($site->id, withProblems: true), $sites->count() > 1))->all(),
            $this->pendingSection($pending),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(langText('admin.publish.history.heading'))
            ->query(CmsAdmin::scopeBySiteId(Publish::query())->with(['user', 'site'])->latest('id'))
            ->poll('10s')
            ->columns([
                TextColumn::make('site.name')->label(langText('admin.common.site'))->visible(static fn (): bool => CmsAdmin::sites()->count() > 1),
                TextColumn::make('status')
                    ->label(langText('admin.publish.history.columns.status'))
                    ->badge()
                    ->formatStateUsing(static fn (PublishStatus $state): string => langText($state->textKey()))
                    ->color(static fn (PublishStatus $state): string => $state->color()),
                TextColumn::make('trigger')
                    ->label(langText('admin.publish.history.columns.trigger'))
                    ->badge()
                    ->formatStateUsing(static fn (PublishTrigger $state): string => self::triggerLabel($state))
                    ->color(static fn (PublishTrigger $state): string => $state->color()),
                TextColumn::make('user.name')->label(langText('admin.publish.history.columns.user'))->placeholder('—'),
                TextColumn::make('started_at')->label(langText('admin.publish.history.columns.startedAt'))->dateTime('Y-m-d H:i'),
                TextColumn::make('finished_at')->label(langText('admin.publish.history.columns.finishedAt'))->dateTime('Y-m-d H:i')->placeholder('—'),
                TextColumn::make('release')
                    ->label(langText('admin.publish.history.columns.release'))
                    ->placeholder('—')
                    ->visible(static fn (): bool => CmsSettings::buildTrigger() === BuildTriggerKind::Publisher),
                TextColumn::make('build_url')
                    ->label(langText('admin.publish.history.columns.build'))
                    ->formatStateUsing(static fn (): string => 'Jenkins')
                    ->url(static fn (Publish $record): ?string => $record->build_url, shouldOpenInNewTab: true)
                    ->placeholder('—')
                    ->visible(static fn (): bool => CmsSettings::buildTrigger() === BuildTriggerKind::Jenkins),
                TextColumn::make('message')->label(langText('admin.publish.history.columns.message'))->state(static fn (Publish $record): ?string => $record->messageText())->limit(80)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('site_id')
                    ->label(langText('admin.common.site'))
                    ->options(static fn (): array => CmsAdmin::siteOptions())
                    ->visible(static fn (): bool => CmsAdmin::sites()->count() > 1),
            ])
            ->recordActions([
                Action::make('refreshStatus')
                    ->label(langText('admin.publish.refreshStatus.label'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(static fn (Publish $record): bool => ! $record->status->isFinished())
                    ->action(static function (Publish $record): void {
                        try {
                            CommandBus::dispatch(new RefreshPublishCommand($record->id));
                        } catch (Throwable $exception) {
                            // The technical text goes to the log only; the admin gets a readable message.
                            report($exception);
                            Notification::make()->danger()->title(langText('admin.publish.refreshStatus.failedTitle'))->body(langText('admin.publish.refreshStatus.failedBody'))->persistent()->send();
                        }
                    }),
                Action::make('markFailed')
                    ->label(langText('admin.publish.markFailed.label'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(langText('admin.publish.markFailed.description'))
                    ->visible(static fn (Publish $record): bool => ! $record->status->isFinished())
                    ->action(static function (Publish $record): void {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            CommandBus::dispatch(new MarkPublishFailedCommand($record->id, $user));
                            Notification::make()->success()->title(langText('admin.publish.markFailed.doneTitle'))->send();
                        }
                    }),
                // ADR-0010 Decision 7: an administrator switches the site back to a release it keeps (the publisher keeps three).
                Action::make('rollBack')
                    ->label(langText('admin.publish.rollBack.label'))
                    ->tooltip(langText('admin.publish.rollBack.tooltip'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(static fn (Publish $record): string => langText('admin.publish.rollBack.heading', format: ['site' => $record->site->name, 'release' => (string) $record->release]))
                    ->modalDescription(static fn (): string => self::automatic()
                        ? langText('admin.publish.rollBack.descriptionAuto')
                        : langText('admin.publish.rollBack.descriptionManual'))
                    ->modalSubmitActionLabel(langText('admin.publish.rollBack.submit'))
                    ->visible(fn (Publish $record): bool => $this->canRollBackTo($record))
                    ->action(static fn (Publish $record, self $livewire) => self::rollBack($record, $livewire)),
            ])
            ->paginated([10, 25]);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label(langText('admin.publish.publish.label'))
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->requiresConfirmation()
                ->modalHeading(langText('admin.publish.publish.heading'))
                ->modalDescription(static fn (): string => langText('admin.publish.publish.description', format: ['duration' => langText(CmsSettings::buildTrigger()->durationTextKey())]))
                ->schema(static fn (): array => self::siteChoice())
                ->visible(static fn (): bool => ! self::automatic() && CmsAdmin::sites()->isNotEmpty())
                ->action(static fn (array $data) => self::publishChosen($data)),
            // DEPLOY_SCHEME=auto publishes every change; an administrator rebuilds a site by hand to recover.
            Action::make('rebuild')
                ->label(langText('admin.publish.rebuild.label'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading(langText('admin.publish.rebuild.heading'))
                ->modalDescription(langText('admin.publish.rebuild.description'))
                ->schema(static fn (): array => self::siteChoice())
                ->visible(static fn (): bool => self::automatic() && CmsAdmin::isAdministrator() && CmsAdmin::sites()->isNotEmpty())
                ->action(static fn (array $data) => self::publishChosen($data)),
            Action::make('publishAll')
                ->label(langText('admin.publish.publishAll.label'))
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(langText('admin.publish.publishAll.description'))
                ->visible(static fn (): bool => ! self::automatic() && CmsAdmin::isScoped() && CmsAdmin::isAdministrator() && Site::query()->count() > 1)
                ->action(static fn () => self::publish(Site::query()->orderBy('name')->get())),
            // After a rollback automatic publishing waits for an administrator (ADR-0010 Decision 7, owner's decision 2026-12-08).
            Action::make('resumePublishing')
                ->label(langText('admin.publish.resume.label'))
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading(langText('admin.publish.resume.heading'))
                ->modalDescription(langText('admin.publish.resume.description'))
                ->schema(static fn (): array => self::pausedChoice())
                ->visible(static fn (): bool => self::automatic() && CmsAdmin::isAdministrator() && self::pausedSites()->isNotEmpty())
                ->action(static fn (array $data, self $livewire) => self::resume($data, $livewire)),
        ];
    }

    private static function automatic(): bool
    {
        return CmsSettings::deployScheme() === DeployScheme::Auto;
    }

    private static function rollBack(Publish $record, self $livewire): void
    {
        $user = auth()->user();
        $site = $record->site;

        if ( ! $user instanceof User || $record->release === null) {
            return;
        }

        try {
            CommandBus::dispatch(new RollBackSiteCommand($user, $site->id, $record->release));
        } catch (RollbackRefused $refused) {
            // The publisher's own text goes to the history and, when unexpected, the log; the admin gets the reason.
            if ($refused->reason === RollbackRefusal::Failed || $refused->reason === RollbackRefusal::Unknown) {
                report($refused);
            }

            Notification::make()->danger()->title(langText('admin.publish.rollBack.refusedTitle', format: ['site' => $site->name]))->body(match ($refused->reason) {
                RollbackRefusal::Busy => langText('admin.publish.rollBack.refusedBusy'),
                RollbackRefusal::UnknownRelease => langText('admin.publish.rollBack.refusedUnknownRelease', format: ['release' => $record->release]),
                RollbackRefusal::Unsupported => $refused->detail === null ? langText('admin.publish.rollBack.refusedFailed') : MessageText::render($refused->detail),
                RollbackRefusal::Failed => langText('admin.publish.rollBack.refusedFailed'),
                RollbackRefusal::Unknown => langText('admin.publish.rollBack.refusedUnknown'),
            })->persistent()->send();

            return;
        }

        Notification::make()->success()->title(langText('admin.publish.rollBack.doneTitle', format: ['site' => $site->name, 'release' => $record->release]))
            ->body(self::automatic() ? langText('admin.publish.rollBack.doneBodyAuto') : langText('admin.publish.rollBack.doneBodyManual'))
            ->send();
        // The status, the notice and Resume publishing change with it: the page is loaded again.
        $livewire->redirect(self::getUrl());
    }

    /** @return Collection<int, Site> the sites in view whose automatic publishing a rollback paused */
    private static function pausedSites(): Collection
    {
        $publishes = app(CurrentPublish::class);

        return CmsAdmin::sites()->filter(static fn (Site $site): bool => $publishes->autoPublishPaused($site->id))->values()->toBase();
    }

    /**
     * The paused sites to resume, also when there is one: the dialog confirms these sites, and only they are resumed, even if
     * another site is paused by the time it is confirmed.
     *
     * @return list<CheckboxList>
     */
    private static function pausedChoice(): array
    {
        $paused = self::pausedSites();

        return [
            CheckboxList::make('sites')
                ->label(langText('admin.common.sites'))
                ->options($paused->mapWithKeys(static fn (Site $site): array => [$site->id => $site->name])->all())
                ->default($paused->map(static fn (Site $site): int => $site->id)->all())
                ->required()
                ->bulkToggleable(),
        ];
    }

    /** @param  array<array-key, mixed>  $data */
    private static function resume(array $data, self $livewire): void
    {
        $user = auth()->user();

        if ( ! $user instanceof User) {
            return;
        }

        $chosen = is_array($data['sites'] ?? null) ? array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $data['sites']) : [];
        $sites = self::pausedSites()->filter(static fn (Site $site): bool => in_array($site->id, $chosen, true));

        foreach ($sites as $site) {
            CommandBus::dispatch(new ResumeAutoPublishCommand($user, $site->id));
        }

        self::publish($sites);
        $livewire->redirect(self::getUrl());
    }

    /** @return list<CheckboxList> the sites to publish, when there is more than one in view */
    private static function siteChoice(): array
    {
        return CmsAdmin::sites()->count() > 1 ? [
            CheckboxList::make('sites')
                ->label(langText('admin.common.sites'))
                ->options(CmsAdmin::siteOptions())
                ->default(CmsAdmin::sites()->filter(static fn (Site $site): bool => self::overview($site->id)->hasUnpublishedChanges)->modelKeys())
                ->required()
                ->bulkToggleable(),
        ] : [];
    }

    /** @param  array<array-key, mixed>  $data */
    private static function publishChosen(array $data): void
    {
        $chosen = is_array($data['sites'] ?? null)
            ? array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $data['sites'])
            : CmsAdmin::sites()->modelKeys();

        self::publish(CmsAdmin::sites()->filter(static fn (Site $site): bool => in_array($site->id, $chosen, true)));
    }

    /** @param  iterable<Site>  $sites */
    private static function publish(iterable $sites): void
    {
        $user = auth()->user();

        if ( ! $user instanceof User) {
            return;
        }

        foreach ($sites as $site) {
            try {
                $outcome = CommandBus::dispatch(new StartPublishCommand($user, $site->id));
            } catch (PublishBlocked $blocked) {
                Notification::make()->danger()->title(langText('admin.publish.publishing.blockedTitle', format: ['site' => $site->name]))->body(MessageText::lines($blocked->problems))->persistent()->send();

                continue;
            }

            $outcome->status === PublishStatus::Failed
                ? Notification::make()->danger()->title(langText('admin.publish.publishing.notStartedTitle', format: ['site' => $site->name]))->body($outcome->message)->send()
                : Notification::make()->success()->title(langText('admin.publish.publishing.startedTitle', format: ['site' => $site->name]))->send();
        }
    }

    private static function triggerLabel(PublishTrigger $trigger): string
    {
        return match ($trigger) {
            PublishTrigger::Auto => langText('admin.publish.trigger.auto'),
            PublishTrigger::Manual => langText('admin.publish.trigger.manual'),
            PublishTrigger::Start => langText('admin.publish.trigger.start'),
            PublishTrigger::Rollback => langText('admin.publish.trigger.rollback'),
        };
    }

    private static function changeLine(PageChange $change): string
    {
        $what = match (true) {
            $change->deleted => langText('admin.publish.change.deleted'),
            $change->created => langText('admin.publish.change.created'),
            default => langText('admin.publish.change.edited'),
        };
        $revisions = langText('admin.publish.change.revisions.one', 'admin.publish.change.revisions.plural', $change->revisions, ['count' => $change->revisions]);
        $sources = implode(', ', array_map(static fn (RevisionSource $source): string => langText($source->textKey()), $change->sources));
        $by = match (true) {
            $change->sources === [] => langText('admin.publish.change.byNone'),
            $change->lastAuthor === null => langText('admin.publish.change.bySources', format: ['sources' => $sources, 'revisions' => $revisions]),
            default => langText('admin.publish.change.bySourcesAuthor', format: ['sources' => $sources, 'author' => $change->lastAuthor, 'revisions' => $revisions]),
        };
        $format = ['title' => $change->title, 'slug' => $change->slug, 'what' => $what, 'by' => $by];

        return $change->changedAt === null
            ? langText('admin.publish.change.line', format: $format)
            : langText('admin.publish.change.lineAt', format: $format + ['date' => $change->changedAt->format('Y-m-d H:i')]);
    }

    private static function overview(int $siteId, bool $withProblems = false): PublishOverview
    {
        return QueryBus::execute(new GetPublishOverviewQuery($siteId, $withProblems));
    }

    private static function rollbackCallout(int $siteId): ?Callout
    {
        $site = Site::query()->find($siteId);
        $notice = $site === null ? null : RollbackNotice::of($site);

        return $notice === null ? null : Callout::make($notice['heading'])->description($notice['description'])->danger();
    }

    private static function pendingLine(PendingRevision $revision): string
    {
        $format = ['title' => $revision->pageTitle, 'slug' => $revision->slug, 'changes' => implode(', ', array_map(langText(...), $revision->changes)), 'author' => $revision->author ?? '', 'date' => $revision->proposedAt?->format('Y-m-d H:i') ?? ''];

        return match (true) {
            $revision->author !== null && $revision->proposedAt !== null => langText('admin.publish.pending.lineByAt', format: $format),
            $revision->author !== null => langText('admin.publish.pending.lineBy', format: $format),
            $revision->proposedAt !== null => langText('admin.publish.pending.lineAt', format: $format),
            default => langText('admin.publish.pending.line', format: $format),
        };
    }

    /** A successful build of a publisher-built site, with a release the site does not serve now; for administrators. */
    private function canRollBackTo(Publish $record): bool
    {
        return CmsSettings::buildTrigger() === BuildTriggerKind::Publisher
            && CmsAdmin::isAdministrator()
            && $record->status === PublishStatus::Success
            && $record->trigger !== PublishTrigger::Rollback
            && $record->release !== null
            && $record->release !== $this->liveRelease($record->site_id);
    }

    /** Read once per site and request (each row of the history asks); not a Livewire property, so it is never stale. */
    private function liveRelease(int $siteId): ?string
    {
        if ( ! array_key_exists($siteId, $this->liveReleases)) {
            $this->liveReleases[$siteId] = app(CurrentPublish::class)->live($siteId)?->release;
        }

        return $this->liveReleases[$siteId];
    }

    private function siteSection(PublishOverview $overview, bool $named): Section
    {
        /** @var list<PageChange> $changes */
        $changes = QueryBus::execute(new GetChangesSincePublishQuery($overview->siteId));

        return Section::make($named ? $overview->siteName : langText('admin.publish.section.status'))
            ->description(langText('admin.publish.section.description'))
            ->schema([
                ...array_filter([self::rollbackCallout($overview->siteId)]),
                $this->statusText($overview),
                Text::make($overview->hasUnpublishedChanges ? langText('admin.publish.section.unpublishedChanges') : langText('admin.publish.section.upToDate'))
                    ->color($overview->hasUnpublishedChanges ? 'warning' : 'success'),
                Text::make(langText('admin.publish.section.notConfigured', format: ['missing' => implode(', ', $overview->missingConfiguration)]))
                    ->color('danger')
                    ->visible($overview->missingConfiguration !== []),
                Text::make(langText('admin.publish.section.problemsHeading'))->color('danger')->visible($overview->problems !== []),
                ...array_map(static fn (Message $problem): Text => Text::make('• ' . MessageText::render($problem))->color('danger'), $overview->problems),
                Text::make(langText('admin.publish.section.changesHeading'))
                    ->visible($changes !== []),
                ...array_map(
                    static fn (PageChange $change): Text => Text::make(self::changeLine($change))
                        ->color(in_array(RevisionSource::Assistant, $change->sources, true) ? 'warning' : 'gray'),
                    array_slice($changes, 0, self::CHANGES_SHOWN),
                ),
                Text::make(langText('admin.publish.section.moreChanges', format: ['count' => count($changes) - self::CHANGES_SHOWN]))->visible(count($changes) > self::CHANGES_SHOWN),
            ]);
    }

    /** @param  list<PendingRevision>  $pending */
    private function pendingSection(array $pending): Section
    {
        return Section::make(langText('admin.publish.pending.heading'))
            ->description(langText('admin.publish.pending.description'))
            ->visible($pending !== [])
            ->schema(array_map(
                static fn (PendingRevision $revision): Text => Text::make(self::pendingLine($revision))->color('warning'),
                $pending,
            ));
    }

    /** Manual: who published last, or a publish running. Automatic: the site is live, publishing or failed (ADR-0010 D9). */
    private function statusText(PublishOverview $overview): Text
    {
        if ( ! self::automatic()) {
            return Text::make($this->statusLine($overview))->weight('bold');
        }

        $current = $overview->currentId === null ? null : Publish::query()->with('user')->find($overview->currentId);

        if ($current instanceof Publish) {
            $since = $current->started_at?->format('H:i:s') ?? '';

            return Text::make($current->user === null
                ? langText('admin.publish.status.publishing', format: ['time' => $since])
                : langText('admin.publish.status.publishingBy', format: ['name' => $current->user->name, 'time' => $since]))
                ->weight('bold')->color('info');
        }

        // The build that finished last decides what is live (a start build may be recorded after an older publish ended); a
        // rollback is no build, but a failure before it no longer says what is live.
        $latest = Publish::query()->where('site_id', $overview->siteId)->where('trigger', '!=', PublishTrigger::Rollback)->whereNotNull('finished_at')->latest('finished_at')->latest('id')->first();
        $publishes = app(CurrentPublish::class);
        $rollback = $publishes->rollback($overview->siteId);

        if ($latest instanceof Publish && $latest->status === PublishStatus::Failed && ($rollback === null || $latest->id > $rollback->id)) {
            return Text::make(langText('admin.publish.status.failed', format: ['message' => Str::limit((string) $latest->messageText(), 500)]))->weight('bold')->color('danger');
        }

        if ($rollback !== null) {
            return $rollback->status === PublishStatus::Success
                ? Text::make(langText('admin.publish.status.liveRolledBack', format: ['time' => $rollback->finished_at?->format('Y-m-d H:i') ?? '', 'release' => (string) $rollback->release]))->weight('bold')->color('warning')
                : Text::make(langText('admin.publish.status.rollbackUnknown', format: ['release' => (string) $rollback->release]))->weight('bold')->color('warning');
        }

        $live = $publishes->live($overview->siteId);

        return $live === null
            ? Text::make(langText('admin.publish.status.notPublished'))->weight('bold')
            : Text::make($live->release === null
                ? langText('admin.publish.status.live', format: ['time' => $live->finished_at?->format('Y-m-d H:i') ?? ''])
                : langText('admin.publish.status.liveRelease', format: ['time' => $live->finished_at?->format('Y-m-d H:i') ?? '', 'release' => $live->release]))->weight('bold')->color('success');
    }

    private function statusLine(PublishOverview $overview): string
    {
        if ($overview->currentId !== null) {
            return langText('admin.publish.status.running', format: ['time' => $overview->currentStartedAt?->format('Y-m-d H:i') ?? '']);
        }

        return $overview->lastPublishedAt === null
            ? langText('admin.publish.status.neverPublished')
            : langText('admin.publish.status.lastPublished', format: ['time' => $overview->lastPublishedAt->format('Y-m-d H:i'), 'user' => $overview->lastPublishedBy ?? '—']);
    }
}
