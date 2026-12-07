import { type FormEvent, useState } from 'react';
import { api, type Row } from '../api';
import { Badge, Header, Modal, Pager, Table, money, today, useAction, useLoad } from '../ui';

const sel = (value: string, onChange: (v: string) => void, rows: Row[] | undefined, text: (r: Row) => string, placeholder: string, required = true) => (
  <select value={value} required={required} onChange={(e) => onChange(e.target.value)}><option value="">{placeholder}</option>{rows?.map((r) => <option key={r.id} value={r.id}>{text(r)}</option>)}</select>
);
const customers = () => useLoad<Row[]>('accounting/parties?kind=customer&all=1');

// ---------------------------------------------------------------- sales orders
export function SalesOrders() {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`sales-orders?page=${page}&status=${status}`);
  const [editing, setEditing] = useState<Row | 'new'>();
  const [viewing, setViewing] = useState<Row>();
  return (
    <>
      <Header title="Sales orders">
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status"><option value="">All</option>{['pending', 'approved', 'invoiced', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}</select>
        <button onClick={() => setEditing('new')}>New order</button>
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'order_no', title: 'No.' }, { key: 'order_date', title: 'Date' }, { key: 'delivery_date', title: 'Delivery' }, { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'qty', title: 'Qty', num: true }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => <button className="ghost" onClick={() => api.get<Row>(`sales-orders/${r.id}`).then(setViewing)}>Open</button>}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && <OrderForm order={editing === 'new' ? undefined : editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); setViewing(undefined); reload(); }} />}
      {viewing && !editing && <OrderView order={viewing} onClose={() => setViewing(undefined)} onEdit={() => setEditing(viewing)} onChanged={() => { setViewing(undefined); reload(); }} />}
    </>
  );
}

function OrderForm({ order, onClose, onSaved }: { order?: Row; onClose: () => void; onSaved: () => void }) {
  const parties = customers();
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [head, setHead] = useState({ party_id: String(order?.party_id ?? ''), order_date: order?.order_date ?? today(), delivery_date: order?.delivery_date ?? '', remarks: order?.remarks ?? '' });
  const [lines, setLines] = useState<Row[]>(order?.lines?.map((l: Row) => ({ product_id: String(l.product_id), qty: String(l.qty), rate: String(l.rate), discount: String(l.discount) })) ?? [{ product_id: '', qty: '1', rate: '', discount: '' }]);
  const [error, setError] = useState('');
  const setLine = (i: number, p: Row) => setLines(lines.map((l, j) => (j === i ? { ...l, ...p } : l)));
  const total = lines.reduce((s, l) => s + Number(l.qty || 0) * Number(l.rate || 0) - Number(l.discount || 0), 0);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    const body = { ...head, delivery_date: head.delivery_date || null, remarks: head.remarks || null, lines: lines.map((l) => ({ ...l, discount: l.discount || 0 })) };
    try {
      if (order) await api.put(`sales-orders/${order.id}`, body); else await api.post('sales-orders', body);
      onSaved();
    } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title={order ? `Edit ${order.order_no}` : 'New sales order'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Customer *</span>{sel(head.party_id, (v) => setHead({ ...head, party_id: v }), parties.data?.filter((p) => p.is_active), (p) => p.name, '— Select —')}</label>
        <label><span>Order date *</span><input type="date" required value={head.order_date} onChange={(e) => setHead({ ...head, order_date: e.target.value })} /></label>
        <label><span>Delivery date</span><input type="date" value={head.delivery_date} onChange={(e) => setHead({ ...head, delivery_date: e.target.value })} /></label>
        <div className="wide table-wrap"><table>
          <thead><tr><th>Product</th><th className="num">Qty</th><th className="num">Rate</th><th className="num">Discount</th><th /></tr></thead>
          <tbody>{lines.map((l, i) => (
            <tr key={i}>
              <td>{sel(l.product_id, (v) => { const p = products.data?.data.find((x) => String(x.id) === v); setLine(i, { product_id: v, rate: p ? String(p.sale_price) : l.rate }); }, products.data?.data, (p) => `${p.code} — ${p.name}`, '— Product —')}</td>
              <td><input type="number" step="any" min="0.001" required value={l.qty} onChange={(e) => setLine(i, { qty: e.target.value })} /></td>
              <td><input type="number" step="any" min="0" required value={l.rate} onChange={(e) => setLine(i, { rate: e.target.value })} /></td>
              <td><input type="number" step="any" min="0" value={l.discount} onChange={(e) => setLine(i, { discount: e.target.value })} /></td>
              <td>{lines.length > 1 && <button type="button" className="ghost" onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</button>}</td>
            </tr>
          ))}</tbody>
        </table></div>
        <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, { product_id: '', qty: '1', rate: '', discount: '' }])}>Add line</button> <b>Total {money(total)}</b></div>
        <label className="wide"><span>Remarks</span><input value={head.remarks} onChange={(e) => setHead({ ...head, remarks: e.target.value })} /></label>
        <div className="wide form-actions"><button>Save order</button></div>
      </form>
    </Modal>
  );
}

function OrderView({ order, onClose, onEdit, onChanged }: { order: Row; onClose: () => void; onEdit: () => void; onChanged: () => void }) {
  const { run, notice } = useAction();
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const [bill, setBill] = useState({ warehouse_id: '', date: today(), vat_rate: '', paid: '', cash_account_id: '' });
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?active=1&per_page=500');
  const act = (path: string, body?: Row, ok = 'Done.') => run(() => api.post(`sales-orders/${order.id}/${path}`, body), ok).then((d) => d && onChanged());
  return (
    <Modal title={`${order.order_no} — ${order.party?.name}`} onClose={onClose}>
      <p><Badge value={order.status} /> Ordered {order.order_date}{order.delivery_date && ` · delivery ${order.delivery_date}`}{order.invoice && ` · invoice ${order.invoice.invoice_no}`}</p>
      {notice}
      <Table columns={[{ key: 'p', title: 'Product', render: (l) => `${l.product?.code} — ${l.product?.name}` }, { key: 'qty', title: 'Qty', num: true }, { key: 'rate', title: 'Rate', num: true, render: (l) => money(l.rate) }, { key: 'discount', title: 'Discount', num: true, render: (l) => money(l.discount) }, { key: 'stock', title: 'In stock', num: true, render: (l) => l.product?.stock_qty }]} rows={order.lines} />
      <div className="actions">
        {order.status === 'pending' && <><button onClick={onEdit}>Edit</button><button onClick={() => act('approve', undefined, 'Approved.')}>Approve</button></>}
        {['pending', 'approved'].includes(order.status) && <button className="ghost danger" onClick={() => window.confirm('Cancel this order?') && act('cancel', undefined, 'Cancelled.')}>Cancel</button>}
      </div>
      {order.status === 'approved' && (
        <div className="form">
          <h3 className="wide">Create invoice</h3>
          <label><span>Warehouse *</span>{sel(bill.warehouse_id, (v) => setBill({ ...bill, warehouse_id: v }), warehouses.data?.data, (w) => w.name, '— Select —')}</label>
          <label><span>Date *</span><input type="date" value={bill.date} onChange={(e) => setBill({ ...bill, date: e.target.value })} /></label>
          <label><span>VAT %</span><input type="number" step="any" min="0" value={bill.vat_rate} onChange={(e) => setBill({ ...bill, vat_rate: e.target.value })} /></label>
          <label><span>Received now</span><input type="number" step="any" min="0" value={bill.paid} onChange={(e) => setBill({ ...bill, paid: e.target.value })} /></label>
          <label><span>Cash / bank</span>{sel(bill.cash_account_id, (v) => setBill({ ...bill, cash_account_id: v }), accounts.data?.data.filter((a) => ['cash', 'bank'].includes(a.group?.system_key)), (a) => a.name, '— Account —', Number(bill.paid) > 0)}</label>
          <div className="wide form-actions"><button disabled={!bill.warehouse_id} onClick={() => act('invoice', { ...bill, vat_rate: bill.vat_rate || 0, paid: bill.paid || 0, cash_account_id: bill.cash_account_id || null }, 'Invoice created.')}>Create invoice</button></div>
        </div>
      )}
    </Modal>
  );
}

export function OrderSummary() {
  const { data, error } = useLoad<{ rows: Row[] }>('sales-orders/summary');
  return (
    <>
      <Header title="Open order demand" />
      {error && <div className="notice error">{error}</div>}
      <Table columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Product' }, { key: 'orders', title: 'Orders', num: true }, { key: 'ordered', title: 'Ordered', num: true }, { key: 'stock', title: 'In stock', num: true }, { key: 'short', title: 'Short', num: true, render: (r) => (r.short > 0 ? <b className="error-text">{r.short}</b> : 0) }]} rows={data?.rows.map((r, i) => ({ ...r, id: i }))} />
      <p className="muted">Pending and approved orders only. "Short" is the quantity you cannot cover from current stock.</p>
    </>
  );
}

// -------------------------------------------------------------------- services
export function Services() {
  const [tab, setTab] = useState<'visits' | 'contracts'>('visits');
  return (
    <>
      <div className="tabs"><button className={tab === 'visits' ? '' : 'ghost'} onClick={() => setTab('visits')}>Visits</button><button className={tab === 'contracts' ? '' : 'ghost'} onClick={() => setTab('contracts')}>Contracts</button></div>
      {tab === 'visits' ? <Visits /> : <Contracts />}
    </>
  );
}

function Visits() {
  const [status, setStatus] = useState('pending');
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`services/visits?status=${status}&page=${page}`);
  const [doing, setDoing] = useState<Row>();
  const { run, notice } = useAction();
  const late = (r: Row) => r.status === 'pending' && r.due_date < today();
  return (
    <>
      <Header title="Service visits"><select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status"><option value="pending">Pending</option><option value="done">Completed</option></select></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'due_date', title: 'Due', render: (r) => <>{r.due_date} {late(r) && <span className="badge rejected">Overdue</span>}</> }, { key: 'c', title: 'Customer', render: (r) => r.contract?.party?.name }, { key: 'mobile', title: 'Mobile', render: (r) => r.contract?.party?.mobile ?? '—' },
          { key: 'p', title: 'Product', render: (r) => r.contract?.product?.name }, { key: 'number', title: 'Visit #', num: true }, { key: 'technician', title: 'Technician' }, { key: 'actual_date', title: 'Done on' }]}
        rows={data?.data}
        actions={(r) => (r.status === 'pending' ? <button className="ghost" onClick={() => setDoing(r)}>Complete</button>
          : <button className="ghost" onClick={() => run(() => api.post(`services/visits/${r.id}/reopen`), 'Reopened.').then(reload)}>Reopen</button>)}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {doing && <CompleteVisit visit={doing} onClose={() => setDoing(undefined)} onSaved={() => { setDoing(undefined); reload(); }} />}
    </>
  );
}

function CompleteVisit({ visit, onClose, onSaved }: { visit: Row; onClose: () => void; onSaved: () => void }) {
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [f, setF] = useState({ actual_date: today(), technician: '', technician_mobile: '', remarks: '' });
  const [billing, setBilling] = useState(false);
  const [wh, setWh] = useState('');
  const [lines, setLines] = useState<Row[]>([{ product_id: '', qty: '1', rate: '' }]);
  const [error, setError] = useState('');
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try {
      await api.post(`services/visits/${visit.id}/complete`, { ...f, technician_mobile: f.technician_mobile || null, remarks: f.remarks || null, invoice: billing ? { warehouse_id: wh, lines } : undefined });
      onSaved();
    } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title={`Complete visit #${visit.number} — ${visit.contract?.party?.name}`} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Service date *</span><input type="date" required value={f.actual_date} onChange={(e) => setF({ ...f, actual_date: e.target.value })} /></label>
        <label><span>Technician *</span><input required value={f.technician} onChange={(e) => setF({ ...f, technician: e.target.value })} /></label>
        <label><span>Technician mobile</span><input value={f.technician_mobile} onChange={(e) => setF({ ...f, technician_mobile: e.target.value })} /></label>
        <label className="wide"><span>Remarks</span><input value={f.remarks} onChange={(e) => setF({ ...f, remarks: e.target.value })} /></label>
        <label className="check"><input type="checkbox" checked={billing} onChange={(e) => setBilling(e.target.checked)} /><span>Bill parts / charges (creates a sale invoice)</span></label>
        {billing && (
          <>
            <label><span>Warehouse *</span>{sel(wh, setWh, warehouses.data?.data, (w) => w.name, '— Select —')}</label>
            {lines.map((l, i) => (
              <div key={i} className="wide row-between">
                {sel(l.product_id, (v) => setLines(lines.map((x, j) => (j === i ? { ...x, product_id: v, rate: String(products.data?.data.find((p) => String(p.id) === v)?.sale_price ?? '') } : x))), products.data?.data, (p) => `${p.code} — ${p.name}`, '— Product —')}
                <input type="number" step="any" min="0.001" required value={l.qty} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, qty: e.target.value } : x)))} />
                <input type="number" step="any" min="0" required value={l.rate} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, rate: e.target.value } : x)))} />
              </div>
            ))}
            <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, { product_id: '', qty: '1', rate: '' }])}>Add line</button></div>
          </>
        )}
        <div className="wide form-actions"><button>Mark complete</button></div>
      </form>
    </Modal>
  );
}

function Contracts() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`services/contracts?page=${page}`);
  const [creating, setCreating] = useState(false);
  const { run, notice } = useAction();
  return (
    <>
      <Header title="Service contracts"><button onClick={() => setCreating(true)}>New contract</button></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'c', title: 'Customer', render: (r) => r.party?.name }, { key: 'p', title: 'Product', render: (r) => r.product?.name }, { key: 'service_type', title: 'Type', render: (r) => <Badge value={r.service_type} /> }, { key: 'period', title: 'Period', render: (r) => `${r.start_date} → ${r.end_date}` }, { key: 'v', title: 'Visits', num: true, render: (r) => `${r.done_count}/${r.visits_count}` }]}
        rows={data?.data}
        actions={(r) => <button className="ghost danger" onClick={() => window.confirm('Delete this contract?') && run(() => api.del(`services/contracts/${r.id}`), 'Deleted.').then(reload)}>Delete</button>}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <ContractForm onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
    </>
  );
}

function ContractForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const parties = customers();
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [f, setF] = useState({ party_id: '', product_id: '', service_type: 'free', start_date: today(), end_date: '', quantity: '1', visits: '2', location: '', description: '' });
  const [error, setError] = useState('');
  const set = (k: keyof typeof f, v: string) => setF({ ...f, [k]: v });
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post('services/contracts', { ...f, location: f.location || null, description: f.description || null }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title="New service contract" onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Customer *</span>{sel(f.party_id, (v) => set('party_id', v), parties.data, (p) => p.name, '— Select —')}</label>
        <label><span>Product *</span>{sel(f.product_id, (v) => set('product_id', v), products.data?.data, (p) => `${p.code} — ${p.name}`, '— Select —')}</label>
        <label><span>Type *</span><select value={f.service_type} onChange={(e) => set('service_type', e.target.value)}><option value="free">Free (warranty)</option><option value="paid">Paid (AMC)</option></select></label>
        <label><span>Units covered *</span><input type="number" min="1" required value={f.quantity} onChange={(e) => set('quantity', e.target.value)} /></label>
        <label><span>Start *</span><input type="date" required value={f.start_date} onChange={(e) => set('start_date', e.target.value)} /></label>
        <label><span>End *</span><input type="date" required value={f.end_date} onChange={(e) => set('end_date', e.target.value)} /></label>
        <label><span>Number of visits *</span><input type="number" min="1" max="60" required value={f.visits} onChange={(e) => set('visits', e.target.value)} /></label>
        <label className="wide"><span>Location</span><input value={f.location} onChange={(e) => set('location', e.target.value)} /></label>
        <label className="wide"><span>Description</span><input value={f.description} onChange={(e) => set('description', e.target.value)} /></label>
        <p className="muted wide">Visits are spaced evenly across the period.</p>
        <div className="wide form-actions"><button>Create contract</button></div>
      </form>
    </Modal>
  );
}

// -------------------------------------------------------------- product orders
const NEXT: Record<string, string[]> = { draft: ['confirmed', 'cancelled'], confirmed: ['in_production', 'cancelled'], in_production: ['completed', 'cancelled'], completed: [], cancelled: [] };

export function ProductOrders() {
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`product-orders?page=${page}&search=${encodeURIComponent(search)}`);
  const [editing, setEditing] = useState<Row | 'new'>();
  const { run, notice } = useAction();
  return (
    <>
      <Header title="Production orders">
        <input type="search" placeholder="Order / article no…" aria-label="Search" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        <button onClick={() => setEditing('new')}>New order</button>
      </Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'order_number', title: 'Order no.' }, { key: 'party', title: 'Customer', render: (r) => r.party?.name }, { key: 'customer_article_no', title: 'Article' }, { key: 'order_date', title: 'Date' }, { key: 'delivery_date', title: 'Delivery' }, { key: 'total_qty', title: 'Qty', num: true }, { key: 'total_amount', title: 'Amount', num: true, render: (r) => money(r.total_amount) }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => api.get<Row>(`product-orders/${r.id}`).then(setEditing)}>Open</button>
            {NEXT[r.status].map((s) => <button key={s} className={s === 'cancelled' ? 'ghost danger' : 'ghost'} onClick={() => run(() => api.post(`product-orders/${r.id}/status`, { status: s }), 'Updated.').then(reload)}>{s === 'cancelled' ? 'Cancel' : `→ ${s.replace('_', ' ')}`}</button>)}
            {r.status === 'draft' && <button className="ghost danger" onClick={() => window.confirm('Delete this draft?') && run(() => api.del(`product-orders/${r.id}`), 'Deleted.').then(reload)}>Delete</button>}
          </>
        )}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && <ProductOrderForm order={editing === 'new' ? undefined : editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); reload(); }} />}
    </>
  );
}

function ProductOrderForm({ order, onClose, onSaved }: { order?: Row; onClose: () => void; onSaved: () => void }) {
  const locked = order && order.status !== 'draft';
  const parties = customers();
  const sizes = useLoad<{ data: Row[] }>('trade/attributes?kind=size&per_page=500');
  const [f, setF] = useState<Row>({ party_id: String(order?.party_id ?? ''), order_number: order?.order_number ?? '', order_category: order?.order_category ?? '', order_type: order?.order_type ?? '', manufacturer_article_no: order?.manufacturer_article_no ?? '', customer_article_no: order?.customer_article_no ?? '', last_no: order?.last_no ?? '', order_date: order?.order_date ?? today(), delivery_date: order?.delivery_date ?? '', description: order?.description ?? '', remarks: order?.remarks ?? '' });
  const [items, setItems] = useState<Row[]>(order?.items?.map((i: Row) => ({ id: i.id, colors: i.colors ?? '', hasImage: !!i.image, sizes: i.sizes.map((s: Row) => ({ size_id: String(s.size_id ?? ''), quantity: String(s.quantity), unit_price: String(s.unit_price) })) })) ?? [{ colors: '', sizes: [{ size_id: '', quantity: '', unit_price: '' }] }]);
  const [error, setError] = useState('');
  const { run, notice } = useAction();
  const setItem = (i: number, p: Row) => setItems(items.map((x, j) => (j === i ? { ...x, ...p } : x)));
  const setSize = (i: number, k: number, p: Row) => setItem(i, { sizes: items[i].sizes.map((s: Row, j: number) => (j === k ? { ...s, ...p } : s)) });
  const total = items.reduce((s, it) => s + it.sizes.reduce((a: number, z: Row) => a + Number(z.quantity || 0) * Number(z.unit_price || 0), 0), 0);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    const body = { ...Object.fromEntries(Object.entries(f).map(([k, v]) => [k, v === '' ? null : v])), items: items.map((it) => ({ id: it.id, colors: String(it.colors).split(',').map((c) => c.trim()).filter(Boolean), sizes: it.sizes.map((s: Row) => ({ ...s, size_id: s.size_id || null })) })) };
    try { if (order) await api.put(`product-orders/${order.id}`, body); else await api.post('product-orders', body); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  const upload = (id: number, file?: File) => {
    if (!file) return;
    const fd = new FormData();
    fd.append('image', file);
    run(() => api.post(`product-orders/items/${id}/image`, fd), 'Image saved.');
  };
  const txt = (k: string, title: string, required = false, type = 'text') => <label><span>{title}{required ? ' *' : ''}</span><input type={type} required={required} disabled={locked} value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} /></label>;
  return (
    <Modal title={order ? `Order ${order.order_number}` : 'New production order'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}{notice}
        <label><span>Customer *</span>{sel(f.party_id, (v) => setF({ ...f, party_id: v }), parties.data, (p) => p.name, '— Select —')}</label>
        {txt('order_number', 'Order number', true)}{txt('order_category', 'Category')}{txt('order_type', 'Type')}{txt('manufacturer_article_no', 'Manufacturer article no.')}{txt('customer_article_no', 'Customer article no.')}{txt('last_no', 'Last no.')}
        {txt('order_date', 'Order date', true, 'date')}{txt('delivery_date', 'Delivery date', false, 'date')}{txt('description', 'Description')}{txt('remarks', 'Remarks')}
        {items.map((it, i) => (
          <div key={i} className="wide card">
            <div className="row-between"><b>Colour set {i + 1}</b>{!locked && items.length > 1 && <button type="button" className="ghost" onClick={() => setItems(items.filter((_, j) => j !== i))}>Remove</button>}</div>
            <label><span>Colours (comma separated)</span><input disabled={locked} value={it.colors} onChange={(e) => setItem(i, { colors: e.target.value })} /></label>
            {it.sizes.map((s: Row, k: number) => (
              <div key={k} className="row-between">
                <select disabled={locked} value={s.size_id} onChange={(e) => setSize(i, k, { size_id: e.target.value })}><option value="">Size</option>{sizes.data?.data.map((z) => <option key={z.id} value={z.id}>{z.name}</option>)}</select>
                <input type="number" step="any" min="0.001" required placeholder="Qty" disabled={locked} value={s.quantity} onChange={(e) => setSize(i, k, { quantity: e.target.value })} />
                <input type="number" step="any" min="0" required placeholder="Unit price" disabled={locked} value={s.unit_price} onChange={(e) => setSize(i, k, { unit_price: e.target.value })} />
                <span>{money(Number(s.quantity || 0) * Number(s.unit_price || 0))}</span>
                {!locked && it.sizes.length > 1 && <button type="button" className="ghost" onClick={() => setItem(i, { sizes: it.sizes.filter((_: Row, j: number) => j !== k) })}>✕</button>}
              </div>
            ))}
            {!locked && <button type="button" className="ghost" onClick={() => setItem(i, { sizes: [...it.sizes, { size_id: '', quantity: '', unit_price: '' }] })}>Add size</button>}
            {it.id && !locked && <label><span>Image (jpg/png, up to 3 MB)</span><input type="file" accept="image/png,image/jpeg" onChange={(e) => upload(it.id, e.target.files?.[0])} /></label>}
            {it.id && it.hasImage && <button type="button" className="ghost" onClick={() => api.download(`product-orders/items/${it.id}/image`, `order-${order?.order_number}-${i + 1}.jpg`)}>Download image</button>}
          </div>
        ))}
        {!locked && <div className="wide"><button type="button" className="ghost" onClick={() => setItems([...items, { colors: '', sizes: [{ size_id: '', quantity: '', unit_price: '' }] }])}>Add colour set</button> <b>Total {money(total)}</b></div>}
        {!locked && <div className="wide form-actions"><button>Save order</button></div>}
        {!order && <p className="muted wide">Save the order first, then reopen it to attach images.</p>}
      </form>
    </Modal>
  );
}
