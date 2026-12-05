<?php

namespace App\Policies;

use App\Models\AiCustomer;
use App\Models\User;

/**
 * AI customers: administrators see them and may edit their editorial settings;
 * creating them and everything that involves money or access (cap, features,
 * status, token) is reserved to the super administrator, who passes every
 * check through Gate::before. A customer is never deleted: it is suspended.
 */
class AiCustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->can('settings.manage');
    }

    public function view(User $user, AiCustomer $customer): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AiCustomer $customer): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, AiCustomer $customer): bool
    {
        return false;
    }
}
