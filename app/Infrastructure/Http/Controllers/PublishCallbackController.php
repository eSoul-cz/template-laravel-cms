<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Infrastructure\Http\Middleware\AuthenticateCmsToken;
use App\Infrastructure\Http\Requests\PublishCallbackRequest;
use App\Infrastructure\Models\Publish;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Http\JsonResponse;

/**
 * POST /cms-api/v1/publishes/{publish}/status: a site's build reports the result of a publish (body in
 * {@see PublishCallbackRequest}). The token must be the callback token of the publish's site; another site's token sees no
 * such publish (404).
 */
final readonly class PublishCallbackController
{
    public function __invoke(PublishCallbackRequest $request, Publish $publish): JsonResponse
    {
        if ($publish->site_id !== AuthenticateCmsToken::site($request)->id) {
            return response()->json(['message' => 'not found'], 404);
        }

        $outcome = CommandBus::dispatch($request->toCommand($publish));

        return response()->json(['status' => $outcome->status->value]);
    }
}
