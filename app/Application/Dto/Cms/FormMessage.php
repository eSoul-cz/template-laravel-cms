<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

/** What a visitor wrote in a form, on which site and in which language of it (null when not known). */
final readonly class FormMessage
{
    public function __construct(
        public string $form,
        public string $name,
        public string $email,
        public string $message,
        public ?int $siteId = null,
        public ?string $locale = null,
    ) {}
}
