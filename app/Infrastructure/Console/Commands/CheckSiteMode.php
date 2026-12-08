<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\SiteMode;
use App\Infrastructure\Models\Page;
use Illuminate\Console\Command;

/**
 * Says whether the site mode can be switched (CMS_SITE_MODE). `scoped` needs every page on exactly one site, which is always
 * true with one site; the pages that are on more than one site, or on none, are listed until each has one. `shared` accepts
 * any content. The command changes nothing: the mode is the environment variable.
 */
final class CheckSiteMode extends Command
{
    protected $signature = 'cms:site-mode {mode : shared or scoped}';

    protected $description = 'Check whether the CMS can switch to a site mode.';

    public function handle(): int
    {
        $mode = SiteMode::tryFrom((string) $this->argument('mode'));

        if ($mode === null) {
            $this->error('The mode is "shared" or "scoped".');

            return self::FAILURE;
        }

        if ($mode === SiteMode::Scoped) {
            $pages = Page::withTrashed()->withCount('sites')->orderBy('id')->get()->reject(static fn (Page $page): bool => $page->getAttribute('sites_count') === 1);

            if ($pages->isNotEmpty()) {
                $this->error('In the scoped mode a page belongs to exactly one site. Give each of these pages one site first:');
                $this->table(['Page', 'Slug', 'Sites'], $pages->map(static fn (Page $page): array => [$page->id, $page->slug, $page->getAttribute('sites_count')])->all());

                return self::FAILURE;
            }
        }

        $current = CmsSettings::siteMode();

        $this->info($current === $mode
            ? "The CMS is in the {$mode->value} mode."
            : "The content allows the {$mode->value} mode: set CMS_SITE_MODE={$mode->value} and deploy.");

        return self::SUCCESS;
    }
}
