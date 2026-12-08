<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** How the author of a revision reads: "Jana Nováková", or "Jana Nováková via Claude" when an assistant wrote it for her. */
final class RevisionAuthor
{
    /**
     * @param  string|null  $user  name of the user; null for the system or a deleted user
     * @param  string|null  $assistant  name of the assistant the user connected, when the command was given one
     * @return Message|null the name, or the wording of an assistant's revision; null when neither a user nor an assistant is known
     */
    public static function label(?string $user, RevisionSource $source, ?string $assistant): ?Message
    {
        if ($source !== RevisionSource::Assistant) {
            return $user === null ? null : new Message('admin.labels.author.person', ['name' => $user]);
        }

        return new Message('admin.labels.author.viaAssistant', [
            'user' => $user ?? new Message('admin.labels.author.deletedUser'),
            'assistant' => $assistant === null || trim($assistant) === '' ? new Message('admin.labels.author.anAssistant') : $assistant,
        ]);
    }
}
