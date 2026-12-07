<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * N4: POST /contracts/reprovide-amount was open to any logged-in user.
     * Given to admin and to every role that can disburse (pay_contract_amount),
     * so nobody who re-provides today loses it.
     */
    private string $name = 'reprovide_contract_amount';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => $this->name, 'guard_name' => 'api']);

        $roles = Role::where('guard_name', 'api')
            ->where(function ($q) {
                $q->where('name', 'admin')
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'pay_contract_amount'));
            })
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo($this->name);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')->where('name', $this->name)->delete();
    }
};
