<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishing to the public site is the owner's alone.
 *
 * The client, on 25 Aug: "how will I manage the editable blogs and storefront
 * promotions etc, and New listings. These changes should come from me only."
 *
 * Viewers can look, support staff cannot reach it at all, and only an admin may
 * change what the public sees. Enforced here rather than hidden in a template,
 * because a hidden button is not a permission.
 */
class OnlyOwnersPublish
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('web')->user();

        if (! $user instanceof \App\Models\User || ! $user->isAdmin()) {
            return redirect()
                ->route('admin.content.posts.index')
                ->with('error', 'Only the account owner can publish to the storefront.');
        }

        return $next($request);
    }
}
