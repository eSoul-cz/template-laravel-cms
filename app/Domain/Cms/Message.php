<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * Copy the domain names by its catalog key and values; it holds no wording. Infrastructure renders it in the language of the
 * reader (`MessageText`). A value that is a Message is rendered first: a field name, a status word, a place.
 */
final readonly class Message
{
    /** @param  array<string, int|string|Message>  $values */
    public function __construct(
        public string $key,
        public array $values = [],
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $values = [];

        foreach (is_array($data['values'] ?? null) ? $data['values'] : [] as $name => $value) {
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $values[(string) $name] = self::fromArray($value);
            } elseif (is_int($value) || is_string($value)) {
                $values[(string) $name] = $value;
            }
        }

        return new self(is_string($data['key'] ?? null) ? $data['key'] : '', $values);
    }

    /** The text of an exception message that only a log reads: the keys with their values, never copy. */
    public static function encode(self ...$messages): string
    {
        return (string) json_encode(array_map(static fn (self $message): array => $message->toArray(), $messages), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The same copy with the same values: what a stored message read back is compared by, never the object. */
    public static function same(?self $one, ?self $other): bool
    {
        return $one === null || $other === null ? $one === $other : $one->toArray() === $other->toArray();
    }

    /** Where a problem is: "Block 2 (text): the field "body" is required." */
    public function at(self $where): self
    {
        return new self('problems.located', ['at' => $where, 'problem' => $this]);
    }

    /**
     * The shape that is stored in a JSON column; {@see self::fromArray()} reads it back.
     *
     * @return array{key: string, values: array<string, int|string|array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'values' => array_map(static fn (int|string|self $value): int|string|array => $value instanceof self ? $value->toArray() : $value, $this->values),
        ];
    }
}
