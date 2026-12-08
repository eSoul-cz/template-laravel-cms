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
use App\Infrastructure\Localization\MessageText;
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
            ->label(langText('admin.revisions.review.label'))
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->modalHeading(static fn (PageRevision $record): string => langText('admin.revisions.review.heading', format: ['title' => $record->page->title]))
            ->modalDescription(static fn (PageRevision $record): string => langText('admin.revisions.review.description', format: ['author' => $record->authorLabel() ?? langText('admin.revisions.review.unknownAuthor')]))
            ->modalContent(static fn (PageRevision $record): View => view('filament.cms.revision-diff', [
                'changes' => PageRevisionDiff::between($record->page->only(PageRevisions::PROPOSABLE), $record->only(PageRevisions::PROPOSABLE)),
            ]))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(langText('admin.revisions.review.close'));
    }

    /** @param  bool  $toPage  open the edit form of the page afterwards, which still holds the content from before */
    public static function accept(bool $toPage): Action
    {
        return AcceptRevisionAction::make('accept')
            ->label(langText('admin.revisions.accept.label'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading(langText('admin.revisions.accept.heading'))
            ->modalDescription(langText('admin.revisions.accept.description'))
            ->action(static function (PageRevision $record, Component $livewire, array $arguments) use ($toPage): void {
                $user = auth()->user();

                if ( ! $user instanceof User) {
                    return;
                }

                try {
                    CommandBus::dispatch(new ApprovePageRevisionCommand($record->id, $user, is_string($arguments['contentHash'] ?? null) ? $arguments['contentHash'] : ''));
                } catch (InvalidPageContent $invalid) {
                    Notification::make()->danger()->title(langText('admin.revisions.accept.invalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

                    return;
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title(langText('admin.revisions.accept.blocked'))->body(MessageText::render($blocked->problem))->persistent()->send();

                    return;
                }

                Notification::make()->success()->title(langText('admin.revisions.accept.done'))->send();

                if ($toPage) {
                    $livewire->redirect(PageResource::getUrl('edit', ['record' => $record->page_id]));
                }
            });
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label(langText('admin.revisions.reject.label'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->visible(static fn (PageRevision $record): bool => $record->status === RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading(langText('admin.revisions.reject.heading'))
            ->modalDescription(langText('admin.revisions.reject.description'))
            ->action(static function (PageRevision $record): void {
                $user = auth()->user();

                if ( ! $user instanceof User) {
                    return;
                }

                try {
                    CommandBus::dispatch(new RejectPageRevisionCommand($record->id, $user));
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title(langText('admin.revisions.reject.blocked'))->body(MessageText::render($blocked->problem))->persistent()->send();

                    return;
                }

                Notification::make()->success()->title(langText('admin.revisions.reject.done'))->send();
            });
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->label(langText('admin.revisions.restore.label'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(static fn (PageRevision $record): bool => $record->status !== RevisionStatus::Pending)
            ->requiresConfirmation()
            ->modalHeading(langText('admin.revisions.restore.heading'))
            ->modalDescription(langText('admin.revisions.restore.description'))
            ->action(static function (PageRevision $record, Component $livewire): void {
                $user = auth()->user();

                try {
                    CommandBus::dispatch(new RestorePageRevisionCommand($record->id, RevisionSource::Admin, $user instanceof User ? $user : null));
                } catch (InvalidPageContent $invalid) {
                    Notification::make()->danger()->title(langText('admin.revisions.restore.invalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

                    return;
                } catch (PageRevisionNotRestorable $blocked) {
                    Notification::make()->danger()->title(langText('admin.revisions.restore.blocked'))->body(MessageText::render($blocked->problem))->persistent()->send();

                    return;
                }

                Notification::make()->success()->title(langText('admin.revisions.restore.done'))->send();
                // Reload the edit form, which still holds the content from before the restore.
                $livewire->redirect(PageResource::getUrl('edit', ['record' => $record->page_id]));
            });
    }
}
