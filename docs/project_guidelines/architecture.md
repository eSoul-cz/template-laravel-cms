<!-- esoul-guidelines:begin architecture -->
# Project guidelines - Architecture

The application is a Laravel monolith: business operations are commands and queries (`esoul-cz/laravel-cqrs`) and there is one database. The user interface is the project's variant: Inertia with Vue pages, a Filament admin panel, or both. The versions are named only in [tools.md](tools.md#versions). The project's ADRs record every decision that deviates from this file.

| Part | Technology | Where | Details |
|---|---|---|---|
| User interface | The project's variant: Inertia and Vue pages and/or a Filament admin panel | `App\Infrastructure\Http`, plus the variant's own directories | [frontend.md](frontend.md) |
| Business operations | Commands and queries via `esoul-cz/laravel-cqrs` | `App\Domain\CQRS` | [cqrs.md](cqrs.md) |
| Business rules and calculations | Framework-free value objects, enums, domain services | `App\Domain\<Module>` | this file |
| Database | The engine the project's ADR chooses in production, SQLite `:memory:` in tests | `database/` | [testing.md](testing.md#database-in-tests) |
| Runtime | Docker images built by Jenkins, deployed by Komodo | `docker/`, `Jenkinsfile` | [deployment.md](deployment.md) |

## Layers

### `App\Domain\<Module>` - the framework-free core

- Contains value objects (money, quantities, rates), enums, domain services and calculators, and the typed domain exceptions (`App\Domain\Exception`) that report a broken business rule.
- MUST NOT reference `Illuminate\Database`, an Eloquent model, a facade, the container, the request or the session. It takes plain values and returns plain values, so every rule and formula is unit-tested without a database.
- Value objects used by several modules live in `App\Domain\ValueObjects`; everything else lives in the module that owns it.
- The one exception is `App\Domain\Providers` (next section). A package layer MAY additionally allow the types of the domain model its package provides, and says so in its own architecture file.

### `App\Domain\Providers` - service providers

- Service providers live in `App\Domain\Providers` (`AppServiceProvider` and the provider of an admin panel, when the project has one) and are listed in `bootstrap/providers.php`.
- A provider binds contracts to implementations, so it uses the container, facades and `App\Infrastructure`. **It is the one place in `App\Domain` that may**, and the layer architecture test exempts exactly this namespace ([testing.md](testing.md#architecture-tests)). A provider holds wiring only, never a business rule.

### `App\Domain\CQRS` - commands, queries and their handlers

- Commands live in `App\Domain\CQRS\Command\<Module>`, queries in `App\Domain\CQRS\Query\<Module>`, each next to its handler ([cqrs.md](cqrs.md)).
- Handlers MAY read and write the Eloquent models in `App\Infrastructure\Models`. **They are the single place a business operation touches persistence**, and they own the transaction and the locks.
- Handlers delegate every calculation and business rule to the framework-free core ([cqrs.md](cqrs.md#writing-commands)).

### `App\Application`

- `App\Application\Dto\<Module>`: the DTOs queries return; what pages and exporters receive.
- `App\Application\Event\<Module>`: events a module raises for others, readonly, carrying ids.
- `App\Application\Contract`: interfaces the infrastructure implements (external clients, storage, exporters, the change history recorder). The container binds the implementation. These are the ports to side effects that handlers call; an interface that core types implement (for example a translatable domain exception) is not a port and lives in `App\Domain`, next to the types.
- Contains no business rule and no persistence, and never references a vendor SDK class. Its DTOs are plain data, so the framework-free core MAY use them ([Dependency direction](#dependency-direction)).

### `App\Infrastructure`

- Eloquent models (`App\Infrastructure\Models`, including `User`), controllers (`App\Infrastructure\Http\Controllers`), middleware (`App\Infrastructure\Http\Middleware`), form requests (`App\Infrastructure\Http\Requests`), policies, casts, external clients (`App\Infrastructure\Integration\<System>`), exporters, console commands, jobs and listeners.
- Contains no business rule. Controllers, console commands, listeners and jobs dispatch commands and execute queries.
- **Controllers stay thin**: authorize through the policy, validate in a form request ([requests-and-validation.md](requests-and-validation.md)), dispatch the command that the request maps itself to ([Mapping to commands and queries](requests-and-validation.md#mapping-to-commands-and-queries)) or execute the queries the page needs, return the response. Nothing else.

### Dependency direction

- `App\Domain` MUST NOT depend on `App\Application` or `App\Infrastructure`, except `App\Domain\Providers` (above) and the CQRS handlers below. The one part of `App\Application` the framework-free core MAY use is `App\Application\Dto`: a calculator MAY take and return those DTOs, because they are plain data. The core depends on nothing else in the application.
- CQRS handlers depend on the core, on `App\Application` (DTOs, events, contracts) and on the models in `App\Infrastructure\Models`, nothing else in `App\Infrastructure`. They never depend on controllers, requests or the session. Handlers talk to external systems through the contracts in `App\Application\Contract`; the container binds the implementation.
- `App\Application` MUST NOT depend on `App\Infrastructure`.
- `App\Infrastructure` depends on the commands, queries and DTOs. Models MAY use domain enums and value objects through casts.
- A repository interface MUST NOT be introduced unless a second implementation actually exists. A handler uses the Eloquent model directly.

The boundaries inside `App\Domain` (the core, `App\Domain\CQRS` which touches Eloquent, and `App\Domain\Providers`) run through the middle of a layer, so they are enforced by an architecture test that is a named exception in [testing.md](testing.md#architecture-tests).

### Fixing a layer-dependency violation

A violation reported by the layer test ([testing.md](testing.md#architecture-tests)) is fixed by moving code to the layer that may hold it, not by relaxing the rule. The class keeps its name and behaviour; only the namespace changes, and every caller and test moves with it in the same change.

- **A. Persistence or a framework call in the domain core.** The class moves into `App\Domain\CQRS` (for example next to the commands or queries it serves) as a collaborator of the handler that calls it. The pure rules stay in the core: a class is split when it mixes the two, and only the part that touches persistence or the framework moves.
- **B. A DTO that builds itself from a model or an HTTP class** (a `fromModel()` factory in `App\Application\Dto`). `App\Application` does not depend on `App\Infrastructure`, so the mapping moves to the side that owns the model: a `to<Dto>()` method on the model, or the query handler that builds the DTO ([Constructing commands and queries](cqrs.md#constructing-commands-and-queries)). A core class that takes or returns an `App\Application\Dto` is not a violation.
- **C. A handler that needs infrastructure other than a model.** Decide by the nature of the dependency:
  - pure framework glue (no persistence, no side effect) MAY stay in the core where the rules of the layer allow it, including the types a package layer allows;
  - a helper that persists moves to `App\Domain\CQRS`, as in A;
  - a side effect (mail, notification, cache or read-model refresh, an external call) goes behind an interface in `App\Application\Contract`; the handler depends on the contract and the infrastructure implements it ([Dependency direction](#dependency-direction)).
- A listener or other class that dispatches commands belongs to `App\Infrastructure`, not to the core.
- An exception to the layer rule is the last resort. It is recorded in the project part of this file (what it covers and why) and in the layer test, and a test failure on any other class is fixed by A, B or C.

## Modules

Module boundaries are namespaces inside the layers, not separate packages. Each module owns its data and exposes behaviour through its commands and queries; other modules ask, they do not reach in. The project lists its modules and what each owns in its architecture ADR (or its plan), not in `CONTEXT.md`. Each external system is one namespace, `Integration\<System>`.

- A module MUST NOT read another module's Eloquent model. Cross-module reads execute the owning module's query. Reaching into another module's model is `Major` in review even when it works.
- A module MUST NOT write another module's data. It dispatches that module's command.
- Code shared by several modules (`App\Domain\ValueObjects`, contracts) depends on no module.

## Persistence

- Migrations are forward-only. A deployed migration is never edited; a mistake is corrected by a new migration. A migration MUST be safe to run while the previous release still serves traffic: add first, remove in a later release.
- Every table scoped to a tenant, customer, sales channel or legal entity carries that scope explicitly. A query that can return another scope's data is a bug, not a filter to add later.
- A yes/no fact SHOULD be stored as a nullable timestamp of when it became true (`archived_at`, not `is_archived`). A plain boolean remains fine where the moment carries no meaning.
- A column with more than two values is mapped to a PHP backed enum through a cast, and the database constrains it as the engine layer says (`package/mariadb`, `package/postgres`). Values the client manages as data (types, tags, categories) are tables, not enums.
- Generated table, column, index and foreign key names MUST stay within the identifier limit of the production engine (the engine layer states it); give long ones an explicit short name. The suite checks this ([testing.md](testing.md#database-in-tests)).
- Money columns hold integer minor units (`BIGINT`); exact decimals are `DECIMAL` with the scale the source material uses. `FLOAT` and `DOUBLE` are never used for money or quantities.
- Translatable content is stored in JSON columns keyed by locale, one row per entity, never a second row per language.

### Schema changes only in migrations

- A schema change (creating, altering or dropping a table, column or index) lives in a migration, never in a handler, job, controller, listener or console command that runs with the application. A large data operation that needs a work table uses a temporary table, or runs as a migration or an explicit Artisan command that takes a lock.

### Queries that stay correct on real data

- Every sorted or paginated list ends its ordering with a unique key (the primary key) and decides where `NULL` values sort. Without the tiebreaker pages overlap and skip rows, and the engines differ in where `NULL` sorts by default.
- A join or a correlated subquery on a mapping table (codes to ids, external keys to records) MUST match at most one row per outer row: back it with a unique index. A MariaDB or MySQL `_ci` collation compares case and accents insensitively, so keys that differ only in case or accents collide; check the collation of a text key.
- A count reported back (imported, updated, skipped) comes from the rows the statement affected, not from a total computed beforehand.
- Check-then-act on shared state is covered by the locking rule in [cqrs.md](cqrs.md#writing-commands).

## Money

The principles are in [domain.md](domain.md#money). On this stack:

- An amount is a project value object (`App\Domain\ValueObjects\Money`: integer minor units and a currency, arithmetic only within one currency), mapped to a `BIGINT` column by a cast.
- Exact decimals (rates, coefficients, percentages) are `BcMath\Number` or decimal strings computed with bcmath.
- **One rounding mode for the whole application, half away from zero by default** (`RoundingMode::HalfAwayFromZero`). A project that needs another mode (for example half-even for a tax rule) records it in its money ADR; one mode per application either way. It is applied at one place per calculation chain, inside the framework-free core, and is never chosen at a call site. PHP `round()` is never used on money.
- **A float never carries money, not even for display.** `float()` is never called on money input, and the formatter does not hand an amount to ICU as a float (`NumberFormatter::formatCurrency()` takes one): it builds the string from the integer or decimal-string parts.
- Numbers are formatted on the server by one formatter per kind (money, quantity, date, percentage); the frontend renders the string it receives.

## MariaDB and MySQL

<!-- from: package/mariadb -->
- Table, column, index and foreign key names MUST stay within 64 characters; the engine rejects longer ones. Give a long generated name an explicit short one ([Persistence](#persistence)).
- A column with more than two values SHOULD be a native `ENUM`, mapped to a PHP backed enum through a cast.

## Admin panels

<!-- from: package/filament -->
An admin panel built on Filament is a separate user interface: the frontend rules of the Inertia pages do not apply to it.

- Its panel provider is `App\Domain\Providers\Filament\AdminPanelProvider`, listed in `bootstrap/providers.php`. Like every provider it holds wiring only, never a business rule.
- Filament resources MAY be used for plain CRUD: maintaining data that carries no business rule beyond validation.
- A custom action that performs a business operation dispatches the corresponding command ([cqrs.md](cqrs.md)) instead of reimplementing it.
- The panel's language is the signed-in user's choice (`users.locale`), else the application's locale (`APP_LOCALE`). A middleware of the panel sets it before the panel renders, because the panel does not run in the `web` group, and a language item in the panel's user menu changes it. It is independent of the content languages the panel edits. Filament's own interface follows it from Filament's translation files; text the project adds to the panel follows it too and, where the project has the text catalog (`package/i18n`), is catalog copy.

## Internationalisation

<!-- from: package/i18n -->
The project's text is a catalog (`lsr/text-catalog`, `lsr-text-catalog`, `lsr/translations`): copy is written once in NEON, translated in gettext PO files and rendered by Blade, PHP code and Vue from the same keys. This section is the architecture of that catalog; the frontend side is in [frontend.md](frontend.md#internationalisation), the checks in [testing.md](testing.md#internationalisation) and the commands in [tools.md](tools.md#internationalisation). The general rule that user-facing text is never hard-coded is in [domain.md](domain.md#languages-and-locales).

### Source and default language

- The **source locale** is the language the NEON copy is written in; the **default locale** is the language a visitor gets without a choice. They are the project's choice and may differ. Both are recorded in [CONTEXT.md](../../CONTEXT.md) and in `lang/locales.json` (`source`, `default`, `locales`).
- The template starts with one value for both; that is a starting value, not a rule. No code, test, URL or guideline text MAY assume a particular language: a locale is named only in `lang/locales.json`, and every consumer (the PHP configs, `vite.config.ts`, the frontend locale map) reads it.
- Changing the source locale rewrites the NEON copy and retranslates every other locale. It is a deliberate change, recorded in `CONTEXT.md`, not an edit of the file.

### What is catalog copy

- Everything the application shows to a user as interface text is catalog copy and lives in NEON under `resources/text-catalog/`: labels, headings, buttons, empty states, notifications, mail copy, application validation messages and attribute names, and the text of generated documents and exports. NEON is the **only** home of such text; a template, component, controller, notification or enum label MUST NOT hold a literal string for it.
- Not catalog copy:
  - Content that users or administrators write and edit at runtime stays in the database, in JSON columns keyed by locale ([Persistence](architecture.md#persistence)). It is not copied into NEON or PO files.
  - Filament's own interface (its pages, tables, forms, actions and notifications) stays on Filament's translation files. A wording fix of it is an override in `lang/vendor/<namespace>/<locale>/`, never a copy of Filament's strings into the catalog. Text the project adds to a panel (labels, headings, helper texts, notifications, the messages of its own rules) is catalog copy, also when only administrators see it.
  - Identifiers, enum values, route names, log and exception messages that no user reads, and developer-facing configuration errors are not translated.
- A string that is shown to users in one place and also asserted or logged elsewhere is still one key; code never compares or branches on translated text.

### Keys

- A key is semantic: the group is the feature or the page branch that owns the copy (`checkout`, `account.orders`), and the leaf names the role of the text (`submitButton`, `emptyState`), not its wording. A key MUST NOT be the sentence itself.
- Every segment is camelCase. A NEON file has one root, equal to its file name; its directory prefixes the key. The group of a key is its root segment, so a page branch and its NEON file move together.
- Copy used by several page branches lives in a group of its own named for what it is (`common`, `validation`), not in the group of the first consumer. Moving copy outward follows the rule for code ([frontend.md](frontend.md#project-structure-and-locality)).
- Plurals are the sibling leaves `one` and `plural`, never a count concatenated with a translated noun. Rich text is an explicit `html` leaf. Variable parts are named placeholders (`%{name}`), never a sentence assembled from fragments: word order differs between languages.
- A context that distinguishes two meanings of the same wording is two keys.
- A key is renamed or removed together with every use in the same change; the compile reports the rest. Existing translations of a renamed key are re-entered, so a rename that only improves taste is not made.

### One locale authority

- The active locale of a request is Laravel's (`App::setLocale()`), set by the `SetLocale` middleware before `HandleInertiaRequests`. The translator, the framework's messages, mails, queued notifications and generated URLs read it; nothing else keeps a second current locale.
- The frontend never decides the locale. It follows the `locale` prop the backend shares, and a change of language is a request to the backend that answers with the page in the new locale ([frontend.md](frontend.md#locale-follows-the-backend)).
- Code that runs outside a request (a queued job, a mail, an export, a console command) takes its locale from the data it works for (the recipient's stored choice, the order's locale) and sets it explicitly for the duration of the work. It never relies on whatever the worker last served.
- A visitor's choice is stored once (cookie or user profile, as the project decides) and read only by the middleware and the language switch.
- An admin panel takes its language from the signed-in user (`users.locale`, else `APP_LOCALE`), set by a middleware of the panel (the rule is in `package/filament`, *Admin panels*), not from the URL or the visitor's choice. The panel's language is independent of the content languages the panel edits, and the copy the project adds to the panel follows it.

### Locale representations

One locale has three spellings, each for one purpose. They MUST NOT be mixed or converted by string manipulation at the call site; one typed mapping (`<js-root>/i18n/locales.ts` on the frontend and the locale list on the backend) produces them.

| Purpose | Form | Example |
|---|---|---|
| Catalog, gettext, PO files, OS locale, `lang/locales.json` | `ll_CC` | `de_DE` |
| `<html lang>`, HTTP headers, `hreflang`, `Intl` | BCP 47, `ll-CC` | `de-DE` |
| URL segment | language only, lower case | `de` |

(The example is an illustration; the project's locales are the ones in `lang/locales.json`.) An underscore form is never passed to `<html lang>` or `Intl`, and a URL segment is never used as a catalog key or a gettext locale.

### URLs per locale

- The default locale has no URL prefix; every other locale has its URL segment as the first path segment. A URL is answered in the locale it names, and a generated link keeps the locale of the current request.
- A visit to `/` goes to the visitor's stored choice or, without one, to the best `Accept-Language` match among the configured locales. Every other URL is never redirected by `Accept-Language`: a URL is stable content.
- A request for a locale that is not in the list is a `404`, not a silent fallback to the default.
- Existing routes are not duplicated per locale by hand. A project that needs another scheme (every locale prefixed, session-only resolution for a logged-in application) changes the one resolver the template provides, and the scheme stays compatible with `route:cache` and with the generated route functions of the frontend.
- A public page lists `hreflang` alternates for every locale it exists in, itself included, with absolute URLs and reciprocal links, and `<html lang>` carries the page's BCP 47 locale. A locale a page has no translation for is omitted from the alternates and from the sitemap ([public-website.md](public-website.md)).
- A page that is not public (a logged-in area) MAY resolve the locale from the user's setting instead of the URL; that is the recorded exception to the two rules above, not a second mechanism in the same area.

### Framework and validation messages

- Laravel's own messages (validation, authentication, passwords, pagination) come from the gettext domain `laravel`, through the loader of `lsr/translations` (`lsr-translations.laravel.enabled`); they are translated in PO files like the copy and compiled with it. A key that is missing there falls back to Laravel's own language files.
- The project's validation messages and attribute names are catalog copy and use the catalog domain `catalog`. They are never written into `lang/*.php` or `lang/*.json`.
- Two translation systems are not mixed in one message: Laravel's `__()` and `trans()` are for the framework's groups served by the `laravel` domain, and application code uses the catalog (`langText()` in PHP, `@langText` in Blade, the facade in Vue).
- A locale with no `laravel` PO is not listed in `lang/locales.json`: its framework and validation messages would be in another language than the page.

### Dates, numbers and money

- Gettext translates messages only. Dates, numbers, money, lists and relative times are formatted with the BCP 47 locale by `Intl` (frontend) and the project's shared formatters (backend), never by a translation key that holds the formatted value ([domain.md](domain.md#time-and-dates), [domain.md](domain.md#money)).
- Storage and transport formats (ISO 8601, decimal strings, currency codes) are locale-independent.

### Translation driver

- `lsr-translations.driver` (environment `TRANSLATIONS_DRIVER`) selects how the compiled catalog is read, and both drivers return the same text:
  - `native` (the default) uses PHP's gettext extension and the compiled MO files. It needs `ext-gettext` and the OS locale, keeps its locale in the process and so MUST NOT run in a threaded runtime (FrankenPHP, Octane with threads).
  - `php` reads compiled PHP catalogs and keeps the locale per request. It needs neither the extension nor OS locales; it is the choice for a threaded runtime and for a host without `ext-gettext`.
- The driver is configured, never detected from the loaded extensions. The image that sets a driver contains what the driver needs, and the test suite runs under the driver production uses ([testing.md](testing.md#internationalisation)).
- Production never compiles or edits a catalog while serving requests: the compiled artifacts are part of the image ([tools.md](tools.md#internationalisation)).

> Local additions go below this managed block. Content outside the block is preserved when the guidelines are synced.
<!-- esoul-guidelines:end architecture -->
