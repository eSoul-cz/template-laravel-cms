<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** How the author of a revision reads: "Jana Nováková", or "Jana Nováková via Claude" when an assistant wrote it for her. */
final class RevisionAuthor
{
    /**
     * @param  string|null  $user  name of the user; null for the system or a deleted user
     * @param  string|null  $assistant  name of the assistant the user connected, when the command was given one
     * @return string|null null when neither a user nor an assistant is known
     */
    public static function label(?string $user, RevisionSource $source, ?string $assistant): ?string
    {
        if ($source !== RevisionSource::Assistant) {
            return $user;
        }

        $via = $assistant === null || trim($assistant) === '' ? 'an assistant' : $assistant;

        return ($user ?? 'a deleted user') . ' via ' . $via;
    }
}
