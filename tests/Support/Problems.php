<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Cms\Message;

/** Reads the problems of the domain by their catalog keys, never by their wording. */
final class Problems
{
    /**
     * The key of the problem itself: for a located problem the key of what is wrong, not of the place.
     */
    public static function key(Message $problem): string
    {
        $inner = $problem->key === 'problems.located' ? ($problem->values['problem'] ?? null) : null;

        return $inner instanceof Message ? self::key($inner) : $problem->key;
    }

    /**
     * @param  list<Message>  $problems
     * @return list<string>
     */
    public static function keys(array $problems): array
    {
        return array_map(self::key(...), $problems);
    }

    /**
     * The whole problem as one string, for an assertion that says what and where: `key{name=value,...}`, a located problem
     * as `place » problem`, a value that is a Message in its own braces.
     */
    public static function flat(Message $problem): string
    {
        if ($problem->key === 'problems.located' && ($problem->values['at'] ?? null) instanceof Message && ($problem->values['problem'] ?? null) instanceof Message) {
            return self::flat($problem->values['at']) . ' » ' . self::flat($problem->values['problem']);
        }

        $values = [];

        foreach ($problem->values as $name => $value) {
            $values[] = $name . '=' . ($value instanceof Message ? self::flat($value) : $value);
        }

        return $values === [] ? $problem->key : $problem->key . '{' . implode(',', $values) . '}';
    }

    /**
     * @param  list<Message>  $problems
     * @return list<string>
     */
    public static function flatten(array $problems): array
    {
        return array_map(self::flat(...), $problems);
    }

    /** The key of the place of a located problem; null for a problem that is not located. */
    public static function place(Message $problem): ?string
    {
        $at = $problem->key === 'problems.located' ? ($problem->values['at'] ?? null) : null;

        return $at instanceof Message ? $at->key : null;
    }

    /** The problem with its place's key and values, for the assertions that say where: `problems.where.page` with `slug`. */
    public static function where(Message $problem): ?Message
    {
        $at = $problem->key === 'problems.located' ? ($problem->values['at'] ?? null) : null;

        return $at instanceof Message ? $at : null;
    }

    /** The problem of a located one, with its own values. */
    public static function problem(Message $problem): Message
    {
        $inner = $problem->key === 'problems.located' ? ($problem->values['problem'] ?? null) : null;

        return $inner instanceof Message ? self::problem($inner) : $problem;
    }
}
