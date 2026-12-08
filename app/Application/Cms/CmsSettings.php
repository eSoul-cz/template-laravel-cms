<?php

declare(strict_types=1);

namespace App\Application\Cms;

use App\Domain\Cms\BuildTriggerKind;
use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\SiteMode;
use LogicException;

/** The CMS configuration that more than one layer reads, checked once. */
final class CmsSettings
{
    /** `CMS_SITE_MODE`; an unknown value is a configuration error, never a silent default. */
    public static function siteMode(): SiteMode
    {
        $value = config('cms.site_mode');
        $mode = is_string($value) ? SiteMode::tryFrom(strtolower(trim($value))) : null;

        if ($mode === null) {
            throw new LogicException('CMS_SITE_MODE must be "shared" or "scoped".');
        }

        return $mode;
    }

    /** `CMS_BUILD_TRIGGER`; an unknown value is a configuration error, never a silent default. */
    public static function buildTrigger(): BuildTriggerKind
    {
        $value = config('cms.build_trigger');
        $trigger = is_string($value) ? BuildTriggerKind::tryFrom(strtolower(trim($value))) : null;

        if ($trigger === null) {
            throw new LogicException('CMS_BUILD_TRIGGER must be "publisher" or "jenkins".');
        }

        return $trigger;
    }

    /**
     * `DEPLOY_SCHEME`. `auto` publishes every change and needs the publisher: with `CMS_BUILD_TRIGGER=jenkins` the CMS refuses
     * to start, so Jenkins is never driven by every save (ADR-0010 Decision 9).
     */
    public static function deployScheme(): DeployScheme
    {
        $value = config('cms.deploy_scheme');
        $scheme = is_string($value) ? DeployScheme::tryFrom(strtolower(trim($value))) : null;

        if ($scheme === null) {
            throw new LogicException('DEPLOY_SCHEME must be "auto" or "manual".');
        }

        if ($scheme === DeployScheme::Auto && self::buildTrigger() === BuildTriggerKind::Jenkins) {
            throw new LogicException('DEPLOY_SCHEME=auto needs the publisher: set CMS_BUILD_TRIGGER=publisher, or DEPLOY_SCHEME=manual to keep Jenkins.');
        }

        return $scheme;
    }

    /** `CMS_AUTO_PUBLISH_DEBOUNCE`: the seconds without a change after which the changes are published. */
    public static function autoPublishDebounceSeconds(): int
    {
        return self::positiveInt('cms.auto_publish.debounce_seconds', 'CMS_AUTO_PUBLISH_DEBOUNCE');
    }

    /** `CMS_AUTO_PUBLISH_MAX_WAIT`: the longest a change waits for a burst of changes to settle, in seconds. */
    public static function autoPublishMaxWaitSeconds(): int
    {
        return self::positiveInt('cms.auto_publish.max_wait_seconds', 'CMS_AUTO_PUBLISH_MAX_WAIT');
    }

    /**
     * `CMS_PUBLISH_TIMEOUT` in minutes. An invalid limit (0, "abc") would end every new publish at once and allow overlapping
     * ones: a configuration error is better than a silent default.
     */
    public static function publishTimeoutMinutes(): int
    {
        return self::positiveInt('cms.publish_timeout_minutes', 'CMS_PUBLISH_TIMEOUT');
    }

    /** `CMS_CONTENT_LOCALE`, else `APP_LOCALE`: the default language of a new site. */
    public static function contentLocale(): string
    {
        $value = config('cms.content_locale') ?: config('app.locale');
        $locale = ContentLocale::normalise(is_string($value) ? $value : '');

        if ( ! ContentLocale::isValid($locale)) {
            throw new LogicException("The content language \"{$locale}\" is not a language code (cs, en, de-at): set CMS_CONTENT_LOCALE.");
        }

        return $locale;
    }

    private static function positiveInt(string $key, string $variable): int
    {
        $value = filter_var(config($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($value === false) {
            throw new LogicException("{$variable} must be a positive integer.");
        }

        return $value;
    }
}
