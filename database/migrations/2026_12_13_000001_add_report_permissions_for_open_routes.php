<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * RS4: admin/reports/v09, admin/reports/v20 and admin/export-acra-report were open
     * to any logged-in user. Each now has its own permission, given to admin and to
     * every role that can already open a report (any view_v*_report), so nobody who
     * uses these reports today loses them.
     */
    private array $names = ['view_v09_report', 'view_v20_report', 'export_acra_report'];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ($this->names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api']);
        }

        $roles = Role::where('guard_name', 'api')
            ->where(function ($q) {
                $q->where('name', 'admin')
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'like', 'view\_v%\_report'));
            })
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo($this->names);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')->whereIn('name', $this->names)->delete();
    }
};
