<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Infrastructure\Cms\ClientAddressHasher;
use App\Infrastructure\Cms\FormOrigins;
use App\Infrastructure\Http\FormResponder;
use App\Infrastructure\Http\Requests\SubmitContactFormRequest;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Symfony\Component\HttpFoundation\Response;

/** POST /forms/contact: the contact form of a site (docs/forms.md); the request's origin says which site. */
final readonly class ContactFormController
{
    public function __invoke(SubmitContactFormRequest $request, ClientAddressHasher $hasher, FormResponder $responder, FormOrigins $origins): Response
    {
        $siteId = $origins->siteIdFor($responder->requestOrigin($request));
        $outcome = CommandBus::dispatch($request->toCommand($hasher->hash($request->ip()), $siteId));

        return $responder->respond($request, $outcome);
    }
}
