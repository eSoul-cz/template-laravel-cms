<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\PublishFinished;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\PublishStatus;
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
                Notification::make()->success()->title("{$publish->site->name} is live")->body($publish->release === null ? null : "Release {$publish->release}."),
                $this->editor($publish->user),
            );

            return;
        }

        $this->send(
            Notification::make()->danger()->title("Publishing {$publish->site->name} failed")
                ->body(trim('The previous version stays live. ' . $this->tail((string) $publish->message))),
            $this->editorAndAdministrators($publish->user),
        );
    }

    /** @param  list<string>  $problems */
    public function notPublished(Site $site, ?User $editor, array $problems): void
    {
        $this->send(
            Notification::make()->warning()->title("{$site->name} was not published")
                ->body("The change is saved, the site stays on its last release until the content can be published:\n" . implode("\n", $problems)),
            $this->editor($editor),
        );
    }

    public function failedToStart(Site $site, ?User $editor, ?string $message): void
    {
        $this->send(
            Notification::make()->danger()->title("Publishing {$site->name} failed")
                ->body(trim('The publisher did not accept the publish after several tries; the previous version stays live. ' . $message)),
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
