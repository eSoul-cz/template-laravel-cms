<!-- esoul-guidelines:begin frontend -->
# Project guidelines - Frontend

## Stack

Vite builds the frontend assets, styled with Tailwind CSS, on Node with pnpm. `package.json` and its lockfile are authoritative for versions ([tools.md](tools.md#versions)).

A Filament admin panel is a separate user interface: the Inertia and Vue rules do not apply to it. Only the Vite, Tailwind CSS and command rules of this file hold for its theme.

## Vite and bundling

- Vite builds the frontend assets with the Laravel plugin (`@vite` in Blade views, the Laravel Vite entry points); `pnpm build` is part of CI.

## Tailwind CSS

- Tailwind CSS, configured CSS-first in `resources/css/app.css` (the version is in [tools.md](tools.md#versions)); no JavaScript Tailwind configuration and no deprecated utilities of earlier majors.
- Colours, type, spacing and radii come from the semantic design tokens declared in `app.css` (`@theme`), which mirror the project's design source. Use semantic colours (`bg-background`, `text-foreground`, `text-muted-foreground`, `border-border`); no hex values and no arbitrary values where a token or a standard utility exists.
- New UI works at the application's responsive breakpoints and, when the project supports dark mode, in dark mode.
- Global CSS is limited to tokens, base styles and genuinely global behaviour.

<!-- from: package/filament -->
- A Filament panel is themed with a Filament theme: a CSS file built by Vite and registered on the panel (`viteTheme()`), generated with `php artisan make:filament-theme --pm=pnpm` (without the option Filament uses npm and creates an npm lockfile). The theme and the application's own Blade views follow the Tailwind token rules of this file (tokens in `app.css`, semantic colours, no arbitrary values); the design-system and Vue rules do not apply to them.
- Colours come from the panel's colour configuration and the semantic design tokens, not from hex values in the theme; a utility class does not override a Filament component's internals where a panel option, a colour or a theme token exists.

## Frontend commands

- pnpm is the only package manager ([dependencies.md](dependencies.md#pnpm-repositories)).
- Vite builds the assets: `pnpm dev` serves them during development and `pnpm build` produces the production build that CI runs ([deployment.md](deployment.md#pipeline)).

## Project structure and locality

<!-- from: package/i18n -->
```text
<js-root>/i18n/
├── copy.ts            # runtime facade: langText, langTextPlural, langHtmlText
├── copy.compiled.ts   # compiled facade used by production builds
├── locales.ts         # the three locale representations, read from lang/locales.json
├── sanitize.ts        # the HTML sanitizer of the facade
└── generated/         # build output of the text catalog; never edited, never committed
```

- `<js-root>/i18n/` is the one global home of the copy facade and the locale map. It belongs to no page branch, and no page branch has its own copy of either.
- Copy is not stored in the frontend: the NEON files are the source ([architecture.md](architecture.md#what-is-catalog-copy)), and `generated/` is rebuilt from them. A page branch holds no translation files.

## Internationalisation

<!-- from: package/i18n -->
### Copy only through the facade

- Every text a user reads comes from the catalog through `@/i18n/copy`: `langText()`, `langTextPlural()` and `langHtmlText()`. A component MUST NOT hold a literal string for interface text, including `placeholder`, `title`, `alt`, `aria-label` and the text of a toast, a dialog or a table column.
- `vue3-gettext` is an implementation detail of the facade. No component, composable or page imports it, calls `$gettext` or `useGettext()`, or builds a second catalog. The facade is the only import for copy.
- A key and its placeholders are typed by the generated catalog, so a typo or a missing placeholder fails the type check. A call is never silenced with a cast to make an unknown key compile.
- A plural uses `langTextPlural()` with the sibling `one` and `plural` keys and the count as a named placeholder. A sentence is never assembled from several keys or from a translated word and a variable.
- A shared piece of text (a button label used by several branches) is a key in a shared group ([architecture.md](architecture.md#keys)); a page branch does not import another branch's keys.
- The design system holds no copy ([Design system](#design-system)): its components take text through props and slots, and the consumer supplies it from the catalog.

### Literal keys

- A call passes a key as a string literal, so the production build can replace it and load only the groups a page uses (compiled mode). A key built at run time (`` `shop.${name}` ``) is not allowed.
- Where the key depends on a value, use a finite map with literal keys and select from it:

```ts
const statusLabel = computed(() =>
    ({
        pending: langText('order.status.pending'),
        paid: langText('order.status.paid'),
    })[status.value],
);
```

- The map is typed by the domain value (`Record<OrderStatus, string>`), so a new value without copy fails the type check ([TypeScript](#typescript)). A helper that receives a key from its caller, re-exports the facade functions or calls them optionally breaks compiled mode; the caller passes the translated string instead.
- A build error from the compiled-mode transform is fixed in the code, never by turning compiled mode off.

### HTML in copy

- Markup in copy is an explicit `html` leaf in NEON and is rendered only with `langHtmlText()`. Its result is the only value that may reach `v-html`; any other string, including a prop, a plain `langText()` result and a value from the server, MUST NOT.
- The sanitizer of the facade (`<js-root>/i18n/sanitize.ts`) runs on the final output, after translation and interpolation, and is never replaced by an identity function to make a call pass. Interpolated values are untrusted input.
- Plain text is rendered with normal template interpolation (`{{ }}`), which escapes it.

### Locale follows the backend

- The locale is Laravel's ([architecture.md](architecture.md#one-locale-authority)). The frontend reads the shared `locale` prop and never decides it from `navigator.language`, local storage or a component's state.
- The Inertia entry awaits the catalog's locale before the first page renders, and awaits it again before it renders a page whose `locale` prop differs from the loaded one. A page never renders with a group of the previous locale.
- A language switch goes through `useLocale().switchLocale()`, which posts to the backend and follows its redirect, so the URL, the session or cookie, the translated props, `<html lang>` and the catalog change together. Changing the catalog locale in the browser alone is prohibited.
- One catalog instance exists per Vue app, and per request wherever the application is rendered on a server. A catalog instance is never kept in module state shared between requests ([Composables with module-level state](#composables-with-module-level-state)).
- Frontend code uses the representation each API needs ([architecture.md](architecture.md#locale-representations)): BCP 47 for `Intl`, the catalog form only for the catalog, the URL segment only for URLs. A link to another locale comes from the backend (the `locale` prop or a generated route function that keeps the locale), not from a URL built in a component.

### Dates, numbers and money

- A date, number, currency, list or relative time is formatted with `Intl` or the project's shared formatter, with the BCP 47 locale of the page ([domain.md](domain.md#time-and-dates)). It is never a catalog key that holds a formatted value, and the formatted string is never parsed back.
- A component receives the formatting locale from the `locale` prop (through `useLocale()`), not from a global.

### Generated files

- `<js-root>/i18n/generated/` is build output. It is in `.gitignore`, is never edited by hand and never committed; if it is wrong, fix the NEON or the PO file and rebuild.
- The type check and the tests run after the catalog was generated ([tools.md](tools.md#internationalisation)); a fresh checkout generates it before `pnpm tsc`.

> Local additions go below this managed block. Content outside the block is preserved when the guidelines are synced.
<!-- esoul-guidelines:end frontend -->
