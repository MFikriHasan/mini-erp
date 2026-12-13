<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\GoodsReceipt;
use App\Models\User;

/** GR dibuat lewat GoodsReceiptService (tombol "Terima Barang" pada PO), tidak lewat form biasa. */
class GoodsReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canSee($user);
    }

    public function view(User $user, GoodsReceipt $receipt): bool
    {
        return $this->canSee($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, GoodsReceipt $receipt): bool
    {
        return false;
    }

    public function delete(User $user, GoodsReceipt $receipt): bool
    {
        return false;
    }

    private function canSee(User $user): bool
    {
        $role = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);

        return in_array($role, [UserRole::Admin, UserRole::Manager, UserRole::Purchasing, UserRole::Warehouse], true);
    }
}
