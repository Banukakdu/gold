import { Component, OnInit, inject, output, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { RouterLink } from '@angular/router';
import { AppDatePipe } from '../../core/app-date.pipe';
import { AuthService } from '../../core/auth.service';
import { MoneyPipe, TYPE_LABELS } from '../../core/money.pipe';
import { errorText } from '../../core/api.interceptor';
import { ApprovalDialogComponent, ApprovalTarget, toCents } from '../../core/approvals';

interface Side { branch_code: string | null; account: string | null; available?: string; last_reconciled_date?: string | null }
interface Row {
  id: number; ref_no: string; type: string; requested_date: string | null; requested_on: string | null; age_days: number; expires_on: string | null;
  from: Side; to: Side; amount: string; other_pending_from_account: string; below_threshold_7d: { count: number; amount: string };
  note: string | null; requested_by: { id: number; name: string } | null; requested_by_you: boolean; requester_inactive: boolean;
  can_approve: boolean; can_cancel: boolean;
}
interface Approvals {
  threshold: string | null;
  to_approve: { data: Row[]; total: number; amount: string };
  my_requests: { data: Row[]; total: number };
}

/** AG-051 S3 "Transfers to approve" (Main approvers, Super Admin) and S4 "My transfer requests" (the requester). */
@Component({
  selector: 'ag-transfer-approvals',
  standalone: true,
  imports: [RouterLink, MoneyPipe, AppDatePipe, ApprovalDialogComponent],
  template: `
    @if (r(); as r) {
      @if (showApprovals()) {
        <section class="card section tr-widget">
          <h2>Transfers to approve @if (r.to_approve.total) { <small class="muted">{{ r.to_approve.total }} · {{ r.to_approve.amount | money }}</small> }</h2>
          @if (ok()) { <div class="ok">{{ ok() }}</div> }
          @if (warn()) { <div class="alert">{{ warn() }}</div> }
          @if (r.to_approve.data.length) {
            <div class="tr-scroll">
              <!-- QA B1: seven columns; the note sits under the ref, the account figures under Available now, and the
                   actions column stays visible (sticky) when the table scrolls. -->
              <table class="list ta-table">
                <thead><tr><th>Requested on</th><th>Ref / note</th><th>From → To</th><th class="num">Amount</th>
                  <th class="num">Available now</th><th>Requested by</th><th class="tr-actions"></th></tr></thead>
                <tbody>
                  @for (t of r.to_approve.data; track t.id) {
                    <tr>
                      <td>{{ t.requested_on | appDate }}<br /><small class="muted">{{ t.age_days }} day{{ t.age_days === 1 ? '' : 's' }}</small></td>
                      <td class="ta-note"><a class="mono" [routerLink]="['/transactions', t.id]">{{ t.ref_no }}</a><br />
                        <small class="muted">{{ label(t.type) }}</small>
                        @if (t.note) { <br /><small>{{ t.note }}</small> }</td>
                      <td>{{ t.from.branch_code }} · {{ t.from.account }}<br />→ {{ t.to.branch_code }} · {{ t.to.account }}</td>
                      <td class="num">{{ t.amount | money }}</td>
                      <td class="num">{{ t.from.available | money }} @if (short(t)) { <span class="tag" data-s="reversed">Short</span> }
                        @if (cents(t.other_pending_from_account) > 0) { <br /><small class="muted">Other pending {{ t.other_pending_from_account | money }}</small> }
                        @if (t.below_threshold_7d.count) {
                          <br /><small class="muted" title="Posted below the threshold from this account in the last 7 days">Below threshold, 7 days: {{ t.below_threshold_7d.count }}, {{ t.below_threshold_7d.amount | money }}</small>
                        }</td>
                      <td>{{ t.requested_by?.name }} @if (t.requester_inactive) { <span class="tag">Inactive</span> }</td>
                      <td class="tr-actions">
                        @if (t.requested_by_you) { <span class="muted">Requested by you</span> }
                        @else if (t.can_approve) {
                          <button type="button" class="link" (click)="open(t, 'approve')">Approve</button>
                          <button type="button" class="link" (click)="open(t, 'reject')">Reject</button>
                        }
                        @else if (t.type === 'fund_allocation') { <span class="muted">A Super Admin approves top-ups</span> }
                      </td>
                    </tr>
                  }
                </tbody>
              </table>
            </div>
            @if (r.to_approve.total > r.to_approve.data.length) { <p class="muted">and {{ r.to_approve.total - r.to_approve.data.length }} more</p> }
          } @else { <p class="muted">No transfers waiting for approval.</p> }
        </section>
      }

      @if (!auth.isAllBranches() && auth.can('transfer.create') && r.my_requests.data.length) {
        <section class="card section tr-widget">
          <h2>My transfer requests</h2>
          @if (mineOk()) { <div class="ok">{{ mineOk() }}</div> }
          @if (mineErr()) { <div class="alert">{{ mineErr() }}</div> }
          <div class="tr-scroll">
            <table class="list">
              <thead><tr><th>Requested on</th><th>Ref</th><th>To</th><th class="num">Amount</th><th>Expires on</th><th></th></tr></thead>
              <tbody>
                @for (t of r.my_requests.data; track t.id) {
                  <tr>
                    <td>{{ t.requested_on | appDate }}</td>
                    <td class="mono"><a [routerLink]="['/transactions', t.id]">{{ t.ref_no }}</a></td>
                    <td>{{ t.to.branch_code }} · {{ t.to.account }}</td>
                    <td class="num">{{ t.amount | money }}</td>
                    <td>{{ t.expires_on | appDate }}</td>
                    <td>@if (t.can_cancel) { <button type="button" class="link" [disabled]="busy()" (click)="cancel(t)">Cancel request</button> }</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          @if (r.my_requests.total > r.my_requests.data.length) { <p class="muted">and {{ r.my_requests.total - r.my_requests.data.length }} more</p> }
        </section>
      }
    } @else if (error()) { <div class="alert">{{ error() }}</div> }

    @if (dialog(); as d) {
      <ag-approval-dialog [target]="d.target" [mode]="d.mode" (done)="done($event)" (cancelled)="dialog.set(null)" (refused)="refused($event)" />
    }
  `,
})
export class TransferApprovalsComponent implements OnInit {
  auth = inject(AuthService);
  private http = inject(HttpClient);
  r = signal<Approvals | null>(null);
  error = signal('');
  ok = signal('');
  warn = signal('');
  mineOk = signal('');
  mineErr = signal('');
  busy = signal(false);
  dialog = signal<{ target: ApprovalTarget; mode: 'approve' | 'reject' } | null>(null);
  /** Fires when an approval posted (or may have posted) money, so the dashboard reloads its balances without an F5. */
  posted = output<void>();

  ngOnInit() { this.load(); }

  /** S3: Super Admin, or transfer.approve while the active branch is MAIN. */
  showApprovals(): boolean {
    if (this.auth.isSuperAdmin()) return true;
    return !!this.auth.activeBranch()?.is_main && this.auth.can('transfer.approve');
  }

  load() {
    this.http.get<Approvals>('/api/v1/transfer-approvals').subscribe({
      next: r => { this.r.set(r); this.error.set(''); },
      error: () => this.error.set('Could not load the transfers to approve.'),
    });
  }

  /** Review m6: integer cents, no floats (negative balances count as below). */
  short(t: Row): boolean { return this.cents(t.from.available) < this.cents(t.amount); }

  cents(v: string | null | undefined): number {
    const s = String(v ?? '0').trim();
    const neg = s.startsWith('-');
    const c = toCents(neg ? s.slice(1) : s) ?? 0;
    return neg ? -c : c;
  }

  open(t: Row, mode: 'approve' | 'reject') {
    this.ok.set('');
    this.warn.set('');
    this.dialog.set({ mode, target: {
      id: t.id, ref_no: t.ref_no, amount: t.amount, requested_date: t.requested_date, requester_inactive: t.requester_inactive,
      from: `${t.from.branch_code} · ${t.from.account}`, to: `${t.to.branch_code} · ${t.to.account}`,
      accounts: [this.side(t.from), this.side(t.to)],
    } });
  }

  /** AG-033 review finding 10: a side as the late-entry warning reads it (the date only when the API sent it). */
  private side(s: Side) {
    return { name: s.account ?? '', branch: s.branch_code ? { code: s.branch_code } : null, last_reconciled_date: s.last_reconciled_date };
  }

  done(res: { ref_no: string }) {
    const mode = this.dialog()?.mode;
    this.dialog.set(null);
    this.ok.set(mode === 'approve' ? `${res.ref_no} approved and posted.` : `${res.ref_no} rejected.`);
    this.load();
    if (mode === 'approve') this.posted.emit();
  }

  /** A 422 for a request decided meanwhile (or a failed funds / lock check): the message stays in the dialog; reload.
   *  Someone else may have approved it meanwhile, so the balances reload too. */
  refused(_message: string) { this.load(); this.posted.emit(); }

  cancel(t: Row) {
    if (this.busy()) return;
    const reason = prompt(`Cancel request ${t.ref_no}? Reason (optional):`);
    if (reason === null) return;
    this.busy.set(true);
    this.mineOk.set('');
    this.mineErr.set('');
    this.http.post(`/api/v1/transfer-approvals/${t.id}/cancel`, reason.trim() ? { comment: reason.trim() } : {}).subscribe({
      next: () => { this.busy.set(false); this.mineOk.set('Request cancelled.'); this.load(); },
      error: e => { this.busy.set(false); this.mineErr.set(errorText(e)); this.load(); },
    });
  }

  label(t: string) { return TYPE_LABELS[t] ?? t; }
}
