<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * CU5: admin/clients/correct-all-reserves and admin/bank-provision/run re-post
     * reserves for every client over a date range, and any logged-in user could call
     * them. They now need run_reserve_recalculation, given to admin only.
     */
    private string $name = 'run_reserve_recalculation';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => $this->name, 'guard_name' => 'api']);

        Role::where('guard_name', 'api')->where('name', 'admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->name));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')->where('name', $this->name)->delete();
    }
};
