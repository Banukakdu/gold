import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { Account } from '../../core/models';
import { lateEntryWarnings } from '../../core/reconciliation';
import { AuthService } from '../../core/auth.service';
import { MoneyPipe } from '../../core/money.pipe';
import { errorText } from '../../core/api.interceptor';
import { LockBannerComponent } from '../period-locks/lock-banner.component';
import { colomboToday } from '../../core/dates';
import { SettingsService } from '../../core/settings.service';
import { toCents } from '../../core/approvals';

/** Branch-to-branch, internal, back-to-Main transfer, or (Super Admin / MAIN `transfer.fund_branch`) a top-up of a branch. */
@Component({
  standalone: true,
  imports: [FormsModule, MoneyPipe, LockBannerComponent],
  template: `
    <h1>Transfer money</h1>
    <ag-lock-banner />
    <form class="card form" (ngSubmit)="save()">
      <label>From account
        <select name="from" [ngModel]="fromId()" (ngModelChange)="setFrom($event)" required>
          @for (a of mine(); track a.id) { <option [ngValue]="a.id">{{ a.branch?.code }} · {{ a.name }} ({{ a.current_balance | money }})</option> }
        </select>
      </label>
      <label>To account
        <select name="to" [ngModel]="toId()" (ngModelChange)="toId.set($event)" required>
          @for (g of toGroups(); track g.label) {
            <optgroup [label]="g.label">
              @for (a of g.accounts; track a.id) { <option [ngValue]="a.id">{{ a.branch?.code }} · {{ a.name }}</option> }
            </optgroup>
          }
        </select>
      </label>
      @if (typeLabel(); as t) { <p class="muted wide">Type: {{ t }}</p> }
      <label>Amount <input type="number" name="amount" [(ngModel)]="m.amount" (ngModelChange)="amount.set($event)" min="0.01" step="0.01" required /></label>
      @if (needsApproval()) {
        <p class="alert info wide">Above {{ threshold() | money }}: this transfer needs {{ typeLabel() === 'Top-up' ? "a Super Admin's" : "Main's" }} approval before it is posted.</p>
      }
      <label>Date <input type="date" name="txn_date" [(ngModel)]="m.txn_date" [max]="today" required /></label>
      @for (w of lateWarnings(); track w) { <p class="warn wide">{{ w }}</p> }
      <label class="wide">Reason <input name="note" [(ngModel)]="m.note" required /></label>
      @if (error()) { <div class="alert wide">{{ error() }}</div> }
      @if (saved()) {
        @if (pending()) { <div class="ok wide">{{ saved() }}</div> }
        @else { <div class="ok wide">{{ saved() }} posted.@if (mustConfirm()) { {{ toCode() || 'The receiving branch' }} must confirm receipt. }</div> }
      }
      @if (warning()) { <div class="alert wide">{{ warning() }}</div> }
      <div class="wide actions"><button type="submit" [disabled]="busy()">{{ needsApproval() ? 'Send for approval' : 'Transfer' }}</button></div>
    </form>
  `,
})
export class TransferFormComponent implements OnInit {
  private http = inject(HttpClient);
  private auth = inject(AuthService);
  private settings = inject(SettingsService);
  /** AG-051 S2: the typed amount, for the approval hint. */
  amount = signal<string | number | null>(null);
  pending = signal(false);
  warning = signal('');
  threshold = computed(() => this.settings.settings()?.transfer_approval_threshold ?? null);

  /**
   * AG-051 S2 (display only; the server decides, R2): threshold set, not Super Admin, a branch transfer, fund return or
   * (AG-041a R5) top-up, amount strictly above the threshold, compared in cents.
   */
  needsApproval = computed(() => {
    const t = toCents(this.threshold());
    const a = toCents(this.amount());
    const type = this.typeLabel();
    return t !== null && a !== null && !this.auth.isSuperAdmin() && ['Branch transfer', 'Fund return to Main', 'Top-up'].includes(type) && a > t;
  });
  mine = signal<Account[]>([]);
  destinations = signal<Account[]>([]);
  busy = signal(false);
  error = signal('');
  saved = signal('');
  today = colomboToday();
  fromId = signal<number | null>(null);
  toId = signal<number | null>(null);
  m: any = { amount: null, txn_date: this.today, note: '' };

  private branchOf(id: number | null) {
    return this.destinations().find(a => a.id === id)?.branch ?? this.mine().find(a => a.id === id)?.branch;
  }

  /**
   * Fund return spec section 4: Main accounts first, then one group per branch code. A user sending from a Main account
   * sees Main accounts only unless they are Super Admin or hold transfer.fund_branch while working in MAIN (AG-041a;
   * the server refuses Main -> branch for the others anyway).
   */
  toGroups = computed(() => {
    const fromId = this.fromId();
    const mayFund = this.auth.isSuperAdmin() || (!!this.auth.activeBranch()?.is_main && this.auth.can('transfer.fund_branch'));
    const mainOnly = !!this.branchOf(fromId)?.is_main && !mayFund;
    const groups = new Map<string, Account[]>();
    const list = this.destinations().filter(a => a.id !== fromId && (!mainOnly || a.branch?.is_main));
    for (const a of [...list.filter(a => a.branch?.is_main), ...list.filter(a => !a.branch?.is_main)
      .sort((x, y) => (x.branch?.code ?? '').localeCompare(y.branch?.code ?? ''))]) {
      const label = a.branch?.is_main ? 'Main' : (a.branch?.code ?? '');
      groups.set(label, [...(groups.get(label) ?? []), a]);
    }
    return [...groups].map(([label, accounts]) => ({ label, accounts }));
  });

  /** Display only; the server derives the type (same rule as LedgerService::transferType). */
  typeLabel = computed(() => {
    const from = this.branchOf(this.fromId());
    const to = this.branchOf(this.toId());
    if (!from || !to || this.fromId() === this.toId()) return '';
    if (from.id === to.id) return 'Internal transfer';
    if (from.is_main) return 'Top-up';
    return to.is_main ? 'Fund return to Main' : 'Branch transfer';
  });

  /** Review fix 1: a To account that is no longer offered (same account, or filtered out by G4) is cleared. */
  setFrom(id: number | null) {
    this.fromId.set(id);
    this.dropHiddenTo();
  }

  private dropHiddenTo() {
    if (!this.toGroups().some(g => g.accounts.some(a => a.id === this.toId()))) this.toId.set(null);
  }

  ngOnInit() {
    this.http.get<Account[]>('/api/v1/accounts').subscribe(a => {
      this.mine.set(a.filter(x => x.status !== 'closed'));
      if (this.fromId() === null) this.setFrom(this.mine()[0]?.id ?? null);
    });
    this.http.get<Account[]>('/api/v1/accounts/destinations').subscribe(a => { this.destinations.set(a); this.dropHiddenTo(); });
  }

  /**
   * AG-033 review finding 10: late-entry warnings for both sides (never blocking). The To account comes from the
   * destinations list, which carries the date only for accounts the user may see (another branch's: Super Admin only).
   */
  lateWarnings() {
    const from = this.mine().find(a => a.id === this.fromId());
    const to = this.mine().find(a => a.id === this.toId()) ?? this.destinations().find(a => a.id === this.toId());
    return lateEntryWarnings([from, to], this.m.txn_date);
  }

  /** AG-052 F2: the transfer awaits receipt; toCode names the receiving branch when it is known. */
  mustConfirm = signal(false);
  toCode = signal('');

  save() {
    if (this.busy()) return; // double-submit guard (QA Q1): a second click can fire before the button disables
    this.busy.set(true);
    this.error.set('');
    // AG-052 F2: the receiving branch, named in the success text when it must confirm receipt.
    const toCode = this.destinations().find(a => a.id === Number(this.toId()))?.branch?.code ?? '';
    this.warning.set('');
    this.http.post<{ ref_no: string; type: string; status?: string; warning?: string | null; receipt_status?: string | null }>('/api/v1/transfers', { ...this.m, from_account_id: this.fromId(), to_account_id: this.toId() }).subscribe({
      next: r => {
        this.mustConfirm.set(r.receipt_status === 'awaiting'); this.toCode.set(toCode);
        // AG-051 S2: the response's status decides the toast; R17 warning (never a block).
        this.pending.set(r.status === 'pending');
        this.warning.set(r.warning ?? '');
        this.saved.set(r.status === 'pending'
          ? `${r.ref_no} sent for approval. Balances do not change until it is approved.`
          : `${r.type === 'fund_return' ? 'Fund return' : r.type === 'fund_allocation' ? 'Top-up' : 'Transfer'} ${r.ref_no}`);
        this.m['amount'] = null; this.amount.set(null); this.m['note'] = ''; this.busy.set(false); this.ngOnInit();
      },
      error: e => { this.error.set(errorText(e)); this.busy.set(false); },
    });
  }
}
