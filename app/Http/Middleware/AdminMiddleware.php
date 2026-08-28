<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    // public function handle($request, Closure $next)
    // {
    //     if(auth()->check() && auth()->user()->role == 'admin'){
    //         return $next($request);
    //     }

    //     abort(403);
    // }

     public function handle(Request $request, Closure $next): Response
    {
        // Sent to the named route rather than a literal '/login'.
        //
        // There is no route at '/login' and none named 'login' — the admin panel
        // lives under a configurable secret prefix, so its login is
        // '<prefix>/central-vault-login'. Redirecting to the literal path sent every
        // unauthenticated visitor to a 404 instead of the login form, and changing
        // ADMIN_PREFIX would have broken it again.
        /*
         * The staff guard, named explicitly.
         *
         * The storefront has its own guard over its own table, and a signed-in
         * shopper is not a partly-authenticated member of staff. Reading whoever the
         * default resolver happens to return meant a Customer could reach the check
         * below and produce a 500 rather than a redirect, because a shopper has no
         * canAccessAdminPanel(). Naming the guard makes that unrepresentable.
         */
        $user = auth('web')->user();

        if (! $user instanceof \App\Models\User) {
            return redirect()->route('admin.login');
        }

        // Viewers get in but cannot change anything; ReadOnlyForViewers enforces
        // that. Keeping the two separate means the question "who may look" and the
        // question "who may act" are answered in one place each.
        if (! $user->canAccessAdminPanel()) {

            auth('web')->logout();

            return redirect()->route('admin.login')
                ->with('error', 'You do not have permission to access the admin panel.');
        }

        return $next($request);
    }
}
