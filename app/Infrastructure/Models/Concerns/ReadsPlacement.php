<?php

declare(strict_types=1);

namespace App\Infrastructure\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * The `page_site` row a page or a site was loaded through (`Site::pages()`, `Page::sites()`): the page's order and menu flag
 * on that site.
 */
trait ReadsPlacement
{
    /** The `sort` of the placement; 0 when the model was not loaded through one. */
    public function placementSort(): int
    {
        $sort = $this->placementValue('sort');

        return is_numeric($sort) ? (int) $sort : 0;
    }

    /** The `in_menu` of the placement; true when the model was not loaded through one. */
    public function placementInMenu(): bool
    {
        $inMenu = $this->placementValue('in_menu');

        return $inMenu === null || (bool) $inMenu;
    }

    private function placementValue(string $column): mixed
    {
        $pivot = $this->relationLoaded('pivot') ? $this->getRelation('pivot') : null;

        return $pivot instanceof Model ? $pivot->getAttribute($column) : null;
    }
}
