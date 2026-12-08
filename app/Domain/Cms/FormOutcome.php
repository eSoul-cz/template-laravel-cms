<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * How a form submission ended. `code` is what the frontend sees (`?form=<code>` and the JSON `code`); the
 * human messages are in `lang/<language>/forms.php` (`outcomes.<code>`), in the language of the visitor's page.
 */
enum FormOutcome: string
{
    case Sent = 'sent';
    case Invalid = 'invalid';
    case OriginForbidden = 'origin_forbidden';
    case RateLimited = 'rate_limited';
    case CaptchaMissing = 'captcha_missing';
    case CaptchaFailed = 'captcha_failed';
    case CaptchaUnavailable = 'captcha_unavailable';
    /** The server is not set up to accept forms safely (no reCAPTCHA secret in production). */
    case Unavailable = 'unavailable';
    /** Neither the database, nor the e-mail, nor the last-resort file took the submission. */
    case Failed = 'failed';

    public function isSent(): bool
    {
        return $this === self::Sent;
    }
}
