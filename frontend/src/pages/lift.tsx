import { type FormEvent, useState } from 'react';
import CrudPage from '../CrudPage';
import { api, type Row } from '../api';
import { Badge, Header, Modal, Pager, Table, money, today, useAction, useLoad } from '../ui';

const opts = (rows: Row[] | undefined, text: (r: Row) => string) => rows?.map((r) => <option key={r.id} value={r.id}>{text(r)}</option>);
const useCustomers = () => useLoad<Row[]>('accounting/parties?kind=customer&all=1');

export function LiftDashboard() {
  const { data, error } = useLoad<Row>('lift/dashboard');
  const cards: [string, string, unknown][] = [['Active lifts', 'units', data?.units], ['Active contracts', 'active_contracts', data?.active_contracts], ['Expiring in 30 days', 'expiring', data?.expiring], ['Overdue jobs', 'overdue_jobs', data?.overdue_jobs],
    ['Jobs this week', 'week_jobs', data?.week_jobs], ['Unbilled jobs', 'unbilled_jobs', data?.unbilled_jobs], ['Unpaid bills', 'unpaid_total', data ? money(data.unpaid_total) : undefined]];
  return (
    <>
      <Header title="Lift service" />
      {error && <div className="notice error">{error}</div>}
      <div className="grid2">{cards.map(([t, k, v]) => <div key={k} className="card"><div className="muted">{t}</div><h2>{String(v ?? '…')}</h2></div>)}</div>
    </>
  );
}

export function LiftUnits() {
  return (
    <CrudPage
      title="Lifts" endpoint="lift/units" canCreate canEdit createLabel="Add lift"
      columns={[{ key: 'lift_code', title: 'Code' }, { key: 'site_name', title: 'Site' }, { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'brand', title: 'Brand' }, { key: 'floors', title: 'Floors', num: true }, { key: 'is_active', title: 'Status', render: (r) => <Badge value={r.is_active ? 'active' : 'inactive'} /> }]}
      fields={[{ name: 'party_id', label: 'Customer', type: 'select', required: true, source: { path: 'accounting/parties?kind=customer', label: (p) => p.name } }, { name: 'site_name', label: 'Site name', required: true }, { name: 'lift_code', label: 'Lift code' },
        { name: 'site_address', label: 'Address', type: 'textarea' }, { name: 'brand', label: 'Brand' }, { name: 'model', label: 'Model' }, { name: 'capacity_persons', label: 'Capacity (persons)', type: 'number' }, { name: 'floors', label: 'Floors', type: 'number' },
        { name: 'installation_date', label: 'Installed on', type: 'date' }, { name: 'remarks', label: 'Remarks', wide: true }, { name: 'is_active', label: 'Active', type: 'checkbox', default: true }]}
    />
  );
}

// ------------------------------------------------------------------- contracts
export function LiftContracts() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`lift/contracts?page=${page}`);
  const [creating, setCreating] = useState(false);
  const [viewing, setViewing] = useState<Row>();
  const { run, notice } = useAction();
  const open = (id: number) => api.get<Row>(`lift/contracts/${id}`).then(setViewing);
  return (
    <>
      <Header title="AMC contracts"><button onClick={() => setCreating(true)}>New contract</button></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'contract_no', title: 'No.' }, { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'period', title: 'Period', render: (r) => `${r.start_date} → ${r.end_date}` }, { key: 'billing_cycle', title: 'Cycle', render: (r) => r.billing_cycle.replace('_', ' ') },
          { key: 'fee_per_cycle', title: 'Fee', num: true, render: (r) => money(r.fee_per_cycle) }, { key: 'units_count', title: 'Lifts', num: true }, { key: 'next_bill_date', title: 'Next bill' }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => <button className="ghost" onClick={() => open(r.id)}>Open</button>}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <ContractForm onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
      {viewing && (
        <Modal title={`${viewing.contract_no} — ${viewing.party?.name}`} onClose={() => setViewing(undefined)}>
          <p><Badge value={viewing.status} /> {viewing.start_date} → {viewing.end_date} · {money(viewing.fee_per_cycle)} {viewing.billing_cycle.replace('_', ' ')} · next bill {viewing.next_bill_date}</p>
          <p>Lifts: {viewing.units.map((u: Row) => u.lift_code || u.site_name).join(', ')}</p>
          {notice}
          <Table columns={[{ key: 'bill_no', title: 'Bill' }, { key: 'period', title: 'Period', render: (b) => `${b.period_from} → ${b.period_to}` }, { key: 'total_amount', title: 'Total', num: true, render: (b) => money(b.total_amount) }, { key: 'status', title: 'Status', render: (b) => <Badge value={b.status} /> }]} rows={viewing.bills} />
          {viewing.status === 'active' && (
            <div className="actions">
              <button onClick={() => run(() => api.post(`lift/contracts/${viewing.id}/bill`, { bill_date: today() }), 'Bill created.').then((ok) => ok && (open(viewing.id), reload()))}>Bill next period</button>
              <button className="ghost danger" onClick={() => window.confirm('Cancel this contract? Scheduled AMC visits are cancelled too.') && run(() => api.post(`lift/contracts/${viewing.id}/cancel`), 'Cancelled.').then((ok) => ok && (setViewing(undefined), reload()))}>Cancel contract</button>
            </div>
          )}
        </Modal>
      )}
    </>
  );
}

function ContractForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const customers = useCustomers();
  const [f, setF] = useState({ party_id: '', start_date: today(), end_date: '', billing_cycle: 'quarterly', fee_per_cycle: '', visits_per_year: '4', terms: '' });
  const units = useLoad<Row[]>(f.party_id ? `lift/units?party_id=${f.party_id}&all=1` : null);
  const [picked, setPicked] = useState<number[]>([]);
  const [error, setError] = useState('');
  const set = (k: keyof typeof f, v: string) => setF({ ...f, [k]: v });
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post('lift/contracts', { ...f, terms: f.terms || null, unit_ids: picked }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title="New AMC contract" onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Customer *</span><select required value={f.party_id} onChange={(e) => { set('party_id', e.target.value); setPicked([]); }}><option value="">— Select —</option>{opts(customers.data?.filter((p) => p.is_active), (p) => p.name)}</select></label>
        <label><span>Billing cycle *</span><select value={f.billing_cycle} onChange={(e) => set('billing_cycle', e.target.value)}><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="half_yearly">Half yearly</option><option value="yearly">Yearly</option></select></label>
        <label><span>Start *</span><input type="date" required value={f.start_date} onChange={(e) => set('start_date', e.target.value)} /></label>
        <label><span>End *</span><input type="date" required value={f.end_date} onChange={(e) => set('end_date', e.target.value)} /></label>
        <label><span>Fee per cycle *</span><input type="number" step="any" min="0.01" required value={f.fee_per_cycle} onChange={(e) => set('fee_per_cycle', e.target.value)} /></label>
        <label><span>Visits per year</span><input type="number" min="0" max="52" value={f.visits_per_year} onChange={(e) => set('visits_per_year', e.target.value)} /></label>
        <div className="wide"><span>Lifts covered *</span>
          {units.data?.map((u) => <label key={u.id} className="check"><input type="checkbox" checked={picked.includes(u.id)} onChange={(e) => setPicked(e.target.checked ? [...picked, u.id] : picked.filter((x) => x !== u.id))} /><span>{u.lift_code || '—'} · {u.site_name}</span></label>)}
          {f.party_id && units.data?.length === 0 && <p className="muted">This customer has no active lifts yet.</p>}</div>
        <label className="wide"><span>Terms</span><input value={f.terms} onChange={(e) => set('terms', e.target.value)} /></label>
        <div className="wide form-actions"><button disabled={!picked.length}>Create contract</button></div>
      </form>
    </Modal>
  );
}

// ------------------------------------------------------------------------ jobs
export function LiftJobs() {
  const [status, setStatus] = useState('scheduled');
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`lift/jobs?status=${status}&page=${page}`);
  const [creating, setCreating] = useState(false);
  const [completing, setCompleting] = useState<Row>();
  const { run, notice } = useAction();
  const late = (r: Row) => r.status === 'scheduled' && r.scheduled_date < today();
  return (
    <>
      <Header title="Service jobs">
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status"><option value="scheduled">Scheduled</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option><option value="">All</option></select>
        <button onClick={() => setCreating(true)}>New job</button>
      </Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'job_no', title: 'Job' }, { key: 'scheduled_date', title: 'Scheduled', render: (r) => <>{r.scheduled_date} {late(r) && <span className="badge rejected">Overdue</span>}</> }, { key: 'u', title: 'Lift', render: (r) => r.unit?.lift_code || r.unit?.site_name },
          { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'job_type', title: 'Type', render: (r) => r.job_type.replace('_', ' ') }, { key: 'technician_name', title: 'Technician' }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => (
          <>
            {r.status === 'scheduled' && <><button className="ghost" onClick={() => setCompleting(r)}>Complete</button><button className="ghost danger" onClick={() => window.confirm('Cancel this job?') && run(() => api.post(`lift/jobs/${r.id}/cancel`), 'Cancelled.').then(reload)}>Cancel</button></>}
            {r.status === 'completed' && r.is_billable && !r.bill_id && <button className="ghost" onClick={() => run(() => api.post(`lift/jobs/${r.id}/bill`, { bill_date: today() }), 'Bill created.').then(reload)}>Bill</button>}
          </>
        )}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <JobForm onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
      {completing && <CompleteJob job={completing} onClose={() => setCompleting(undefined)} onSaved={() => { setCompleting(undefined); reload(); }} />}
    </>
  );
}

function JobForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const units = useLoad<Row[]>('lift/units?all=1');
  const [f, setF] = useState({ lift_unit_id: '', job_type: 'repair', scheduled_date: today(), technician_name: '', technician_mobile: '', problem: '' });
  const [error, setError] = useState('');
  const set = (k: keyof typeof f, v: string) => setF({ ...f, [k]: v });
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post('lift/jobs', Object.fromEntries(Object.entries(f).map(([k, v]) => [k, v || null]))); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title="New service job" onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Lift *</span><select required value={f.lift_unit_id} onChange={(e) => set('lift_unit_id', e.target.value)}><option value="">— Select —</option>{opts(units.data, (u) => `${u.lift_code || '—'} · ${u.site_name} (${u.party?.name})`)}</select></label>
        <label><span>Type *</span><select value={f.job_type} onChange={(e) => set('job_type', e.target.value)}><option value="repair">Repair</option><option value="breakdown">Breakdown</option><option value="amc_visit">AMC visit</option></select></label>
        <label><span>Scheduled *</span><input type="date" required value={f.scheduled_date} onChange={(e) => set('scheduled_date', e.target.value)} /></label>
        <label><span>Technician</span><input value={f.technician_name} onChange={(e) => set('technician_name', e.target.value)} /></label>
        <label><span>Technician mobile</span><input value={f.technician_mobile} onChange={(e) => set('technician_mobile', e.target.value)} /></label>
        <label className="wide"><span>Problem</span><input value={f.problem} onChange={(e) => set('problem', e.target.value)} /></label>
        <div className="wide form-actions"><button>Create job</button></div>
      </form>
    </Modal>
  );
}

function CompleteJob({ job, onClose, onSaved }: { job: Row; onClose: () => void; onSaved: () => void }) {
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const [f, setF] = useState({ completed_date: today(), work_done: '', technician_name: job.technician_name ?? '', is_billable: job.job_type !== 'amc_visit', service_charge: '' });
  const [parts, setParts] = useState<Row[]>([]);
  const [error, setError] = useState('');
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post(`lift/jobs/${job.id}/complete`, { ...f, work_done: f.work_done || null, technician_name: f.technician_name || null, service_charge: f.service_charge || 0, parts }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  const setPart = (i: number, p: Row) => setParts(parts.map((x, j) => (j === i ? { ...x, ...p } : x)));
  return (
    <Modal title={`Complete ${job.job_no}`} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Completed on *</span><input type="date" required value={f.completed_date} onChange={(e) => setF({ ...f, completed_date: e.target.value })} /></label>
        <label><span>Technician</span><input value={f.technician_name} onChange={(e) => setF({ ...f, technician_name: e.target.value })} /></label>
        <label className="wide"><span>Work done</span><input value={f.work_done} onChange={(e) => setF({ ...f, work_done: e.target.value })} /></label>
        <label className="check"><input type="checkbox" checked={f.is_billable} onChange={(e) => setF({ ...f, is_billable: e.target.checked })} /><span>Billable to the customer</span></label>
        {f.is_billable && <label><span>Service charge</span><input type="number" step="any" min="0" value={f.service_charge} onChange={(e) => setF({ ...f, service_charge: e.target.value })} /></label>}
        {parts.map((p, i) => (
          <div key={i} className="wide row-between">
            <select required value={p.product_id} onChange={(e) => setPart(i, { product_id: e.target.value, unit_price: String(products.data?.data.find((x) => String(x.id) === e.target.value)?.sale_price ?? '') })}><option value="">— Part —</option>{opts(products.data?.data, (x) => `${x.code} — ${x.name} (${x.stock_qty})`)}</select>
            <select required value={p.warehouse_id} onChange={(e) => setPart(i, { warehouse_id: e.target.value })}><option value="">Warehouse</option>{opts(warehouses.data?.data, (w) => w.name)}</select>
            <input type="number" step="any" min="0.001" required placeholder="Qty" value={p.quantity} onChange={(e) => setPart(i, { quantity: e.target.value })} />
            {f.is_billable && <input type="number" step="any" min="0" placeholder="Price" value={p.unit_price} onChange={(e) => setPart(i, { unit_price: e.target.value })} />}
            <button type="button" className="ghost" onClick={() => setParts(parts.filter((_, j) => j !== i))}>✕</button>
          </div>
        ))}
        <div className="wide"><button type="button" className="ghost" onClick={() => setParts([...parts, { product_id: '', warehouse_id: '', quantity: '', unit_price: '' }])}>Add part used</button></div>
        <p className="muted wide">Parts leave stock at their average cost, billable or not.</p>
        <div className="wide form-actions"><button>Mark complete</button></div>
      </form>
    </Modal>
  );
}

// ----------------------------------------------------------------------- bills
export function LiftBills() {
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`lift/bills?status=${status}&page=${page}`);
  const [paying, setPaying] = useState<Row>();
  const { run, notice } = useAction();
  return (
    <>
      <Header title="Lift bills"><select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status"><option value="">All</option>{['unpaid', 'partial', 'paid', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}</select></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'bill_no', title: 'Bill' }, { key: 'bill_date', title: 'Date' }, { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'bill_type', title: 'Type' }, { key: 'total_amount', title: 'Total', num: true, render: (r) => money(r.total_amount) },
          { key: 'paid_amount', title: 'Paid', num: true, render: (r) => money(r.paid_amount) }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => (
          <>
            {['unpaid', 'partial'].includes(r.status) && <button className="ghost" onClick={() => setPaying(r)}>Receive</button>}
            {r.status === 'unpaid' && <button className="ghost danger" onClick={() => window.confirm('Cancel this bill?') && run(() => api.post(`lift/bills/${r.id}/cancel`), 'Cancelled.').then(reload)}>Cancel</button>}
          </>
        )}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {paying && <PayForm bill={paying} onClose={() => setPaying(undefined)} onSaved={() => { setPaying(undefined); reload(); }} />}
    </>
  );
}

function PayForm({ bill, onClose, onSaved }: { bill: Row; onClose: () => void; onSaved: () => void }) {
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?active=1&per_page=500');
  const due = Math.round((bill.total_amount - bill.paid_amount) * 100) / 100;
  const [f, setF] = useState({ amount: String(due), cash_account_id: '', date: today(), remarks: '' });
  const [error, setError] = useState('');
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post(`lift/bills/${bill.id}/pay`, { ...f, remarks: f.remarks || null }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title={`Receive payment — ${bill.bill_no}`} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <p className="wide">Due: <b>{money(due)}</b></p>
        <label><span>Amount *</span><input type="number" step="any" min="0.01" max={due} required value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></label>
        <label><span>Date *</span><input type="date" required value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></label>
        <label><span>Cash / bank *</span><select required value={f.cash_account_id} onChange={(e) => setF({ ...f, cash_account_id: e.target.value })}><option value="">— Account —</option>{opts(accounts.data?.data.filter((a) => ['cash', 'bank'].includes(a.group?.system_key)), (a) => a.name)}</select></label>
        <label><span>Remarks</span><input value={f.remarks} onChange={(e) => setF({ ...f, remarks: e.target.value })} /></label>
        <div className="wide form-actions"><button>Receive</button></div>
      </form>
    </Modal>
  );
}
