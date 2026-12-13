<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\StockBalance;
use App\Models\User;

/** Saldo stok hanya dibaca; perubahan hanya lewat StockService. */
class StockBalancePolicy
{
    public function viewAny(User $user): bool
    {
        $role = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);

        return in_array($role, [UserRole::Admin, UserRole::Manager, UserRole::Purchasing, UserRole::Warehouse], true);
    }

    public function view(User $user, StockBalance $balance): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockBalance $balance): bool
    {
        return false;
    }

    public function delete(User $user, StockBalance $balance): bool
    {
        return false;
    }
}
