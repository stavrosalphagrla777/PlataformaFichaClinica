<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Recuperación de contraseña vía API: solicitud de enlace y aplicación del token.
 * El correo SMTP real y su entrega deben validarse por Alexis antes del despliegue.
 */
class PasswordResetController extends Controller
{
    /** Solicita enlace de restablecimiento sin revelar si existe el usuario. */
    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $status = Password::sendResetLink($request->only('email'));

        // Siempre devolvemos 200 para no revelar si el correo existe o no
        return response()->json(['message' => 'Si el correo existe, recibirás un enlace.']);
    }

    /** Valida token y reemplaza la contraseña; revoca tokens previos. */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|string|confirmed|min:' . (app()->environment('production') ? 12 : 8),
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password)
                ])->setRememberToken(Str::random(60));

                $user->save();

                // Borrar todos los tokens del usuario al cambiar la contraseña
                $user->tokens()->delete();
                if (config('session.driver') === 'database') {
                    \Illuminate\Support\Facades\DB::connection(config('session.connection'))
                        ->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Contraseña restablecida.']);
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }
}