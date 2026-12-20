import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { firstValueFrom } from 'rxjs';
import { errorText } from '../../core/api.interceptor';
import { colomboToday } from '../../core/dates';
import { SettingsService } from '../../core/settings.service';
import { MoneyPipe } from '../../core/money.pipe';
import { InTransitInfo, inTransitLine } from '../../core/receipts';
import { PendingApprovalInfo, pendingApprovalLine } from '../../core/approvals';
import { dayLabel } from '../../core/reconciliation';

/** Lock confirm review (controls finding 7 + AG-062 finding 5): information only, never blocks. */
interface Review extends InTransitInfo, PendingApprovalInfo {
  closes_from: string | null; self_voids: number; self_reversals: number; files_removed?: number; files_removed_self?: number; backup_warning?: string | null;
  /** AG-033 S4: bank accounts not reconciled through the month end (information only). */
  bank_reconciliation?: { branch: { id: number; code: string }; account: { id: number; code: string | null; name: string };
    last_statement_date: string | null; changed_since_completion: boolean }[];
  /** AG-033b finding 4: "1 bank statement file removed", "1 completed bank reconciliation without a statement copy". */
  statement_copy_lines?: string[];
  /** AG-033d S2: completed statements in the newly closed months not checked / needing a re-check (information only). */
  bank_reconciliation_checks?: CheckReviewRow[];
}
interface CheckReviewItem { statement_id: number; account: { id: number; code: string | null; name: string }; statement_date: string }
interface CheckReviewRow { branch: { id: number; code: string }; not_checked: CheckReviewItem[]; recheck: CheckReviewItem[] }
interface Person { id: number; name: string; tag: string | null }
interface Lock {
  id: number; branch_id: number | null; period: string;
  locked_by: Person | null; locked_at: string; unlocked_at: string | null; unlocked_by: Person | null; unlock_reason: string | null;
  /** R7: which months an unlock reopens (active locks only). */
  reopens: string | null;
}
interface Grid {
  year: number; current_period: string;
  branches: { id: number; code: string; name: string; status: string }[];
  closed_through: { global: string | null; branches: Record<string, string> };
  locks: Lock[];
}
interface Cell {
  text: string; sub?: string;
  action?: { kind: 'lock' | 'unlock'; label: string; lock?: Lock };
  future: boolean; history: Lock[];
}

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const label = (period: string) => `${MONTHS[+period.slice(5, 7) - 1]} ${period.slice(0, 4)}`;
const short = (period: string) => `${MONTHS[+period.slice(5, 7) - 1].slice(0, 3)} ${period.slice(0, 4)}`;

/** AG-033 S4: "<code> <account>: last reconciled to <date | never>", with the branch code when the lock covers all branches. */
export function bankReconciliationLines(rows: NonNullable<Review['bank_reconciliation']>, allBranches: boolean): string {
  return rows.map(r => `${allBranches ? r.branch.code + ' · ' : ''}${r.account.code ? r.account.code + ' ' : ''}${r.account.name}: last reconciled to `
    + `${r.last_statement_date ? dayLabel(r.last_statement_date) : 'never'}${r.changed_since_completion ? ', changed since completion' : ''}`).join('\n');
}

/**
 * AG-033d S2: "KDY: 1 completed bank reconciliation not checked (KDY Bank 30 Nov 2026)" and "KDY: 1 checked bank
 * reconciliation needs a re-check (...)"; omitted at 0, at most 5 statements then "and N more". Never blocking.
 */
export function bankCheckLines(rows: CheckReviewRow[]): string[] {
  const list = (items: CheckReviewItem[]) => {
    const shown = items.slice(0, 5).map(i => `${i.account.name} ${dayLabel(i.statement_date)}`).join(', ');
    return items.length > 5 ? `${shown} and ${items.length - 5} more` : shown;
  };
  const out: string[] = [];
  for (const r of rows) {
    const n = r.not_checked.length, m = r.recheck.length;
    if (n) out.push(`${r.branch.code}: ${n} completed bank reconciliation${n === 1 ? '' : 's'} not checked (${list(r.not_checked)})`);
    if (m) out.push(`${r.branch.code}: ${m} checked bank reconciliation${m === 1 ? ' needs' : 's need'} a re-check (${list(r.recheck)})`);
  }
  return out;
}

/** AG-091 period locks (docs/specs/controls.md S2 + accounting review finding 1, 7). Super Admin only. */
@Component({
  standalone: true,
  imports: [FormsModule],
  template: `
    <h1>Period locks</h1>
    <form class="filters" (ngSubmit)="load()">
      <select name="year" [(ngModel)]="year" (ngModelChange)="load()">
        @for (y of years; track y) { <option [ngValue]="y">{{ y }}</option> }
      </select>
      <span class="muted">A lock closes the month and every earlier month for its branch (books closed through).</span>
    </form>
    @if (msg()) { <div class="alert">{{ msg() }}</div> }
    @if (ok()) { <div class="ok">{{ ok() }}</div> }

    @if (grid(); as g) {
      <div class="card">
        <table class="list">
          <thead><tr><th>Month</th><th>All branches</th>@for (b of g.branches; track b.id) { <th>{{ b.code }}@if (b.status !== 'active') { <span class="muted"> (inactive)</span> }</th> }</tr></thead>
          <tbody>
            @for (p of periods(); track p) {
              <tr>
                <td>{{ monthName(p) }}</td>
                @for (col of columns(); track col.id) {
                  @let c = cell(p, col.id);
                  <td>
                    <div><span class="tag" [attr.data-s]="c.text === 'Open' ? 'pl-open' : 'pl-locked'">{{ c.text }}</span></div>
                    @if (c.sub) { <small class="muted">{{ c.sub }}</small> }
                    <div>
                      @if (c.action; as a) {
                        <button class="link" [disabled]="c.future || busy()" [title]="c.future ? 'Future months cannot be locked.' : ''"
                          (click)="a.kind === 'lock' ? lock(p, col.id) : startUnlock(a.lock!)">{{ a.label }}</button>
                      }
                      @if (c.history.length) { <button class="link" (click)="toggleHistory(p, col.id)">History</button> }
                    </div>
                  </td>
                }
              </tr>
            }
          </tbody>
        </table>
      </div>
    }

    @if (unlocking(); as l) {
      <div class="card section" style="margin-top:12px">
        <h2 style="margin-top:0">Unlock {{ monthName(l.period) }} for {{ scopeName(l.branch_id) }}</h2>
        <label>Reason (10-500 characters)
          <textarea rows="3" [(ngModel)]="reason" name="reason" maxlength="500"></textarea>
        </label>
        <p><b>{{ l.reopens }}</b></p>
        <p class="muted">Reports for the reopened months will show PROVISIONAL again. The lock is kept as history.</p>
        <button [disabled]="busy() || reason.trim().length < 10" (click)="unlock(l)">Unlock</button>
        <button class="ghost" (click)="unlocking.set(null)">Cancel</button>
      </div>
    }

    @if (history(); as h) {
      <div class="card section" style="margin-top:12px">
        <h2 style="margin-top:0">History: {{ monthName(h.period) }}, {{ scopeName(h.branch) }} <button class="link" (click)="history.set(null)">Close</button></h2>
        <table class="list">
          <thead><tr><th>Locked by</th><th>Locked at</th><th>Unlocked by</th><th>Unlocked at</th><th>Reason</th></tr></thead>
          <tbody>
            @for (l of historyRows(); track l.id) {
              <tr>
                <td>{{ l.locked_by?.name }}</td><td class="mono">{{ when(l.locked_at) }}</td>
                <td>{{ l.unlocked_by?.name ?? '—' }}</td><td class="mono">{{ l.unlocked_at ? when(l.unlocked_at) : 'active' }}</td>
                <td>{{ l.unlock_reason ?? '' }}</td>
              </tr>
            }
          </tbody>
        </table>
      </div>
    }
  `,
})
export class PeriodLocksComponent implements OnInit {
  private http = inject(HttpClient);
  private settings = inject(SettingsService);
  year = Number(colomboToday().slice(0, 4)); // Asia/Colombo business year
  years = Array.from({ length: 8 }, (_, i) => this.year - 6 + i);
  grid = signal<Grid | null>(null);
  msg = signal('');
  ok = signal('');
  busy = signal(false);
  unlocking = signal<Lock | null>(null);
  history = signal<{ period: string; branch: number | null } | null>(null);
  reason = '';

  periods = computed(() => { const y = this.grid()?.year ?? this.year; return MONTHS.map((_, i) => `${y}-${String(i + 1).padStart(2, '0')}`); });
  columns = computed(() => [{ id: null as number | null }, ...(this.grid()?.branches ?? []).map(b => ({ id: b.id as number | null }))]);
  historyRows = computed(() => { const h = this.history(); return h ? this.locksAt(h.period, h.branch) : []; });

  ngOnInit() { this.load(); }

  load() {
    this.http.get<Grid>('/api/v1/period-locks', { params: { year: this.year } }).subscribe({
      next: g => { this.grid.set(g); this.msg.set(''); },
      error: e => this.msg.set(errorText(e)),
    });
  }

  monthName(p: string) { return label(p); }
  scopeName(branchId: number | null) { return branchId === null ? 'all branches' : this.grid()?.branches.find(b => b.id === branchId)?.code ?? '?'; }
  /** Q1: times in Asia/Colombo, like the audit log. */
  when(iso: string) { return this.settings.dateTime(iso); }

  private locksAt(period: string, branch: number | null): Lock[] {
    return (this.grid()?.locks ?? []).filter(l => l.period === period && l.branch_id === branch);
  }

  /** Cell state: Locked / Locked (all branches) / Closed (through ...) / Open (finding 1: cumulative locks). */
  cell(p: string, branch: number | null): Cell {
    const g = this.grid()!;
    const future = p > g.current_period;
    const history = this.locksAt(p, branch);
    const active = history.find(l => !l.unlocked_at);
    const by = (l: Lock) => `by ${l.locked_by?.name ?? '?'} ${this.settings.date(l.locked_at)}`;
    const global = g.closed_through.global ?? '';

    // Q2: a later lock keeps this month closed, so its unlock would be refused: say which one to unlock first.
    const later = (through: string, scope: string): Cell | null => through > p && active
      ? { text: 'Locked', sub: `${by(active)} · unlock ${short(through)}${scope} first`, future: false, history } : null;

    if (branch === null) {
      const blocked = later(global, ' (all branches)');
      if (blocked) return blocked;
      if (active) return { text: 'Locked', sub: by(active), action: { kind: 'unlock', label: 'Unlock all branches', lock: active }, future: false, history };
      if (global > p) return { text: `Closed (through ${short(global)})`, future, history };
      return { text: 'Open', action: { kind: 'lock', label: 'Lock all branches' }, future, history };
    }
    if (this.locksAt(p, null).some(l => !l.unlocked_at)) return { text: 'Locked (all branches)', future, history };
    const own = g.closed_through.branches[String(branch)] ?? '';
    const blocked = global > own ? later(global, ' (all branches)') : later(own, '');
    if (blocked) return blocked;
    if (active) return { text: 'Locked', sub: by(active), action: { kind: 'unlock', label: 'Unlock', lock: active }, future: false, history };
    const through = [global, g.closed_through.branches[String(branch)] ?? ''].sort().pop() ?? '';
    if (through > p) return { text: `Closed (through ${short(through)})`, future, history };
    return { text: 'Open', action: { kind: 'lock', label: 'Lock' }, future, history };
  }

  async lock(p: string, branch: number | null) {
    if (this.busy()) return; // double-submit guard (QA Q1): a second click can fire before the button disables
    this.msg.set('');
    this.ok.set('');
    const scope = branch === null ? 'all branches' : this.scopeName(branch);
    // Locks are cumulative (accountant sign-off): say which earlier open months this lock closes too.
    let review: Review | null = null;
    try {
      const params: Record<string, string> = { period: p };
      if (branch !== null) params['branch_id'] = String(branch);
      review = await firstValueFrom(this.http.get<Review>('/api/v1/period-locks/review', { params }));
    } catch { /* the review is information only */ }
    const from = review?.closes_from;
    const range = from === undefined ? `${label(p)} and every earlier open month`
      : from === null ? `${label(p)} and every earlier month (there is no earlier lock)`
      : from === p ? label(p) : `${label(from)} to ${label(p)}`;
    let text = `Lock ${label(p)} for ${scope}? This closes ${range}. No entry dated in a closed month can be created, edited, voided or reversed until it is unlocked.`;
    if (p === this.grid()?.current_period) text += ' This blocks today\'s entries.';
    // Finding 7: information only, it never blocks the lock. Counts cover every month this lock newly closes.
    // AG-062 finding 5: evidence removed from entries in the months being closed.
    if (review && (review.self_voids || review.self_reversals || review.files_removed)) {
      const files = review.files_removed ?? 0, own = review.files_removed_self ?? 0;
      const parts = [review.self_voids ? `${review.self_voids} self-void${review.self_voids === 1 ? '' : 's'}` : '',
        review.self_reversals ? `${review.self_reversals} self-reversal${review.self_reversals === 1 ? '' : 's'}` : '',
        files ? `${files} file${files === 1 ? '' : 's'} removed (${own} by the uploader)` : ''];
      const list = parts.filter(Boolean);
      const joined = list.length > 1 ? `${list.slice(0, -1).join(', ')} and ${list[list.length - 1]}` : list[0];
      text += `\n\n${joined} ${from === p ? 'this month' : 'in these months'} - review the audit log first`
        + (files ? ' (Audit log > Attachments, Self only).' : '.');
    }
    // AG-093 R15 (backups review F9): information only, it never blocks the lock.
    if (review?.backup_warning) text += `\n\n${review.backup_warning}`;
    // AG-052 S7 / R14: transfers in transit at the month end (information only).
    const transit = inTransitLine(review, `the end of ${label(p)}`, v => new MoneyPipe().transform(v));
    if (transit) text += `\n\n${transit}`;
    // AG-051 S8: requests dated in the month and still pending (information only).
    const pendingLine = pendingApprovalLine(review, label(p), v => new MoneyPipe().transform(v));
    if (pendingLine) text += `\n\n${pendingLine}`;
    // AG-033 S4 (Q8): bank accounts not reconciled through the month end; information only, never blocking.
    if (review?.bank_reconciliation?.length) text += `\n\n${bankReconciliationLines(review.bank_reconciliation, branch === null)}`;
    // AG-033b finding 4: bank statement copies of statements dated in these months; information only, never blocking.
    if (review?.statement_copy_lines?.length) text += `\n\n${review.statement_copy_lines.join('\n')}`;
    // AG-033d S2 (D4): statements not checked or needing a re-check; information only.
    const checks = bankCheckLines(review?.bank_reconciliation_checks ?? []);
    if (checks.length) text += `\n\n${checks.join('\n')}`;
    if (!confirm(text) || this.busy()) return;
    this.busy.set(true);
    this.http.post('/api/v1/period-locks', { period: p, branch_id: branch }).subscribe({
      next: () => { this.busy.set(false); this.ok.set(`${label(p)} locked for ${scope}.`); this.load(); },
      error: e => { this.busy.set(false); this.msg.set(errorText(e)); },
    });
  }

  startUnlock(l: Lock) {
    this.reason = '';
    this.msg.set('');
    this.ok.set('');
    this.unlocking.set(l);
  }

  unlock(l: Lock) {
    if (this.busy()) return; // double-submit guard (QA Q1): a second click can fire before the button disables
    this.busy.set(true);
    this.http.post(`/api/v1/period-locks/${l.id}/unlock`, { reason: this.reason.trim() }).subscribe({
      next: (r: any) => { this.busy.set(false); this.unlocking.set(null); this.ok.set(`${label(l.period)} unlocked for ${this.scopeName(l.branch_id)}. ${r?.message ?? ''}`); this.load(); },
      error: e => { this.busy.set(false); this.msg.set(errorText(e)); },
    });
  }

  toggleHistory(period: string, branch: number | null) {
    const h = this.history();
    this.history.set(h && h.period === period && h.branch === branch ? null : { period, branch });
  }
}
