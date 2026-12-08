<?php

declare(strict_types=1);

return [
    /*
     * The languages an administrator can choose for the admin panel from its user menu (`ADMIN_LOCALES`, comma separated,
     * for example `cs,en`). Filament ships its own interface in each of them. A user without a choice, or with one the list
     * no longer holds, gets `APP_LOCALE`, so the list names `APP_LOCALE` too. Empty: the panel runs in `APP_LOCALE`.
     */
    'locales' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('ADMIN_LOCALES', ''))))),
];
