<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Infrastructure\Filament\PanelLanguage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the admin panel in the signed-in user's language. The panel is not in the `web` group, so it sets the locale
 * itself; it is persistent, so Livewire's update requests of the panel get the same language as the page.
 */
final class SetPanelLanguage
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = PanelLanguage::chosenBy($request->user());
        if ($locale !== null) {
            App::setLocale($locale);
        }

        return $next($request);
    }
}
