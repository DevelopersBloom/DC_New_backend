<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * RS5: posting rules and business events could be changed and deleted by any
     * logged-in user. Changing them now needs manage_posting_rules, given to admin
     * only; reading them needs view_chart_of_accounts.
     */
    private string $name = 'manage_posting_rules';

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
