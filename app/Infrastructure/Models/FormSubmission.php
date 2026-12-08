<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Cms\FormMailStatus;
use Database\Factories\FormSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A form submission kept as the backup of the notification e-mail. Personal data: delete it after the
 * retention period of the project (docs/forms.md).
 *
 * @property int $id
 * @property int|null $site_id null when the site was deleted
 * @property string|null $locale the language of the page the visitor posted from, when the frontend sent it
 * @property string $form
 * @property string $name
 * @property string $email
 * @property string $message
 * @property string $client_hash HMAC-SHA256 of the client address, never the address
 * @property string|null $recaptcha_score
 * @property FormMailStatus $mail_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Site|null $site
 */
#[Fillable(['site_id', 'locale', 'form', 'name', 'email', 'message', 'client_hash', 'recaptcha_score', 'mail_status'])]
#[UseFactory(FormSubmissionFactory::class)]
class FormSubmission extends Model
{
    /** @use HasFactory<FormSubmissionFactory> */
    use HasFactory;

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recaptcha_score' => 'decimal:2',
            'mail_status' => FormMailStatus::class,
        ];
    }
}
