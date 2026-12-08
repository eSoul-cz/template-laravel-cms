<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Pages;

use App\Application\Cms\CmsSettings;
use App\Application\Dto\Cms\PageChange;
use App\Application\Dto\Cms\PendingRevision;
use App\Application\Dto\Cms\PublishOverview;
use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\DeployScheme;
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

    protected static ?string $navigationLabel = 'Publish';

    protected static ?string $title = 'Publish';

    /** @var array<int, string|null> site id => the release it serves, for this request ({@see self::liveRelease()}) */
    private array $liveReleases = [];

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

    public function content(Schema $schema): Schema
    {
        $sites = CmsAdmin::sites();

        if ($sites->isEmpty()) {
            return $schema->components([
                Text::make('There is no site yet: create one with `php artisan cms:site:create <key>`.')->color('warning'),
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
            ->heading('History')
            ->query(CmsAdmin::scopeBySiteId(Publish::query())->with(['user', 'site'])->latest('id'))
            ->poll('10s')
            ->columns([
                TextColumn::make('site.name')->label('Site')->visible(static fn (): bool => CmsAdmin::sites()->count() > 1),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(static fn (PublishStatus $state): string => $state->label())
                    ->color(static fn (PublishStatus $state): string => $state->color()),
                TextColumn::make('trigger')
                    ->badge()
                    ->formatStateUsing(static fn (PublishTrigger $state): string => $state->value)
                    ->color(static fn (PublishTrigger $state): string => $state->color()),
                TextColumn::make('user.name')->label('User')->placeholder('—'),
                TextColumn::make('started_at')->dateTime('Y-m-d H:i'),
                TextColumn::make('finished_at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextColumn::make('release')
                    ->label('Release')
                    ->placeholder('—')
                    ->visible(static fn (): bool => CmsSettings::buildTrigger() === BuildTriggerKind::Publisher),
                TextColumn::make('build_url')
                    ->label('Build')
                    ->formatStateUsing(static fn (): string => 'Jenkins')
                    ->url(static fn (Publish $record): ?string => $record->build_url, shouldOpenInNewTab: true)
                    ->placeholder('—')
                    ->visible(static fn (): bool => CmsSettings::buildTrigger() === BuildTriggerKind::Jenkins),
                TextColumn::make('message')->limit(80)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('site_id')
                    ->label('Site')
                    ->options(static fn (): array => CmsAdmin::siteOptions())
                    ->visible(static fn (): bool => CmsAdmin::sites()->count() > 1),
            ])
            ->recordActions([
                Action::make('refreshStatus')
                    ->label('Refresh status')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(static fn (Publish $record): bool => ! $record->status->isFinished())
                    ->action(static function (Publish $record): void {
                        try {
                            CommandBus::dispatch(new RefreshPublishCommand($record->id));
                        } catch (Throwable $exception) {
                            // The technical text goes to the log only; the admin gets a readable message.
                            report($exception);
                            Notification::make()->danger()->title('The build status could not be read')->body('See the application log for details.')->persistent()->send();
                        }
                    }),
                Action::make('markFailed')
                    ->label('Mark as failed')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Use this when the build is stuck. A late result of the build is still recorded.')
                    ->visible(static fn (Publish $record): bool => ! $record->status->isFinished())
                    ->action(static function (Publish $record): void {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            CommandBus::dispatch(new MarkPublishFailedCommand($record->id, $user));
                            Notification::make()->success()->title('The publish was marked as failed')->send();
                        }
                    }),
                // ADR-0010 Decision 7: an administrator switches the site back to a release it keeps (the publisher keeps three).
                Action::make('rollBack')
                    ->label('Roll back')
                    ->tooltip('Roll the site back to this release')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(static fn (Publish $record): string => "Roll {$record->site->name} back to {$record->release}?")
                    ->modalDescription(static fn (): string => self::automatic()
                        ? 'The site serves this release again at once. Automatic publishing then pauses: saved changes wait until an administrator resumes publishing.'
                        : 'The site serves this release again at once, until the next publish replaces it with the current content.')
                    ->modalSubmitActionLabel('Roll back')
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
                ->label('Publish')
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->requiresConfirmation()
                ->modalHeading('Publish the site?')
                ->modalDescription(static fn (): string => 'The static site is rebuilt from the saved content and deployed. This takes ' . CmsSettings::buildTrigger()->duration() . '.')
                ->schema(static fn (): array => self::siteChoice())
                ->visible(static fn (): bool => ! self::automatic() && CmsAdmin::sites()->isNotEmpty())
                ->action(static fn (array $data) => self::publishChosen($data)),
            // DEPLOY_SCHEME=auto publishes every change; an administrator rebuilds a site by hand to recover.
            Action::make('rebuild')
                ->label('Rebuild now')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Rebuild the site now?')
                ->modalDescription('Changes publish themselves. This rebuilds the site from its current content, for example after a failed build.')
                ->schema(static fn (): array => self::siteChoice())
                ->visible(static fn (): bool => self::automatic() && CmsAdmin::isAdministrator() && CmsAdmin::sites()->isNotEmpty())
                ->action(static fn (array $data) => self::publishChosen($data)),
            Action::make('publishAll')
                ->label('Publish all sites')
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Every site is rebuilt from its saved content and deployed.')
                ->visible(static fn (): bool => ! self::automatic() && CmsAdmin::isScoped() && CmsAdmin::isAdministrator() && Site::query()->count() > 1)
                ->action(static fn () => self::publish(Site::query()->orderBy('name')->get())),
            // After a rollback automatic publishing waits for an administrator (ADR-0010 Decision 7, owner's decision 2026-12-08).
            Action::make('resumePublishing')
                ->label('Resume publishing')
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Resume automatic publishing?')
                ->modalDescription('The site is published from its current content, which replaces the rolled back release, and saved changes publish themselves again.')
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

            Notification::make()->danger()->title("{$site->name} was not rolled back")->body(match ($refused->reason) {
                RollbackRefusal::Busy => 'A build is running or a publish is waiting to be built, and it would replace the rollback at once. Try again when it has finished.',
                RollbackRefusal::UnknownRelease => "The site no longer has release {$record->release}: the publisher keeps the last three releases.",
                RollbackRefusal::Unsupported => $refused->getMessage(),
                RollbackRefusal::Failed => 'The publisher could not switch the release. See the application log for details.',
                RollbackRefusal::Unknown => 'The publisher did not answer, and it is not known whether the site switched. Automatic publishing is paused: check the site, then resume publishing or roll back again.',
            })->persistent()->send();

            return;
        }

        Notification::make()->success()->title("{$site->name} serves {$record->release} again")
            ->body(self::automatic() ? 'Automatic publishing is paused until an administrator resumes it.' : 'The next publish replaces it with the current content.')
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
                ->label('Sites')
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
                ->label('Sites')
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
                Notification::make()->danger()->title("{$site->name} cannot be published")->body(implode("\n", $blocked->problems))->persistent()->send();

                continue;
            }

            $outcome->status === PublishStatus::Failed
                ? Notification::make()->danger()->title("The build of {$site->name} could not be started")->body($outcome->message)->send()
                : Notification::make()->success()->title("The publish of {$site->name} was started")->send();
        }
    }

    private static function changeLine(PageChange $change): string
    {
        $what = match (true) {
            $change->deleted => 'deleted',
            $change->created => 'created',
            default => 'edited',
        };
        $by = $change->sources === []
            ? 'no revision recorded'
            : implode(', ', array_map(static fn (RevisionSource $source): string => $source->label(), $change->sources))
                . ($change->lastAuthor === null ? '' : " ({$change->lastAuthor})")
                . ', ' . $change->revisions . ($change->revisions === 1 ? ' revision' : ' revisions');

        return "{$change->title} (/{$change->slug}): {$what} - {$by}" . ($change->changedAt === null ? '' : ', ' . $change->changedAt->format('Y-m-d H:i'));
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

        return Section::make($named ? $overview->siteName : 'Status')
            ->description('Builds the static site from the content saved here and deploys it. Until then visitors see the previous version.')
            ->schema([
                ...array_filter([self::rollbackCallout($overview->siteId)]),
                $this->statusText($overview),
                Text::make($overview->hasUnpublishedChanges ? 'There are unpublished changes.' : 'The site is up to date.')
                    ->color($overview->hasUnpublishedChanges ? 'warning' : 'success'),
                Text::make('The site is not configured, set ' . implode(', ', $overview->missingConfiguration) . '.')
                    ->color('danger')
                    ->visible($overview->missingConfiguration !== []),
                Text::make('The content cannot be published yet:')->color('danger')->visible($overview->problems !== []),
                ...array_map(static fn (string $problem): Text => Text::make("• {$problem}")->color('danger'), $overview->problems),
                Text::make('Changes since the last publish (pages whose accepted changes came after it started; look at what an assistant changed before publishing):')
                    ->visible($changes !== []),
                ...array_map(
                    static fn (PageChange $change): Text => Text::make(self::changeLine($change))
                        ->color(in_array(RevisionSource::Assistant, $change->sources, true) ? 'warning' : 'gray'),
                    array_slice($changes, 0, self::CHANGES_SHOWN),
                ),
                Text::make('… and ' . (count($changes) - self::CHANGES_SHOWN) . ' more pages.')->visible(count($changes) > self::CHANGES_SHOWN),
            ]);
    }

    /** @param  list<PendingRevision>  $pending */
    private function pendingSection(array $pending): Section
    {
        return Section::make('Pending changes')
            ->description('Changes an assistant proposed for existing pages. They are not on the site and not unpublished changes: accept or reject them under "Pending changes" in the menu.')
            ->visible($pending !== [])
            ->schema(array_map(
                static fn (PendingRevision $revision): Text => Text::make("{$revision->pageTitle} (/{$revision->slug}): " . implode(', ', $revision->changes) . ($revision->author === null ? '' : " - {$revision->author}") . ($revision->proposedAt === null ? '' : ', ' . $revision->proposedAt->format('Y-m-d H:i')))->color('warning'),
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
            return Text::make('Publishing' . ($current->user === null ? '' : ", the change of {$current->user->name}") . ', since ' . $current->started_at?->format('H:i:s') . '.')
                ->weight('bold')->color('info');
        }

        // The build that finished last decides what is live (a start build may be recorded after an older publish ended); a
        // rollback is no build, but a failure before it no longer says what is live.
        $latest = Publish::query()->where('site_id', $overview->siteId)->where('trigger', '!=', PublishTrigger::Rollback)->whereNotNull('finished_at')->latest('finished_at')->latest('id')->first();
        $publishes = app(CurrentPublish::class);
        $rollback = $publishes->rollback($overview->siteId);

        if ($latest instanceof Publish && $latest->status === PublishStatus::Failed && ($rollback === null || $latest->id > $rollback->id)) {
            return Text::make('Failed: ' . Str::limit((string) $latest->message, 500) . ' The previous version stays live.')->weight('bold')->color('danger');
        }

        if ($rollback !== null) {
            return $rollback->status === PublishStatus::Success
                ? Text::make('Live since ' . $rollback->finished_at?->format('Y-m-d H:i') . ", release {$rollback->release} (rolled back).")->weight('bold')->color('warning')
                : Text::make("Not known: a rollback to {$rollback->release} got no answer.")->weight('bold')->color('warning');
        }

        $live = $publishes->live($overview->siteId);

        return $live === null
            ? Text::make('Not published yet.')->weight('bold')
            : Text::make('Live since ' . $live->finished_at?->format('Y-m-d H:i') . ($live->release === null ? '' : ", release {$live->release}") . '.')->weight('bold')->color('success');
    }

    private function statusLine(PublishOverview $overview): string
    {
        if ($overview->currentId !== null) {
            return 'A publish is running since ' . $overview->currentStartedAt?->format('Y-m-d H:i') . '.';
        }

        return $overview->lastPublishedAt === null
            ? 'The site has not been published yet.'
            : 'Last published ' . $overview->lastPublishedAt->format('Y-m-d H:i') . ' by ' . ($overview->lastPublishedBy ?? '—') . '.';
    }
}
