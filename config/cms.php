<?php

declare(strict_types=1);

return [
    /*
     * Path mode of the admin, a documented exception: the backend shares the domain of the static site under /admin
     * instead of living on its own subdomain (the default). Set it together with SESSION_PATH=/admin: Livewire's update
     * endpoint then moves under /admin (App\Infrastructure\Cms\AdminPathMode), where the session cookie is sent.
     */
    'admin_path_mode' => (bool) env('CMS_ADMIN_PATH_MODE', false),

    /*
     * The site mode (App\Domain\Cms\SiteMode): `shared` (default) is one admin for every site, a page appears on one or more
     * sites; `scoped` makes each site a tenant of the admin (/admin/<site>/…), a page belongs to exactly one site and the
     * members of a site edit it. With one site both look the same. `php artisan cms:site-mode scoped` says whether a switch is possible.
     */
    'site_mode' => env('CMS_SITE_MODE', 'shared'),

    /*
     * Key of the site the data migration creates for content that existed before the site model (default: the application
     * name, slugged). A new installation creates its sites with `php artisan cms:site:create <key>`.
     */
    'site_key' => env('CMS_SITE_KEY'),

    /*
     * The default content language of a new site and of the content that existed before the site model (default:
     * APP_LOCALE): cs, en, de-at. A site's languages are data (Sites in the admin), each one needs a dictionary in the frontend.
     */
    'content_locale' => env('CMS_CONTENT_LOCALE'),

    /*
     * The per-site secrets CMS_SITE_<KEY>_EXPORT_TOKEN, _CALLBACK_TOKEN, _PUBLISHER_TOKEN and _JENKINS_JOB_URL
     * (App\Domain\Cms\SiteVariable), collected from the environment as [<KEY> => [<variable> => value]]. <KEY> is the site key
     * in upper case with `-` replaced by `_`. A token chooses its site; a site without its export token cannot be exported (404).
     */
    'site_env' => (static function (): array {
        $sites = [];

        foreach ([getenv(), $_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                if (is_string($name) && is_string($value) && $value !== ''
                    && preg_match('/^CMS_SITE_([A-Z0-9_]+)_(EXPORT_TOKEN|CALLBACK_TOKEN|PUBLISHER_TOKEN|JENKINS_JOB_URL)$/', $name, $match) === 1) {
                    $sites[$match[1]][$match[2]] = $value;
                }
            }
        }

        return $sites;
    })(),

    /*
     * Addresses (IP or CIDR, comma separated) that may call /cms-api: a build that fetches the export and reports the publish
     * result over HTTP. Not a control over FastCGI, where the client (the publisher's gateway) sets the address: leave it
     * empty there, the tokens are the control (ADR-0010 Decision 3). Empty = no restriction.
     */
    'api_allowed_ips' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CMS_API_ALLOWED_IPS', ''))))),

    /*
     * Disks. `media` holds the uploads of the admin (private, never served directly). `public` is the content
     * addressed copy that the export writes and the web server serves at /_cms/.
     */
    'media_root' => storage_path('app/cms-media'),
    'public_media_root' => env('CMS_PUBLIC_MEDIA_ROOT') ?: storage_path('app/cms-public'),

    /*
     * What the Publish button starts (ADR-0010 Decision 4, App\Domain\Cms\BuildTriggerKind): `publisher` (default) asks the
     * site's publisher, which builds and installs the site in seconds and takes a publish while another one runs; `jenkins`
     * starts the Jenkins job of the site (CMS_SITE_<KEY>_JENKINS_JOB_URL), one publish of a site at a time.
     */
    'build_trigger' => env('CMS_BUILD_TRIGGER', 'publisher'),

    /*
     * The publisher of a site on the project network, `{site}` replaced by the site key; its bearer token is
     * CMS_SITE_<KEY>_PUBLISHER_TOKEN.
     */
    'publisher' => [
        'url' => env('CMS_PUBLISHER_URL', 'http://publisher-{site}:8787'),
    ],

    /*
     * With CMS_BUILD_TRIGGER=jenkins: the Jenkins user and API token that start the sites' jobs.
     */
    'jenkins' => [
        'user' => env('CMS_JENKINS_USER'),
        'api_token' => env('CMS_JENKINS_API_TOKEN'),
    ],

    /*
     * A publish without a result for longer than this many minutes is marked failed, so it cannot block the next publish
     * forever (the callback is best effort). The publisher kills a build after 10 minutes.
     */
    'publish_timeout_minutes' => env('CMS_PUBLISH_TIMEOUT', 10),

    /*
     * How content reaches the sites (ADR-0010 Decision 9, App\Domain\Cms\DeployScheme): `auto` (the default of new projects)
     * publishes every accepted change of a site a few seconds after the last one, `manual` waits for the Publish button.
     * `auto` needs CMS_BUILD_TRIGGER=publisher; with `jenkins` the application refuses to start.
     */
    'deploy_scheme' => env('DEPLOY_SCHEME', 'auto'),

    /*
     * DEPLOY_SCHEME=auto: a site is published once no change came for `debounce_seconds`, but a change waits at most
     * `max_wait_seconds` for a burst of changes to settle (App\Infrastructure\Cms\AutoPublishSite). A debounce longer than the
     * longest wait is cut to it: the first wait is the shorter of the two.
     */
    'auto_publish' => [
        'debounce_seconds' => env('CMS_AUTO_PUBLISH_DEBOUNCE', 3),
        'max_wait_seconds' => env('CMS_AUTO_PUBLISH_MAX_WAIT', 30),
    ],

    /*
     * POST /forms/contact: the contact form of the static site (docs/forms.md). Pipeline: honeypot, rate limit,
     * reCAPTCHA v3, delivery (database record + e-mail), last-resort file.
     */
    'forms' => [
        /*
         * Extra origins (comma separated, e.g. https://staging.example.com) whose browsers may post to the endpoint and
         * that `return_to` may point at, besides the URL and the other origins of each site (App\Infrastructure\Cms\FormOrigins);
         * a post from one of them belongs to the first site. They are also the origins that still work while the database
         * is down. The Origin header (or the origin of the Referer) must be known. No origin at all = every post is rejected
         * (403) in production; any origin is accepted in a local environment.
         */
        'allowed_origins' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CMS_FORMS_ALLOWED_ORIGINS', ''))))),

        /*
         * E-mail recipients of a submission (comma separated) when the site's settings name none (its form recipients,
         * else its contact e-mail), or the site is not known. SMTP itself is the normal MAIL_* configuration.
         */
        'recipients' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CMS_FORMS_RECIPIENTS', ''))))),

        // Name of the hidden trap field of the form. A filled field gets a fake success and nothing is sent.
        'honeypot_field' => 'website',

        // At most `attempts` submissions per client address (known by its hash only) in `decay_seconds`. The
        // counters live in the cache store: use `file` or `database`, never a directory under the webroot.
        'rate_limit' => [
            'attempts' => 5,
            'decay_seconds' => 600,
        ],

        /*
         * reCAPTCHA v3 (action `contact`). Without a secret the check is skipped with a logged warning outside
         * production, and the endpoint answers 503 in production.
         */
        'recaptcha' => [
            'secret' => env('CMS_FORMS_RECAPTCHA_SECRET'),
            'min_score' => (float) (env('CMS_FORMS_RECAPTCHA_MIN_SCORE') ?: 0.5),
        ],

        // Last resort when neither the database nor the e-mail took a submission: one JSON line per submission,
        // YYYY-MM.jsonl, outside the webroot.
        'last_resort_path' => storage_path('app/private/forms-last-resort'),
    ],
];
