<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Domain\Cms\Blocks\BlockValidator;
use App\Domain\Cms\ContentExport;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageLimits;
use App\Infrastructure\Models\Page;

/**
 * Checks the content a command is about to write to a page, whoever the caller is: the maximum lengths, the slug
 * (its shape and that no other page, deleted ones included, has it) and the blocks against the block catalogue.
 * Only the attributes that are present are checked; a new page needs a title and a slug.
 */
final readonly class PageContent
{
    public function __construct(private BlockValidator $blocks) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed> the attributes, with `blocks` as a plain list
     *
     * @throws InvalidPageContent
     */
    public function check(array $attributes, ?Page $page): array
    {
        $exists = $page?->exists === true;
        $problems = [];

        foreach (['title', 'slug'] as $required) {
            if ( ! $exists && ! array_key_exists($required, $attributes)) {
                $problems[] = "The {$required} is required.";
            }
        }

        if (array_key_exists('title', $attributes)) {
            $problems = [...$problems, ...$this->title($attributes['title'])];
        }

        if (array_key_exists('slug', $attributes)) {
            $problems = [...$problems, ...$this->slug($attributes['slug'], $exists ? $page->id : null)];
        }

        if (array_key_exists('description', $attributes)) {
            $problems = [...$problems, ...$this->optionalText('description', $attributes['description'], PageLimits::DESCRIPTION)];
        }

        if (array_key_exists('og_image', $attributes)) {
            $problems = [...$problems, ...$this->optionalText('og_image', $attributes['og_image'], PageLimits::PATH)];
        }

        if (array_key_exists('blocks', $attributes)) {
            $problems = [...$problems, ...$this->blocks->validate($attributes['blocks'])];

            // The Builder state is keyed by item uuids; a stored list is the plain shape.
            $attributes['blocks'] = is_array($attributes['blocks']) ? array_values($attributes['blocks']) : null;
        }

        if ($problems !== []) {
            throw new InvalidPageContent($problems);
        }

        return $attributes;
    }

    /** @return list<string> */
    private function title(mixed $title): array
    {
        if ( ! is_string($title) || trim($title) === '') {
            return ['The title is required.'];
        }

        return mb_strlen($title) > PageLimits::TITLE ? ['The title must be at most ' . PageLimits::TITLE . ' characters.'] : [];
    }

    /** @return list<string> */
    private function slug(mixed $slug, ?int $ownId): array
    {
        if ( ! is_string($slug) || $slug === '') {
            return ['The slug is required.'];
        }

        if (mb_strlen($slug) > PageLimits::SLUG) {
            return ['The slug must be at most ' . PageLimits::SLUG . ' characters.'];
        }

        if (preg_match(ContentExport::SLUG_PATTERN, $slug) !== 1) {
            return ['The slug may contain only a-z, 0-9 and single hyphens.'];
        }

        $taken = Page::withTrashed()->where('slug', $slug)->when($ownId !== null, static fn ($pages) => $pages->whereKeyNot($ownId))->exists();

        return $taken ? ["The slug \"{$slug}\" is used by another page."] : [];
    }

    /** @return list<string> */
    private function optionalText(string $name, mixed $value, int $maxLength): array
    {
        if ($value === null) {
            return [];
        }

        if ( ! is_string($value)) {
            return ["The {$name} must be text."];
        }

        return mb_strlen($value) > $maxLength ? ["The {$name} must be at most {$maxLength} characters."] : [];
    }
}
