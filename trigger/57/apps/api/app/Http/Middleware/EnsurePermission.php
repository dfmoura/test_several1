<?php

namespace App\Http\Middleware;

use App\Support\RbacCatalog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePermission
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Não autenticado.');
        }

        $user->loadMissing('role.permissions');

        $ok = false;
        foreach ($permissions as $perm) {
            if ($user->canPermission($perm)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            abort(403, 'Sem permissão: '.implode(' | ', $permissions));
        }

        if ((bool) config('literp.sod_enforce', true) && ! $user->isAdmin()) {
            foreach (RbacCatalog::sodPairs() as [$a, $b]) {
                if ($user->canPermission($a) && $user->canPermission($b)) {
                    $touched = array_intersect($permissions, [$a, $b]);
                    if ($touched !== []) {
                        abort(403, "SoD: não combine {$a} com {$b} no mesmo usuário.");
                    }
                }
            }
        }

        return $next($request);
    }
}
