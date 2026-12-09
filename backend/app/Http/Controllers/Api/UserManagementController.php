<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CourseAccess;
use App\Support\AccountAccessRevocation;
use App\Support\AdminMutationGuard;
use App\Support\ActivityAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * API de administración de cuentas, estado y roles para clientes con token.
 * La ruta exige rol administrador; mantener alineada con reglas del panel web.
 */
class UserManagementController extends Controller
{
    /** Lista usuarios con filtros y paginación mediante API. */
    public function index(Request $request)
    {
        $query = User::with('roles');

        if ($request->has('rol')) {
            $query->role($request->rol);
        }
        if ($request->has('nivel_educativo')) {
            $query->where('nivel_educativo', $request->nivel_educativo);
        }
        if ($request->has('activo')) {
            $query->where('activo', $request->activo);
        }
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%");
            });
        }

        $users = $query->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ];
        });

        return response()->json(['data' => $users]);
    }

    private function validateAcademicCourse(Request $request): void
    {
        if ($request->rol !== 'estudiante') {
            return;
        }
        $level = $request->nivel_educativo === '3_medio' ? '3.º medio' : '4.º medio';
        if (!CourseAccess::validCourse($request->curso, $level)) {
            throw ValidationException::withMessages(['curso' => 'El curso no corresponde al nivel educativo.']);
        }
    }

    /** Crea cuenta y asigna permisos desde la API. */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string',
            'email' => ['required', 'email', 'max:255', 'unique:users', app()->environment('production') ? 'not_regex:/@ficha\.test$/i' : 'string'],
            'username' => 'nullable|alpha_dash|max:60|unique:users,username',
            "password" => "required|string|min:" . (app()->environment("production") ? 12 : 8),
            'rol' => 'required|in:administrador,docente,estudiante|exists:roles,name',
            'nivel_educativo' => 'exclude_unless:rol,estudiante|required|in:3_medio,4_medio',
            'curso' => 'exclude_unless:rol,estudiante|required|string|max:50',
        ]);

        $this->validateAcademicCourse($request);

        $user = DB::transaction(function () use ($request) {
            AdminMutationGuard::lock($request->user());
            $user = User::create([
                'username' => $request->input('username'),
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'nivel_educativo' => $request->rol === 'estudiante' ? $request->nivel_educativo : null,
                'curso' => $request->rol === 'estudiante' ? $request->curso : null,
                'activo' => true,
            ]);

            $user->assignRole($request->rol);
            ActivityAudit::record($request->user(), 'crear_usuario', 'Alta administrativa API', $user);
            return $user;
        });
        $user->refresh();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ]
        ], 201);
    }

    /** Edita una cuenta existente. */
    public function update(Request $request, User $user)
    {
        $request->validate([
            'name' => 'sometimes|string',
            'email' => ['sometimes', 'required', 'email', 'max:255', 'unique:users,email,' . $user->id, app()->environment('production') ? 'not_regex:/@ficha\.test$/i' : 'string'],
        ]);

        DB::transaction(function () use ($request, $user) {
            AdminMutationGuard::lock($request->user());
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->update($request->only('name', 'email'));
            if ($lockedUser->wasChanged('email')) {
                AccountAccessRevocation::revoke($lockedUser);
            }
            ActivityAudit::record($request->user(), 'actualizar_usuario', 'Edicion administrativa API', $lockedUser);
        });
        $user->refresh();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ]
        ]);
    }

    /** Inhabilita la cuenta y previene nuevos accesos. */
    public function desactivar(User $user, Request $request)
    {
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'No puedes desactivar tu propia cuenta.'], 422);
        }
        DB::transaction(function () use ($user, $request) {
            AdminMutationGuard::lock($request->user());
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->update(['activo' => false]);
            AccountAccessRevocation::revoke($lockedUser);
            ActivityAudit::record($request->user(), 'desactivar_usuario', 'Desactivacion administrativa API', $lockedUser);
        });
        $user->refresh();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ]
        ]);
    }

    /** Habilita una cuenta desactivada. */
    public function activar(User $user, Request $request)
    {
        DB::transaction(function () use ($user, $request) {
            AdminMutationGuard::lock($request->user());
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $lockedUser->update(['activo' => true]);
            ActivityAudit::record($request->user(), 'activar_usuario', 'Activacion administrativa API', $lockedUser);
        });
        $user->refresh();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ]
        ]);
    }

    /** Actualiza rol, nivel educativo y curso. */
    public function asignarRolNivel(Request $request, User $user)
    {
        $request->validate([
            'rol' => 'required|in:administrador,docente,estudiante|exists:roles,name',
            'nivel_educativo' => 'exclude_unless:rol,estudiante|required|in:3_medio,4_medio',
            'curso' => 'exclude_unless:rol,estudiante|required|string|max:50',
        ]);

        if ($request->user()->id === $user->id && $request->rol !== 'administrador') {
            return response()->json(['message' => 'No puedes quitarte tu propio rol de administrador.'], 422);
        }

        $this->validateAcademicCourse($request);

        DB::transaction(function () use ($user, $request) {
            AdminMutationGuard::lock($request->user());
            $user = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $roleChanged = !$user->hasRole($request->rol) || $user->getRoleNames()->count() !== 1;
            $user->syncRoles([$request->rol]);
            $user->update([
                'nivel_educativo' => $request->rol === 'estudiante' ? $request->nivel_educativo : null,
                'curso' => $request->rol === 'estudiante' ? $request->curso : null,
            ]);
            if ($roleChanged) {
                AccountAccessRevocation::revoke($user);
            }
            ActivityAudit::record($request->user(), 'actualizar_rol_nivel', 'Cambio administrativo de rol y nivel API', $user);
        });

        $user->refresh();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'rol' => $user->getRoleNames()->first(),
                'nivel_educativo' => $user->nivel_educativo,
                'curso' => $user->curso,
                'activo' => (bool) $user->activo,
            ]
        ]);
    }
}