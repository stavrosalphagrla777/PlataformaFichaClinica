<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('web')->user();
        if ($user && (!$user->activo ||
            !$user->hasAnyRole(['administrador', 'docente', 'estudiante']) ||
            (app()->environment('production') && str_ends_with(strtolower($user->email), '@ficha.test')))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Cuenta no habilitada para acceder'], 403);
            }
            return redirect()->route('preview.login');
        }
        return $next($request);
    }
}
