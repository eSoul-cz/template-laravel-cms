<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Cms\SiteMode;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

/**
 * Boots the test's application in a given site mode, whatever CMS_SITE_MODE of `.env` says. The mode is read when the admin
 * panel is built, so it is set on the configuration as soon as it is loaded: an environment variable would lose to the
 * value of `.env`, which Dotenv sets again for every application after the first.
 */
trait InSiteMode
{
    abstract protected static function siteMode(): SiteMode;

    public function createApplication(): Application
    {
        $app = require Application::inferBasePath() . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
            $app->make('config')->set('cms.site_mode', static::siteMode()->value);
        });
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
