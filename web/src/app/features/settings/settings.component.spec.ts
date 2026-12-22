import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { Component } from '@angular/core';
import { AuthService } from '../../core/auth.service';
import { me } from '../../core/notifications.service.spec';
import { OtherBranch, SettingsComponent, defaultChangeDialog, limitText, limitCents } from './settings.component';

@Component({ standalone: true, template: '' })
class BlankComponent {}

function full(over: Record<string, unknown> = {}) {
  return {
    company_name: 'Gold Traders', logo: null, currency_code: 'LKR', currency_decimals: 2, date_format: 'D MMM YYYY', fiscal_year_start_month: 4,
    current_fiscal_year: { start_year: 2026, label: 'FY 2026-27', start: '2026-04-01', end: '2027-03-31' },
    transfer_receipt_required: false, transfer_approval_threshold: null, transfer_approval_warning: null,
    two_factor_required_for_admins: false, two_factor_pending_admins: { count: 0, users: [] },
    currency_locked: false, fiscal_year_start_locked: false, date_formats: ['D MMM YYYY'], currencies: ['LKR'], last_changed: {},
    expense_approval_default_threshold: null,
    expense_approval_default_branches: [{ id: 1, code: 'MAIN', name: 'Main' }],
    expense_approval_other_branches: [
      { id: 3, code: 'GAL', name: 'Galle', mode: 'none', own_threshold: null },
      { id: 2, code: 'KDY', name: 'Kandy', mode: 'own', own_threshold: '100000.00' },
    ] as OtherBranch[],
    expense_approval_default_warning: null,
    ...over,
  };
}

function button(el: ParentNode, text: string): HTMLButtonElement {
  return Array.from(el.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent!.trim() === text)!;
}

/** docs/specs/expense-approval-default-limit.md S1, R10, AC 23 and AC 25 (web). */
describe('Default expense approval limit: Settings (S1)', () => {
  let http: HttpTestingController;
  let el: HTMLElement;
  let fixture: ComponentFixture<SettingsComponent>;
  const settle = async () => { fixture.detectChanges(); await fixture.whenStable(); fixture.detectChanges(); };

  afterEach(() => el?.remove());

  async function open(over: Record<string, unknown> = {}) {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([{ path: '**', component: BlankComponent }])],
    });
    const auth = TestBed.inject(AuthService);
    auth.token.set('token');
    auth.me.set(me([], true));
    auth.meAt = Date.now() + 60_000;
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(SettingsComponent);
    el = fixture.nativeElement as HTMLElement;
    document.body.appendChild(el);
    fixture.detectChanges();
    http.expectOne('/api/v1/settings').flush(full(over));
    await settle();
  }

  async function typeDefault(v: string) {
    const input = el.querySelector<HTMLInputElement>('input[name="expense_approval_default_threshold"]')!;
    input.value = v;
    input.dispatchEvent(new Event('input'));
    await settle();
  }

  const save = async () => { button(el.querySelector('form')!, 'Save').click(); await settle(); };

  it('AC 23: the field, help, "Applies to" line and warning', async () => {
    await open({ expense_approval_default_threshold: '30000.00', expense_approval_default_branches: [
      { id: 3, code: 'GAL', name: 'Galle' }, { id: 1, code: 'MAIN', name: 'Main' }], expense_approval_other_branches: [],
      expense_approval_default_warning: 'Only the Super Admin can approve expenses above the company default in GAL.' });
    expect(el.textContent).toContain('Expenses above this amount need approval (company default)');
    expect(el.querySelector<HTMLInputElement>('input[name="expense_approval_default_threshold"]')!.value).toBe('30000.00');
    expect(el.textContent).toContain('Leave empty for no company default. 0 means every expense.');
    expect(el.querySelector('.ead-applies')!.textContent).toContain('Applies to 2 branches: GAL, MAIN.');
    expect(el.querySelector('.warn')!.textContent).toContain('Only the Super Admin can approve expenses above the company default in GAL.');
    expect(el.querySelector('.ead-others')).toBeNull();
    expect(el.textContent).not.toContain('Expense approval thresholds are set here when');
  });

  it('AC 25: lists the branches not using the default; Save confirms first and Cancel sends nothing', async () => {
    await open();
    expect(el.querySelector('.ead-applies')!.textContent).toContain('Applies to 1 branch: MAIN.');
    expect(el.querySelector('.ead-others')!.textContent).toContain('Not using the company default: Own limit KDY 100,000.00. No approval needed: GAL.');
    await typeDefault('30000.00');
    await save();
    const dlg = el.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(dlg.textContent).toContain('Change the company expense approval limit?');
    expect(dlg.textContent).toContain('MAIN: never -> 30,000.00');
    expect(dlg.textContent).toContain('Pending requests are not changed. Branches with their own limit or no approval are not affected: GAL, KDY.');
    button(dlg, 'Cancel').click();
    await settle();
    http.expectNone(r => r.method === 'PUT');
    expect(el.querySelector('[role="dialog"]')).toBeNull();

    await save();
    button(el.querySelector<HTMLElement>('[role="dialog"]')!, 'Save').click();
    await settle();
    const put = http.expectOne(r => r.method === 'PUT' && r.url === '/api/v1/settings');
    expect(put.request.body).toEqual({ expense_approval_default_threshold: '30000.00' });
    put.flush(full({ expense_approval_default_threshold: '30000.00' }));
    await settle();
    expect(el.textContent).toContain('Settings saved.');
  });

  it('AC 25: clearing a set default shows the "loosens" title', async () => {
    await open({ expense_approval_default_threshold: '30000.00' });
    await typeDefault('');
    await save();
    const dlg = el.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(dlg.textContent).toContain('This loosens expense approval in 1 branch');
    expect(dlg.textContent).toContain('MAIN: 30,000.00 -> never');
  });

  it('S1: a bad amount is refused before the dialog; the same value in another form is not a change', async () => {
    await open({ expense_approval_default_threshold: '30000.00' });
    await typeDefault('30000');
    expect(button(el.querySelector('form')!, 'Save').disabled).toBeTrue();
    await typeDefault('1.234');
    await save();
    expect(el.querySelector('[role="dialog"]')).toBeNull();
    expect(el.textContent).toContain('Enter an amount of 0 or more with up to 2 decimals, or leave it empty.');
    http.expectNone(r => r.method === 'PUT');
  });

  it('R10: the dialog content helpers', () => {
    expect(limitCents('50000.5')).toBe(5000050);
    expect(limitCents('')).toBeNull();
    expect(defaultChangeDialog('30000.00', '50000', [{ id: 1, code: 'MAIN', name: 'Main' }], []).title).toBe('This loosens expense approval in 1 branch');
    expect(defaultChangeDialog('30000.00', '20000', [{ id: 1, code: 'MAIN', name: 'Main' }], []).title).toBe('Change the company expense approval limit?');
    expect(defaultChangeDialog(null, '20000', [], []).note).toBe('Pending requests are not changed.');
    // QA B: no branch on the default -> never "loosens ... in 0 branches".
    expect(defaultChangeDialog('30000.00', null, [], []).title).toBe('Change the company expense approval limit?');
    expect(limitText('30000')).toBe('30,000.00');
    expect(limitText('')).toBe('never');
  });
});
