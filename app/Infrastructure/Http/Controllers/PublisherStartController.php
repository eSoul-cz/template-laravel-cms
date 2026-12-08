<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Infrastructure\Http\Middleware\AuthenticateCmsToken;
use App\Infrastructure\Http\Requests\PublisherStartRequest;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Http\JsonResponse;

/**
 * POST /cms-api/v1/publishes: a publisher reports the build it ran when it started (a code deploy reaches the site this way).
 * The callback token chooses the site; the publish is recorded as finished with the trigger `start` (`201 {publishId}`).
 */
final readonly class PublisherStartController
{
    public function __invoke(PublisherStartRequest $request): JsonResponse
    {
        $publishId = CommandBus::dispatch($request->toCommand(AuthenticateCmsToken::site($request)));

        return response()->json(['publishId' => $publishId], 201);
    }
}
