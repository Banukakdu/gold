<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use App\Notifications\AccessChangedNotification;
use App\Notifications\InAppNotification;
use App\Notifications\PasswordResetAlertNotification;
use App\Notifications\TwoFactorAlertNotification;
use App\Support\BranchAdmins;
use App\Support\Money;
use Illuminate\Support\Facades\Notification;

/** Emails every active Super Admin when a non-Super Admin changes access (AC 48). */
class AccessAlerts
{
    public static function notify(string $event, ?int $branchId, string $target, ?array $old, ?array $new): void
    {
        $actor = auth()->user();
        if (! $actor || $actor->is_super_admin) {
            return;
        }
        $admins = User::where('is_super_admin', true)->where('status', 'active')->get();
        if ($admins->isEmpty()) {
            return;
        }
        $branch = $branchId ? (Branch::find($branchId)?->code ?? (string) $branchId) : 'templates';
        try {
            // Queued after commit; the audit row is already written, so a mail failure is only reported.
            Notification::send($admins, new AccessChangedNotification($event, "{$actor->name} <{$actor->email}>", $branch, $target, $old, $new));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Password reset spec R13b: a Super Admin's or a branch administrator's password was reset (by email or console).
     * Every OTHER active Super Admin is told; resets of other users are in the audit log only.
     */
    public static function passwordReset(User $user, string $via = 'email'): void
    {
        if (! $user->is_super_admin && ! BranchAdmins::branchesOf($user)) {
            return;
        }
        self::toOtherSuperAdmins($user, new PasswordResetAlertNotification('reset', "{$user->name} <{$user->email}>", $via));
    }

    /** R13c / accounting review finding 7: a Super Admin email reset was refused because the switch is off. */
    public static function passwordResetRefused(User $user): void
    {
        self::toOtherSuperAdmins($user, new PasswordResetAlertNotification('refused', $user->email));
    }

    /**
     * AG-005 R12: a two-factor alert to every active Super Admin except $exceptUserId (the actor; for the console and the
     * user's own changes, the user concerned). Queued after commit; a mail failure is only reported.
     */
    public static function twoFactor(TwoFactorAlertNotification $n, ?int $exceptUserId): void
    {
        $admins = User::where('is_super_admin', true)->where('status', 'active')
            ->when($exceptUserId !== null, fn ($q) => $q->whereKeyNot($exceptUserId))->get();
        if ($admins->isEmpty()) {
            return;
        }
        try {
            Notification::send($admins, $n);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Default-limit spec accounting review SHOULD 5 (AC 28): a Super Admin cleared or raised the company default, set a
     * branch to "No approval needed" or raised a branch's effective limit. Every OTHER active Super Admin gets one in-app
     * alert naming the branches and old -> new effective limits. Tightening sends nothing (the caller only calls on a
     * loosening). A failure is only reported: the change is already saved and audited.
     *
     * @param  array<int, array{code: string, old: ?int, new: ?int}>  $changes
     */
    public static function expenseApprovalLoosened(User $actor, array $changes, string $what = 'branch'): void
    {
        if ($changes === []) {
            return;
        }
        try {
            $notifications = app(InAppNotifications::class);
            $fmt = fn (?int $c) => $c === null ? 'never' : Money::format(Money::fromCents($c));
            $lines = array_map(fn ($c) => "{$c['code']}: {$fmt($c['old'])} -> {$fmt($c['new'])}", $changes);
            $codes = implode(', ', array_column($changes, 'code'));
            $notifications->send($notifications->superAdmins(), (int) $actor->id, InAppNotification::EXPENSE_APPROVAL_LOOSENED, [
                'title' => "Expense approval loosened in {$codes}",
                'body' => "{$actor->name} changed the ".($what === 'default' ? 'company default expense approval limit' : 'expense approval of a branch')
                    .'. '.implode('; ', $lines).'.',
                'branch_id' => null, 'branch_code' => null, 'url' => $what === 'default' ? '/settings' : '/branches',
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function toOtherSuperAdmins(User $user, PasswordResetAlertNotification $n): void
    {
        $admins = User::where('is_super_admin', true)->where('status', 'active')->whereKeyNot($user->id)->get();
        if ($admins->isEmpty()) {
            return;
        }
        try {
            Notification::send($admins, $n);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
