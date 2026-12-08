import { type FormEvent, type ReactElement, useEffect, useState } from 'react';
import { NavLink, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { api, token } from './api';
import { AuthContext, type Role, type User } from './auth';
import Assistant from './pages/Assistant';
import Attendance from './pages/Attendance';
import Dashboard from './pages/Dashboard';
import Leaves from './pages/Leaves';
import { MyPayslips, PayrollRun, PayrollRuns, Payslip } from './pages/Payroll';
import { Account, Backups, Reports, Settings } from './pages/admin';
import * as M from './pages/modules';
import * as X from './pages/more';
import * as A from './pages/accounting';
import * as T from './pages/trade';
import * as O from './pages/orders';
import * as P from './pages/production';
import * as L from './pages/lift';

const ALL: Role[] = ['admin', 'hr', 'manager', 'employee'];
const ACC: Role[] = ['admin', 'accountant'];
const HR: Role[] = ['admin', 'hr'];
const LEAD: Role[] = ['admin', 'hr', 'manager'];

interface Item { path: string; title: string; element: ReactElement; roles: Role[] }

const MENU: { group: string; items: Item[] }[] = [
  { group: 'Overview', items: [
    { path: '/', title: 'Dashboard', element: <Dashboard />, roles: ALL },
    { path: '/assistant', title: 'AI assistant', element: <Assistant />, roles: ALL },
  ] },
  { group: 'People', items: [
    { path: '/employees', title: 'Employees', element: <M.Employees />, roles: ALL },
    { path: '/departments', title: 'Departments', element: <M.Departments />, roles: HR },
    { path: '/designations', title: 'Designations', element: <M.Designations />, roles: HR },
    { path: '/documents', title: 'Documents', element: <M.Documents />, roles: ALL },
    { path: '/organization', title: 'Branches & sections', element: <X.Organization />, roles: HR },
    { path: '/lifecycle', title: 'Promotion & exit', element: <X.Lifecycle />, roles: HR },
    { path: '/assets', title: 'Assets', element: <M.Assets />, roles: ALL },
  ] },
  { group: 'Time', items: [
    { path: '/attendance', title: 'Attendance', element: <Attendance />, roles: ALL },
    { path: '/leaves', title: 'Leave', element: <Leaves />, roles: ALL },
    { path: '/attendance-requests', title: 'Delay / out-of-office', element: <X.AttendanceRequests />, roles: ALL },
    { path: '/late-leave', title: 'Late → leave', element: <X.LateLeave />, roles: HR },
    { path: '/entitlements', title: 'Leave quota', element: <X.Entitlements />, roles: ALL },
    { path: '/holidays', title: 'Holidays', element: <M.Holidays />, roles: ALL },
    { path: '/shifts', title: 'Shifts', element: <M.Shifts />, roles: HR },
    { path: '/leave-types', title: 'Leave types', element: <M.LeaveTypes />, roles: HR },
  ] },
  { group: 'Pay', items: [
    { path: '/payroll', title: 'Payroll', element: <PayrollRuns />, roles: HR },
    { path: '/payslips', title: 'My payslips', element: <MyPayslips />, roles: ALL },
    { path: '/overtime', title: 'Overtime', element: <X.Overtime />, roles: HR },
    { path: '/pay-heads', title: 'Pay heads', element: <X.PayHeads />, roles: HR },
    { path: '/adjustments', title: 'Bonus & deductions', element: <M.Adjustments />, roles: HR },
    { path: '/loans', title: 'Loans', element: <M.Loans />, roles: ALL },
    { path: '/expenses', title: 'Expenses', element: <M.Expenses />, roles: ALL },
  ] },
  { group: 'Accounts', items: [
    { path: '/vouchers', title: 'Vouchers', element: <A.Vouchers />, roles: ACC },
    { path: '/chart-of-accounts', title: 'Chart of accounts', element: <A.ChartOfAccounts />, roles: ACC },
    { path: '/customers', title: 'Customers', element: <A.Parties kind="customer" />, roles: ACC },
    { path: '/customer-types', title: 'Customer types', element: <A.CustomerTypes />, roles: ACC },
    { path: '/suppliers', title: 'Suppliers', element: <A.Parties kind="supplier" />, roles: ACC },
    { path: '/ledger', title: 'Ledger', element: <A.Ledger />, roles: ACC },
    { path: '/financials', title: 'Financial reports', element: <A.Financials />, roles: ACC },
  ] },
  { group: 'Trade', items: [
    { path: '/sales', title: 'Sales', element: <T.Invoices kind="sales" />, roles: ACC },
    { path: '/sales-orders', title: 'Sales orders', element: <O.SalesOrders />, roles: ACC },
    { path: '/order-summary', title: 'Open order demand', element: <O.OrderSummary />, roles: ACC },
    { path: '/purchases', title: 'Purchases', element: <T.Invoices kind="purchases" />, roles: ACC },
    { path: '/products', title: 'Products', element: <T.Products />, roles: ACC },
    { path: '/product-masters', title: 'Brands, categories…', element: <T.ProductMasters />, roles: ACC },
    { path: '/warehouses', title: 'Warehouses', element: <T.Warehouses />, roles: ACC },
    { path: '/stock', title: 'Stock report', element: <T.StockReport />, roles: ACC },
    { path: '/stock-docs', title: 'Transfer & damage', element: <T.StockDocs />, roles: ACC },
    { path: '/services', title: 'Service & AMC', element: <O.Services />, roles: ACC },
    { path: '/trade-summary', title: 'Sales/purchase summary', element: <T.TradeSummary />, roles: ACC },
  ] },
  { group: 'Production', items: [
    { path: '/production-orders', title: 'Customer orders', element: <O.ProductOrders />, roles: ACC },
    { path: '/recipes', title: 'Recipes', element: <P.Recipes />, roles: ACC },
    { path: '/batches', title: 'Batches', element: <P.Batches />, roles: ACC },
    { path: '/daily-production', title: 'Daily log', element: <P.DailyProduction />, roles: ACC },
    { path: '/production-summary', title: 'Summary & cost', element: <P.ProductionSummary />, roles: ACC },
  ] },
  { group: 'Lift service', items: [
    { path: '/lift', title: 'Lift dashboard', element: <L.LiftDashboard />, roles: ACC },
    { path: '/lift-units', title: 'Lifts', element: <L.LiftUnits />, roles: ACC },
    { path: '/lift-contracts', title: 'AMC contracts', element: <L.LiftContracts />, roles: ACC },
    { path: '/lift-jobs', title: 'Service jobs', element: <L.LiftJobs />, roles: ACC },
    { path: '/lift-bills', title: 'Lift bills', element: <L.LiftBills />, roles: ACC },
  ] },
  { group: 'Talent', items: [
    { path: '/jobs', title: 'Job openings', element: <M.Jobs />, roles: LEAD },
    { path: '/candidates', title: 'Candidates', element: <M.Candidates />, roles: HR },
    { path: '/reviews', title: 'Performance', element: <M.Reviews />, roles: ALL },
  ] },
  { group: 'Company', items: [
    { path: '/meetings', title: 'Meetings', element: <X.Meetings />, roles: ALL },
    { path: '/announcements', title: 'Announcements', element: <M.Announcements />, roles: ALL },
    { path: '/attendance-reports', title: 'Attendance reports', element: <X.MoreReports />, roles: LEAD },
    { path: '/reports', title: 'Reports', element: <Reports />, roles: LEAD },
    { path: '/users', title: 'Users', element: <M.Users />, roles: ['admin'] },
    { path: '/settings', title: 'Settings', element: <Settings />, roles: ['admin'] },
    { path: '/backups', title: 'Backups', element: <Backups />, roles: ['admin'] },
    { path: '/audit', title: 'Audit log', element: <M.AuditLogs />, roles: ['admin'] },
  ] },
];

function Login({ onLogin }: { onLogin: (u: User) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try {
      const res = await api.post<{ token: string; user: User }>('login', { email, password });
      token.set(res.token);
      onLogin(res.user);
    } catch (err) {
      setError((err as Error).message);
    }
  };
  return (
    <main className="login">
      <form className="card" onSubmit={submit}>
        <h1>HR & Payroll</h1>
        <p className="muted">Sign in to continue</p>
        {error && <div className="notice error" role="alert">{error}</div>}
        <label>Email<input type="email" autoComplete="username" required value={email} onChange={(e) => setEmail(e.target.value)} /></label>
        <label>Password<input type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} /></label>
        <button>Sign in</button>
      </form>
    </main>
  );
}

function Bell() {
  const [n, setN] = useState<{ total: number; items: { title: string; count: number; link: string; level: string }[] }>();
  const [open, setOpen] = useState(false);
  const load = () => api.get<{ total: number; items: { title: string; count: number; link: string; level: string }[] }>('notifications').then(setN).catch(() => {});
  useEffect(() => {
    load();
    const t = window.setInterval(load, 120000);
    return () => window.clearInterval(t);
  }, []);
  return (
    <div className="bell">
      <button className="ghost" aria-label={`Notifications (${n?.total ?? 0})`} onClick={() => { setOpen((o) => !o); load(); }}>🔔{n && n.total > 0 ? <b> {n.total}</b> : null}</button>
      {open && (
        <div className="card bell-panel" role="menu">
          {n && n.items.length === 0 && <p className="muted">Nothing needs your attention.</p>}
          {n?.items.map((i) => <NavLink key={i.title} to={i.link} onClick={() => setOpen(false)} className="row-between"><span>{i.title}</span><b className={i.level === 'warning' ? 'error-text' : ''}>{i.count}</b></NavLink>)}
        </div>
      )}
    </div>
  );
}

export default function App() {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(!!token.get());
  const [menuOpen, setMenuOpen] = useState(false);
  const location = useLocation();

  useEffect(() => {
    if (token.get()) api.get<User>('me').then(setUser).catch(() => {}).finally(() => setLoading(false));
  }, []);
  useEffect(() => setMenuOpen(false), [location.pathname]);

  if (loading) return <p className="muted login">Loading…</p>;
  if (!user) return <Login onLogin={setUser} />;

  const logout = async () => {
    await api.post('logout').catch(() => {});
    token.set(null);
    setUser(null);
  };
  const can = (i: Item) => i.roles.includes(user.role);

  return (
    <AuthContext.Provider value={user}>
      <div className="layout">
        <aside className={menuOpen ? 'open' : ''}>
          <div className="brand">{user.company}</div>
          <nav>
            {MENU.map((g) => g.items.some(can) && (
              <div key={g.group}>
                <h4>{g.group}</h4>
                {g.items.filter(can).map((i) => <NavLink key={i.path} to={i.path} end={i.path === '/'}>{i.title}</NavLink>)}
              </div>
            ))}
          </nav>
        </aside>
        <div className="content">
          <div className="topbar">
            <button className="ghost menu-button" onClick={() => setMenuOpen((o) => !o)}>☰ Menu</button>
            <span className="grow" />
            <Bell />
            <NavLink to="/account">{user.name} ({user.role})</NavLink>
            <button className="ghost" onClick={logout}>Sign out</button>
          </div>
          <main>
            <Routes>
              {MENU.flatMap((g) => g.items).filter(can).map((i) => <Route key={i.path} path={i.path} element={i.element} />)}
              {HR.includes(user.role) && <Route path="/payroll/:id" element={<PayrollRun />} />}
              <Route path="/payslips/:id" element={<Payslip />} />
              <Route path="/account" element={<Account />} />
              {user.role === 'accountant' && <Route path="/" element={<Navigate to="/vouchers" replace />} />}
              <Route path="*" element={<Navigate to="/" replace />} />
            </Routes>
          </main>
        </div>
      </div>
    </AuthContext.Provider>
  );
}
