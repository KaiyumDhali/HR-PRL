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
