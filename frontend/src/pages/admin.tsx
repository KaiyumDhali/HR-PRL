import { type FormEvent, useState } from 'react';
import { api, type Row } from '../api';
import { useUser } from '../auth';
import { Header, money, thisMonth, useAction, useLoad, Table, Form } from '../ui';

function csv(name: string, rows: Row[]) {
  if (!rows.length) return;
  const cell = (v: unknown) => {
    const s = String(v ?? '');
    return `"${(/^[=+\-@\t\r]/.test(s) ? `'${s}` : s).replace(/"/g, '""')}"`;
  };
  const text = [Object.keys(rows[0]).join(','), ...rows.map((r) => Object.values(r).map(cell).join(','))].join('\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv' }));
  a.download = `${name}.csv`;
  a.click();
  URL.revokeObjectURL(a.href);
}

export function Reports() {
  const { isHr } = useUser();
  const [tab, setTab] = useState('attendance');
  const [month, setMonth] = useState(thisMonth());
  const { data, error } = useLoad<Row[]>(tab === 'attendance' ? `reports/attendance?month=${month}` : `reports/${tab}`);
  // Guard against showing the previous report's rows while the next one loads.
  const key = tab === 'attendance' ? 'present' : tab === 'headcount' ? 'department' : 'total_net';
  const rows = data && (data.length === 0 || key in data[0]) ? data : undefined;
  const columns = Object.keys(rows?.[0] ?? {}).map((k) => ({
    key: k,
    title: k.replace(/_/g, ' '),
    num: typeof rows![0][k] === 'number',
    render: k.startsWith('total_') || k === 'monthly_salary' ? (r: Row) => money(r[k]) : undefined,
  }));

  return (
    <>
      <Header title="Reports">
        {isHr && (
          <select aria-label="Report" value={tab} onChange={(e) => setTab(e.target.value)}>
            <option value="attendance">Monthly attendance</option>
            <option value="headcount">Headcount & salary cost</option>
            <option value="payroll">Payroll history</option>
          </select>
        )}
        {tab === 'attendance' && <input type="month" aria-label="Month" value={month} onChange={(e) => setMonth(e.target.value)} />}
        <button className="ghost" disabled={!rows?.length} onClick={() => csv(`${tab}-report`, rows!)}>Export CSV</button>
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table columns={columns.length ? columns : [{ key: 'none', title: 'Report' }]} rows={rows} />
    </>
  );
}

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

export function Settings() {
  const { data } = useLoad<Row>('settings');
  if (!data) return <p className="muted">Loading…</p>;
  return <SettingsForm initial={data} />;
}

function SettingsForm({ initial }: { initial: Row }) {
  const [v, setV] = useState(initial);
  const { run, notice, busy } = useAction();
  const set = (k: string, val: unknown) => setV((s) => ({ ...s, [k]: val }));
  const setO = (k: string, val: unknown) => set('overtime', { ...v.overtime, [k]: val });
  const setL = (k: string, val: unknown) => set('late_policy', { ...v.late_policy, [k]: val });
  const input = (k: string, title: string, type = 'number') => (
    <label key={k}><span>{title}</span><input type={type} step="any" value={v[k] ?? ''} onChange={(e) => set(k, e.target.value)} /></label>
  );
  const slabs = v.tax_slabs as [number | string | null, number | string][];
  const setSlab = (i: number, j: number, val: string) => set('tax_slabs', slabs.map((s, x) => (x === i ? s.map((c, y) => (y === j ? (val === '' ? null : val) : c)) : s)));
  const save = (e: FormEvent) => {
    e.preventDefault();
    run(() => api.put('settings', v), 'Settings saved.');
  };

  return (
    <>
      <Header title="Settings" />
      {notice}
      <form className="form card" onSubmit={save}>
        {input('company_name', 'Company name', 'text')}
        {input('company_address', 'Company address', 'text')}
        {input('company_phone', 'Company phone', 'text')}
        {input('company_email', 'Company email', 'email')}
        {input('vat_reg_no', 'VAT / BIN number', 'text')}
        {input('tin_no', 'TIN', 'text')}
        {input('default_vat_rate', 'Default VAT % on sales')}
        {input('invoice_footer', 'Invoice footer note', 'text')}
        {input('currency', 'Currency', 'text')}
        {input('overtime_multiplier', 'Overtime multiplier')}
        {input('monthly_work_hours', 'Monthly work hours (overtime rate)')}
        <fieldset className="wide">
          <legend>Weekly holidays</legend>
          {DAYS.map((d, i) => (
            <label key={d} className="check"><input type="checkbox" checked={v.weekend_days.includes(i)} onChange={(e) => set('weekend_days', e.target.checked ? [...v.weekend_days, i] : v.weekend_days.filter((x: number) => x !== i))} /><span>{d}</span></label>
          ))}
        </fieldset>
        <label><span>Absence deduction basis</span><select value={v.absence_basis} onChange={(e) => set('absence_basis', e.target.value)}><option value="working">Salary ÷ working days</option><option value="calendar">Salary ÷ days in month</option></select></label>
        <label><span>Overtime pay base</span><select value={v.overtime_rate_base} onChange={(e) => set('overtime_rate_base', e.target.value)}><option value="basic">Basic salary</option><option value="gross">Gross salary</option></select></label>
        <h2 className="wide">Leave approval chain</h2>
        <fieldset className="wide"><legend>Steps in order (none ticked = one approver is enough)</legend>
          {['manager', 'hr', 'admin'].map((r) => (
            <label key={r} className="check"><input type="checkbox" checked={v.leave_flow.includes(r)} onChange={(e) => set('leave_flow', ['manager', 'hr', 'admin'].filter((x) => (x === r ? e.target.checked : v.leave_flow.includes(x))))} /><span>{r}</span></label>
          ))}</fieldset>
        <h2 className="wide">Overtime rules</h2>
        <label><span>Mode</span><select value={v.overtime.mode} onChange={(e) => setO('mode', e.target.value)}><option value="manual">Manual only</option><option value="auto_review">Generate, then review</option><option value="auto_approve">Generate and approve</option></select></label>
        {([['min_minutes', 'Minimum minutes'], ['round_minutes', 'Round down to (min)'], ['max_hours_per_day', 'Max hours per working day'], ['holiday_max_hours', 'Max hours on holiday']] as const).map(([k, t]) => (
          <label key={k}><span>{t}</span><input type="number" step="any" value={v.overtime[k]} onChange={(e) => setO(k, e.target.value)} /></label>
        ))}
        <label className="check"><input type="checkbox" checked={v.overtime.count_holiday_work} onChange={(e) => setO('count_holiday_work', e.target.checked)} /><span>Pay work on weekends / holidays</span></label>
        <h2 className="wide">Late policy</h2>
        <label><span>Every N late days</span><input type="number" value={v.late_policy.late_count} onChange={(e) => setL('late_count', e.target.value)} /></label>
        <label><span>Deduct days</span><input type="number" value={v.late_policy.deduct_days} onChange={(e) => setL('deduct_days', e.target.value)} /></label>
        <label className="wide"><span>Take from, in order (comma separated leave type names; “Salary” = pay cut)</span><input value={v.late_policy.order.join(', ')} onChange={(e) => setL('order', e.target.value.split(',').map((x: string) => x.trim()).filter(Boolean))} /></label>
        <label className="check"><input type="checkbox" checked={v.late_policy.repeat} onChange={(e) => setL('repeat', e.target.checked)} /><span>Repeat for every N days</span></label>
        <label className="check"><input type="checkbox" checked={v.late_policy.count_early_out} onChange={(e) => setL('count_early_out', e.target.checked)} /><span>Count early out too</span></label>
        <h2 className="wide">Income tax (verify with your tax adviser)</h2>
        {input('tax_free_limit', 'Tax-free limit (general)')}
        {input('tax_free_limit_female', 'Tax-free limit (female)')}
        {input('tax_salary_exempt_fraction', 'Exempt share of salary (0–1)')}
        {input('tax_salary_exempt_cap', 'Maximum exemption per year')}
        {input('minimum_tax', 'Minimum tax per year')}
        <fieldset className="wide">
          <legend>Slabs above the tax-free limit (blank width = remaining income)</legend>
          {slabs.map((s, i) => (
            <div key={i} className="toolbar">
              <label>Width <input type="number" value={s[0] ?? ''} onChange={(e) => setSlab(i, 0, e.target.value)} /></label>
              <label>Rate % <input type="number" step="any" value={s[1] ?? ''} onChange={(e) => setSlab(i, 1, e.target.value)} /></label>
              <button type="button" className="ghost danger" onClick={() => set('tax_slabs', slabs.filter((_, x) => x !== i))}>Remove</button>
            </div>
          ))}
          <button type="button" className="ghost" onClick={() => set('tax_slabs', [...slabs, [null, 0]])}>Add slab</button>
        </fieldset>
        <div className="wide form-actions"><button disabled={busy}>Save settings</button></div>
      </form>
    </>
  );
}

export function Account() {
  const { user } = useUser();
  const [done, setDone] = useState(0);
  return (
    <>
      <Header title="My account" />
      <div className="card">
        <p><b>{user.name}</b> · {user.email} · {user.role}</p>
        {done > 0 && <div className="notice ok">Password changed.</div>}
        <Form
          key={done}
          submitLabel="Change password"
          fields={[
            { name: 'current_password', label: 'Current password', type: 'password', required: true, wide: true },
            { name: 'password', label: 'New password (min 8)', type: 'password', required: true },
            { name: 'password_confirmation', label: 'Confirm new password', type: 'password', required: true },
          ]}
          onSubmit={async (v) => { await api.post('password', v); setDone((n) => n + 1); }}
        />
      </div>
    </>
  );
}

export function Backups() {
  const { data, error, reload } = useLoad<{ data: Row[] }>('backups');
  const { run, notice, busy } = useAction();
  const size = (n: number) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(Math.round(n / 1024), 1)} KB`);
  return (
    <>
      <Header title="Database backups"><button disabled={busy} onClick={() => run(() => api.post('backups'), 'Backup created.').then(reload)}>{busy ? 'Working…' : 'Back up now'}</button></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <p className="muted">A backup also runs every night at 02:00 and the last 14 are kept. Backups hold all company data: store downloaded copies safely.</p>
      <Table
        columns={[{ key: 'name', title: 'File' }, { key: 'created', title: 'Created' }, { key: 'size', title: 'Size', num: true, render: (r) => size(r.size) }]}
        rows={data?.data.map((r) => ({ ...r, id: r.name }))}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => api.download(`backups/${r.name}`, r.name)}>Download</button>
            <button className="ghost danger" onClick={() => window.confirm('Delete this backup?') && run(() => api.del(`backups/${r.name}`), 'Deleted.').then(reload)}>Delete</button>
          </>
        )}
      />
    </>
  );
}
