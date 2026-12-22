<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Services\AccessAlerts;
use App\Services\ExpenseApprovals;
use App\Services\LedgerService;
use App\Support\Money;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BranchController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $q = Branch::query()
            // Double-entry R8: money accounts only.
            ->withSum(['accounts as balance' => fn ($a) => $a->withoutGlobalScopes()->money()], 'current_balance')
            ->orderByDesc('is_main')->orderBy('name');
        if (! $user->is_super_admin) {
            $q->whereIn('id', $user->branches()->pluck('branches.id'));
        }
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }

        // AG-064 / default-limit spec section 5: the expense approval choice and effective limit, read-only for branch users.
        $approvals = app(ExpenseApprovals::class);

        return $q->get()->each(fn (Branch $b) => $this->withApproval($b, $approvals));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|alpha_num|max:10|unique:branches,code',
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
        ]);

        return DB::transaction(function () use ($data) {
            $branch = Branch::create($data + ['status' => 'active']);
            // AG-011: every branch starts with a zero-balance Cash account
            Account::create(['branch_id' => $branch->id, 'name' => 'Cash', 'type' => 'cash']);
            AuditLog::record('branch.created', $branch, null, $data, $branch->id);

            // N7: the new branch's cash, bank and wallet accounts, not its whole chart.
            return response()->json($branch->load(['accounts' => fn ($q) => $q->money()]), 201);
        }, LedgerService::ATTEMPTS);
    }

    public function update(Request $request, Branch $branch)
    {
        $input = $request->json()->all() ?: $request->all();
        // Default-limit spec section 5: a stale client sending the old key must not save silently.
        if (array_key_exists('expense_approval_threshold', $input)) {
            throw ValidationException::withMessages(['expense_approval_threshold' => self::OLD_KEY]);
        }
        $data = $request->validate([
            'code' => ['sometimes', 'alpha_num', 'max:10', Rule::unique('branches', 'code')->ignore($branch->id)],
            'name' => 'sometimes|string|max:255',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
            'status' => 'sometimes|in:active,inactive',
            // Default-limit spec S2: default | own | none; own needs an amount (null / "" = missing), the others none.
            'expense_approval_mode' => ['required_with:expense_approval_own_threshold', 'string', Rule::in(Branch::APPROVAL_MODES)],
            'expense_approval_own_threshold' => ['nullable', function (string $a, mixed $v, \Closure $fail) use ($input) {
                if ($v === null || (is_string($v) && trim($v) === '')) {
                    return;
                }
                if (! in_array($input['expense_approval_mode'] ?? null, Branch::APPROVAL_MODES, true)) {
                    return; // reported on expense_approval_mode
                }
                if (($input['expense_approval_mode'] ?? null) !== Branch::APPROVAL_OWN) {
                    $fail(self::OWN_ONLY);
                } elseif (! (is_string($v) || is_int($v)) || ! preg_match('/^\d{1,13}(\.\d{1,2})?$/', trim((string) $v))) {
                    $fail(self::THRESHOLD_INVALID);
                }
            }],
        ], [
            'expense_approval_mode.required_with' => self::MODE_INVALID,
            'expense_approval_mode.string' => self::MODE_INVALID,
            'expense_approval_mode.in' => self::MODE_INVALID,
        ]);
        $mode = $data['expense_approval_mode'] ?? null;
        $ownRaw = $data['expense_approval_own_threshold'] ?? null;
        $ownRaw = $ownRaw === null || trim((string) $ownRaw) === '' ? null : trim((string) $ownRaw);
        if ($mode === Branch::APPROVAL_OWN && $ownRaw === null) {
            throw ValidationException::withMessages(['expense_approval_own_threshold' => self::OWN_REQUIRED]);
        }
        if ($branch->is_main && ($data['status'] ?? 'active') !== 'active') {
            return response()->json(['message' => 'The Main branch cannot be deactivated.'], 422);
        }
        $approvals = app(ExpenseApprovals::class);
        $actor = $request->user();
        $loosened = null;

        DB::transaction(function () use ($branch, $data, $mode, $ownRaw, $approvals, &$loosened) {
            if ($mode !== null) {
                // Reviewer SHOULD-FIX 1: the company default row is locked first (the order SettingsController uses:
                // settings, then branches), so a parallel default change waits and the audit's before/after limits
                // are the ones in force. The memo is flushed so nothing later in this request reads a stale default.
                app(Settings::class)->freshExpenseApprovalDefaultThresholdCents(lock: true);
                app(Settings::class)->flush();
            }
            // Old values from the row as it is now, locked, not from the copy loaded before the transaction.
            $branch = Branch::query()->whereKey($branch->getKey())->lockForUpdate()->firstOrFail();
            $fields = Arr::except($data, ['expense_approval_mode', 'expense_approval_own_threshold']);
            $old = $branch->only(array_keys($fields));
            $new = $fields;
            if ($mode !== null) {
                $cents = $mode === Branch::APPROVAL_OWN ? Money::toCents($ownRaw) : null;
                $before = $approvals->effectiveLimit($branch, fresh: true)['cents'];
                $old += [
                    'expense_approval_mode' => $branch->expenseApprovalMode(),
                    'expense_approval_own_threshold' => self::decimal($branch->expenseApprovalOwnThresholdCents()),
                    'expense_approval_threshold' => self::decimal($before),
                ];
                // The cents column holds the own limit only: not null if and only if mode = own (section 5).
                $branch->forceFill(['expense_approval_mode' => $mode, 'expense_approval_threshold_cents' => $cents]);
                $after = $approvals->effectiveLimit($branch, fresh: true)['cents'];
                $new += [
                    'expense_approval_mode' => $mode,
                    'expense_approval_own_threshold' => self::decimal($cents),
                    'expense_approval_threshold' => self::decimal($after),
                ];
                if (ExpenseApprovals::loosens($before, $after)) {
                    $loosened = [['code' => $branch->code, 'old' => $before, 'new' => $after]];
                }
            }
            $branch->fill($fields)->save();
            AuditLog::record('branch.updated', $branch, $old, $new, $branch->id);
        }, LedgerService::ATTEMPTS);
        if ($loosened) {
            // Accounting review SHOULD 5: the other Super Admins hear of a loosened control.
            AccessAlerts::expenseApprovalLoosened($actor, $loosened);
        }

        $this->withApproval($branch->refresh(), $approvals);
        // R18 on the effective limit: information only, nothing is refused.
        $branch->setAttribute('expense_approval_warning', $approvals->branchWarning($branch));

        return $branch;
    }

    /** GET /branches row: mode, own amount, effective limit (R1) and its source. */
    private function withApproval(Branch $b, ExpenseApprovals $approvals): Branch
    {
        $limit = $approvals->effectiveLimit($b);
        $mode = $b->expenseApprovalMode();
        // The approval keys always come last in the row, in this order (the column's place depends on the schema;
        // BackfillTest ac27 compares rows from a migrated and a fresh schema, so it relies on this).
        $b->offsetUnset('expense_approval_mode');
        $b->setAttribute('expense_approval_mode', $mode);
        $b->setAttribute('expense_approval_own_threshold', self::decimal($b->expenseApprovalOwnThresholdCents()));
        $b->setAttribute('expense_approval_threshold', self::decimal($limit['cents']));
        $b->setAttribute('expense_approval_source', $limit['source']);

        return $b;
    }

    private static function decimal(?int $cents): ?string
    {
        return $cents === null ? null : Money::fromCents($cents);
    }

    /** QA A: the own limit cannot be left empty, so its format error has no "or leave it empty". */
    public const THRESHOLD_INVALID = 'Enter an amount of 0 or more with up to 2 decimals.';

    public const MODE_INVALID = 'Choose Use company default, Own limit or No approval needed.';

    public const OWN_REQUIRED = "Enter the branch's own limit.";

    public const OWN_ONLY = 'Only an own limit has an amount.';

    public const OLD_KEY = 'Send expense_approval_mode and expense_approval_own_threshold instead.';
}
