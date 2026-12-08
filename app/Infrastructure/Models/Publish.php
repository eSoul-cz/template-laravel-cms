<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Cms\Message;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Localization\MessageText;
use Database\Factories\PublishFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One build of a site: started from the admin, or reported by the site's build.
 *
 * @property int $id
 * @property int $site_id
 * @property int|null $user_id
 * @property PublishStatus $status
 * @property PublishTrigger $trigger
 * @property string|null $content_hash
 * @property string|null $build_ref the publisher's address of the publish, or the Jenkins queue item
 * @property string|null $build_url the Jenkins build; null with the publisher
 * @property string|null $release the release the publisher installed (`r<UTC timestamp>-<short sha>`); of a rollback, the release it switched to
 * @property string|null $previous_release of a rollback, the release the site left
 * @property string|null $message the output text of the publisher or of the build; what the domain says about the publish is `message_key`
 * @property string|null $message_key catalog key of what the domain wrote about the publish (a rollback, a timeout), with `message_values`
 * @property array<string, mixed>|null $message_values
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property-read User|null $user
 * @property-read Site $site
 */
#[Fillable(['site_id', 'user_id', 'status', 'trigger', 'content_hash', 'build_ref', 'build_url', 'release', 'previous_release', 'message', 'message_key', 'message_values', 'started_at', 'finished_at'])]
#[UseFactory(PublishFactory::class)]
class Publish extends Model
{
    /** @use HasFactory<PublishFactory> */
    use HasFactory;

    /**
     * The columns that hold what the domain wrote about a publish; `message` keeps the output text of the publisher.
     *
     * @return array{message_key: string|null, message_values: array<string, mixed>|null}
     */
    public static function noteColumns(?Message $note): array
    {
        return [
            'message_key' => $note?->key,
            'message_values' => $note === null || $note->values === [] ? null : $note->toArray()['values'],
        ];
    }

    /** What the domain wrote about the publish, or null when the message is the publisher's own. */
    public function note(): ?Message
    {
        return $this->message_key === null ? null : Message::fromArray(['key' => $this->message_key, 'values' => $this->message_values ?? []]);
    }

    /** The message in the language of the reader: the domain's note when there is one, else the publisher's own text. */
    public function messageText(): ?string
    {
        $note = $this->note();

        return $note === null ? $this->message : MessageText::render($note);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => PublishStatus::class,
            'trigger' => PublishTrigger::class,
            'message_values' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
