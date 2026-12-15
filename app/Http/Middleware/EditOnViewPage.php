<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One layout to edit a record (client, 18 Dec 2026: Edit on a list opened another form than View, then Edit). The
 * old edit page of a record whose view page edits in place is not shown: its address opens the view page with its
 * boxes ready (?edit=1), so the Edit of a list, an old link and View -> Edit all end on the same page.
 */
class EditOnViewPage
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && preg_match('#/edit/?$#', $request->getPathInfo())) {
            return redirect()->to(preg_replace('#/edit/?$#', '', $request->url()).'?edit=1');
        }

        return $next($request);
    }
}
