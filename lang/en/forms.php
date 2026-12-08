<?php

declare(strict_types=1);

// The answers of the form endpoint (POST /forms/contact) to the visitors of the sites, in the language of their page
// (UseFormLocale). A project translates them into each language of its sites: lang/<language>/forms.php.
return [
    'outcomes' => [
        'sent' => 'Thank you, your message has been sent.',
        'invalid' => 'Please check the form and try again.',
        'origin_forbidden' => 'This website is not allowed to send messages.',
        'rate_limited' => 'Too many messages from your address. Please try again later:alternative.',
        'captcha_missing' => 'Enable JavaScript:alternative to send this form.',
        'captcha_failed' => 'We could not verify that you are human. Please try again:alternative.',
        'captcha_unavailable' => 'The spam check is not available right now. Please try again later:alternative.',
        'unavailable' => 'The form is temporarily unavailable. Please try again later:alternative.',
        'failed' => 'Your message could not be saved. Please try again later:alternative.',
    ],
    // Appended where a message has :alternative, when the site has a contact e-mail.
    'alternative' => ' or contact us at :contact',
    'return_to' => 'The :attribute must be a URL on an allowed origin.',
    'attributes' => [
        'name' => 'name',
        'email' => 'e-mail',
        'message' => 'message',
        'return_to' => 'return address',
        'recaptcha_token' => 'spam check',
    ],
];
