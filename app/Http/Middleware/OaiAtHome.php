<?php

namespace App\Http\Middleware;

use App\Http\Controllers\OaiController;
use App\Journal\Seo\Oai\OaiPmh;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers OAI-PMH requests sent to the home page ("/?verb=Identify") like
 * /oai does, for validators and harvesters that were given the site's address
 * instead of the OAI-PMH base URL. The response still names /oai as the base URL.
 */
class OaiAtHome
{
    public function __construct(private OaiController $controller, private OaiPmh $oai) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() || $request->path() !== '/' || ! $request->query->has('verb')) {
            return $next($request);
        }

        return ($this->controller)($request, $this->oai);
    }
}
