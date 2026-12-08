<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\PublishFinished;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\Message;
use App\Domain\Cms\PublishStatus;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The admin's database notifications of automatic publishing (ADR-0010 Decision 9): "Live" or "Failed" when a build reports,
 * and why a change was not published. A failure reaches the editor and the administrators.
 */
final readonly class PublishNotifications
{
    /** The callback of a publish arrived; only with `DEPLOY_SCHEME=auto`, where nobody waits on the Publish page. */
    public function handle(PublishFinished $event): void
    {
        $publish = Publish::query()->with(['site', 'user'])->find($event->publishId);

        if ( ! $publish instanceof Publish || CmsSettings::deployScheme() !== DeployScheme::Auto) {
            return;
        }

        if ($publish->status === PublishStatus::Success) {
            $this->send(
                Notification::make()->success()->title(langText('admin.publish.notification.liveTitle', format: ['site' => $publish->site->name]))->body($publish->release === null ? null : langText('admin.publish.notification.liveBody', format: ['release' => $publish->release])),
                $this->editor($publish->user),
            );

            return;
        }

        $this->send(
            Notification::make()->danger()->title(langText('admin.publish.notification.failedTitle', format: ['site' => $publish->site->name]))
                ->body(trim(langText('admin.publish.notification.failedBody', format: ['reason' => $this->tail((string) $publish->messageText())]))),
            $this->editorAndAdministrators($publish->user),
        );
    }

    /** @param  list<Message>  $problems */
    public function notPublished(Site $site, ?User $editor, array $problems): void
    {
        $this->send(
            Notification::make()->warning()->title(langText('admin.publish.notification.notPublishedTitle', format: ['site' => $site->name]))
                ->body(langText('admin.publish.notification.notPublishedBody', format: ['problems' => MessageText::lines($problems)])),
            $this->editor($editor),
        );
    }

    public function failedToStart(Site $site, ?User $editor, ?string $message): void
    {
        $this->send(
            Notification::make()->danger()->title(langText('admin.publish.notification.failedTitle', format: ['site' => $site->name]))
                ->body(trim(langText('admin.publish.notification.startFailedBody', format: ['message' => $message ?? '']))),
            $this->editorAndAdministrators($editor),
        );
    }

    /** The end of a build's message: the reason of a failure is at the end of its log. */
    private function tail(string $message, int $length = 500): string
    {
        return Str::length($message) > $length ? '…' . Str::substr($message, -$length) : $message;
    }

    /** @return Collection<int, User> */
    private function editor(?User $editor): Collection
    {
        return new Collection($editor === null ? [] : [$editor]);
    }

    /** @return Collection<int, User> */
    private function editorAndAdministrators(?User $editor): Collection
    {
        return User::query()->where('is_admin', true)->get()->toBase()->push(...($editor === null ? [] : [$editor]))->unique('id')->values();
    }

    /** @param  Collection<int, User>  $users */
    private function send(Notification $notification, Collection $users): void
    {
        if ($users->isNotEmpty()) {
            $notification->sendToDatabase($users);
        }
    }
}
