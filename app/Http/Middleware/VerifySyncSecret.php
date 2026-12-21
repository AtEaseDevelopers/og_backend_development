<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the /api/sync/* endpoints the AutoCount plugin calls. The plugin sends the shared secret as X-Sync-Secret;
 * it must match config('og.autocount.sync_secret'). An empty configured secret refuses every request so the
 * endpoints are never open by accident.
 */
class VerifySyncSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('og.autocount.sync_secret');
        $provided = (string) $request->header('X-Sync-Secret');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            abort(401, 'Invalid sync secret.');
        }

        return $next($request);
    }
}
