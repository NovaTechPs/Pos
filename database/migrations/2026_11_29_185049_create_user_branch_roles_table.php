<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Branch roles: an employee keeps their own branch and role, and may work in other branches with a
     * role chosen for each one. Replaces the per-branch permission sets on roles and the data scope tables:
     * seeing other employees' and other branches' records becomes two plain permissions.
     *
     * Existing settings are carried over: every branch permission set becomes a role of its own, given to
     * the employees of that role in that branch, and a data scope wider than the defaults grants the
     * matching permission to its role.
     */
    public function up(): void
    {
        Schema::create('user_branch_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'branch_id']);
        });

        $now = now();

        // A fresh database gets its permissions from PermissionSeeder; an existing one gets the two new ones here.
        $permissionIds = [];
        if (DB::table('permissions')->exists()) {
            foreach ([
                'records.view_other_employees' => 'رؤية فواتير وسندات الموظفين الآخرين',
                'records.view_other_branches' => 'رؤية فواتير وسندات الفروع الأخرى',
            ] as $name => $label) {
                $permissionIds[$name] = DB::table('permissions')->where('name', $name)->value('id')
                    ?? DB::table('permissions')->insertGetId(['name' => $name, 'display_name' => $label, 'group' => 'الإدارة', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        if (Schema::hasTable('role_branches')) {
            $this->carryOverBranchPermissionSets($now);
            Schema::drop('role_branch_permission');
            Schema::drop('role_branches');
        }

        if (Schema::hasTable('role_data_scopes')) {
            if ($permissionIds !== []) {
                $this->carryOverDataScopes($permissionIds);
            }
            Schema::drop('user_branch_scopes');
            Schema::drop('role_data_scopes');
        }
    }

    /** Each branch set becomes a role «<role> - <branch>» for that role's employees in that branch. */
    private function carryOverBranchPermissionSets(mixed $now): void
    {
        $sets = DB::table('role_branches')
            ->join('roles', 'roles.id', '=', 'role_branches.role_id')
            ->join('branches', 'branches.id', '=', 'role_branches.branch_id')
            ->get(['role_branches.id', 'role_branches.tenant_id', 'role_branches.role_id', 'role_branches.branch_id', 'roles.name as role_name', 'branches.name as branch_name']);

        foreach ($sets as $set) {
            $roleId = DB::table('roles')->insertGetId([
                'tenant_id' => $set->tenant_id, 'name' => $set->role_name.' - '.$set->branch_name,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $permissionIds = DB::table('role_branch_permission')->where('role_branch_id', $set->id)->pluck('permission_id');
            DB::table('permission_role')->insert($permissionIds->map(fn ($id): array => ['permission_id' => $id, 'role_id' => $roleId])->all());

            foreach (DB::table('users')->where('role_id', $set->role_id)->where('tenant_id', $set->tenant_id)->get(['id', 'branch_id']) as $user) {
                if ((int) $user->branch_id === (int) $set->branch_id) {
                    DB::table('users')->where('id', $user->id)->update(['role_id' => $roleId]);
                } else {
                    DB::table('user_branch_roles')->insert([
                        'tenant_id' => $set->tenant_id, 'user_id' => $user->id, 'branch_id' => $set->branch_id,
                        'role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * A role that saw every record of its branch gets «other employees»; one that saw other branches
     * more than by default gets «other branches».
     *
     * @param  array<string, int>  $permissionIds
     */
    private function carryOverDataScopes(array $permissionIds): void
    {
        $defaultOther = ['receipts' => 'own', 'payments' => 'own'];
        foreach (DB::table('role_data_scopes')->whereNotIn('area', ['reports', 'statement'])->get() as $scope) {
            $grant = [];
            if ($scope->own_branch === 'full' && ! in_array($scope->area, ['returns', 'purchases'], true)) {
                $grant[] = $permissionIds['records.view_other_employees'];
            }
            if (! in_array($scope->other_branches, ['none', $defaultOther[$scope->area] ?? 'none'], true)) {
                $grant[] = $permissionIds['records.view_other_branches'];
            }
            foreach ($grant as $permissionId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $scope->role_id]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_branch_roles');
    }
};
