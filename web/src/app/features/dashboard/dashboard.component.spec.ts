import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { Component } from '@angular/core';
import { AuthService } from '../../core/auth.service';
import { me } from '../../core/notifications.service.spec';
import { DashboardComponent } from './dashboard.component';

@Component({ standalone: true, template: '' })
class BlankComponent {}

const MAIN = { id: 1, code: 'CMB', name: 'Colombo', is_main: true, roles: ['Super Admin'], permissions: ['transaction.view', 'report.dashboard'] };

function dash(cmb: string, kdy: string) {
  return {
    scope: 'all', total_balance: '1000000.00', income: '0.00', expense: '0.00', net: '0.00', accounts: [],
    branch_balances: [{ id: 1, code: 'CMB', name: 'Colombo', balance: cmb }, { id: 2, code: 'KDY', name: 'Kandy', balance: kdy }],
    top_expense_categories: [], trend: [], recent: [],
  };
}

function transferRow() {
  return {
    id: 41, ref_no: 'CMB-TRF-2026-000012', type: 'branch_transfer', requested_date: '2026-12-14', requested_on: '2026-12-14', age_days: 0,
    expires_on: '2027-01-13', from: { branch_code: 'CMB', account: 'CMB Bank', available: '800000.00' },
    to: { branch_code: 'KDY', account: 'KDY Bank' }, amount: '150000.00', other_pending_from_account: '0.00',
    below_threshold_7d: { count: 0, amount: '0.00' }, note: null, requested_by: { id: 9, name: 'CMB Branch Admin' },
    requested_by_you: false, requester_inactive: false, can_approve: true, can_cancel: false,
  };
}

function expenseRow() {
  return {
    id: 42, ref_no: 'KDY-EXP-2026-000456', branch: { id: 2, code: 'KDY' }, requested_date: '2026-12-14', requested_on: '2026-12-14',
    age_days: 0, expires_on: '2027-01-13', account: { id: 5, name: 'KDY Bank', available: '200000.00' },
    category_path: 'Utilities > Electricity', payee_payer: 'CEB', amount: '75000.00', other_pending_from_account: '0.00', files_count: 1,
    below_threshold_7d: { count: 0, amount: '0.00' }, requested_by: { id: 9, name: 'KDY Cashier' }, requested_by_you: false,
    requester_inactive: false, requester_left_branch: false, super_admin_only: false, approver_onboarded_requester: false,
    requested_period_locked: false, can_approve: true, can_cancel: false,
  };
}

/** Bug: after approving a transfer (or expense) the dashboard balances only updated on F5. */
describe('Dashboard balances after an approval', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<DashboardComponent>;
  let el: HTMLElement;

  function mount(transfers: unknown[], expenses: unknown[]) {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([{ path: '**', component: BlankComponent }])],
    });
    const auth = TestBed.inject(AuthService);
    auth.token.set('token');
    auth.me.set(me([MAIN], true));
    auth.meAt = Date.now() + 60_000;
    auth.switchBranch('all');
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(DashboardComponent);
    el = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    http.expectOne('/api/v1/dashboard').flush(dash('800000.00', '200000.00'));
    fixture.detectChanges();
    http.expectOne('/api/v1/transfer-approvals').flush({ threshold: '100000.00',
      to_approve: { data: transfers, total: transfers.length, amount: '150000.00' }, my_requests: { data: [], total: 0 } });
    http.expectOne('/api/v1/expense-approvals').flush({ threshold: '50000.00', negative_balance: 'block',
      to_approve: { data: expenses, total: expenses.length, amount: '75000.00' }, my_requests: { data: [], total: 0 } });
    http.match('/api/v1/transfer-receipts').forEach(r => r.flush(null, { status: 500, statusText: 'not under test' }));
    fixture.detectChanges();
  }

  function bars(): string[] {
    return Array.from(el.querySelectorAll('.bar')).map(b => b.textContent!.replace(/\s+/g, ' ').trim());
  }

  function approve(section: string, url: string, ref: string) {
    const card = Array.from(el.querySelectorAll<HTMLElement>('section.tr-widget')).find(s => s.querySelector('h2')!.textContent!.includes(section))!;
    Array.from(card.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent!.trim() === 'Approve')!.click();
    fixture.detectChanges();
    const send = Array.from(el.querySelectorAll<HTMLButtonElement>('.ap-dialog button')).find(b => b.textContent!.trim() === 'Approve')!;
    send.click();
    fixture.detectChanges();
    http.expectOne(url).flush({ ref_no: ref });
    http.match('/api/v1/notifications/unread-count').forEach(r => r.flush({ unread_count: 0 }));
    fixture.detectChanges();
  }

  afterEach(() => TestBed.resetTestingModule());

  it('reloads the branch balances right after a transfer is approved, with no page refresh', () => {
    mount([transferRow()], []);
    expect(bars().join(' | ')).toContain('800,000.00');

    approve('Transfers to approve', '/api/v1/transfer-approvals/41/approve', 'CMB-TRF-2026-000012');
    expect(el.textContent).toContain('CMB-TRF-2026-000012 approved and posted.');
    http.expectOne('/api/v1/transfer-approvals').flush({ threshold: '100000.00',
      to_approve: { data: [], total: 0, amount: '0.00' }, my_requests: { data: [], total: 0 } });
    http.expectOne('/api/v1/dashboard').flush(dash('650000.00', '350000.00'));
    fixture.detectChanges();

    const text = bars().join(' | ');
    expect(text).toContain('650,000.00');
    expect(text).toContain('350,000.00');
    expect(text).not.toContain('800,000.00');
  });

  it('reloads the balances after an expense is approved too', () => {
    mount([], [expenseRow()]);
    approve('Expenses to approve', '/api/v1/expense-approvals/42/approve', 'KDY-EXP-2026-000456');
    http.match('/api/v1/expense-approvals').forEach(r => r.flush({ threshold: '50000.00', negative_balance: 'block',
      to_approve: { data: [], total: 0, amount: '0.00' }, my_requests: { data: [], total: 0 } }));
    http.expectOne('/api/v1/dashboard').flush(dash('800000.00', '125000.00'));
    fixture.detectChanges();
    expect(bars().join(' | ')).toContain('125,000.00');
  });

  it('does not reload the balances after a reject (nothing posted)', () => {
    mount([transferRow()], []);
    const card = el.querySelector<HTMLElement>('section.tr-widget')!;
    Array.from(card.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent!.trim() === 'Reject')!.click();
    fixture.detectChanges();
    const dialog = el.querySelector<HTMLElement>('.ap-dialog')!;
    const comment = dialog.querySelector<HTMLTextAreaElement>('textarea');
    if (comment) { comment.value = 'Not needed'; comment.dispatchEvent(new Event('input')); fixture.detectChanges(); }
    Array.from(dialog.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent!.trim() === 'Reject')!.click();
    fixture.detectChanges();
    http.expectOne('/api/v1/transfer-approvals/41/reject').flush({ ref_no: 'CMB-TRF-2026-000012' });
    http.match('/api/v1/notifications/unread-count').forEach(r => r.flush({ unread_count: 0 }));
    http.match('/api/v1/transfer-approvals').forEach(r => r.flush({ threshold: '100000.00',
      to_approve: { data: [], total: 0, amount: '0.00' }, my_requests: { data: [], total: 0 } }));
    http.expectNone('/api/v1/dashboard');
  });
});
