<?php

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * AG-041a Main admin tops up a branch (docs/specs/main-admin-fund-branch.md R9). Permissions only, resumable (every
 * step checks first). Posts nothing.
 *  - (a) permission transfer.fund_branch where missing, given to the "*" templates (as PermissionSeeder::run does for a
 *    key new to the catalogue). On a fresh install the permission tables are still empty here and the seeder adds it;
 *  - (b) MAIN branch roles that hold every other catalogue key except the MAIN-only keys (unchanged copies of Branch
 *    Admin) get it, with one role.updated audit row each. Holders are skipped;
 *  - (c) non-main branch roles are left alone: the key only counts in MAIN.
 * down() removes the key and its grants, with a role.updated audit row for each role that loses it.
 */
return new class extends Migration
{
    public const PERMISSION = 'transfer.fund_branch';

    public const GRANT_SOURCE = 'migration main_fund_branch';

    public const SOURCE = 'rollback main_fund_branch';

    /** Keys that only ever counted in MAIN: not required of a full copy. */
    public const MAIN_ONLY = ['transfer.approve'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! DB::table('permissions')->exists()) {
            return; // fresh install: the seeder creates the catalogue
        }
        $id = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->value('id');
        if ($id === null) {
            $now = now();
            $id = DB::table('permissions')->insertGetId(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            // Frozen: the templates that held every key ('*') when this migration was written.
            foreach (DB::table('roles')->whereNull('branch_id')->whereIn('name', ['Branch Admin'])->pluck('id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }
        $this->grantMainCopies((int) $id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $ids = DB::table('permissions')->where('name', self::PERMISSION)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $holders = DB::table('roles as r')->join('role_has_permissions as h', 'h.role_id', '=', 'r.id')
            ->whereIn('h.permission_id', $ids)->orderBy('r.id')->get(['r.id', 'r.name', 'r.branch_id']);
        foreach ($holders as $role) {
            $old = $this->keysOf((int) $role->id);
            $this->audit($role, $old, array_values(array_diff($old, [self::PERMISSION])), self::SOURCE);
        }
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * (b) MAIN roles holding every other key of the catalogue in the `permissions` table (not the live PermissionSeeder
     * constant, so a later key never needs an edit here), except the MAIN-only keys.
     */
    private function grantMainCopies(int $permissionId): void
    {
        $main = DB::table('branches')->where('is_main', true)->value('id');
        if ($main === null) {
            return;
        }
        $otherIds = DB::table('permissions')->where('guard_name', 'web')->whereNotIn('name', [self::PERMISSION, ...self::MAIN_ONLY])->pluck('id');
        if ($otherIds->isEmpty()) {
            return;
        }
        $roles = DB::table('roles as r')->where('r.branch_id', $main)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('role_has_permissions as h')->whereColumn('h.role_id', 'r.id')->where('h.permission_id', $permissionId))
            ->whereRaw('(SELECT COUNT(*) FROM role_has_permissions h2 WHERE h2.role_id = r.id AND h2.permission_id IN ('.$otherIds->implode(',').')) = ?', [$otherIds->count()])
            ->orderBy('r.id')->get(['r.id', 'r.name', 'r.branch_id']);
        foreach ($roles as $role) {
            $old = $this->keysOf((int) $role->id);
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $role->id]);
            $new = [...$old, self::PERMISSION];
            sort($new);
            $this->audit($role, $old, $new, self::GRANT_SOURCE);
        }
    }

    private function keysOf(int $roleId): array
    {
        return DB::table('role_has_permissions as h')->join('permissions as p', 'p.id', '=', 'h.permission_id')
            ->where('h.role_id', $roleId)->orderBy('p.name')->pluck('p.name')->all();
    }

    private function audit(object $role, array $old, array $new, string $source): void
    {
        AuditLog::create(['user_id' => null, 'branch_id' => $role->branch_id, 'event' => 'role.updated', 'auditable_type' => Role::class,
            'auditable_id' => $role->id, 'old_values' => ['name' => $role->name, 'permissions' => $old],
            'new_values' => ['name' => $role->name, 'permissions' => $new, 'source' => $source],
            'ip' => null, 'user_agent' => 'console']);
    }
};
