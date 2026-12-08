<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\PublishFinished;
use App\Application\Cms\SitesChanged;
use App\Application\Contract\Cms\BuildTrigger;
use App\Application\Contract\Cms\CaptchaVerifier;
use App\Application\Contract\Cms\FormLastResort;
use App\Application\Contract\Cms\FormMailer;
use App\Application\Contract\Cms\FormRateLimiter;
use App\Application\Contract\Cms\FormRecipients;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Application\Contract\Cms\SiteRollback;
use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\SiteMode;
use App\Infrastructure\Cms\AdminPathMode;
use App\Infrastructure\Cms\CacheFormRateLimiter;
use App\Infrastructure\Cms\ConfiguredFormRecipients;
use App\Infrastructure\Cms\ContactFormMailer;
use App\Infrastructure\Cms\JenkinsClient;
use App\Infrastructure\Cms\LastResortFile;
use App\Infrastructure\Cms\PublicMedia;
use App\Infrastructure\Cms\PublisherClient;
use App\Infrastructure\Cms\PublishNotifications;
use App\Infrastructure\Cms\QueueAutoPublish;
use App\Infrastructure\Cms\RecaptchaVerifier;
use App\Infrastructure\Console\Commands\CheckSiteMode;
use App\Infrastructure\Console\Commands\CreateSite;
use App\Infrastructure\Console\Commands\PrunePublicMedia;
use App\Infrastructure\Filament\RollbackNotice;
use App\Infrastructure\Http\Middleware\AcceptJson;
use App\Infrastructure\Http\Middleware\RequireAllowedFormOrigin;
use App\Infrastructure\Http\Middleware\RestrictToAllowedIps;
use App\Infrastructure\Http\Middleware\UseFormLocale;
use App\Infrastructure\Models\Site;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the CMS: the contracts of App\Application\Contract\Cms, media disks, the site mode of the admin, the /cms-api and
 * /forms routes, the site and prune commands and the schedule.
 */
final class CmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The one catalogue of block types: the page form and the validator are built from it.
        $this->app->singleton(BlockCatalogue::class, BlockCatalogue::standard(...));
        $this->app->singleton(PublicMediaStore::class, PublicMedia::class);
        // CMS_BUILD_TRIGGER: the site's publisher (default) or its Jenkins job; read when a publish first needs it.
        $this->app->singleton(BuildTrigger::class, static fn (Application $app): BuildTrigger => match (CmsSettings::buildTrigger()) {
            BuildTriggerKind::Publisher => $app->make(PublisherClient::class),
            BuildTriggerKind::Jenkins => $app->make(JenkinsClient::class),
        });
        // Rolling a site back from the admin (ADR-0010 Decision 7): only the publisher can, it owns the site's files.
        $this->app->singleton(SiteRollback::class, PublisherClient::class);
        $this->app->singleton(FormRateLimiter::class, CacheFormRateLimiter::class);
        $this->app->singleton(CaptchaVerifier::class, RecaptchaVerifier::class);
        $this->app->singleton(FormRecipients::class, ConfiguredFormRecipients::class);
        $this->app->singleton(FormMailer::class, ContactFormMailer::class);
        $this->app->singleton(FormLastResort::class, LastResortFile::class);

        // Disks are added here so that config/filesystems.php of the Laravel skeleton stays untouched.
        $disks = config()->array('filesystems.disks');
        $disks['cms-media'] ??= ['driver' => 'local', 'root' => config('cms.media_root'), 'url' => '/cms-media', 'visibility' => 'public', 'throw' => true];
        $disks['cms-public'] ??= ['driver' => 'local', 'root' => config('cms.public_media_root'), 'url' => '/_cms', 'visibility' => 'public', 'throw' => true];
        config()->set('filesystems.disks', $disks);

        // The `scoped` site mode makes each site a tenant of the admin (/admin/<site key>/…) with a site switcher. The
        // panel is built after the providers are registered, so this runs before AdminPanelProvider::panel().
        Panel::configureUsing(static function (Panel $panel): void {
            if (CmsSettings::siteMode() === SiteMode::Scoped) {
                $panel->tenant(Site::class, slugAttribute: 'key')->tenantMenu();
            }

            // "Live", "Failed" and unpublished changes of automatic publishing (PublishNotifications).
            $panel->databaseNotifications()->databaseNotificationsPolling('15s');

            // A site that serves a rolled back release says so above every page (ADR-0010 Decision 7).
            $panel->renderHook(PanelsRenderHook::CONTENT_START, static fn (): ?string => RollbackNotice::banner()?->render());
        });
    }

    public function boot(): void
    {
        // An unknown CMS_SITE_MODE, CMS_BUILD_TRIGGER or DEPLOY_SCHEME, or DEPLOY_SCHEME=auto with Jenkins, stops the
        // application instead of guessing.
        CmsSettings::siteMode();
        CmsSettings::buildTrigger();
        CmsSettings::deployScheme();

        // DEPLOY_SCHEME=auto: content changes queue the publish of their sites, a build's result notifies the editors.
        Event::listen(SitesChanged::class, QueueAutoPublish::class);
        Event::listen(PublishFinished::class, PublishNotifications::class);

        // The allowlist goes first: it rejects a foreign address before model binding or the token.
        Route::middleware([RestrictToAllowedIps::class, AcceptJson::class, SubstituteBindings::class])
            ->prefix('cms-api')
            ->group(base_path('routes/cms-api.php'));

        // The public form endpoint for the browsers of the visitors. Deliberately not in the `web` group: a plain
        // cross-origin post has no CSRF token and the endpoint needs no cookie or session. What protects it is the
        // origin check, the honeypot, the rate limit and reCAPTCHA (docs/forms.md). The language goes first, so that every
        // answer, a refused origin too, is in the language of the visitor's page.
        Route::middleware([UseFormLocale::class, RequireAllowedFormOrigin::class])
            ->prefix('forms')
            ->group(base_path('routes/forms.php'));

        // Backend under /admin of the site's domain: the Livewire update endpoint moves under /admin (see AdminPathMode).
        if (config()->boolean('cms.admin_path_mode')) {
            AdminPathMode::apply();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PrunePublicMedia::class, CreateSite::class, CheckSiteMode::class]);
        }

        // Site media that no build of the last 7 days referenced (see PrunePublicMedia).
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(PrunePublicMedia::class)->dailyAt('03:30');
        });
    }
}
