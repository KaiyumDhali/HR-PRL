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
        {input('currency', 'Currency', 'text')}
        {input('overtime_multiplier', 'Overtime multiplier')}
        {input('monthly_work_hours', 'Monthly work hours (overtime rate)')}
        <fieldset className="wide">
          <legend>Weekly holidays</legend>
          {DAYS.map((d, i) => (
            <label key={d} className="check"><input type="checkbox" checked={v.weekend_days.includes(i)} onChange={(e) => set('weekend_days', e.target.checked ? [...v.weekend_days, i] : v.weekend_days.filter((x: number) => x !== i))} /><span>{d}</span></label>
          ))}
        </fieldset>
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
