<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who may see, listen to and monitor other agents' calls used to be a hardcoded
 * list of role names, so a role added from Settings → Roles (e.g. Team Lead)
 * could only ever see its own calls. view_all_calls makes it a permission.
 * The built-in supervisor roles keep working without it (User::supervisesCalls).
 */
return new class extends Migration
{
    private const SUPERVISOR_ROLES = ['Admin', 'Management', 'Marketing Head', 'Center Manager', 'Call Quality Analyst'];

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'view_all_calls', 'guard_name' => 'web']);

        $roles = Role::with('permissions')->whereIn('name', self::SUPERVISOR_ROLES)
            // Roles created in the UI for team leads.
            ->orWhereRaw("LOWER(name) IN ('tl', 'team lead', 'team leader', 'teamlead', 'team head')")
            ->orWhereRaw("LOWER(name) LIKE '%team lead%'")
            ->orWhereRaw("LOWER(name) LIKE '%team leader%'")
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo('view_all_calls');
        }

        // Super Admin holds every permission.
        Role::with('permissions')->where('name', 'Super Admin')->first()?->givePermissionTo('view_all_calls');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        Permission::where('name', 'view_all_calls')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
