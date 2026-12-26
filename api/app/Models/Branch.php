<?php

namespace App\Models;

use App\Services\ChartOfAccounts;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'address', 'phone', 'is_main', 'status'];

    protected $casts = ['is_main' => 'boolean'];

    /** AG-064: the API shows the limit as `expense_approval_threshold` (decimal string), never the cents column. */
    protected $hidden = ['expense_approval_threshold_cents'];

    /** Double-entry R1: a new branch gets its chart (inter-branch pair with MAIN, category accounts) in the same DB transaction. */
    protected static function booted(): void
    {
        static::created(fn (Branch $b) => app(ChartOfAccounts::class)->setupBranch($b));
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('is_default')->withTimestamps();
    }

    /** Expense approval modes (docs/specs/expense-approval-default-limit.md R1). */
    public const APPROVAL_DEFAULT = 'default';

    public const APPROVAL_OWN = 'own';

    public const APPROVAL_NONE = 'none';

    public const APPROVAL_MODES = [self::APPROVAL_DEFAULT, self::APPROVAL_OWN, self::APPROVAL_NONE];

    public function expenseApprovalMode(): string
    {
        $v = $this->getAttribute('expense_approval_mode');

        return in_array($v, self::APPROVAL_MODES, true) ? $v : self::APPROVAL_DEFAULT;
    }

    /**
     * The branch's OWN limit in cents (mode `own` only; null otherwise). Not the effective limit: every reader of the
     * limit uses ExpenseApprovals::effectiveLimit (R2).
     */
    public function expenseApprovalOwnThresholdCents(): ?int
    {
        $v = $this->getAttribute('expense_approval_threshold_cents');

        return $v === null || $this->expenseApprovalMode() !== self::APPROVAL_OWN ? null : (int) $v;
    }

    public static function main(): self
    {
        return static::where('is_main', true)->firstOrFail();
    }

    /**
     * Every branch row FOR UPDATE, in id order (one lock order everywhere, so no deadlock). The year-end close and
     * reopen, and period lock / unlock, all take it first, so they run one at a time (settings spec R8 / R13).
     */
    public static function lockAll(): void
    {
        static::query()->orderBy('id')->lockForUpdate()->get(['id']);
    }
}
