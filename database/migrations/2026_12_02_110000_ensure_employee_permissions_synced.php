<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (! $schema->hasTable('permissions') || ! $schema->hasTable('permission_role') || ! $schema->hasTable('roles')) {
            return;
        }

        $permissions = [
            ['name' => 'employee.view', 'label' => 'View Employees', 'group' => 'Employee Management'],
            ['name' => 'employee.create', 'label' => 'Create Employee', 'group' => 'Employee Management'],
            ['name' => 'employee.edit', 'label' => 'Edit Employee', 'group' => 'Employee Management'],
            ['name' => 'employee.delete', 'label' => 'Delete Employee', 'group' => 'Employee Management'],
            ['name' => 'employee.sync', 'label' => 'Sync Employees', 'group' => 'Employee Management'],
            ['name' => 'employee.export', 'label' => 'Export Employees', 'group' => 'Employee Management'],
        ];

        $permissionIds = [];
        foreach ($permissions as $permission) {
            $existing = DB::table('permissions')->where('name', $permission['name'])->first();
            if ($existing) {
                $permissionIds[$permission['name']] = (int) $existing->id;
                continue;
            }

            $permissionIds[$permission['name']] = (int) DB::table('permissions')->insertGetId([
                ...$permission,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $fullEmployeePermissions = array_keys($permissionIds);
        $managerPermissions = ['employee.view', 'employee.create', 'employee.edit'];

        $roleNamesToPermissionNames = [
            'super-admin' => $fullEmployeePermissions,
            'superadmin' => $fullEmployeePermissions,
            'admin' => $fullEmployeePermissions,
            'owner' => $fullEmployeePermissions,
            'manager' => $managerPermissions,
            'executive' => $managerPermissions,
            'direktur' => $managerPermissions,
            'bu-manager' => $managerPermissions,
            'finance' => $managerPermissions,
            'hrd-manager' => $managerPermissions,
            'hrd' => $managerPermissions,
            'supervisor' => ['employee.view'],
        ];

        $hasTimestamps = $schema->hasColumn('permission_role', 'created_at');
        $roles = DB::table('roles')->whereIn('name', array_keys($roleNamesToPermissionNames))->get(['id', 'name']);

        foreach ($roles as $role) {
            $permissionNames = $roleNamesToPermissionNames[$role->name] ?? [];
            foreach ($permissionNames as $permissionName) {
                $permissionId = $permissionIds[$permissionName] ?? null;
                if (! $permissionId) {
                    continue;
                }

                $exists = DB::table('permission_role')
                    ->where('role_id', $role->id)
                    ->where('permission_id', $permissionId)
                    ->exists();

                if (! $exists) {
                    $row = [
                        'role_id' => $role->id,
                        'permission_id' => $permissionId,
                    ];
                    if ($hasTimestamps) {
                        $row['created_at'] = now();
                        $row['updated_at'] = now();
                    }
                    DB::table('permission_role')->insert($row);
                }
            }

            Cache::forget("sidebar.permission_map.role.{$role->id}");
        }
    }

    public function down(): void
    {
        // Intentional no-op: do not strip core employee permissions on rollback.
    }
};
