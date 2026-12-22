import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { Component, Type } from '@angular/core';
import { AuthService } from '../../core/auth.service';
import { me } from '../../core/notifications.service.spec';
import { ToastService } from '../../core/toast.service';
import { phoneFrame } from '../../../testing/phone-frame';
import { BranchListComponent } from './branch-list.component';
import { EntryFormComponent } from '../transactions/entry-form.component';

@Component({ standalone: true, template: '' })
class BlankComponent {}

const KDY = { id: 2, code: 'KDY', name: 'Kandy', is_main: false };
const ADMIN = { ...KDY, roles: ['Branch Admin'], permissions: ['transaction.view', 'expense.create', 'expense.approve'] };
const CASHIER = { ...KDY, roles: ['Cashier'], permissions: ['transaction.view', 'expense.create'] };

function setup(branch = ADMIN, superAdmin = true) {
  TestBed.configureTestingModule({
    providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([{ path: '**', component: BlankComponent }])],
  });
  const auth = TestBed.inject(AuthService);
  auth.token.set('token');
  auth.me.set(me([branch], superAdmin));
  auth.meAt = Date.now() + 60_000;
  auth.switchBranch('2');
}

function mount<T>(type: Type<T>): { fixture: ComponentFixture<T>; el: HTMLElement } {
  const fixture = TestBed.createComponent(type);
  const el = fixture.nativeElement as HTMLElement;
  document.body.appendChild(el);
  return { fixture, el };
}

function button(el: ParentNode, text: string): HTMLButtonElement {
  return Array.from(el.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent!.trim() === text)!;
}

function type(el: ParentNode, selector: string, value: string) {
  const input = el.querySelector<HTMLInputElement>(selector)!;
  input.value = value;
  input.dispatchEvent(new Event('input'));
}

function branch(id: number, code: string, mode: 'default' | 'own' | 'none', effective: string | null, own: string | null = null) {
  return { id, code, name: code, is_main: code === 'MAIN', status: 'active', balance: '0.00', expense_approval_mode: mode,
    expense_approval_own_threshold: own, expense_approval_threshold: effective, expense_approval_source: mode === 'default' ? 'company_default' : 'branch' };
}

/** docs/specs/expense-approval-default-limit.md S2 / AC 23 (web). */
describe('Default expense approval limit: Branches (S2)', () => {
  let http: HttpTestingController;
  let el: HTMLElement;
  let fixture: ComponentFixture<BranchListComponent>;
  const settle = async () => { fixture.detectChanges(); await fixture.whenStable(); fixture.detectChanges(); };

  afterEach(() => { el?.remove(); TestBed.inject(ToastService).clear(); });

  async function open(def: string | null = '30000.00', rows = [
    branch(1, 'MAIN', 'default', def), branch(2, 'KDY', 'own', '100000.00', '100000.00'), branch(3, 'GAL', 'none', null),
  ]) {
    setup();
    http = TestBed.inject(HttpTestingController);
    const m = mount(BranchListComponent);
    el = m.el;
    fixture = m.fixture;
    fixture.detectChanges();
    http.expectOne('/api/v1/branches').flush(rows);
    http.expectOne('/api/v1/settings/public').flush({ expense_approval_default_threshold: def });
    await settle();
  }

  function cell(code: string): string {
    const row = Array.from(el.querySelectorAll('tbody tr')).find(r => r.querySelector('td')!.textContent!.trim() === code)!;
    return row.querySelector('.br-approval')!.textContent!.trim();
  }

  it('AC 23: the column shows the choice and the effective limit', async () => {
    await open();
    expect(cell('MAIN')).toBe('Uses company default (30,000.00)');
    expect(cell('KDY')).toBe('100,000.00');
    expect(cell('GAL')).toBe('No approval needed');
    el.remove();
    TestBed.resetTestingModule();
    await open(null, [branch(1, 'MAIN', 'default', null)]);
    expect(cell('MAIN')).toBe('Uses company default (never)');
  });

  it('AC 23: the amount input is enabled only for "Own limit"; the default radio shows the company default', async () => {
    await open();
    Array.from(el.querySelectorAll('tbody tr'))[0].querySelector<HTMLButtonElement>('button')!.click(); // MAIN > Edit
    await settle();
    const dlg = el.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(dlg.textContent).toContain('Use company default (now 30,000.00)');
    expect(dlg.textContent).toContain('Follows later changes to the company default.');
    expect(dlg.textContent).toContain("Branch users' expenses of any amount post at once.");
    expect(dlg.textContent).not.toContain('Leave empty for never');
    const input = () => dlg.querySelector<HTMLInputElement>('input[name="limit"]')!;
    expect(dlg.querySelector<HTMLInputElement>('input[value="default"]')!.checked).toBeTrue();
    expect(input().disabled).toBeTrue();
    dlg.querySelector<HTMLInputElement>('input[value="own"]')!.click();
    await settle();
    expect(input().disabled).toBeFalse();
    button(dlg, 'Save').click();
    await settle();
    expect(dlg.textContent).toContain("Enter the branch's own limit.");
    http.expectNone(r => r.method === 'PUT');
    dlg.querySelector<HTMLInputElement>('input[value="none"]')!.click();
    await settle();
    expect(input().disabled).toBeTrue();
    button(dlg, 'Save').click();
    const put = http.expectOne(r => r.method === 'PUT' && r.url === '/api/v1/branches/1');
    expect(put.request.body).toEqual({ expense_approval_mode: 'none' });
    put.flush({ id: 1, expense_approval_warning: null });
    http.expectOne('/api/v1/branches').flush([branch(1, 'MAIN', 'none', null)]);
    http.expectOne('/api/v1/settings/public').flush({ expense_approval_default_threshold: '30000.00' });
    await settle();
    expect(el.textContent).toContain('Branch saved.');
    expect(cell('MAIN')).toBe('No approval needed');
  });

  it('S2: "Use company default (now: never)" and API errors stay in the dialog', async () => {
    await open(null, [branch(2, 'KDY', 'own', '100000.00', '100000.00')]);
    button(el, 'Edit').click();
    await settle();
    const dlg = el.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(dlg.textContent).toContain('Use company default (now: never)');
    expect(dlg.querySelector<HTMLInputElement>('input[name="limit"]')!.value).toBe('100000.00');
    dlg.querySelector<HTMLInputElement>('input[value="default"]')!.click();
    await settle();
    button(dlg, 'Save').click();
    const put = http.expectOne(r => r.method === 'PUT' && r.url === '/api/v1/branches/2');
    expect(put.request.body).toEqual({ expense_approval_mode: 'default' });
    put.flush({ message: 'Choose Use company default, Own limit or No approval needed.',
      errors: { expense_approval_mode: ['Choose Use company default, Own limit or No approval needed.'] } }, { status: 422, statusText: 'Unprocessable' });
    await settle();
    expect(el.querySelector('[role="dialog"]')!.textContent).toContain('Choose Use company default, Own limit or No approval needed.');
  });

  it('S2: at 390px the radios stack and nothing scrolls sideways', async () => {
    await open();
    const frame = await phoneFrame();
    frame.adopt(el);
    button(el, 'Edit').click();
    await settle();
    const dlg = el.querySelector<HTMLElement>('[role="dialog"]')!;
    const radios = Array.from(dlg.querySelectorAll<HTMLInputElement>('input[type="radio"]')).map(r => r.getBoundingClientRect().top);
    expect(radios[0]).toBeLessThan(radios[1]);
    expect(radios[1]).toBeLessThan(radios[2]);
    expect(dlg.getBoundingClientRect().right).toBeLessThanOrEqual(390);
    expect(dlg.scrollWidth).toBeLessThanOrEqual(dlg.clientWidth);
    frame.remove();
  });
});

/** AC 23 (web): the entry form hint on the effective limit of a branch on a 30,000.00 default. */
describe('Default expense approval limit: entry form', () => {
  let el: HTMLElement;
  afterEach(() => { el?.remove(); TestBed.inject(ToastService).clear(); });

  async function form(superAdmin: boolean) {
    setup(CASHIER, superAdmin);
    const http = TestBed.inject(HttpTestingController);
    const m = mount(EntryFormComponent);
    el = m.el;
    m.fixture.componentRef.setInput('kind', 'expense');
    m.fixture.detectChanges();
    await m.fixture.whenStable();
    http.match('/api/v1/branches').forEach(r => r.flush([{ id: 2, code: 'KDY', expense_approval_threshold: '30000.00',
      expense_approval_mode: 'default', expense_approval_source: 'company_default' }]));
    http.match('/api/v1/accounts').forEach(r => r.flush([]));
    http.match(r => r.url === '/api/v1/categories').forEach(r => r.flush([]));
    http.match('/api/v1/period-locks/status').forEach(r => r.flush({}));
    m.fixture.detectChanges();
    await m.fixture.whenStable();
    type(el, 'input[name="amount"]', '30000.01');
    m.fixture.detectChanges();
    await m.fixture.whenStable();
    m.fixture.detectChanges();
  }

  it('shows the hint for 30,000.01 for a branch user, not for the Super Admin', async () => {
    await form(false);
    expect(el.textContent).toContain('this expense needs approval before it is posted');
    expect(el.textContent).toContain('30,000.00');
    expect(button(el, 'Send for approval')).toBeTruthy();
    el.remove();
    TestBed.resetTestingModule();
    await form(true);
    expect(el.textContent).not.toContain('needs approval before it is posted');
    expect(button(el, 'Save expense')).toBeTruthy();
  });
});
