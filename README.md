# Application name

Replace this title and the sentence below with what the application does.

## Getting started

1. Clone: `git clone git@github.com:eSoul-cz/<repository>.git`, then `git lfs pull` where the project keeps `assets/` or `.pen` files in LFS.
2. Agent skills: the project commits `skills-lock.json` and `.agents/skills/`, so they come with the clone; `npx skills experimental_install` restores or refreshes them. Optional personal layers (installed once per user, not part of the project): `npx @esoul-cz/skills install project helpers`; `npx @esoul-cz/skills layers` lists them.
3. Local environment: [Setup](#setup) (`cp .env.example .env`, `docker compose up -d --build`).
4. Access, asked from the project lead or devops: the GitHub repository, the Freelo project (`CONTEXT.md` › Freelo), the Jenkins job (its `Jenkins` check runs on every pull request), Komodo (read-only, for the stack and its logs) and the project's vault in 1Password (secrets and staging logins live there, never in Git). Then read `AGENTS.md` and `CONTEXT.md`.

## Requirements

- Docker with Compose (OrbStack or Docker Desktop). The application runs only in the Docker stack; `artisan serve` on the host is not supported.
- PHP 8.5, Composer, Node 26 and pnpm 12 on the host are optional: only for running the linters, static analysis and the tests outside the container.
- Access to the eSoul container registry (`rg.fr-par.scw.cloud`) to pull the PHP base image.

## Setup

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec laravel php artisan key:generate   # only when APP_KEY in .env is empty
```

The first start installs the Composer and pnpm dependencies, waits for the database, runs the migrations and starts php-fpm, the queue listener, the scheduler and Vite. Follow it with `docker compose logs -f laravel`.
`composer create-project` already copies `.env` and generates the key.

**In a project fresh from the template, commit `pnpm-lock.yaml` after the first start**, which writes it (`composer.lock` is already there). The release image runs `pnpm install --frozen-lockfile` and cannot be built without it. Pull-request builds do not show the gap: their tests run `pnpm install`, which leaves a lockfile in the workspace before the test image is built, so the first failure is the build of `main`.

## Ports

| Port | Service | Setting |
|---|---|---|
| 8080 | The application (nginx) | `APP_PORT` |
| 5173 | Vite dev server | `VITE_PORT` |
| 8025 | Mailpit inbox: every mail the application sends | `MAILPIT_UI_PORT` |
| 1025 | Mailpit SMTP | `MAIL_PORT` |
| 3306 | MariaDB, for a client on the host | `FORWARD_DB_PORT` |

## Commands

Application commands run in the container:

```bash
docker compose exec laravel php artisan <command>
docker compose exec laravel php artisan migrate
docker compose exec laravel php artisan db:seed       # local development data (DatabaseSeeder: the test account)
```

Checks, in the container or on the host; CI runs the same ones:

```bash
composer phpstan   # Larastan, level 10
composer cs        # Pint, check only (`composer pint` fixes)
composer test      # PHPUnit in parallel, SQLite in memory
composer mutation  # Infection on the lines changed against main (local, never in CI)
pnpm build         # Vite production build
```

## Configuration

The settings are in `.env` (local) and in the stack's environment (deployed). A new variable is added to `.env.example` with a placeholder and named in the pull request's deploy notes.

| Variable | Meaning |
|---|---|
| `APP_PORT`, `VITE_PORT`, `MAILPIT_UI_PORT`, `FORWARD_DB_PORT`, `WWWUSER`, `WWWGROUP` | The local stack only (`docker-compose.yml`) |
| `RUN_MIGRATIONS`, `RUN_SCHEDULER`, `RUN_QUEUE_WORKER` | What the production container starts, each exactly `true` or `false`. Exactly one container of a stack runs the scheduler |
| `TRUSTED_PROXIES` | Addresses or CIDR ranges of the reverse proxies whose forwarded headers are trusted. Empty trusts none, which is right behind the host NGINX. Never `*` |
| `MONEY_DEFAULT_CURRENCY` | ISO code used by `App\Infrastructure\Casts\MoneyCast` when a row has no currency |
| `OTEL_*` | OpenTelemetry export, see below |

## Production start

`docker/production/start` caches the configuration, runs the migrations where `RUN_MIGRATIONS=true` and starts Supervisor. A failing migration does not stop the container: `MIGRATION FAILED` is written to standard error and php-fpm starts anyway, so whoever monitors the deployment reads the log and decides (fix forward or roll back). The script never seeds. A seeder is run by hand in the container (`docker exec <container> php artisan db:seed --class=ProductionSeeder --force`). Only the specialised seeders may run in staging or production: a production seeder (what every environment needs; idempotent, create-only, no account) and a demo seeder (deliberate demo content, no account with credentials outside local development). `DatabaseSeeder` is the general seeder for local development: it refuses to run outside `local` and `testing`. Heavy data tasks (recalculations, syncs, imports) run in the background, never in this script.

## OpenTelemetry

Every deployed application exports traces and metrics over OTLP/HTTP (protobuf, port 4318) to the host collector, which needs no PHP extension; gRPC (port 4317) is optional per project and needs the `grpc` extension. Logs go to standard output and error. The base image has the `opentelemetry` PHP extension; the template ships only the `OTEL_*` placeholders in `.env.example` and keeps `OTEL_PHP_AUTOLOAD_ENABLED=false`, so nothing is exported yet.
To switch it on, a maintainer approves and adds the SDK, the OTLP exporter and the Laravel auto-instrumentation packages, sets `OTEL_PHP_AUTOLOAD_ENABLED=true` and a real `OTEL_SERVICE_NAME`, and the stack's environment names the collector (`OTEL_EXPORTER_OTLP_ENDPOINT`).
Host-side test runs export `OTEL_PHP_DISABLED_INSTRUMENTATIONS=all` when the extension is installed.

Metrics use delta temporality (`OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta`): php-fpm builds a meter provider per request, so a cumulative total would start from zero with every request; the collector adds the deltas up per stream and drops a point that arrives out of order. So that two processes never write one stream at the same moment, each PHP process (a php-fpm request, an artisan command, the scheduler, a queue worker) reports its own `service.instance.id`, `<instance>-<slot>`: `bootstrap/telemetry.php` (loaded by Composer's autoloader) takes the lowest free slot as a lock file in the temporary directory and holds it until the request or the process ends, after the SDK's export. `<instance>` is a `service.instance.id` from `OTEL_RESOURCE_ATTRIBUTES`, else the host name; Prometheus stores the result as the label `instance`, so a container has as many series as it ever ran PHP processes at once, and a dashboard sums over `instance`.
The stack's environment sets the same `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` and `OTEL_PHP_DETECTORS` as `.env.example`: the `process` detector (`process.pid`) and the `service_instance` detector (a random id per request) would make every process or request a series of its own. Leave `OTEL_PHP_EXPERIMENTAL_AUTO_ROOT_SPAN` off: it builds the SDK while Composer loads it, before the slot is taken.
A process that cannot take a slot (the temporary directory is missing or not writable) keeps the instance without a slot, can lose delta points again, and writes `OpenTelemetry: no instance slot in …` to the PHP error log; in Prometheus its series carry an `instance` without the `-<slot>` suffix.

## Production image

`docker/production/Dockerfile` builds the release image: php-fpm on port 9000 under Supervisor with the optional queue worker and scheduler, and no web server (the host nginx reaches php-fpm over FastCGI). Its `HEALTHCHECK` fails when a Supervisor program that should run is not `RUNNING` or when a FastCGI request for `/up` does not answer `200`.

## Addons

The addons this project took are listed in `.esoul/template.json`; their documentation is linked below.

<!-- @esoul-addon i18n -->
- [Internationalisation](docs/i18n.md): the text catalog (NEON copy, gettext PO translations), the locale in the URL and the language switch.
<!-- @esoul-addon-end i18n -->
<!-- @esoul-slot addons -->

## Troubleshooting

- **`docker compose up` hangs at "Waiting for the database"**: the MariaDB container is still initialising on the first start; the entrypoint retries for two minutes. `docker compose logs mariadb` shows the reason when it does not come up.
- **Port already in use**: change `APP_PORT`, `VITE_PORT`, `MAILPIT_UI_PORT` or `FORWARD_DB_PORT` in `.env`.
- **Files written by the container belong to root on Linux**: set `WWWUSER` and `WWWGROUP` to `id -u` and `id -g` in `.env` and rebuild (`docker compose up -d --build`). Docker Desktop and OrbStack ignore them.
- **Missing PHP extension or base image**: the extension belongs to the shared base image, not to this repository's Dockerfile.

## Admin panel (Filament)

The Filament panel is served at `/admin` and themed from `resources/css/filament/admin/theme.css`, a Vite entry (`pnpm build` builds it, `pnpm dev` serves it).

- Create a user with `docker compose exec laravel php artisan make:filament-user`, then give it access with `docker compose exec laravel php artisan admin:promote <email>`. Only users with `users.is_admin` set can open the panel.
- Regenerate the theme with `php artisan make:filament-theme admin --pm=pnpm`; without `--pm` Filament uses npm and creates an npm lockfile.
- **Panel language:** each user picks the panel's language in the user menu, which lists the languages of `ADMIN_LOCALES` (for example `cs,en`, `APP_LOCALE` among them) by their own names. The choice is stored in `users.locale` and set by the panel middleware `SetPanelLanguage`; without a choice, or with one the list no longer holds, the panel runs in `APP_LOCALE`. Filament's own interface follows it from Filament's translation files (a wording fix is an override in `lang/vendor/<namespace>/<locale>/`). Text the project adds to the panel follows the same locale. With an empty `ADMIN_LOCALES` the menu offers no languages.

## Headless CMS

This application is the backend of one or more static Astro sites: editors maintain pages and site settings in the admin (`/admin`), the Publish page
asks the publisher of a site to build it, and each site's build reads its content from `GET /cms-api/v1/export`. The contract (versioned, guarded by
`tests/Fixtures/content-export.golden.json`) is `docs/contract.md` of the `astro-cms` monorepo; the form endpoint is `docs/forms.md`.

| Path | What |
| `/admin` | Filament admin: pages, pending changes, site settings, Publish, form submissions, sites (administrators) |
| `/cms-api/v1/export`, `/cms-api/v1/publishes/{id}/status` | Content export of a site and the callback of its build (IP allowlist and the site's bearer tokens, `CMS_*` in `.env.example`) |
| `/forms/contact` | The contact form of the sites (`docs/forms.md`) |
| `/_cms/`, `/cms-media/` | Public media and admin uploads, served by NGINX from `storage/app/cms-public` and `storage/app/cms-media` |

- **Sites and languages (ADR-0011 and ADR-0012 of esoul-infrastructure):** one CMS publishes one or more sites (`sites`: key, name, URL, other origins); one
  site in one language is the N=1 case. A new installation creates its first site with `php artisan cms:site:create <key> --url=https://example.com
  [--locale=cs]`; the migration `2026_12_07_000002` moves the content of an older installation onto site 1 (`CMS_SITE_KEY`, default the application name,
  and its language `CMS_CONTENT_LOCALE`, default `APP_LOCALE`). Each site has an ordered list of languages (`site_locales`: the first is the default
  one at the root of the site, the others under `/<code>/`), each with its home page; settings are per site and language (an empty field falls back to
  the default language's value). A page belongs to sites through `page_site` with its order and menu flag per site; it is in one language
  (`locale`), its translations are pages of their own that share its `translation_key`, and its slug is unique per site and language. Administrators
  manage the sites, their languages and members under **Sites**.
- **Translating in the admin (ADR-0012 Decision 5):** with one language nothing of it shows. With several, the header of a page and of a shared block
  has a language switcher (`English (default) · Czech (outdated) · Translate to German (falls back)`): a language with a version opens it, a language
  without one offers **Translate to …**, which copies the default language's version (blocks, title, slug unless the language has it, the sites that
  have the language) unpublished and opens it. A translation shows the default language's version read-only beside its content (**Source**). The lists
  have a **Languages** column with the state per language (translated, outdated: the default language's version was saved later, falls back, not
  offered, missing) and the page list a **Needs translation in** filter (pages that fall back or are outdated there). **Site settings** edit one site
  with a tab per language, the default's values as placeholders (`App\Infrastructure\Filament\Translations`).
- **The admin's language:** the admin runs in Czech or English, as each user picks it in the user menu (`ADMIN_LOCALES`, `users.locale`, else
  `APP_LOCALE`). Its text is catalog copy (the `i18n` addon, `docs/i18n.md`): `resources/text-catalog/admin/*.neon`, written in Czech and translated
  in `lang/gettext/en_US/LC_MESSAGES/catalog.po`. The domain names its problems and notes by key: `App\Domain\Cms\Message` (a catalog key with its
  values, a problem with its place through `at()`), rendered in the reader's language by `App\Infrastructure\Localization\MessageText`. The
  problems are in `problems.neon`, and a publish stores its note as `message_key` and `message_values`. The visitor form answers are `forms.neon`
  (`docs/forms.md`). The content languages of the sites are a separate thing: they need no catalog locale, except for the form answers.
- **The site mode (`CMS_SITE_MODE`):** `shared` (default) is one admin for every site: a page appears on one or more sites (the **Sites** section of
  its form), the lists have a site column and filter, and the Publish page publishes one, several or all sites. `scoped` makes each site a tenant of
  the admin (`/admin/<site key>/…` with a site switcher): a page belongs to exactly the current site, members of a site (`site_user`) edit only it,
  administrators see every site and get **Publish all sites**. With one site both modes look the same. `php artisan cms:site-mode scoped` lists the
  pages that block a switch (a page on more than one site).
- **Secrets per site, in env:** `CMS_SITE_<KEY>_EXPORT_TOKEN`, `_CALLBACK_TOKEN`, `_PUBLISHER_TOKEN` and `_JENKINS_JOB_URL`, where `<KEY>` is the site
  key in upper case with `-` replaced by `_`. The token of a request chooses the site: the export of a site answers only its export token, and the
  callback of a publish only its site's callback token. A site without its tokens cannot be exported (404) or published; the Publish page names the
  missing variables.
- **Publishing (ADR-0010 Decision 4):** `CMS_BUILD_TRIGGER=publisher` (default) asks the site's publisher on the project network
  (`CMS_PUBLISHER_URL`, default `http://publisher-{site}:8787`, bearer `CMS_SITE_<KEY>_PUBLISHER_TOKEN`; `PublisherClient`): it builds and installs the
  site in a few seconds, and a publish may start while another one runs (the publisher coalesces them into its next build,
  `CoalescingBuildTrigger`). `CMS_BUILD_TRIGGER=jenkins` starts the site's Jenkins job instead (`CMS_SITE_<KEY>_JENKINS_JOB_URL`, `CMS_JENKINS_USER`,
  `CMS_JENKINS_API_TOKEN`; `JenkinsClient`), one publish of a site at a time. Either build reports to the callback; the history shows the
  publisher's release (`publishes.release`) or the Jenkins build (`build_url`), and **Refresh status** asks the build service when a callback is
  missing (`build_ref`). A publish without a result after `CMS_PUBLISH_TIMEOUT` minutes (default 10) is marked failed.
- **Automatic publishing (ADR-0010 Decision 9):** `DEPLOY_SCHEME=auto` (the default of new projects) publishes every accepted change: a saved,
  created, deleted or restored page, an approved or restored revision, a change of a page's sites, order or menu flag, site settings and shared
  blocks, from the admin and the AI connector alike (`ContentChanges::touch()` announces `SitesChanged`). `AutoPublishSite`, one queued job per
  site, waits until no change came for `CMS_AUTO_PUBLISH_DEBOUNCE` seconds (3) but at most `CMS_AUTO_PUBLISH_MAX_WAIT` (30) after the first (a debounce longer than that is cut to it; both take a positive integer of seconds, the job's retry window grows with the longest wait),
  then publishes with the trigger `auto` and the last editor as the user, unless the site already has that content or a build in progress is taking it (export hash). Debouncing needs a real queue (`database`, `redis`): the `sync` connection ignores delays, so there every change publishes at once and an unreachable publisher is reported at once, without retries. Drafts and
  pending proposals change nothing the export shows. Content with export problems is not published and the editor gets a notification; an
  unreachable publisher is tried again after 10 s, 60 s and 5 min, then the editor and the administrators are told. The editor sees
  "Saved. Publishing…", then a database notification "live" or "failed" when the build reports. The Publish page shows each site live,
  publishing or failed, the history shows the trigger (`auto`, `manual`, `start`: the build at a publisher's start, `POST /cms-api/v1/publishes`),
  and administrators get **Rebuild now**. `DEPLOY_SCHEME=manual` keeps the Publish button. `auto` needs the publisher: with
  `CMS_BUILD_TRIGGER=jenkins` the application refuses to start. The queue worker polls every second. The pending changes live in the cache: when it loses them, the job compares the export with what the site has and publishes the difference. "Saved. Publishing…" shows only when the save changed what a site shows.
- **Rollback (ADR-0010 Decision 7):** with the publisher, an administrator rolls a site back from the Publish page: **Roll back to this
  release** on a successful build of the history (with a confirmation) asks the site's publisher (`POST /rollbacks {to}`, `SiteRollback`,
  `PublisherClient`) to serve that release again; the publisher keeps the last three. Each attempt is a row of the history (trigger
  `rollback`, who, when, `previous_release` → `release`, the result). A publisher busy with a build or a waiting publish (409) and a release
  the site no longer has (422) are told to the administrator and change nothing. After a rollback, **automatic publishing of that site is
  paused**: saves are recorded as unpublished changes but publish nothing, and a banner above the admin (in its site's section on the
  Publish page) names the release. **Resume publishing** (administrators) ends the pause and publishes the current content. With
  `DEPLOY_SCHEME=manual` the banner warns that the next publish replaces the rollback. A successful build that installs a newer release
  than the one the rollback left (a publish, Rebuild now, the build of a new publisher container at a deploy) ends it; a repeated report of
  an older build does not. Rollbacks are per site, in either `CMS_SITE_MODE`. A lost answer
  of the publisher is checked against its `GET /release` (a staging site's basic auth does not stand in the way): a switch that happened is
  recorded as a rollback and pauses; when the publisher cannot say either, the attempt is recorded as `unknown`, pauses too and the banner
  asks to check the site. A rollback and an automatic publish of the same site take one lock (`SitePublishLock`), so none starts between
  the switch and the pause. The media prune keeps the files of every release the publisher keeps (the newest three, the active and the
  previous one), and prunes nothing of a site that may serve a release whose build the history does not hold.
- **Contract v2:** the export of a site holds `site`, its `locales` with their settings, and its published pages of every language. A language
  without a translation of a published default-language page gets a fallback entry with the default page's content (`fallback: {contentLocale,
  originalPath}`), unless the page is not offered in other languages.
- **Contract change:** the exporter and the golden test change here, the Zod schema, the golden copy (`pnpm contract:sync`) and the fixture in the frontend,
  and `docs/contract.md`: one pull request in each repository, linked to each other. After changing the exporter or `tests/Support/SampleContent.php`:
  `GOLDEN_UPDATE=1 php artisan test --filter=GoldenExportTest`.
- **Block catalogue:** `App\Domain\Cms\Blocks\BlockCatalogue::standard()` is the one list of block types (`heading`, `text`, `image`, `shared`), their fields, which are required and
  their maximum lengths (every text field has one; a `text` body is at most 20000 characters, an `image` is a file directly in `images/` of the media disk). The Builder of the
  page form (`PageBlocks`) is generated from it, `BlockValidator` checks every write against it (an unknown block type or field, or an invalid value, is refused and nothing is
  stored), and `describe()` and `blocksJsonSchema()` give the types and the JSON schema of the blocks to anything that writes through the commands, such as the tools of a
  connector. A project adds a component of its own there, and in the exporter and the frontend of the content contract.
- **Shared blocks (ADR-0011 Decision 6):** a named list of blocks (**Shared blocks** in the admin, `shared_blocks` with revisions) that pages of any site include with
  the block type `shared` (`data.shared_block` = its translation key). It holds the catalogue without `shared`. One row per language, the variants linked by a
  translation key: the export inlines the variant in the page's language in place of the `shared` block, else the default language's variant, whose blocks then carry
  `lang` with that language, so the frontend never sees the `shared` type; a page's `updatedAt` is the latest of its own and its shared blocks' times. Saving one
  (`SaveSharedBlockCommand`) changes every site whose pages use it; `DeleteSharedBlockCommand` refuses a variant that a page still needs and names those pages. In the
  `scoped` site mode an editor changes a shared block only when they are a member of every site that uses it.
- **Page revisions:** `pages` is written only by `PageWriter`, through `SavePageCommand` (the admin forms, the system), `ApprovePageRevisionCommand` and
  `RestorePageRevisionCommand`. Every write checks the content (`PageContent`: maximum lengths, the language, the slug, the sites, the blocks) and records a
  `page_revisions` snapshot (title, slug, description, noindex, og_image, blocks, is_published) with its author, `source` (`admin`, `assistant`, `system`) and, for an
  assistant, its name: the history reads "Jana Nováková via Claude". The sites of a page are not part of its content: changing them records no revision. The **History**
  tab of a page lists them and restores one in one step (`RestorePageRevisionCommand`, itself a new revision; it also brings a deleted page back). A save that changes
  nothing records no revision. Pages are soft deleted, so the history of a deleted page stays (the Trashed filter of the page list shows it).
- **Drafts and pending revisions (for an assistant or another client that must not publish):** `CreateDraftPageCommand` creates a page with `is_published` set to false by the
  command itself (never a home page, never `noindex`), on the site it names or the only one; `ProposePageRevisionCommand` stores a change of an existing page as a **pending
  revision** (`page_revisions.status` `pending`, one per page; only title, slug (not of a published page or a home page), description and blocks), which is never written to
  `pages` and never read by the export. **Pending changes** in the admin menu lists them with a diff and Accept (`ApprovePageRevisionCommand`: the pending row becomes the
  history entry, still attributed to "user via assistant") or Reject (`RejectPageRevisionCommand`); accepting names the content hash that was shown
  (`PendingRevision::$contentHash`), so a proposal replaced since is refused; the History tab offers the same. `RestorePageRevisionCommand` with the source `assistant` is a
  proposal too. `SavePageCommand` refuses the source `assistant`. Reads for tools: `ListPagesQuery`, `GetPageQuery`, `ListPageRevisionsQuery`, `GetPageRevisionQuery`,
  `ListBlockTypesQuery`, `GetPendingRevisionsQuery`. The template has no assistant of its own: the AI connector addon calls these.
- **Publish page:** per site, it lists the changes accepted since the site's last successful publish with their source (`GetChangesSincePublishQuery`) and, apart, the
  pending changes. Pending revisions and draft pages are not unpublished changes (no Publish badge): only what the site's export would show differently counts, decided
  by the hash of the export against the hash of the last successful publish.
- **Where this backend lives:** on a subdomain of the site (default) or, as a documented exception, under `/admin` of the site's domain (`CMS_ADMIN_PATH_MODE=true`,
  `SESSION_PATH=/admin`); see `.env.example` and the README of the `astro-cms` monorepo.
- **Persistent paths** (bind mounts of the stack): `storage/app/cms-public`, `storage/app/cms-media`, `storage/app/private/forms-last-resort`. The site's NGINX refuses
  `/cms-api/` (the publishers reach it over FastCGI on the project network) and `CMS_API_ALLOWED_IPS` stays empty; only a site on the Jenkins
  fallback keeps `/cms-api/` public, with its build agent in `CMS_API_ALLOWED_IPS`.
- A static site without a CMS that only needs forms starts from this template too: it creates its site (`cms:site:create`) for the form's origin and ignores the pages.
