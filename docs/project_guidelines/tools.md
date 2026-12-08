<!-- esoul-guidelines:begin tools -->
# Project guidelines - Tools

The commands below are the project's contract with developers, agents and CI.

## Versions

| Area | Tool | Version / source |
|---|---|---|
| Runtime | PHP | 8.5 |
| Framework | Laravel | 13 (exact version in `composer.lock`) |
| Commands and queries | `esoul-cz/laravel-cqrs` | see [cqrs.md](cqrs.md) |
| Node | Node.js | 26 |
| Node package manager | pnpm | 12 (the latest release, pinned in `package.json` `packageManager`) |
| Frontend build | Vite | 8 |
| PHP quality | Pint (`laravel` preset), Larastan (PHPStan level 10 on `app/`), PHPUnit 13 with Paratest | `pint.json`, `phpstan.neon`, `phpunit.xml` |
| Test database | SQLite `:memory:` | `phpunit.xml`, see [testing.md](testing.md#database-in-tests) |
| Runtime and delivery | Docker (base image `php-fpm-laravel:8.5`), Jenkins, Komodo | see [deployment.md](deployment.md) |
| Agent tooling | Laravel Boost (guidelines, skills, MCP), skills in `.agents/skills` | `AGENTS.md`, `.ai/guidelines/`, `skills-lock.json` |

`composer.json`, `package.json` and their lockfiles are authoritative for installed versions. Use documentation that matches the installed majors (Laravel, PHPUnit, Tailwind and the other installed packages), even when a skill links to a newer one; check the installed source before concluding that a feature does not exist. Adding or upgrading a dependency needs the maintainer's approval.

<!-- from: package/mutation-testing -->
Mutation testing adds this row:

| Area | Tool | Source |
|---|---|---|
| Mutation testing | Infection (local, optional) | `infection.json5` |

## Where tools run

The application runs only in the Docker stack ([deployment.md](deployment.md)). Application commands (migrations, seeders, generators, Tinker) run in the container:

```bash
docker compose exec laravel php artisan <command>
```

Lint, static analysis, formatting and the tests MAY run on the host (PHP, Composer, Node and pnpm installed) or in the container. The tests use SQLite `:memory:` and never need the database service. A host-side run exports `OTEL_PHP_DISABLED_INSTRUMENTATIONS=all` when the OpenTelemetry PHP extension is installed; it has to be in the shell environment, because `.env` and `phpunit.xml` are read only after the autoloader has run.

A fresh checkout or git worktree has no `vendor/` and no `.env`:

```bash
cp .env.example .env
composer install
php artisan key:generate
```

## Read-only verification

Run these before pushing. They never rewrite tracked files, and CI runs the same ones.

### PHP

```bash
composer phpstan  # Larastan (PHPStan level 10) over app/
composer cs       # pint --test
composer test     # php artisan test --parallel
```

### Guidelines

```bash
vendor/bin/esoul-guidelines check  # drift of the rendered guidelines, the AGENTS.md block and the lock; never writes
```

CI runs it as the stage `Guidelines check` of the shared pipeline, from the project's own `vendor/` (see [deployment.md](deployment.md#pipeline)); a failure is fixed with `esoul-guidelines sync` after the content was moved out of the managed block, not by editing the block.

### Narrow runs

```bash
php artisan test --parallel tests/Feature/<Area> tests/Unit/<Area>   # the touched area, before a commit
php artisan test --filter=<TestName>                                  # one behaviour while editing
```

The whole suite runs once on the code that will be pushed, not after every edit ([testing.md](testing.md#testing-workflow)); the test groups are in [testing.md](testing.md#test-groups).

### Frontend

```bash
pnpm build
```

## Static analysis

- Larastan runs PHPStan at **level 10** over `app/`, with `bleedingEdge`. The baseline stays empty: a new error is fixed, not baselined.
- An ignore is the narrowest possible (one identifier, one path) with a comment explaining why.
- Test code MAY be analysed as well (`phpstan/phpstan-phpunit`); when it is, type the data a test reads instead of suppressing an error.

## Formatting and lint autofixes

```bash
vendor/bin/pint --dirty --format agent   # PHP files changed in the working tree
composer pint                            # the whole PHP tree
```

- `pint.json` is the PHP formatting contract: the `laravel` preset plus the project rules declared there, including `declare(strict_types=1)`. The project does not claim blanket PSR-12.
- Mutating commands are explicit developer actions. Run them deliberately, review the diff, then rerun the read-only checks. CI uses only the read-only commands (`composer cs`).

## Tool caches

PHPStan, PHPUnit, Pint, ESLint, Prettier and Vitest keep their caches in the gitignored `tmp/` directory, which Jenkins persists between builds. Delete `tmp/` if a cached result looks stale.

<!-- from: package/mutation-testing -->
On LSR, Infection's cache is `temp/tools/infection`, next to the other tool caches.

## Code generators

- Commands, queries and handlers: `make:cqrs-command`, `make:cqrs-query`, always with `--handler` and `--return` ([cqrs.md](cqrs.md#creating-commands-and-queries)).
- Everything else Laravel generates (`make:model`, `make:migration`, `make:policy`, `make:request`, `make:test`) is moved into its layer and module before committing ([architecture.md](architecture.md)).

## Laravel Boost

- Laravel Boost, when installed, generates its own block in `AGENTS.md` between `<laravel-boost-guidelines>` tags from `.ai/guidelines/` and the installed packages. **Never edit inside that block**; `php artisan boost:update` rewrites it.
- The project guidelines live in `docs/project_guidelines/` and are the authority wherever they conflict with generated Boost text. In particular, Boost's advice to deploy with Laravel Cloud does not apply ([deployment.md](deployment.md)).
- Skills live in `.agents/skills/` and are committed; `.claude/skills/<name>` links to them.
- `boost.json` and `.mcp.json` are gitignored: every developer runs `php artisan boost:install` once after cloning. **`composer update` runs `php artisan boost:update`** (the `post-update-cmd` script), which refreshes the guidelines and skills; commit the result only when updating them was the point of the work.
- Boost registers its commands only with `APP_ENV=local` or `APP_DEBUG=true`, so a fresh checkout needs its `.env` first. Its database tools need the database reachable, so the MCP server runs in the container (`docker compose exec -T laravel php artisan boost:mcp`).

## PHP conventions

- When chaining from a newly instantiated class, write `new Foo()->bar()`; the only parentheses are the constructor call.
- Long-running queue workers do not clear `once()` between jobs; keep job-dependent memoization on job-local objects.

## Documentation checks

When the project keeps application documentation that is built to PDF:

```bash
docs/documentation validate
docs/documentation build
```

The build requires Docker; PDFs are written to the gitignored `docs/pdf/` ([documentation.md](documentation.md#generated-documentation)).

## Known pitfalls

- A migration that passes on SQLite can fail on the production engine; the engine layer (`package/mariadb`, `package/postgres`) lists the known traps. Run migrations and queries on the production engine in the `db-engine` group ([testing.md](testing.md)); identifier length is covered in [architecture.md](architecture.md#persistence).
- PHPStan reports "no files to analyse" on a new project whose `app/` is still empty. Guard that step in the pipeline; do not disable the analysis.

<!-- from: package/mariadb -->
- On MariaDB and MySQL a `timestamp()` column without `nullable()` or a default fails under strict mode (error 1067), and `ONLY_FULL_GROUP_BY` rejects a `SELECT` expression that differs from the `GROUP BY` one. Both pass on SQLite.

## Mutation testing (local, optional)

<!-- from: package/mutation-testing -->
```bash
composer mutation
```

`composer mutation` runs Infection on your machine before you push. It is optional, never a CI gate and sets no score threshold. How to read the output and handle escaped mutants is described in the mutation testing section of [testing.md](testing.md#mutation-testing).

## Internationalisation

<!-- from: package/i18n -->
### Files and what is generated

| Path | Kind |
|---|---|
| `lang/locales.json` | committed: `source`, `default`, ordered `locales` |
| `resources/text-catalog/*.neon` | committed: the copy, in the source language |
| `lang/gettext/<locale>/LC_MESSAGES/catalog.po`, `laravel.po` | committed: translations (the source locale's `catalog.po` is rewritten from NEON by every compile) |
| the POT, MO and PHP catalog files under `lang/gettext/`, `bootstrap/cache/text-catalog.php`, `<js-root>/i18n/generated/` | build output: ignored, never edited and never committed |

- The locale list is edited in `lang/locales.json` only ([architecture.md](architecture.md#source-and-default-language)); `config/text-catalog.php`, `config/lsr-translations.php`, `vite.config.ts` and the frontend locale map read it.
- A generated file that is wrong is fixed in its source (NEON, a PO file, the locale list) and regenerated.

### Commands

```bash
php artisan texts:cache:compile                    # compile the catalog: POT, PO merge, MO, PHP catalogs, frontend modules
php artisan translations:compile                   # compile the PO files of the other domains (`laravel`) into MO and PHP catalogs
php artisan translations:laravel:extract <locale>  # write the `laravel` POT and merge the locale's PO, seeded from Laravel's own files
php artisan texts:locale:add <locale>              # prepare a target PO of the catalog for a new locale
```

- Both compile commands run in the pipeline's prepare step and in the `php_builder` stage of the production image, in that order, so a missing or fuzzy translation of a listed locale stops the build in CI and in the image ([deployment.md](deployment.md#pipeline)). They exit non-zero on failure and publish nothing partial.
- Nothing compiles at run time and no compile command is added to `artisan optimize` or to a start-up script.
- The Vite plugin validates the generated frontend files and fails the build when they are missing or inconsistent. `PHP_ARTIFACTS_PREGENERATED=true` tells it that the PHP stage has already generated them, so the Node stage needs no PHP.
- After a change of NEON or PO files, run `texts:cache:compile` locally, then the frontend type check and tests, because the type check reads the generated catalog.

### Adding a locale

1. Run `texts:cache:compile` once so the POT is current, then `php artisan texts:locale:add <locale>` (catalog) and `php artisan translations:laravel:extract <locale>` (framework and validation messages, seeded from Laravel's own files for that locale when they exist).
2. Translate both PO files ([The PO round trip](#the-po-round-trip)), leaving no empty or fuzzy entry.
3. Add the locale to `locales` in `lang/locales.json`; the BCP 47 and URL forms of the new locale are checked in `<js-root>/i18n/locales.ts` ([architecture.md](architecture.md#locale-representations)).
4. Run both compile commands and the tests; the compile refuses a listed locale that is incomplete, so list it only when it is translated.
5. Update the locale list in [CONTEXT.md](../../CONTEXT.md) in the same change.

### The PO round trip

- Translators work on PO files, never on NEON files and never on generated files. The source copy is changed only in NEON, in the source language; translators receive the change as new or fuzzy entries in the other locales' PO files.
- Poedit and Weblate both work on the committed PO files. A translator's change is committed as the PO file, reviewed like any change, and reaches the build through the compile.
- A source change makes the translations of that key fuzzy; the compile refuses fuzzy entries, so the translator confirms or rewrites each one before the build passes. A PO file's header (`Plural-Forms`, `Language`) is not edited by hand.
- Upgrading Laravel can change the English source texts of the framework's messages. Rerun `translations:laravel:extract` for each listed locale and translate the entries it marks fuzzy; the loader falls back to Laravel's own text for a key that changed, so nothing breaks in between, but the page is then in two languages until the entry is translated.
- The source locale's `catalog.po` is regenerated by every compile and is not translated by hand.

### Translation driver

- `TRANSLATIONS_DRIVER` is `native` (the default) or `php` ([architecture.md](architecture.md#translation-driver)). It is set in `.env.example` and in the deployment's environment; the image has `ext-gettext` for `native` and does not need it for `php`.
- Under the `native` driver on glibc, a listed locale that the OS does not have (`locale -a`) leaves text untranslated without an error; the non-source-locale test run on the image catches it ([testing.md](testing.md#internationalisation)).

> Local additions go below this managed block. Content outside the block is preserved when the guidelines are synced.
<!-- esoul-guidelines:end tools -->
