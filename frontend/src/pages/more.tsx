import { useState } from 'react';
import CrudPage from '../CrudPage';
import { api, type Page, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Field, Form, Header, Modal, Table, label, money, thisMonth, today, useAction, useLoad } from '../ui';

const employeeSelect: Field = { name: 'employee_id', label: 'Employee', type: 'select', required: true, source: { path: 'employees', label: (e) => `${e.code} — ${e.name}` } };
const empCol = { key: 'employee', title: 'Employee', render: (r: Row) => r.employee?.name ?? '—' };
const nameFields: Field[] = [{ name: 'name', label: 'Name', required: true }, { name: 'code', label: 'Code' }];
const nameCols = [{ key: 'name', title: 'Name' }, { key: 'code', title: 'Code' }];

const MASTERS: [string, string][] = [['branches', 'Branches'], ['sections', 'Sections'], ['lines', 'Lines'], ['grades', 'Grades'], ['employee-types', 'Employee types'], ['salary-sections', 'Salary sections']];

export function Organization() {
  const { isHr } = useUser();
  const [tab, setTab] = useState(MASTERS[0][0]);
  return (
    <>
      <div className="tabs">{MASTERS.map(([k, t]) => <button key={k} className={tab === k ? '' : 'ghost'} onClick={() => setTab(k)}>{t}</button>)}</div>
      <CrudPage key={tab} title={MASTERS.find(([k]) => k === tab)![1]} endpoint={tab} canCreate={isHr} canEdit={isHr} canDelete={isHr} columns={nameCols} fields={nameFields} />
    </>
  );
}

export function Lifecycle() {
  const [tab, setTab] = useState('promotions');
  const tabs: [string, string][] = [['promotions', 'Promotions'], ['resignations', 'Resignations'], ['terminations', 'Terminations']];
  const date = (name: string, title: string, required = true): Field => ({ name, label: title, type: 'date', required });
  const cfg: Record<string, { cols: Row[]; fields: Field[] }> = {
    promotions: {
      cols: [empCol, { key: 'effective_date', title: 'Effective' }, { key: 'department', title: 'Department', render: (r: Row) => r.department?.name ?? '—' }, { key: 'designation', title: 'Designation', render: (r: Row) => r.designation?.title ?? '—' }, { key: 'branch', title: 'Branch', render: (r: Row) => r.branch?.name ?? '—' }, { key: 'applied', title: 'Applied', render: (r: Row) => (r.applied ? 'Yes' : 'On effective date') }],
      fields: [employeeSelect, date('effective_date', 'Effective date'),
        { name: 'department_id', label: 'New department', type: 'select', source: { path: 'departments', label: (d) => d.name } },
        { name: 'designation_id', label: 'New designation', type: 'select', source: { path: 'designations', label: (d) => d.title } },
        { name: 'branch_id', label: 'New branch', type: 'select', source: { path: 'branches', label: (d) => d.name } },
        { name: 'description', label: 'Note', wide: true }],
    },
    resignations: {
      cols: [empCol, { key: 'notice_date', title: 'Notice' }, { key: 'resignation_date', title: 'Resignation' }, { key: 'last_working_date', title: 'Last working day' }, { key: 'description', title: 'Note' }],
      fields: [employeeSelect, date('notice_date', 'Notice date', false), date('resignation_date', 'Resignation date'), date('last_working_date', 'Last working day'), { name: 'description', label: 'Note', wide: true }],
    },
    terminations: {
      cols: [empCol, { key: 'notice_date', title: 'Notice' }, { key: 'termination_date', title: 'Termination' }, { key: 'description', title: 'Reason' }],
      fields: [employeeSelect, date('notice_date', 'Notice date', false), date('termination_date', 'Termination date'), { name: 'description', label: 'Reason', wide: true }],
    },
  };
  return (
    <>
      <div className="tabs">{tabs.map(([k, t]) => <button key={k} className={tab === k ? '' : 'ghost'} onClick={() => setTab(k)}>{t}</button>)}</div>
      <p className="muted">Resignation and termination close the employee's login from the last day. Deleting the record reinstates the employee.</p>
      <CrudPage key={tab} title={tabs.find(([k]) => k === tab)![1]} endpoint={tab} canCreate canDelete canEdit={tab === 'promotions' ? false : false}
        columns={cfg[tab].cols as never} fields={cfg[tab].fields} />
    </>
  );
}

export function Meetings() {
  const { isHr } = useUser();
  return <CrudPage title="Meetings" endpoint="meetings" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'date', title: 'Date' }, { key: 'time', title: 'Time' }, { key: 'title', title: 'Title' }, { key: 'note', title: 'Note' }]}
    fields={[{ name: 'title', label: 'Title', required: true, wide: true }, { name: 'date', label: 'Date', type: 'date', required: true, default: today() }, { name: 'time', label: 'Time', type: 'time' },
      { name: 'branch_id', label: 'Branch', type: 'select', source: { path: 'branches', label: (b) => b.name } }, { name: 'note', label: 'Note', type: 'textarea' }]} />;
}

export function PayHeads() {
  const [assign, setAssign] = useState(false);
  const [version, setVersion] = useState(0);
  return (
    <>
      <CrudPage key={`h${version}`} title="Pay heads (allowances & deductions)" endpoint="pay-heads" canCreate canEdit canDelete createLabel="Add pay head"
        toolbar={<button className="ghost" onClick={() => setAssign(true)}>Assign to employees</button>}
        columns={[{ key: 'name', title: 'Name' }, { key: 'type', title: 'Type', render: (r) => <Badge value={r.type === 'income' ? 'bonus' : 'deduction'} /> }, { key: 'formula', title: 'Formula' }, { key: 'requires_full_attendance', title: 'Needs full attendance', render: (r) => (r.requires_full_attendance ? 'Yes' : 'No') }, { key: 'is_active', title: 'Active', render: (r) => (r.is_active ? 'Yes' : 'No') }]}
        fields={[{ name: 'name', label: 'Name', required: true }, { name: 'type', label: 'Type', type: 'select', options: ['income', 'deduction'], required: true }, { name: 'formula', label: 'Formula, e.g. {Basic Salary}*0.1 (also {Gross})', required: true, wide: true },
          { name: 'requires_full_attendance', label: 'Only if no absence in the month (attendance bonus)', type: 'checkbox' }, { name: 'is_active', label: 'Active', type: 'checkbox', default: true }, { name: 'remarks', label: 'Remarks', wide: true }]} />
      {assign && <Assignments onClose={() => { setAssign(false); setVersion((v) => v + 1); }} />}
    </>
  );
}

function Assignments({ onClose }: { onClose: () => void }) {
  return (
    <Modal title="Pay head assignments" onClose={onClose}>
      <CrudPage title="Assignments" endpoint="employee-pay-heads" canCreate canDelete createLabel="Assign"
        columns={[empCol, { key: 'head', title: 'Pay head', render: (r) => r.pay_head?.name }, { key: 'effective_date', title: 'Effective from' }]}
        fields={[employeeSelect, { name: 'pay_head_id', label: 'Pay head', type: 'select', required: true, source: { path: 'pay-heads', label: (h) => `${h.name} (${h.type})` } }, { name: 'effective_date', label: 'Effective from', type: 'date', required: true, default: today() }]} />
    </Modal>
  );
}

export function Overtime() {
  const [month, setMonth] = useState(thisMonth());
  const [picked, setPicked] = useState<number[]>([]);
  const [manual, setManual] = useState(false);
  const { data, reload } = useLoad<{ locked: boolean; entries: Row[] }>(`overtime?month=${month}`);
  const { run, notice, busy } = useAction();
  const act = async (fn: () => Promise<unknown>, ok?: string) => { if (await run(fn, ok)) { setPicked([]); reload(); } };
  const toggle = (id: number) => setPicked((p) => (p.includes(id) ? p.filter((x) => x !== id) : [...p, id]));
  return (
    <>
      <Header title="Overtime">
        <input type="month" aria-label="Month" value={month} onChange={(e) => setMonth(e.target.value)} />
        <button disabled={busy || data?.locked} onClick={() => act(() => api.post('overtime/generate', { month }))}>Generate from attendance</button>
        <button className="ghost" disabled={data?.locked} onClick={() => setManual(true)}>Add manual</button>
      </Header>
      <p className="muted">Only employees with “Overtime” switched on in their profile are included. Only approved rows are paid. Rules (minimum, rounding, daily cap) are in Settings.</p>
      {data?.locked && <div className="notice error">Payroll for this month is approved, so overtime is locked.</div>}
      {notice}
      <div className="toolbar">
        <button className="ghost" disabled={!picked.length || data?.locked} onClick={() => act(() => api.post('overtime/status', { ids: picked, status: 'approved' }))}>Approve selected</button>
        <button className="ghost danger" disabled={!picked.length || data?.locked} onClick={() => act(() => api.post('overtime/status', { ids: picked, status: 'rejected' }))}>Reject selected</button>
      </div>
      <Table rows={data?.entries} columns={[
        { key: 'sel', title: '', render: (r) => <input type="checkbox" aria-label="Select" checked={picked.includes(r.id)} onChange={() => toggle(r.id)} /> },
        empCol, { key: 'date', title: 'Date' }, { key: 'minutes', title: 'Hours', num: true, render: (r) => (r.minutes / 60).toFixed(2) },
        { key: 'source', title: 'Source' }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }, { key: 'note', title: 'Note' }]}
        actions={(r) => !data?.locked && <button className="ghost danger" onClick={() => act(() => api.del(`overtime/${r.id}`), 'Deleted.')}>Delete</button>} />
      {manual && (
        <Modal title="Manual overtime" onClose={() => setManual(false)}>
          <Form fields={[employeeSelect, { name: 'date', label: 'Date', type: 'date' }, { name: 'hours', label: 'Hours', type: 'number', required: true }, { name: 'note', label: 'Note', wide: true }]}
            onSubmit={async (v) => { await api.post('overtime', { ...v, month }); setManual(false); reload(); }} />
        </Modal>
      )}
    </>
  );
}

export function LateLeave() {
  const { data: settings } = useLoad<Row>('settings');
  const [month, setMonth] = useState(thisMonth());
  const { data, reload, error } = useLoad<Row[]>(`late-leave?month=${month}`);
  const { run, notice, busy } = useAction();
  const p = settings?.late_policy;
  const apply = async (r: Row) => { if (await run(() => api.post('late-leave/apply', { month, employee_id: r.employee_id, deductions: r.suggestion }), 'Applied.')) reload(); };
  const fmt = (list: Row[]) => (list.length ? list.map((d) => `${d.days} × ${d.type}`).join(', ') : '—');
  return (
    <>
      <Header title="Late → leave / salary">
        <input type="month" aria-label="Month" value={month} onChange={(e) => setMonth(e.target.value)} />
        <button disabled={busy} onClick={() => window.confirm('Apply the suggested deduction to everyone who needs one and has none yet?') && run(() => api.post('late-leave/apply-all', { month })).then(reload)}>Apply suggestions to all</button>
      </Header>
      {p && <p className="muted">Rule: every {p.late_count} late day(s) = {p.deduct_days} day(s), taken from {p.order.join(' → ')}{p.repeat ? ' (repeats)' : ''}. Change it in Settings. Delay-in / out-of-office requests excuse a late day.</p>}
      {notice}{error && <div className="notice error">{error}</div>}
      <Table rows={data} columns={[
        { key: 'code', title: 'Code' }, { key: 'name', title: 'Name' }, { key: 'late_days', title: 'Late', num: true }, { key: 'early_days', title: 'Early out', num: true },
        { key: 'days_to_deduct', title: 'Days to deduct', num: true }, { key: 'suggestion', title: 'Suggestion', render: (r) => fmt(r.suggestion) },
        { key: 'applied', title: 'Applied', render: (r) => fmt(r.applied) }]}
        actions={(r) => r.days_to_deduct > 0 && <button className="ghost" disabled={busy} onClick={() => apply(r)}>Apply suggestion</button>} />
    </>
  );
}

export function AttendanceRequests() {
  const { user, isHr, isLead } = useUser();
  const types = ['delay_in', 'early_out', 'out_of_office'];
  return <CrudPage title="Attendance requests" endpoint="attendance-requests" createLabel="New request" canCreate={isHr || !!user.employee_id}
    canDelete={(r) => r.status === 'pending' && (isHr || r.employee_id === user.employee_id)}
    columns={[empCol, { key: 'date', title: 'Date' }, { key: 'type', title: 'Type', render: (r) => label(r.type) }, { key: 'expected_time', title: 'Time' }, { key: 'remarks', title: 'Remarks' }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
    rowActions={(r, { run }) => isLead && r.status === 'pending' && (r.employee_id !== user.employee_id || user.role === 'admin') && (
      <>
        <button className="ghost" onClick={() => run(() => api.post(`attendance-requests/${r.id}/decide`, { status: 'approved' }), 'Approved.')}>Approve</button>
        <button className="ghost danger" onClick={() => run(() => api.post(`attendance-requests/${r.id}/decide`, { status: 'rejected' }), 'Rejected.')}>Reject</button>
      </>
    )}
    fields={[...(isHr ? [{ ...employeeSelect, required: false, label: 'Employee (blank = yourself)' }] : []), { name: 'date', label: 'Date', type: 'date', required: true, default: today() },
      { name: 'type', label: 'Type', type: 'select', options: types, required: true }, { name: 'expected_time', label: 'Expected arrival / departure', type: 'time' }, { name: 'remarks', label: 'Reason', wide: true },
      ...(isHr ? [{ name: 'approve_now', label: 'Approve immediately', type: 'checkbox' as const }] : [])]} />;
}

export function Entitlements() {
  const [open, setOpen] = useState(false);
  const [version, setVersion] = useState(0);
  return (
    <>
      <CrudPage key={version} title="Leave quota per employee" endpoint="leave-entitlements" canDelete toolbar={<button onClick={() => setOpen(true)}>Set quota</button>}
        columns={[empCol, { key: 'leave_type', title: 'Leave type', render: (r) => r.leave_type?.name }, { key: 'year', title: 'Year' }, { key: 'days', title: 'Days', num: true }]} />
      <p className="muted">Without a quota here, the default days of the leave type apply.</p>
      {open && (
        <Modal title="Set yearly leave quota" onClose={() => setOpen(false)}>
          <Form submitLabel="Apply" onSubmit={async (v) => { await api.post('leave-entitlements', v); setOpen(false); setVersion((n) => n + 1); }}
            fields={[{ name: 'year', label: 'Year', type: 'number', required: true, default: new Date().getFullYear() }, { name: 'leave_type_id', label: 'Leave type', type: 'select', required: true, source: { path: 'leave-types', label: (t) => t.name } },
              { name: 'days', label: 'Days', type: 'number', required: true }, { ...employeeSelect, required: false, label: 'One employee (blank = everyone below)' },
              { name: 'department_id', label: 'Department', type: 'select', source: { path: 'departments', label: (d) => d.name } }, { name: 'branch_id', label: 'Branch', type: 'select', source: { path: 'branches', label: (d) => d.name } }]} />
        </Modal>
      )}
    </>
  );
}

export function MoreReports() {
  const [tab, setTab] = useState('daily');
  const [date, setDate] = useState(today());
  const [month, setMonth] = useState(thisMonth());
  const [year, setYear] = useState(String(new Date().getFullYear()));
  const path = tab === 'daily' ? `reports/daily?date=${date}` : tab === 'card' ? `reports/time-card?month=${month}` : `reports/leave?year=${year}`;
  const { data, error } = useLoad<Row>(path);
  const [filter, setFilter] = useState('');
  const rows: Row[] | undefined = tab === 'daily' ? data?.rows?.filter((r: Row) => !filter || r.status === filter) : tab === 'card' ? data?.rows : (data as unknown as Row[]);
  const ready = Array.isArray(rows);
  return (
    <>
      <Header title="Attendance & leave reports">
        <select aria-label="Report" value={tab} onChange={(e) => setTab(e.target.value)}>
          <option value="daily">Daily summary (present / absent list)</option><option value="card">Monthly time card</option><option value="leave">Yearly leave report</option>
        </select>
        {tab === 'daily' && <><input type="date" value={date} onChange={(e) => setDate(e.target.value)} />
          <select aria-label="Filter" value={filter} onChange={(e) => setFilter(e.target.value)}><option value="">All</option>{['present', 'late', 'absent', 'leave', 'half_day', 'off'].map((s) => <option key={s} value={s}>{label(s)}</option>)}</select></>}
        {tab === 'card' && <input type="month" value={month} onChange={(e) => setMonth(e.target.value)} />}
        {tab === 'leave' && <input type="number" aria-label="Year" value={year} onChange={(e) => setYear(e.target.value)} />}
        <button className="ghost" onClick={() => window.print()}>Print</button>
      </Header>
      {error && <div className="notice error">{error}</div>}
      {tab === 'daily' && data && <p className="muted">{data.off_day ? 'Weekend / holiday. ' : ''}{Object.entries(data.totals as Record<string, number>).map(([k, v]) => `${label(k)}: ${v}`).join(' · ')}</p>}
      {tab === 'daily' && <Table rows={ready ? rows : undefined} columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Name' }, { key: 'department', title: 'Department' }, { key: 'check_in', title: 'In' }, { key: 'check_out', title: 'Out' }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]} />}
      {tab === 'card' && (
        <div className="table-wrap"><table className="card-grid"><thead><tr><th>Name</th>{data && Array.from({ length: data.days }, (_, i) => <th key={i} className="num">{i + 1}</th>)}<th>P</th><th>A</th><th>Leave</th></tr></thead>
          <tbody>{data?.rows?.map((r: Row) => <tr key={r.code}><td>{r.name}</td>{r.cells.map((c: string, i: number) => <td key={i} className={`num cell-${c}`}>{c}</td>)}<td>{r.present}</td><td>{r.absent}</td><td>{r.leave}</td></tr>)}</tbody></table>
          <p className="muted">P present · L late · A absent · H half day · V leave · W weekend/holiday</p></div>
      )}
      {tab === 'leave' && ready && <Table rows={rows} columns={Object.keys(rows[0] ?? { code: 1, name: 1 }).map((k) => ({ key: k, title: k }))} />}
    </>
  );
}

export function ProfileExtras({ id, canEdit }: { id: number; canEdit: boolean }) {
  const { user, isHr } = useUser();
  const own = user.employee_id === id;
  const [tab, setTab] = useState('educations');
  const [version, setVersion] = useState(0);
  const [adding, setAdding] = useState(false);
  const tabs: Record<string, { title: string; cols: Row[]; fields: Field[] }> = {
    educations: { title: 'Education', cols: [{ key: 'degree', title: 'Degree' }, { key: 'institution', title: 'Institution' }, { key: 'passing_year', title: 'Year' }, { key: 'result', title: 'Result' }],
      fields: [{ name: 'degree', label: 'Degree', required: true }, { name: 'institution', label: 'Institution', required: true }, { name: 'passing_year', label: 'Passing year' }, { name: 'result', label: 'Result' }] },
    'job-histories': { title: 'Job history', cols: [{ key: 'company', title: 'Company' }, { key: 'position', title: 'Position' }, { key: 'from_date', title: 'From' }, { key: 'to_date', title: 'To' }],
      fields: [{ name: 'company', label: 'Company', required: true }, { name: 'position', label: 'Position', required: true }, { name: 'from_date', label: 'From', type: 'date' }, { name: 'to_date', label: 'To', type: 'date' }, { name: 'notes', label: 'Notes', type: 'textarea' }] },
    'job-responsibilities': { title: 'Responsibilities', cols: [{ key: 'title', title: 'Title' }, { key: 'description', title: 'Description' }],
      fields: [{ name: 'title', label: 'Title', required: true, wide: true }, { name: 'description', label: 'Description', type: 'textarea' }] },
  };
  const t = tabs[tab];
  const { data, reload } = useLoad<Page<Row>>(own || isHr ? `${tab}?employee_id=${id}&per_page=100&v=${version}` : null);
  const { run, notice } = useAction();
  if (!own && !isHr) return null;
  return (
    <section className="extras">
      <div className="tabs">{Object.entries(tabs).map(([k, v]) => <button key={k} className={tab === k ? '' : 'ghost'} onClick={() => setTab(k)}>{v.title}</button>)}{canEdit && <button className="ghost" onClick={() => setAdding(true)}>Add</button>}</div>
      {notice}
      <Table rows={data?.data} columns={t.cols as never} actions={canEdit ? (r) => <button className="ghost danger" onClick={() => run(() => api.del(`${tab}/${r.id}`), 'Deleted.').then(reload)}>Delete</button> : undefined} />
      {adding && <Modal title={`Add — ${t.title}`} onClose={() => setAdding(false)}><Form fields={t.fields} onSubmit={async (v) => { await api.post(tab, { ...v, employee_id: id }); setAdding(false); setVersion((n) => n + 1); }} /></Modal>}
      <span hidden>{money(0)}</span>
    </section>
  );
}
