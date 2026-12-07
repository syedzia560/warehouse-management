# User guide — foundation release

1. Ask your administrator to create the owner account using the installation command. Sign in at the configured workspace address. Privileged accounts must enroll an authenticator and securely save the ten one-time recovery codes before proceeding.
2. Complete the three-step company setup: company/contact details, warehouse/financial year, then review. Base currency is AED and opening stock/balances are zero.
3. Add actual suppliers/slaughterhouses, customers, fleet vehicles, animal species and locations in Business directory. Search by name and use the status filter. Edit records to correct master information or mark them inactive; references remain unchanged.
4. Check Chart of accounts. You can add accounts and rename them. System accounts and accounts used in journals retain their original code and type.
5. Use Owner capital to record contributions, owner drawings, loans to the business or repayments. Select the actual cash/bank account and posting date. Capital is equity, not revenue.
6. Use Expenses for paid AED operating expenses. Choose an expense account and cash/bank funding account. Posting immediately affects the ledger; receipt uploads, taxes and approvals are not part of this increment.
7. Use General ledger to view journal lines or post a balanced manual journal. Enter money to at most two decimal places. Manual journals require accounting knowledge; the server validates account access and balance.
8. To correct an entry, open View and choose Reverse this journal (Owner permission). Enter a reason and reversal date. The original entry remains in history and the reversal offsets its lines. An entry can be reversed only once.
9. Open Trial balance for server-calculated debits, credits and balances. Apply optional dates and export CSV. A date range is activity within the range, not an opening-balance rollforward statement.
10. Use Period locks to protect a closed date range. Future postings/reversals dated inside it are blocked. This release intentionally has no unlock action.
11. Add employee login accounts under Users & roles. Choose a default role or create a company-specific role in Custom roles. Default roles remain protected. You can edit employee details, role and active state; access changes sign out existing sessions. You cannot deactivate yourself or remove the last active Owner. Owner has broad access, Accountant has financial posting/view, Warehouse Supervisor has master directory access without confidential finances, and Driver has the minimal dashboard. Assigned collection screens are pending.
12. Review Audit log for significant changes and postings. Use the moon/sun button for theme and the profile/sign-out control to end your session.

Capital and Expense screens currently show the full journal history, clearly indicated above their tables. All posted journal records can be viewed from General ledger. There are no released inventory receiving, preservation, sales, export, payroll or official certificate workflows yet. Their absence is intentional and tracked in the development plan.

## New Phase 1 controls

- **Security:** enroll TOTP, regenerate recovery codes using your password plus a second factor, or sign out other devices. Recovery codes appear once and cannot be retrieved later. Keep them outside the application.
- **Password recovery:** select Forgot password on the login screen, follow the emailed link, and set a strong replacement password. MFA stays enabled and old sessions are revoked. The administrator must first configure SMTP delivery.
- **Custom roles:** select permissions for a new role and assign it to a user. Every role retains dashboard access. Master creation and editing can be granted separately; financial export is a separate permission. Changing a role's permissions signs out users with that role.
- **Company settings:** edit company/contact/VAT-registration details, edit your warehouse, upload a raster logo, configure number prefixes/padding, add currencies, and record dated reference rates. Existing references continue their counters. Historical rates cannot be overwritten. Current posting remains AED.
- **Master data:** choose grades, conditions, units, payment methods, expense categories, countries, ports or shipping terms; create, search, edit and deactivate actual reference records.
- **Search:** use the header magnifier or Ctrl/Command K. Results contain only records permitted by your role and open a filtered record list.
- **Notifications:** the bell shows your personal account/workspace messages; mark them read individually. Expiry, overdue and operational alerts will be added when those workflows exist.

Dialogs contain keyboard focus, close with Escape and restore focus to their opener. A Skip to content link is available to keyboard users. A full browser/screen-reader accessibility review remains a release gate.
