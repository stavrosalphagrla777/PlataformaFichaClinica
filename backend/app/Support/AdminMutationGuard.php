<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

final class AdminMutationGuard
{
    public static function lock(User $actor): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Administrative transaction required.');
        }

        Role::query()->where('name', 'administrador')
            ->where('guard_name', 'web')->lockForUpdate()->firstOrFail();

        $current = User::query()->lockForUpdate()->findOrFail($actor->getKey());

        abort_unless($current->activo && $current->hasRole('administrador')
            && !(app()->environment('production')
                && str_ends_with(strtolower($current->email), '@ficha.test')), 403);
    }
}
