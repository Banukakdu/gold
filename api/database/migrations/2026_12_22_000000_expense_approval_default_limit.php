<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company default expense approval limit (docs/specs/expense-approval-default-limit.md section 5 "Schema"). ADD only,
 * resumable (every step checks first), no behaviour change on deploy:
 *  - branches.expense_approval_mode varchar(10) not null default 'default' (default | own | none);
 *  - mode `own` where branches.expense_approval_threshold_cents is not null (inactive branches too), `default` where it
 *    is null. The cents column now holds the own limit only (not null if and only if mode = own);
 *  - settings row expense_approval_default_threshold = null (no company default) where missing.
 * The company default starts empty, so every branch's effective limit equals its limit before deploy: no audit rows.
 */
return new class extends Migration
{
    public const COLUMN = 'expense_approval_mode';

    public const SETTING = 'expense_approval_default_threshold';

    public const ROLLBACK_REFUSED = 'Rollback stopped before any change: a company default expense approval limit is set and branches using it '
        .'would stop holding expenses. Clear it on the Settings screen first (audited), then roll back.';

    public function up(): void
    {
        if (! Schema::hasColumn('branches', self::COLUMN)) {
            Schema::table('branches', fn (Blueprint $t) => $t->string(self::COLUMN, 10)->default('default'));
        }
        // Only rows not yet migrated: a branch already on `none` (a second run after use) is never touched.
        DB::table('branches')->whereNotNull('expense_approval_threshold_cents')->where(self::COLUMN, '!=', 'own')->update([self::COLUMN => 'own']);
        DB::table('branches')->whereNull('expense_approval_threshold_cents')->where(self::COLUMN, 'own')->update([self::COLUMN => 'default']);
        $now = now();
        DB::table('settings')->insertOrIgnore(['key' => self::SETTING, 'value' => null, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        $v = DB::table('settings')->where('key', self::SETTING)->value('value');
        if ($v !== null && $v !== '') {
            throw new RuntimeException(self::ROLLBACK_REFUSED);
        }
        // Own amounts stay in the cents column; `default` and `none` both have null = never, the behaviour before.
        // The null settings row stays (older code does not read it).
        if (Schema::hasColumn('branches', self::COLUMN)) {
            Schema::table('branches', fn (Blueprint $t) => $t->dropColumn(self::COLUMN));
        }
    }
};
