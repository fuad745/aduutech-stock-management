<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the read-only product API with a static shared key.
 *
 * - STOCK_API_KEY empty/unset  => the API is disabled and answers 404.
 * - X-Api-Key missing or wrong => 401.
 */
class VerifyStockApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.stock_api.key');

        if (! is_string($expected) || trim($expected) === '') {
            abort(404);
        }

        $provided = $request->header('X-Api-Key');

        if (! is_string($provided) || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
