<?php

declare(strict_types=1);

// Czech messages of the validation rules the form endpoint uses. A rule missing here falls back to English
// (APP_FALLBACK_LOCALE); a project that needs every rule in Czech takes a complete file, e.g. from laravel-lang/lang.
return [
    'email' => 'Pole :attribute musí být platná e-mailová adresa.',
    'max' => [
        'string' => 'Pole :attribute může mít nejvýše :max znaků.',
    ],
    'required' => 'Pole :attribute je povinné.',
    'string' => 'Pole :attribute musí být text.',
];
