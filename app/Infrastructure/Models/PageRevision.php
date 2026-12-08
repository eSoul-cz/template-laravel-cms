<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Cms\RevisionAuthor;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Localization\MessageText;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Snapshot of the content of a page after one write: who wrote it (`user_id`, null for the system or a deleted user),
 * through what (`source`) and, for an assistant, which one (`assistant`). An applied revision is history and never changes. A
 * pending revision is the proposal of an assistant for an existing page (one per page, replaced by the next proposal)
 * until a person accepts it (it becomes applied, `created_at` moves to that moment and `decided_by` is the person) or
 * rejects it (`decided_by` too). It is never written to `pages` and never read by the export.
 *
 * @property int $id
 * @property int $page_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property bool $noindex
 * @property string|null $og_image
 * @property array<array-key, mixed>|null $blocks
 * @property bool $is_published
 * @property int|null $user_id
 * @property string|null $assistant
 * @property int|null $decided_by
 * @property RevisionSource $source
 * @property RevisionStatus $status
 * @property Carbon|null $created_at when the revision took its current state
 * @property-read Page $page
 * @property-read User|null $user
 * @property-read User|null $decidedBy
 */
#[Fillable(['page_id', 'title', 'slug', 'description', 'noindex', 'og_image', 'blocks', 'is_published', 'user_id', 'assistant', 'decided_by', 'source', 'status'])]
class PageRevision extends Model
{
    public const null UPDATED_AT = null;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'applied'];

    /** @return BelongsTo<Page, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** "<user>", or "<user> via <assistant>" for an assistant; null for the system. */
    public function authorLabel(): ?string
    {
        $author = RevisionAuthor::label($this->user?->name, $this->source, $this->assistant);

        return $author === null ? null : MessageText::render($author);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'noindex' => 'boolean',
            'blocks' => 'array',
            'is_published' => 'boolean',
            'source' => RevisionSource::class,
            'status' => RevisionStatus::class,
        ];
    }
}
