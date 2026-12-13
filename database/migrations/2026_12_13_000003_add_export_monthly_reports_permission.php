<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * RS7 follow-up: download-monthly-export and download-quarter-export were open to
     * any logged-in user, for any branch. Given to admin and to every role that can
     * already open a report (any view_v*_report), so nobody who uses them loses them.
     */
    private string $name = 'export_monthly_reports';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => $this->name, 'guard_name' => 'api']);

        Role::where('guard_name', 'api')
            ->where(function ($q) {
                $q->where('name', 'admin')
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'like', 'view\_v%\_report'));
            })
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->name));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')->where('name', $this->name)->delete();
    }
};
