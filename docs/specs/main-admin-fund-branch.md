# Spec: Main branch admin funds a branch (Top-up through Transfer money)

## 1. Goal and scope
Change request from the product owner (2026-12-28): "branch admin also need it". The admin of the **MAIN** branch, not only the Super Admin, must be able to send money from a MAIN account to another branch's account.

Backlog: extends **AG-041** (top-up a branch from Main, type 'Fund Allocation') and **AG-053** (rebalance between branches). Today both are Super Admin only. There is no separate backlog ID; see Q1.

**Today** (fund return G4 / R9, `docs/specs/fund-return.md`):
- `TransferController::transfer` returns 403 `MAIN_TO_BRANCH` for every non-super user when the from-account is in MAIN and the to-account is in another branch.
- `transfer-form.component.ts` `toGroups` hides other branches' accounts for a non-super user sending from a MAIN account.

**This spec**
- A new fixed permission `transfer.fund_branch`. It only counts while the active branch is MAIN, like `transfer.approve`. A MAIN user who holds it may post MAIN -> branch through **Transfer money** (`POST /transfers`). The type stays `fund_allocation` (shown as "Top-up").
- AG-051 approval holds are extended to cover a `fund_allocation` posted by a non-Super-Admin (R5). Today this type is never held, because only a Super Admin could post it.
- Web: the To list, the "Type: Top-up" line, the approval hint and the success text.
- Rollout of the key to existing installs (R9).

**Out of scope (unchanged)**
- "Fund a branch" (`POST /allocations`, `super` middleware, `allocation-form.component.ts`, its menu item) stays Super Admin only. So does `opening_allocation` (opening balance), which `/transfers` can never create.
- Capital (`POST /capital`) stays Super Admin only.
- Reversing a `fund_allocation` stays Super Admin only (`SUPER_ADMIN_TYPES`, R7).
- Branch -> branch, fund return, internal transfer: no change. They already work for a Branch Admin (or any role with `transfer.create`) of a non-main branch, from that branch's own accounts only; see section 6a and ACs 23-28 (regression). Admins of non-main branches gain nothing new.
- No change to postings, reports, AG-052 receipt rules or the funds check.

## 2. Personas and permissions
New key: `transfer.fund_branch`. Existing keys used: `transfer.create`, `transfer.approve`, `transfer.acknowledge`, `transfer.reverse`, `role.manage`.

| Persona | Holds `transfer.fund_branch`? | MAIN -> branch via Transfer money |
|---|---|---|
| Super Admin, "All branches" or any branch | n/a (`is_super_admin`) | yes, as today, never held |
| MAIN user with the Branch Admin template (`*`) | yes (new installs; existing installs see R9) | **yes** (new). Held for approval above the threshold (R5) |
| MAIN Accountant / Cashier / Viewer (templates) | no | no: 403 (G4 message, new text) |
| MAIN user in a custom role the Super Admin or MAIN Branch Admin ticked the key on | yes | yes. The role also needs `transfer.create` for the route |
| Branch Admin of KDY/GAL (non-main) | yes (copy of `*`), but it does not count outside MAIN | no. Their From list holds only their own branch's accounts. A MAIN from-account is 404 (branch scope). They keep KDY -> GAL (branch transfer) and KDY -> MAIN (fund return), section 6a |
| A user with the key in KDY and a role without it in MAIN, working in MAIN | no (in MAIN) | no: 403 |

Templates: `Branch Admin` (`*`) gets the key automatically. `Accountant`, `Cashier` and `Viewer` do not get it.
Granting: the existing rule applies (`RoleController::assertCanGrant`). A MAIN Branch Admin holds the key, so they may tick it on a MAIN role. A user without the key cannot grant it.

### Decision: a dedicated key, not "any MAIN user with `transfer.create`"
- With `transfer.create` alone, every MAIN Accountant (template) could move Main's money to branches. The accounting review of fund return (MUST 1) and controls finding 8 treat allocations as a head-office decision. A separate key keeps that decision with the people the Super Admin chooses.
- The Super Admin can grant the key per role or take it away without touching ordinary transfer rights.
- The existing patterns fit: the key is MAIN-only like `transfer.approve`, `*` templates pick it up on re-seed, and the Roles screen checklist shows it.
- Cost: a migration for existing installs (R9) and one more key in the "MAIN-only" lists of earlier migrations.

## 3. User flows
**F1 MAIN Branch Admin (holds the key, threshold not reached).** Switcher = MAIN -> menu "Transfer money" -> From = MAIN · Bank -> the To list shows the "Main" group, then KDY, GAL… -> To = KDY · Cash -> the form shows "Type: Top-up" -> Amount 50,000.00, Date, Reason -> **Transfer** -> "Top-up MAIN-ALC-2026-000045 posted." If AG-052 receipt is on, the text adds "KDY must confirm receipt."
**F2 Same user, amount above the AG-051 threshold.** The hint "Above <threshold>: this transfer needs a Super Admin's approval before it is posted." appears and the button reads **Send for approval** -> "MAIN-ALC-2026-000046 sent for approval. Balances do not change until it is approved." A **Super Admin** approves it under "Transfers to approve" (accounting review MUST 1; a MAIN user with `transfer.approve` sees the row but gets no Approve/Reject buttons). It posts on the approval date. The requester cannot approve their own request (403 `You requested this top-up. A Super Admin must approve it.`) and can still cancel it.
**F3 MAIN Accountant (no key).** From = MAIN · Bank -> the To list shows Main accounts only (as today). A forged API call is refused with 403 (new G4 text).
**F4 Super Admin, "All branches".** No change: every account is in To, "Type: Top-up", posted at once, never held. "Fund a branch" also stays.
**F5 KDY Branch Admin.** No change. From lists KDY accounts only. KDY -> MAIN is "Fund return to Main" and KDY -> GAL is "Branch transfer".
**F6 Reverse.** The MAIN Branch Admin has no Reverse action on the ALC row (button hidden). The API returns 403 "Only a Super Admin can reverse this entry." They ask the Super Admin to reverse it.

## 4. Screens
**Transfer money** (`/transfers/new`, route guard `transfer.create`), existing. Changes only:
- **To account** (`<select>`, required). The groups stay as they are ("Main" first, then one group per branch code). Other branches' accounts are hidden only when **all** of these hold: the From account is in MAIN, the user is not Super Admin, and the user lacks `transfer.fund_branch` in the active branch (`auth.can('transfer.fund_branch')` with `activeBranch().is_main`). A To account that is no longer offered after From changes is cleared (existing `dropHiddenTo`).
- **Type line**: "Type: Top-up" for MAIN -> branch (label already exists).
- **Approval hint** (`needsApproval`): also true for "Top-up" when the user is not Super Admin and the amount is above the threshold. For a Top-up the text is "Above <threshold>: this transfer needs a Super Admin's approval before it is posted." (branch transfers and fund returns keep "...needs Main's approval..."). Button text "Send for approval".
- **Success text**: posted -> "Top-up MAIN-ALC-YYYY-NNNNNN posted." (+ receipt sentence as today). Pending -> unchanged pending text.
- **Errors**: the API message in the existing alert (403 G4 text, insufficient balance, locked period, closed year, inactive account).
- Other fields (Amount > 0, 2 decimals; Date <= today; Reason required, max 500) are unchanged.

**Roles** (existing checklist): the key appears under the transfer group with the label "Fund a branch from Main (counts only in MAIN)". It comes from the catalogue, so no other change is needed. Check the label source with the developer; see Q4.

**Settings** (Super Admin, existing): the approval threshold help text changes to "Applies to branch transfers, fund returns and top-ups made by users who are not Super Admin; Super Admin transfers and internal transfers are never held. Top-ups are approved by a Super Admin; branch transfers and fund returns by Main ('transfer.approve' in MAIN, grant it before setting this)."

**Menu**: "Fund a branch" stays Super Admin only. No new menu item.

## 5. API
- `POST /api/v1/transfers` (`perm:transfer.create`). Request and response are unchanged (`type = fund_allocation`, `status` posted|pending, `receipt_status`, `warning`).
  - Guard (replaces G4): when the from-account is in MAIN and the to-account is not, allow only if `user.is_super_admin` **or** (the active branch is MAIN and `user.canDo('transfer.fund_branch')`). Otherwise 403 with the new `MAIN_TO_BRANCH`: `You do not have permission to send funds from Main to a branch (transfer.fund_branch). Ask a Super Admin.` The guard runs before posting, so nothing is posted and no audit row is written.
  - Other errors are unchanged: 404 from-account not in the active branch; 422 insufficient balance, locked period (MAIN or receiving branch), closed year, inactive account or branch, validation.
- `GET /api/v1/auth/me` (or wherever branch `permissions` come from): the new key appears in the MAIN branch's `permissions` for holders. No code change expected.
- `GET /api/v1/accounts/destinations`: unchanged (already lists every branch's active money accounts with `branch.is_main`).
- `POST /api/v1/transfer-approvals/{id}/approve|reject` and `GET` widget: unchanged contract. They now also list and decide `fund_allocation` requests (R5).
- `POST /api/v1/transactions/{id}/reverse`: unchanged (`fund_allocation` stays in `SUPER_ADMIN_TYPES`).
- `POST /api/v1/allocations`, `POST /api/v1/capital`: unchanged (`super`).
- No new endpoint.

## 6. Business rules
- **R1 Type.** The server derives the type (`LedgerService::transferType`). MAIN -> other branch = `fund_allocation`, ref `MAIN-ALC-YYYY-NNNNNN`, `branch_id` = MAIN, `related_branch_id` = receiving branch. `/transfers` never creates `opening_allocation`.
- **R2 Who.** `is_super_admin`, or active branch MAIN and `transfer.fund_branch` held there (plus `transfer.create` for the route). The key held in any other branch counts for nothing. Hiding accounts in the web is a convenience; the server guard is the control.
- **R3 Postings** (unchanged, same as "Fund a branch" top-up). MAIN Bank -> KDY Cash 50,000.00: MAIN Dr BCA(KDY) / Cr Bank; KDY Dr Cash / Cr HO current account. 4 lines, balanced per branch. Tests assert by account role, not by literal code.
- **R4 Funds and periods.** The from-account balance must be >= the amount, always blocked (`assertFunds`; the AG-040 block/warn setting is not used on `/transfers`). Both MAIN's month and the receiving branch's month must be open. The closed-year check runs first. MAIN is the sender, so there is no head-office message (`headOfficeOf: null`).
- **R5 Approval (AG-051).** Add `Transaction::FUND_ALLOCATION` to `TransferApprovals::TYPES`.
  - `rule()` already holds only non-Super-Admin posts above the threshold, so Super Admin posts and "Fund a branch" are never held.
  - **Approver (accounting review MUST 1):** a held `fund_allocation` is approved or rejected by a **Super Admin only**, never the requester (403 `OWN_TOP_UP`: `You requested this top-up. A Super Admin must approve it.`; other types keep `OWN_REQUEST`). `TransferApprovals::isApprover` (or `lockedForDecision`) takes the request type into account: for `fund_allocation` a non-Super-Admin gets 403 `Top-ups above the threshold are approved by a Super Admin.` Branch transfers and fund returns keep the AG-051 rule (Super Admin or MAIN `transfer.approve`). Reason: for a top-up MAIN is the requester, so a MAIN co-worker is not an independent head-office check, and a MAIN Branch Admin holds `user.create` + `transfer.approve` and could approve through a second login they created.
  - The approval-requested notification for a `fund_allocation` goes to the Super Admins only; the queued email is re-checked when sent and dropped for anyone who is not an active Super Admin. The "Transfers to approve" list shows the row to MAIN approvers read-only (no Approve/Reject), so they can see it is waiting. Its `total` / `amount` count only the rows the user can decide (top-ups are left out for a non-Super-Admin).
  - Cancel and 30-day expiry work as for other held transfers (`types()` now includes `fund_allocation`).
  - On approval every check is repeated on the approval date. `postApproved` must pass `headOfficeOf: null` for `fund_allocation` (today it passes 'transfer' for every non-fund-return type).
  - A pending request posts nothing and counts in R14 pending-from-account totals.
- **R6 Receipt (AG-052).** Unchanged. `fund_allocation` is already in `TransferReceipts::TYPES`, so when the setting is on, the receiving branch must confirm. The requester cannot confirm their own (`created_by`).
- **R7 Reversal.** Unchanged: Super Admin only (`SUPER_ADMIN_TYPES`). Reason: the reversal credits the branch's account and debits MAIN, i.e. it pulls money back from a branch. That stays a head-office decision, and the MAIN admin can ask the Super Admin.
- **R8 Audit.** One `transaction.fund_allocation` row per posting (branch MAIN, by the poster). A hold writes the AG-051 request audit, and approval writes `transfer.approved`, then `transaction.fund_allocation`. Refusals (403/404/422) write nothing. A role change that ticks or unticks the key writes `role.updated` (existing).
- **R8a Super Admin notice (accounting review SHOULD 5).** When a `fund_allocation` requested or posted by a user who is not a Super Admin is committed (posted directly, or a held one approved), every active Super Admin except the actor gets one in-app notification `transfer.top_up_posted` (tagged MAIN, link `/transactions/{id}`): title "Top-up MAIN-ALC-… of <amount> to <branch code> posted by <name>.", body "From <MAIN account> to <branch account>, <amount>, posted by <name>[, approved by <name>]." Nothing while a request is pending. No notification when a Super Admin posts (directly, or through "Fund a branch").
- **R9 Rollout of the key.**
  - *Fresh install:* `PermissionSeeder` creates the key. The `Branch Admin` template (`*`) gets it. Branch roles copied from templates later ("Copy role templates", N3) copy it.
  - *Re-running the seeder* adds the key to `*` templates only (`$added`). It does **not** touch branch roles already copied from templates.
  - *Existing install:* a new migration, like AG-051's `2026_11_28_000000_transfer_approvals.php`:
    - (a) inserts the key if missing and gives it to the `*` templates, with one `role.updated` audit row per template (`source: migration main_fund_branch template`);
    - (b) gives it to every **MAIN** branch role that holds every other catalogue key except the MAIN-only keys (an unchanged copy of Branch Admin), with one `role.updated` audit row each (`source: migration main_fund_branch`). It is resumable and skips holders. Each grant and its audit row are written in one DB transaction (the template grants with the key's insert), so a grant is never left without its `role.updated` row. The migration logs (and prints on the console) one line: `main_fund_branch: transfer.fund_branch granted to N MAIN role(s).`;
    - (c) does not give it to non-main branch roles (it would mean nothing there);
    - `down()` removes the key and its grants and writes a `role.updated` audit row for each role that loses it.
  - A MAIN role the Super Admin has narrowed is left alone; the Super Admin ticks the key on the Roles screen (release note).
  - Earlier migrations that work out "full copies" from `PermissionSeeder::PERMISSIONS` (`2026_11_28` `$others`, `2026_11_30` and `2026_12_01` `LATER`) must exclude `transfer.fund_branch`. Otherwise, on an upgrade from before them, the catalogue looks incomplete and they grant nothing. `2026_12_07` `MAIN_ONLY` should list it as MAIN-only.
- **R10 Isolation.** Unchanged: from-account through the branch scope (non-super users send only from the active branch); destinations list all branches' active money accounts.
- **R11 Deactivated user / removed role.** Normal auth: a deactivated user's tokens are revoked. Removing the key from the role takes effect on the next request (permission cache cleared on role save, existing).

## 6a. Branch admins: branch -> branch and branch -> Main (regression, no change)
Product owner follow-up: "branch admins must also be allowed to transfer from other branches to other branches". Read as: the Branch Admin of a non-main branch sends from **their own branch's** accounts to an account of any other branch, or to Main. Checked against the code (accountant, 2026-12-28); this already works and must keep working:
- Route `POST /transfers` needs `transfer.create`. The Branch Admin template (`*`) and the Accountant template hold it; Cashier and Viewer do not.
- From account: `Account::with('branch')->findOrFail()` in `TransferController::transfer` is branch-scoped (`BranchScoped`, active branch from `X-Branch-Id`, which `SetBranchContext` only accepts for a branch the user belongs to). Another branch's or MAIN's account is 404. The web From list (`GET /accounts`) holds the active branch's accounts only.
- To account: `GET /accounts/destinations` lists every branch's active money accounts (no balances). `toGroups` hides other branches only when the From account is in MAIN.
- Type (`LedgerService::transferType`): KDY -> GAL = `branch_transfer` (`KDY-TRF-…`, through head office, AG-053); KDY -> MAIN = `fund_return`. The G4 guard only touches MAIN -> branch.
- Controls that apply unchanged: AG-051 hold above the threshold, approved by Main (`transfer.approve` in MAIN or Super Admin); AG-052 receipt confirmation by the receiving branch; funds check on the sending account; both branches' periods open (MAIN as head-office side); reversal of a `branch_transfer` by a user with `transfer.reverse` (AG-054), of a `fund_return` by a Super Admin only (fund return G5).
- **Never**: "from other branches" does not mean a Branch Admin may send from a branch they are not admin of. Sending from GAL's account needs a GAL membership and working in GAL (switcher). No change to the branch scope is allowed for this request.
- Verified by a throw-away feature test (GAL Branch Admin: GAL -> KDY 201 `branch_transfer`, GAL -> MAIN 201 `fund_return`, from KDY or MAIN account 404, `X-Branch-Id` = KDY 403, `/accounts` only GAL, destinations include KDY and MAIN). ACs 23-28 make it permanent.

## 7. Acceptance criteria
Data: branches MAIN, KDY, GAL; MAIN Bank 100,000.00; KDY Cash active.
Users:
- MAIN-BA: Branch Admin copy in MAIN, has `transfer.fund_branch`.
- MAIN-BA2: second MAIN Branch Admin.
- MAIN-ACC: Accountant template in MAIN, no key.
- KDY-BA: Branch Admin copy in KDY, with the key.
- SA: Super Admin.
Approval threshold blank (never) unless stated; receipt setting off unless stated.

**API**
1. Given MAIN-BA with X-Branch-Id = MAIN, When POST `/transfers` MAIN Bank -> KDY Cash 50,000.00 today, note "Top-up", Then 201, `type = fund_allocation`, `status = posted`, `ref_no` matches `MAIN-ALC-\d{4}-\d{6}`, the 4 lines of R3, MAIN Bank 50,000.00, KDY Cash +50,000.00, and one `transaction.fund_allocation` audit row by MAIN-BA in MAIN.
2. Given MAIN-ACC (has `transfer.create`, not the key), When the same POST is sent, Then 403 with message `You do not have permission to send funds from Main to a branch (transfer.fund_branch). Ask a Super Admin.` Transactions, ledger lines, balances and audit count are unchanged. MAIN Bank -> MAIN Cash by MAIN-ACC still returns 201 `internal_transfer`.
3. Given KDY-BA with X-Branch-Id = KDY, When POST with from = MAIN Bank, Then 404 and nothing is posted.
4. Given a user whose MAIN role lacks the key and whose KDY role has it, working in MAIN, When POST MAIN Bank -> KDY Cash, Then 403 (G4 text).
5. Given SA in All branches mode, When POST MAIN Bank -> KDY Cash 10,000.00, Then 201 `fund_allocation`, posted (unchanged).
6. Given MAIN Bank 100,000.00, When MAIN-BA sends 100,000.01, Then 422 "Insufficient balance in MAIN Bank (available 100,000.00)." and nothing is written.
7. Given the month locked for KDY only (or MAIN only), When MAIN-BA posts a top-up dated in it, Then 422 "The period YYYY-MM is locked…" and nothing is posted. Given a closed year, Then 422 "<FY label> is closed."
8. Given threshold 25,000.00, When MAIN-BA posts 30,000.00, Then 201 with `status = pending`, `approval_status = pending`, no ledger lines, and balances unchanged. MAIN-BA approving it gets 403 `You requested this top-up. A Super Admin must approve it.` MAIN-BA2 (has `transfer.approve`, X-Branch-Id = MAIN) approving or rejecting it gets 403 `Top-ups above the threshold are approved by a Super Admin.` and the request stays pending (it is listed for MAIN-BA2 without actions, and is not counted in MAIN-BA2's `to_approve` total and amount; it is in SA's). SA approving it gets 200: posted, dated the approval date, 4 lines, audit `transfer.approved` then `transaction.fund_allocation`. A KDY branch transfer request above the threshold is still approved by MAIN-BA2 (AG-051 unchanged).
9. Given threshold 25,000.00, When SA posts 30,000.00 MAIN -> KDY through `/transfers`, Then 201 posted (not held), and the audit carries `approval = not_required_super_admin` as for other types. `POST /allocations` by SA is never held.
10. Given threshold 25,000.00 and a pending top-up request, When only KDY's month is locked on the approval date, Then approve returns 422 with the plain lock message (no "head office side" text) and the request stays pending.
11. Given the receipt setting on, When AC 1 is posted, Then `receipt_status = awaiting`. A KDY user with `transfer.acknowledge` can confirm it; MAIN-BA cannot confirm their own.
12. Given the top-up of AC 1, When MAIN-BA (or MAIN-ACC with `transfer.reverse`) reverses it, Then 403 "Only a Super Admin can reverse this entry." and the original stays posted. SA can reverse it (201).
13. Given MAIN-ACC with `role.manage` but without the key, When they save a MAIN role with `transfer.fund_branch` ticked, Then 403 "You cannot grant permissions you do not have: transfer.fund_branch". MAIN-BA can tick it on a MAIN role (200, `role.updated` audit).
14. Given a fresh `migrate:fresh --seed`, Then `transfer.fund_branch` exists, the Branch Admin template holds it, and Accountant, Cashier and Viewer do not.
15. Given a database migrated to just before the new migration, with a MAIN "Branch Admin" copy holding all other keys, a MAIN narrowed copy, and a KDY Branch Admin copy, When `php artisan migrate` runs, Then the key exists, the `*` templates and the MAIN full copy hold it (one `role.updated` audit row), and the narrowed MAIN copy and the KDY copy do not. Running it again changes nothing. `migrate:rollback` of it removes the key and its grants.
16. Given an upgrade from before AG-051 run in one deploy, Then the earlier migrations still grant their keys to full copies (they exclude `transfer.fund_branch` from their "other keys" sets).

**Web**
17. Given MAIN-BA on `/transfers/new` with From = MAIN · Bank, Then the To list shows the "Main" group and the KDY and GAL groups. Choosing KDY · Cash shows "Type: Top-up".
18. Given MAIN-ACC with From = MAIN · Bank, Then the To list shows only the "Main" group. With From = MAIN · Cash, a KDY account chosen earlier is cleared.
19. Given AC 1 made from the screen, Then the success text is "Top-up MAIN-ALC-YYYY-NNNNNN posted." and the From balance refreshes. With the receipt setting on, "KDY must confirm receipt." is added.
20. Given threshold 25,000.00 and MAIN-BA typing 30,000.00 for a Top-up, Then the approval hint "Above 25,000.00: this transfer needs a Super Admin's approval before it is posted." shows and the button reads "Send for approval". After submit the pending text shows. For SA the hint never shows.
21. Given MAIN-BA, Then the menu still has no "Fund a branch" item, and the Reverse action is not shown on the ALC row.
22. Given the Roles screen in MAIN, Then `transfer.fund_branch` is listed in the checklist.
**Branch admins, regression (section 6a).** KDY-BA as above (member of KDY only); GAL Cash active.
23. Given KDY-BA with X-Branch-Id = KDY and KDY Cash 50,000.00, When POST `/transfers` KDY Cash -> GAL Cash 10,000.00, Then 201 `type = branch_transfer`, ref `KDY-TRF-\d{4}-\d{6}`, `branch_id` = KDY, `related_branch_id` = GAL, lines balanced per branch (KDY, MAIN head-office side, GAL), KDY Cash -10,000.00, GAL Cash +10,000.00, consolidated income and expense unchanged.
24. Given KDY-BA, When POST KDY Cash -> MAIN Bank 5,000.00, Then 201 `type = fund_return`.
25. Given KDY-BA with X-Branch-Id = KDY, When POST with from = GAL Cash (or MAIN Bank), Then 404 and nothing is written. With X-Branch-Id = GAL (not a member), Then 403. `GET /accounts` returns KDY accounts only; `GET /accounts/destinations` includes MAIN, KDY and GAL accounts.
26. Given threshold 25,000.00, When KDY-BA posts KDY -> GAL 30,000.00, Then 201 pending; MAIN-BA2 (MAIN `transfer.approve`) can approve it (AG-051 unchanged); KDY-BA cannot (403 `Transfers are approved by Main.`).
27. Web: KDY-BA on `/transfers/new` sees only KDY accounts under From and the Main, GAL (and other branch) groups under To; KDY -> GAL shows "Type: Branch transfer", KDY -> MAIN shows "Type: Fund return to Main".
28. Given MAIN-BA's top-up of AC 1, Then the consolidated income statement and cash flow show no income or expense for it, the consolidated cash total is unchanged, and the sum of branch balances equals the consolidated balance (BCA(KDY) in MAIN and the HO current account in KDY eliminate).
29. Each API AC has a feature test (23-26, 28 and 30-32 included). The existing `test_ac17_main_user_cannot_send_main_funds_to_a_branch` is updated (the Branch Admin case now posts; the Accountant case gets the new text). `php artisan test`, `pint --test` and `ng build` pass.
30. (R8a) Given a second active Super Admin SA2 and an inactive Super Admin, When AC 1 is posted, Then SA and SA2 each have one unread `transfer.top_up_posted` row (MAIN, `/transactions/<id>`) and nobody else has one. When SA posts AC 5 (or `POST /allocations`), Then no such row is written. Given threshold 25,000.00 and MAIN-BA's pending top-up, Then no row while pending; when SA approves it, SA2 gets one row ("approved by SA"), SA (the actor) none.
31. Given MAIN-BA's pending top-up, Then the queued approval-request email's re-check (`TransferApprovalRequestedMail::shouldSend`) is false for MAIN-BA2 (MAIN `transfer.approve`, not Super Admin) and true for SA.
32. (R11) Given MAIN-BA has posted a top-up, When SA removes `transfer.fund_branch` from the MAIN Branch Admin role (`PUT /roles/{id}`), Then MAIN-BA's next MAIN -> KDY `POST /transfers` returns 403 (G4 text) and nothing is written.

## 8. Open questions (with assumptions)
- **Q1 Backlog ID.** No row covers this. *Assumption:* track it as a change to AG-041 / AG-053 (suggest a new row "AG-041a Main admin tops up a branch").
- **Q2 Hold top-ups by non-Super-Admins above the AG-051 threshold?** *Assumption:* yes (R5). The reason allocations were never held ("Super Admin only") no longer holds. Accountant to confirm.
- **Q3 Should the MAIN admin also get "Fund a branch" (opening balance) and capital?** *Assumption:* no. Opening balance and capital stay Super Admin only; MAIN admins top up through Transfer money.
- **Q4 Key name and label.** *Assumption:* `transfer.fund_branch`, label "Fund a branch from Main (counts only in MAIN)". If the Roles screen shows raw keys, no label work is needed.
- **Q5 Add the key to `TwoFactorPolicy::ADMIN_KEYS` (2FA required)?** *Assumption:* no. `*` holders already hold `user.create` / `role.manage`, which require 2FA. A custom role with only this key would not require it; the accountant may want it added.
- **Q6 Reversal by the MAIN admin?** *Assumption:* no (R7). The admin asks the Super Admin.
- **Q7 Should the "Transfers to approve" widget label `fund_allocation` rows "Top-up"?** *Assumption:* yes, using the existing type label map (money pipe / report labels).

## Files likely to change
- `api/database/seeders/PermissionSeeder.php` (new key, comment: MAIN-only, `*` templates only)
- `api/database/migrations/2026_12_29_000000_main_fund_branch.php` (new, R9)
- `api/database/migrations/2026_11_28_000000_transfer_approvals.php`, `2026_11_30_000000_expense_approvals.php`, `2026_12_01_000000_bank_reconciliation.php`, `2026_12_07_000000_reconciliation_checks.php` (exclude or mark the new key as MAIN-only)
- `api/app/Http/Controllers/Api/V1/TransferController.php` (guard and `MAIN_TO_BRANCH` text)
- `api/app/Services/TransferApprovals.php` (`TYPES` += `FUND_ALLOCATION`; type-aware `isApprover` / `lockedForDecision` and list action flags: top-ups Super Admin only, accounting review MUST 1; notification recipients), `api/app/Support/TwoFactorPolicy.php` (SHOULD 4), `api/app/Services/LedgerService.php` (`postApproved` `headOfficeOf` for `fund_allocation`)
- `api/tests/Feature/FundReturn/PostingAndAccessTest.php` (AC 17 update), new `api/tests/Feature/MainFundBranch/*`, migration test
- `web/src/app/features/transfers/transfer-form.component.ts` (`toGroups`, `needsApproval`, success text)
- `web/src/app/features/settings/settings.component.ts` (threshold help text)
- `web/src/app/features/dashboard/transfer-approvals.component.ts` (type label, if not already generic)
- `docs/specs/fund-return.md` and `docs/specs/transfer-approvals.md` (note that G4/R9 and the scope line are superseded by this spec)

## Accounting review (accountant, 2026-12-28)
Checked against `TransferController::transfer`, `LedgerService::transfer` / `postApproved` / `transferType` / `assertOpenFor`, `TransferApprovals` (`TYPES`, `rule`, `isApprover`, `visible`, `pendingFromAccount`), `PermissionSeeder`, `TwoFactorPolicy`, `AccessAlerts` and `transfer-form.component.ts`. The spec has been edited where noted.

**Fine as written (one line each)**
- Double entry: R3 is the existing top-up posting (4 lines, balanced per branch); only who may post changes. Inter-branch elimination is unchanged, AC 28 added as a regression.
- A dedicated MAIN-only key `transfer.fund_branch` instead of plain `transfer.create`: agreed. MAIN Accountants must not move head-office cash to branches.
- Giving the key to `*` templates and, by migration, to unchanged MAIN Branch Admin copies only (narrowed MAIN roles and non-main roles left alone): agreed; the key is inert outside MAIN.
- Excluding the key from the "other keys" sets of `2026_11_28`, `2026_11_30`, `2026_12_01` and listing it in `2026_12_07` `MAIN_ONLY`: agreed (otherwise upgrades silently grant nothing).
- Adding `FUND_ALLOCATION` to `TransferApprovals::TYPES`: agreed. Side effects are wanted: pending top-ups count in the from-account's pending total (R14/R17), expire after 30 days, can be cancelled by the requester.
- `postApproved` passing `headOfficeOf: null` for `fund_allocation`: agreed and required; MAIN is the sender, not the head-office side, so the plain lock message is correct (AC 10).
- Funds check always blocking, both months open, closed year first: correct.
- Reversal of `fund_allocation` stays Super Admin only: agreed (Q6). Correction path for a wrong top-up: the Super Admin reverses it (keeps the audit link to the original). A receiving branch's fund return is a new movement, not a correction, and must not be used to hide an error.
- "Fund a branch" / opening allocation and capital stay Super Admin only: agreed (Q3). Opening balances and owner capital change equity, not just where cash sits.
- Audit (R8) and refusals writing nothing: correct.
- Branch admins, branch -> branch and branch -> Main (request 2): confirmed from the code and a throw-away feature test that it already works, from the own branch only. Section 6a and ACs 23-27 added; no code change.

**Findings**
1. **MUST - held top-ups are approved by a Super Admin only (spec edited: F2, R5, AC 8, Settings text).** The draft let any other MAIN `transfer.approve` holder approve. For a top-up MAIN is the requester, so a MAIN colleague is not an independent head-office check, and a MAIN Branch Admin holds `user.create` + `transfer.approve` and can create a second login and approve their own request (the Super Admin only gets an access-change email after the fact). Rule: for `type = fund_allocation`, approve/reject requires `is_super_admin`; otherwise 403 `Top-ups above the threshold are approved by a Super Admin.` Branch transfers and fund returns keep the AG-051 approvers. The approval-requested notification for a top-up goes to Super Admins only. Acceptance: AC 8 as edited. *Files:* add `TransferApprovals::isApprover` / `lockedForDecision` (type-aware) and the approvals list's action flags to "Files likely to change".
2. **MUST - keep the server guard the only control and keep "own branch only" for the From account.** No `withoutGlobalScopes()` on the from-account in `TransferController::transfer`, for this or the branch-admin request. Acceptance: AC 3 and AC 25 (404 from another branch's or MAIN's account; 403 for a branch the user is not a member of).
3. **MUST - regression tests for branch admins (section 6a).** ACs 23-27 must be feature tests; today no test posts a transfer as a non-main **Branch Admin** (existing fund return tests use the Accountant), so the PO's second request is not protected.
4. **SHOULD - add `transfer.fund_branch` to `TwoFactorPolicy::ADMIN_KEYS` (Q5).** Below the threshold (and the threshold is blank by default) the key moves head-office cash with no second person. A custom MAIN role with only this key and `transfer.create` would otherwise escape the "2FA for admins" rule. Acceptance: with the 2FA requirement on, a MAIN user whose only admin-type key is `transfer.fund_branch` is required to enrol.
5. **SHOULD - Super Admin visibility of top-ups not posted by a Super Admin.** Post an in-app notification to every active Super Admin for each `fund_allocation` posted (or approved) where the poster is not a Super Admin: "Top-up MAIN-ALC-… of <amount> to <branch> posted by <name>." Acceptance: AC 1 creates one notification per active Super Admin; AC 5 creates none. Without it, below-threshold top-ups are seen only if someone reads the Transfers report.
6. **SHOULD - release note: set the transfer approval threshold.** The threshold is blank by default, which means no top-up is ever held. Recommend the owner sets it (e.g. LKR 250,000) before granting the key, and checks which MAIN roles received the key by migration (the `role.updated` rows with `source: migration main_fund_branch`).
7. **SHOULD - one label for the type (Q7).** The form says "Top-up" but `money.pipe.ts` labels `fund_allocation` "Fund allocation". Use "Top-up (fund allocation)" or one of the two consistently in the form, the approvals widget and the Transfers report so the owner recognises the same transaction everywhere.

**Answers to the open questions**
- Q1: agree, track as "AG-041a Main admin tops up a branch"; the PO to confirm the row.
- Q2: yes, hold above the threshold, approved by a Super Admin only (finding 1).
- Q3: agree, no. Opening allocation and capital stay Super Admin.
- Q4: name and label fine.
- Q5: add it (finding 4, SHOULD).
- Q6: agree, Super Admin only.
- Q7: yes, and align the label (finding 7).

## Release note (accounting review SHOULD 6)
- MAIN Branch Admins can now top up a branch through **Transfer money** (new permission `transfer.fund_branch`, counts only in MAIN). Before granting it, set **Settings > Transfers above this amount need approval** (e.g. LKR 250,000.00): it is blank (never) by default, so no top-up is held. Top-ups above it wait for a **Super Admin**. Check which MAIN roles received the key on upgrade in the Audit log (`role.updated` rows with `source: migration main_fund_branch`; the migration also prints "granted to N MAIN role(s)"). **If no such row appears** (for example the MAIN Branch Admin role was narrowed earlier), the Super Admin ticks `transfer.fund_branch` on the MAIN Branch Admin role on the Roles screen (Branch = MAIN); otherwise the MAIN admin still cannot top up. Super Admins get an in-app notice for every top-up posted by someone else (R8a). The key also makes its holders "admins" for the two-factor requirement. The type `fund_allocation` is now labelled "Top-up" everywhere (lists, reports, exports).

## Accountant sign-off (2026-12-28)
Build checked: commits 6fefcc7 and e96269b on origin/main. `php artisan test`: 1287 passed, 4 skipped.

1. MUST, Super Admin only approves held top-ups: **DONE.** `TransferApprovals::mayDecideType` is used in `lockedForDecision` (403 `OWN_TOP_UP` / `TOP_UP_BY_SUPER_ADMIN`), in the row `can_approve` and in `canApprove`. Approval-request notice and email go to Super Admins only (`SendInAppNotifications::handleApprovalRequested`, `TransferApprovalRequestedMail::shouldSend`). `postApproved` passes `headOfficeOf: null` for `fund_allocation`. Tests: `ApprovalTest::test_ac8_held_top_up_is_approved_by_a_super_admin_only`, `ReviewFixesTest::test_ac31_*`.
2. MUST, From account stays in the user's own branch, and only the server decides: **DONE.** `TransferController::transfer` still loads `$from` through the branch scope. The key counts only when the active branch is MAIN (`mayFundBranch`). Tests: `PostingAndAccessTest::test_ac2/ac3/ac4`, `BranchAdminRegressionTest::test_ac25_own_branch_only`.
3. MUST, regression tests for branch admins: **DONE.** `BranchAdminRegressionTest::test_ac23` (branch -> branch), `test_ac24` (branch -> MAIN), `test_ac25`, `ApprovalTest::test_ac26_kdy_branch_admin_transfer_is_approved_by_main` (AG-051 unchanged).
4. SHOULD, 2FA admin key: **DONE.** `TwoFactorPolicy::ADMIN_KEYS` includes `transfer.fund_branch`. `EnforcementTest` covers a custom role whose only admin key is this one.
5. SHOULD, Super Admin notice: **DONE.** `TopUpPosted` is dispatched after commit for a direct post by a non-Super-Admin and for an approved held request whose requester is not a Super Admin. Nothing is sent while a request is pending or when a Super Admin posts. Tests: `ReviewFixesTest::test_ac30_*`.
6. SHOULD, release note on the threshold: **DONE.** See "Release note" above (threshold, audit `source: migration main_fund_branch`, what to do if no row appears).
7. SHOULD, one label: **DONE.** "Top-up" in `money.pipe.ts`, `ReportService::TYPE_LABELS`, the form and the success text.

Other checks:
- Double entry and consolidation: a top-up posts 4 balanced lines (BCA/HO). `test_ac28_top_up_eliminates_in_the_consolidation` shows income/expense and consolidated cash flow unchanged, sum of branches = consolidated, trial balance balanced, elimination 0, `ledger:verify` clean. Funds check, both months' locks and the closed-year check apply (`test_ac6`, `test_ac7`, `ClosedYearTest`, `test_ac10`).
- Reversal: `fund_allocation` is still in `TransferController::SUPER_ADMIN_TYPES` (`test_ac12_reversal_stays_super_admin_only`).
- Migration and role templates: on a fresh seed only the Branch Admin template has the key (`test_ac14`). The upgrade grants it to unchanged MAIN Branch Admin copies only. Each grant is written in one `DB::transaction` with its `role.updated` audit row (old and new permissions, source). Non-main roles are not changed. Rollback is audited (`test_ac15`, `test_ac16`). Earlier migrations now leave the key out of their checks for a full copy.
- Known limitation, not blocking: for a non-Super-Admin MAIN approver, the approvals widget's "and N more" can be wrong, because the total leaves out top-ups but the rows still list them (read-only). No figure posted or reported is affected. Fix in a later ticket by counting the same set the rows show, or by hiding top-up rows from non-Super-Admins.

Verdict: **SIGNED OFF.**
