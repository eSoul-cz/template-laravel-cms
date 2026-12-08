<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\SiteMode;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the admin shows of the sites, by the site mode: in the `scoped` mode the current tenant only, in the `shared` mode
 * every site. One place, so that each resource and page scopes the same way.
 */
final class CmsAdmin
{
    public static function isScoped(): bool
    {
        return CmsSettings::siteMode() === SiteMode::Scoped;
    }

    /** "Saved. Publishing…" with `DEPLOY_SCHEME=auto`, where a saved change publishes itself; null keeps Filament's title. */
    public static function publishingTitle(): ?string
    {
        return CmsSettings::deployScheme() === DeployScheme::Auto ? langText('admin.common.savedPublishing') : null;
    }

    /** The current site of the `scoped` mode; null in the `shared` mode. */
    public static function tenant(): ?Site
    {
        $tenant = self::isScoped() ? Filament::getTenant() : null;

        return $tenant instanceof Site ? $tenant : null;
    }

    /**
     * The sites the admin works with now: the tenant, or every site.
     *
     * @return Collection<int, Site>
     */
    public static function sites(): Collection
    {
        $tenant = self::tenant();

        return $tenant !== null ? new Collection([$tenant]) : Site::query()->orderBy('name')->get();
    }

    /**
     * The sites in view as select options.
     *
     * @return array<int, string> id => name
     */
    public static function siteOptions(): array
    {
        $options = [];

        foreach (self::sites() as $site) {
            $options[$site->id] = $site->name;
        }

        return $options;
    }

    /** Whether the signed-in user is an administrator: they manage the sites and, in the `shared` mode, their settings. */
    public static function isAdministrator(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_admin;
    }

    /** Whether more than one language exists: until then the admin shows no language field, column or action. */
    public static function isMultilingual(): bool
    {
        return SiteLocale::query()->distinct()->count('locale') > 1;
    }

    /**
     * Restricts a query of rows with a `site_id` to the tenant in the `scoped` mode.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scopeBySiteId(Builder $query): Builder
    {
        $tenant = self::tenant();

        return $tenant === null ? $query : $query->where($query->qualifyColumn('site_id'), $tenant->id);
    }

    /**
     * Restricts a query of rows with a `site_id` to the sites of the signed-in member; an administrator sees every row,
     * including the ones of a deleted site. The `shared` mode sets no tenant, so this is what keeps a member out of the
     * rows of the sites they do not belong to.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scopeByMemberSites(Builder $query): Builder
    {
        if (self::isAdministrator()) {
            return $query;
        }

        $user = auth()->user();

        return $query->whereIn($query->qualifyColumn('site_id'), $user instanceof User ? $user->sites()->pluck('sites.id')->all() : []);
    }
}
