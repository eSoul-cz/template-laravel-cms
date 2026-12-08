<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Snapshot of a shared block after one write: its name and blocks, and who wrote it (null for the system or a deleted user).
 * History; never changes.
 *
 * @property int $id
 * @property int $shared_block_id
 * @property string $name
 * @property array<array-key, mixed>|null $blocks
 * @property int|null $user_id
 * @property Carbon|null $created_at
 * @property-read SharedBlock $sharedBlock
 * @property-read User|null $user
 */
#[Fillable(['shared_block_id', 'name', 'blocks', 'user_id'])]
class SharedBlockRevision extends Model
{
    public const null UPDATED_AT = null;

    /** @return BelongsTo<SharedBlock, $this> */
    public function sharedBlock(): BelongsTo
    {
        return $this->belongsTo(SharedBlock::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'blocks' => 'array',
        ];
    }
}
