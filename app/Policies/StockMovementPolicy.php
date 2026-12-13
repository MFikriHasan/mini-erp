<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\StockMovement;
use App\Models\User;

/** Ledger stok: boleh dilihat peran terkait, tidak pernah dibuat, diubah, atau dihapus lewat UI. */
class StockMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($this->roleOf($user), [UserRole::Admin, UserRole::Manager, UserRole::Purchasing, UserRole::Warehouse], true);
    }

    public function view(User $user, StockMovement $movement): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function delete(User $user, StockMovement $movement): bool
    {
        return false;
    }

    // Koreksi stok lewat baris pembalik: hanya gudang
    public function reverse(User $user, StockMovement $movement): bool
    {
        return $this->roleOf($user) === UserRole::Warehouse;
    }

    private function roleOf(User $user): ?UserRole
    {
        return $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);
    }
}
