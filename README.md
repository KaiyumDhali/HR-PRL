# HR & Payroll System

Full HR and payroll management. Backend: **Laravel 12** (REST API). Frontend: **React + TypeScript** (Vite).

## Features
- Roles: admin, HR, manager, employee (each sees only what they should; salary data is private)
- Employees, departments, designations, shifts, documents, assets
- Attendance: self check-in/out, manual entry, device CSV import, auto late/overtime, mark absentees
- Leave: types, balances, apply/approve/cancel, holidays and weekends excluded
- Payroll: monthly run (draft → approved → paid), absence deduction, overtime, bonus/deduction, provident fund,
  income tax (Bangladesh slabs, editable), loan installments, expense reimbursement, payslips (print/PDF), bank CSV
- Loans, expense claims, recruitment (jobs, candidates), performance reviews, announcements
- Reports (CSV export), audit log, settings
- Org structure: branches, sections, lines, grades, employee types, salary sections; extra employee profile (family, emergency, education, job history, responsibilities)
- Promotion, resignation, termination (closes login from the last day; `php artisan hr:apply-separations` runs daily)
- Leave: optional approval chain (manager → HR → admin), per-employee yearly quota, multi-day holidays
- Attendance requests (delay-in, early-out, out-of-office) that excuse lateness; shift break time
- Late policy: every N late days cost leave (in your order) or salary; monthly page applies it
- Overtime rules (min, rounding, daily cap, holiday work), generated from attendance then approved
- Pay heads with safe formulas ({Basic Salary}, {Gross}), attendance-bonus rule, salary hold
- Reports: daily present/absent, monthly time card, yearly leave; meetings
- AI assistant (Bangla/English) using the Claude API: answers questions and *proposes* actions; nothing changes until you press Confirm

## Setup
```bash
composer setup            # installs, migrates, seeds, builds the frontend
php artisan serve         # open http://localhost:8000/app/
```
Seeding prints the admin login (set `ADMIN_EMAIL` / `ADMIN_PASSWORD` in `.env` first to choose it).
Set `SEED_DEMO=true` for demo staff (password `demo-password`; never in production).

Development: `composer dev` (API on :8000, frontend on :5173).
For production use MySQL/PostgreSQL via `DB_*` in `.env`.

## AI assistant
Add `ANTHROPIC_API_KEY` to `.env`. Without it the rest of the system works normally.

## Tax note
Default slabs follow the Finance Act 2026 general rates (tax-free Tk 4,00,000; 10/15/20/25/30%).
The salary exemption and minimum tax are estimates. Change them in Settings and confirm with a tax adviser.

## Tests
`php artisan test` · `npm --prefix frontend run build`

## Accounting (ported from samisa, phase 1)

Role `accountant` (and `admin`) get: chart of accounts, receipt / payment / journal vouchers (double entry, debit must equal credit,
void instead of delete), ledger, trial balance, balance sheet, profit & loss, customers and suppliers (each gets its own ledger account
automatically), receivable / payable lists. Voucher numbers come from a locked sequence; system groups (cash, bank, receivable, payable)
are found by key, not by hard-coded ids. No data from the samisa SQL dumps is imported.

Trade (phase 2): products with brand / category / unit / colour / size masters, warehouses, stock ledger (never negative), purchase and sales invoices with partial returns and void, transfer and damage, stock report. Stock uses moving-average cost; every document posts balanced entries (inventory, COGS, sales, VAT, party). Credit limits are enforced.

Orders and services (phase 3): sales orders (pending → approved → invoiced once, with open-demand vs stock report), service contracts with scheduled visits (warranty or AMC; a visit can bill parts as a normal sale), customer production orders (article, colours, size grid, images, status flow).

Production (phase 4): recipes (BOM), production batches (requisition → admin approval → completion), materials leave stock at real moving-average cost and the output enters stock at that cost plus an optional capitalised extra cost, reversal, cost sheet with variance against the recipe, daily log (record only), summary. Fixes samisa: costs were typed by the user; here they come from stock.

Lift service (phase 5): lifts, AMC contracts (cycle billing with a prorated last period, scheduled visits, no overlapping contracts for the same lift), service jobs with parts (parts leave stock at average cost, billable or not), job and contract bills, payments, bill cancellation by voiding. Everything posts to the same books (service income, COGS, inventory).

Still to come from samisa: backup and system pieces, notifications, company settings.

## System (phase 6)

- **Company details** (Settings): name, address, phone, email, VAT/BIN, TIN, default VAT % (pre-fills new sales), invoice footer.
- **Notifications** (bell in the top bar): worked out live from the data for each role, e.g. leave and attendance requests (admin/HR), batches and orders waiting for approval (admin), overdue service visits and lift jobs, contracts ending soon, unbilled jobs, unpaid bills and low stock (accounts).
- **Backups** (admin): `Back up now`, download, delete. `php artisan db:backup` runs every night at 02:00 (needs the Laravel scheduler: `* * * * * php artisan schedule:run`) and keeps the last 14. SQLite uses a consistent `VACUUM INTO` copy; MySQL/PostgreSQL call `mysqldump`/`pg_dump`, which must be installed on the server. Passwords go through the environment, never the command line.

## Samisa gaps worth knowing

- The samisa repo has a database password and a Windows path written into `DownloaddbController.php` and its SQL dumps are public. Change that password and rotate any real secrets.
- Not ported: PDF printing, per-feature permission matrix (replaced by roles), employee ledger.
