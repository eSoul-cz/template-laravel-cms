<?php

declare(strict_types=1);

namespace App\Infrastructure\Localization;

use App\Domain\Cms\Message;

/** Renders the copy the domain names by key (a problem, a refusal, a word) in the language of the current request. */
final class MessageText
{
    /** The values that are Messages are rendered first, then the key with the values. */
    public static function render(Message $message): string
    {
        $values = [];

        foreach ($message->values as $name => $value) {
            $values[$name] = $value instanceof Message ? self::render($value) : (string) $value;
        }

        return langText($message->key, format: $values);
    }

    /** @param  list<Message>  $messages  one line each */
    public static function lines(array $messages): string
    {
        return implode("\n", array_map(self::render(...), $messages));
    }
}
