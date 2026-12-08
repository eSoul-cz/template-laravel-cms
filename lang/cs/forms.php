<?php

declare(strict_types=1);

// Odpovědi formulářového endpointu (POST /forms/contact) návštěvníkům webů, v jazyce jejich stránky (UseFormLocale).
return [
    'outcomes' => [
        'sent' => 'Děkujeme, vaše zpráva byla odeslána.',
        'invalid' => 'Zkontrolujte prosím formulář a zkuste to znovu.',
        'origin_forbidden' => 'Tento web nemůže odesílat zprávy.',
        'rate_limited' => 'Z vaší adresy přišlo příliš mnoho zpráv. Zkuste to prosím později:alternative.',
        'captcha_missing' => 'Pro odeslání formuláře zapněte JavaScript:alternative.',
        'captcha_failed' => 'Nepodařilo se ověřit, že nejste robot. Zkuste to prosím znovu:alternative.',
        'captcha_unavailable' => 'Ochrana proti spamu teď není dostupná. Zkuste to prosím později:alternative.',
        'unavailable' => 'Formulář je dočasně nedostupný. Zkuste to prosím později:alternative.',
        'failed' => 'Vaši zprávu se nepodařilo uložit. Zkuste to prosím později:alternative.',
    ],
    'alternative' => ' nebo nám napište na :contact',
    'return_to' => 'Pole :attribute musí být adresa na povoleném webu.',
    'attributes' => [
        'name' => 'jméno',
        'email' => 'e-mail',
        'message' => 'zpráva',
        'return_to' => 'návratová adresa',
        'recaptcha_token' => 'ochrana proti spamu',
    ],
];
