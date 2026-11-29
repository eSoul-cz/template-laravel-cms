<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages;

use App\Domain\Cms\Diff\PageRevisionDiff;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\PageRevisions;
use App\Domain\CQRS\Command\Cms\ApprovePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\RejectPageRevisionCommand;
use App\Domain\CQRS\Command\Cms\RestorePageRevisionCommand;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** The actions on a revision, shared by the page history and the list of pending changes: see the changes, accept, reject, restore. */
final class RevisionActions
{
    /** Shows what accepting the proposal would change on the page. */
    public static function review(): Action
    {
        return Action::make('review')
            ->label('See changes')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->modalHeading(static fn (PageRevision $record): string => "Proposed changes of \"{$record->page->title}\"")
            ->modalDescription(static fn (PageRevision $record): string => 'Proposed by ' . ($record->authorLabel() ?? 'an unknown author') . '. Lines with - are on the page now, lines with + would replace them.')
            ->modalContent(static fn (PageRevision $record): View => view('filament.cms.revision-diff', [
                'changes' => PageRevisionDiff::between($record->page->only(PageRevisions::PROPOSABLE), $record->only(PageRevisions::PROPOSABLE)),
            ]))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** @param  bool  $toPage  open the edit form of the page afterwards, which still holds the content from before */
    public static function accept(bool $toPage): Action
    {
        return AcceptRevisionAction::make('accept')
            ->label('Accept')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading('Accept this proposal?')
            ->modalDescription('The page gets the proposed title, slug, description and content, replacing the current ones (they stay in the history). The live site changes after the next publish.')
            ->action(static function (PageRevision $record, Component $livewire, array $arguments) use ($toPage): void {
                $user = auth()->user();

                if ( ! $user instanceof User) {
                    return;
                }

                try {
                    CommandBus::dispatch(new ApprovePageRevisionCommand($record->id, $user, is_string($arguments['contentHash'] ?? null) ? $arguments['contentHash'] : ''));
                } catch (InvalidPageContent $invalid) {
                    Notification::make()->danger()->title('This proposal is not valid any more')->body(implode("\n", $invalid->problems))->persistent()->send();

                    return;
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title('This proposal cannot be accepted')->body($blocked->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('The proposal was accepted')->send();

                if ($toPage) {
                    $livewire->redirect(PageResource::getUrl('edit', ['record' => $record->page_id]));
                }
            });
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading('Reject this proposal?')
            ->modalDescription('The page stays as it is. The proposal remains in the history as rejected.')
            ->action(static function (PageRevision $record): void {
                $user = auth()->user();

                if ( ! $user instanceof User) {
                    return;
                }

                try {
                    CommandBus::dispatch(new RejectPageRevisionCommand($record->id, $user));
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title('This proposal cannot be rejected')->body($blocked->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('The proposal was rejected')->send();
            });
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->label('Restore')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(static fn (PageRevision $record): bool => $record->status !== RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading('Restore this revision?')
            ->modalDescription('The page gets the content of this revision. The current content stays in the history.')
            ->action(static function (PageRevision $record, Component $livewire): void {
                $user = auth()->user();

                try {
                    CommandBus::dispatch(new RestorePageRevisionCommand($record->id, RevisionSource::Admin, $user instanceof User ? $user : null));
                } catch (InvalidPageContent $invalid) {
                    Notification::make()->danger()->title('This revision no longer fits the block catalogue')->body(implode("\n", $invalid->problems))->persistent()->send();

                    return;
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title('This revision cannot be restored')->body($blocked->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('The revision was restored')->send();
                // Reload the edit form, which still holds the content from before the restore.
                $livewire->redirect(PageResource::getUrl('edit', ['record' => $record->page_id]));
            });
    }
}
