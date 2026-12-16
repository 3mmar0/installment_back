<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !$user->isPlatformAdmin()) {
            abort(403, 'هذا الإجراء متاح لمسؤول المنصة فقط');
        }

        return $next($request);
    }
}
