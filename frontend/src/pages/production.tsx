import { type FormEvent, useState } from 'react';
import { api, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Header, Modal, Pager, Table, money, today, useAction, useLoad } from '../ui';

const opts = (rows: Row[] | undefined, text: (r: Row) => string) => rows?.map((r) => <option key={r.id} value={r.id}>{text(r)}</option>);
const productText = (p: Row) => `${p.code} — ${p.name}`;

// --------------------------------------------------------------------- recipes
export function Recipes() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`production/boms?page=${page}`);
  const [editing, setEditing] = useState<Row | 'new'>();
  const { run, notice } = useAction();
  return (
    <>
      <Header title="Recipes (bill of materials)"><button onClick={() => setEditing('new')}>New recipe</button></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'p', title: 'Finished product', render: (r) => r.product && productText(r.product) }, { key: 'quantity', title: 'Makes', num: true }, { key: 'lines_count', title: 'Lines', num: true }, { key: 'note', title: 'Note' }]}
        rows={data?.data}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => api.get<Row>(`production/boms/${r.id}`).then(setEditing)}>Edit</button>
            <button className="ghost danger" onClick={() => window.confirm('Delete this recipe?') && run(() => api.del(`production/boms/${r.id}`), 'Deleted.').then(reload)}>Delete</button>
          </>
        )}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && <RecipeForm bom={editing === 'new' ? undefined : editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); reload(); }} />}
    </>
  );
}

function RecipeForm({ bom, onClose, onSaved }: { bom?: Row; onClose: () => void; onSaved: () => void }) {
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [product, setProduct] = useState(String(bom?.product_id ?? ''));
  const [quantity, setQuantity] = useState(String(bom?.quantity ?? '1'));
  const [note, setNote] = useState(bom?.note ?? '');
  const [lines, setLines] = useState<Row[]>(bom?.lines?.map((l: Row) => ({ product_id: String(l.product_id), quantity: String(l.quantity), kind: l.kind })) ?? [{ product_id: '', quantity: '', kind: 'consume' }]);
  const [error, setError] = useState('');
  const setLine = (i: number, p: Row) => setLines(lines.map((l, j) => (j === i ? { ...l, ...p } : l)));
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post('production/boms', { product_id: product, quantity, note: note || null, lines }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title={bom ? 'Edit recipe' : 'New recipe'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Finished product *</span><select required disabled={!!bom} value={product} onChange={(e) => setProduct(e.target.value)}><option value="">— Select —</option>{opts(products.data?.data, productText)}</select></label>
        <label><span>Recipe is written for (qty) *</span><input type="number" step="any" min="0.001" required value={quantity} onChange={(e) => setQuantity(e.target.value)} /></label>
        <label className="wide"><span>Note</span><input value={note} onChange={(e) => setNote(e.target.value)} /></label>
        {lines.map((l, i) => (
          <div key={i} className="wide row-between">
            <select required value={l.product_id} onChange={(e) => setLine(i, { product_id: e.target.value })}><option value="">— Ingredient —</option>{opts(products.data?.data, productText)}</select>
            <input type="number" step="any" min="0.001" required placeholder="Qty" value={l.quantity} onChange={(e) => setLine(i, { quantity: e.target.value })} />
            <select value={l.kind} onChange={(e) => setLine(i, { kind: e.target.value })}><option value="consume">Consumed</option><option value="wastage">Wastage (info)</option></select>
            {lines.length > 1 && <button type="button" className="ghost" onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</button>}
          </div>
        ))}
        <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, { product_id: '', quantity: '', kind: 'consume' }])}>Add ingredient</button></div>
        <div className="wide form-actions"><button>Save recipe</button></div>
      </form>
    </Modal>
  );
}

// --------------------------------------------------------------------- batches
export function Batches() {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`production/batches?page=${page}&status=${status}`);
  const [creating, setCreating] = useState(false);
  const [open, setOpen] = useState<number>();
  return (
    <>
      <Header title="Production batches">
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status"><option value="">All</option>{['requested', 'approved', 'completed', 'cancelled', 'reversed'].map((s) => <option key={s} value={s}>{s}</option>)}</select>
        <button onClick={() => setCreating(true)}>New requisition</button>
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'batch_no', title: 'Batch' }, { key: 'date', title: 'Date' }, { key: 'p', title: 'Product', render: (r) => r.product?.name }, { key: 'w', title: 'Warehouse', render: (r) => r.warehouse?.name }, { key: 'planned_qty', title: 'Planned', num: true }, { key: 'produced_qty', title: 'Produced', num: true }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => <button className="ghost" onClick={() => setOpen(r.id)}>Open</button>}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <BatchForm onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
      {open && <BatchView id={open} onClose={() => { setOpen(undefined); reload(); }} />}
    </>
  );
}

function BatchForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const orders = useLoad<{ data: Row[] }>('product-orders?per_page=200');
  const [f, setF] = useState({ date: today(), warehouse_id: '', product_id: '', planned_qty: '', product_order_id: '', remarks: '' });
  const [error, setError] = useState('');
  const set = (k: keyof typeof f, v: string) => setF({ ...f, [k]: v });
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try { await api.post('production/batches', { ...f, product_order_id: f.product_order_id || null, remarks: f.remarks || null }); onSaved(); } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title="Production requisition" onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Date *</span><input type="date" required value={f.date} onChange={(e) => set('date', e.target.value)} /></label>
        <label><span>Warehouse *</span><select required value={f.warehouse_id} onChange={(e) => set('warehouse_id', e.target.value)}><option value="">— Select —</option>{opts(warehouses.data?.data, (w) => w.name)}</select></label>
        <label><span>Product to make *</span><select required value={f.product_id} onChange={(e) => set('product_id', e.target.value)}><option value="">— Select —</option>{opts(products.data?.data, productText)}</select></label>
        <label><span>Planned quantity *</span><input type="number" step="any" min="0.001" required value={f.planned_qty} onChange={(e) => set('planned_qty', e.target.value)} /></label>
        <label><span>For customer order</span><select value={f.product_order_id} onChange={(e) => set('product_order_id', e.target.value)}><option value="">— None —</option>{opts(orders.data?.data.filter((o) => ['confirmed', 'in_production'].includes(o.status)), (o) => o.order_number)}</select></label>
        <label className="wide"><span>Remarks</span><input value={f.remarks} onChange={(e) => set('remarks', e.target.value)} /></label>
        <p className="muted wide">Materials are worked out from the product's recipe.</p>
        <div className="wide form-actions"><button>Request</button></div>
      </form>
    </Modal>
  );
}

function BatchView({ id, onClose }: { id: number; onClose: () => void }) {
  const { user } = useUser();
  const { data: b, reload } = useLoad<Row>(`production/batches/${id}`);
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?active=1&per_page=500');
  const { run, notice } = useAction();
  const [sheet, setSheet] = useState<Row>();
  const [produced, setProduced] = useState('');
  const [used, setUsed] = useState<Record<number, string>>({});
  const [extra, setExtra] = useState('');
  const [extraAcct, setExtraAcct] = useState('');
  const [mat, setMat] = useState({ product_id: '', qty: '' });
  if (!b) return <Modal title="Batch" onClose={onClose}><p className="muted">Loading…</p></Modal>;
  const act = (path: string, body?: Row, ok = 'Done.') => run(() => api.post(`production/batches/${id}/${path}`, body), ok).then((d) => d && reload());
  const usedBody = Object.fromEntries(Object.entries(used).filter(([, v]) => v !== ''));
  return (
    <Modal title={`${b.batch_no} — ${b.product?.name}`} onClose={onClose}>
      <p><Badge value={b.status} /> {b.warehouse?.name} · planned {b.planned_qty}{b.productOrder && ` · order ${b.productOrder.order_number}`}{b.produced_qty != null && ` · produced ${b.produced_qty}`}</p>
      {notice}
      <Table columns={[{ key: 'p', title: 'Material', render: (l) => productText(l.product) }, { key: 'qty', title: 'Requested', num: true }, { key: 'stock', title: 'In stock', num: true, render: (l) => l.product.stock_qty },
        ...(b.status === 'approved' ? [{ key: 'u', title: 'Actually used', render: (l: Row) => <input type="number" step="any" min="0" placeholder={String(l.qty)} value={used[l.id] ?? ''} onChange={(e) => setUsed({ ...used, [l.id]: e.target.value })} /> }] : [{ key: 'used_qty', title: 'Used', num: true }, { key: 'cost', title: 'Cost', num: true, render: (l: Row) => money(l.cost) }])]} rows={b.lines} />
      {['requested', 'approved'].includes(b.status) && (
        <div className="form">
          <label><span>Add material</span><select value={mat.product_id} onChange={(e) => setMat({ ...mat, product_id: e.target.value })}><option value="">— Product —</option>{opts(products.data?.data, productText)}</select></label>
          <label><span>Qty</span><input type="number" step="any" min="0.001" value={mat.qty} onChange={(e) => setMat({ ...mat, qty: e.target.value })} /></label>
          <div className="wide form-actions"><button className="ghost" disabled={!mat.product_id || !mat.qty} onClick={() => act('materials', mat, 'Added; needs approval again.').then(() => setMat({ product_id: '', qty: '' }))}>Add material</button></div>
        </div>
      )}
      <div className="actions">
        {b.status === 'requested' && user.role === 'admin' && <button onClick={() => act('approve', undefined, 'Approved.')}>Approve</button>}
        {b.status === 'requested' && user.role !== 'admin' && <span className="muted">Waiting for admin approval.</span>}
        {['requested', 'approved'].includes(b.status) && <button className="ghost danger" onClick={() => window.confirm('Cancel this batch?') && act('cancel', undefined, 'Cancelled.')}>Cancel</button>}
        {b.status === 'completed' && <button className="ghost danger" onClick={() => window.confirm('Reverse this batch? Materials return to stock and the output is removed.') && act('reverse', undefined, 'Reversed.')}>Reverse</button>}
        {['completed', 'reversed'].includes(b.status) && <button className="ghost" onClick={() => api.get<Row>(`production/batches/${id}/cost-sheet`).then(setSheet)}>Cost sheet</button>}
      </div>
      {b.status === 'approved' && (
        <div className="form">
          <h3 className="wide">Complete production</h3>
          <label><span>Quantity produced *</span><input type="number" step="any" min="0.001" required value={produced} onChange={(e) => setProduced(e.target.value)} /></label>
          <label><span>Extra cost (labour, overhead)</span><input type="number" step="any" min="0" value={extra} onChange={(e) => setExtra(e.target.value)} /></label>
          {Number(extra) > 0 && <label><span>Taken from expense account *</span><select value={extraAcct} onChange={(e) => setExtraAcct(e.target.value)}><option value="">— Account —</option>{opts(accounts.data?.data.filter((a) => a.group?.nature === 'expense'), (a) => a.name)}</select></label>}
          <p className="muted wide">The finished product is valued at the real cost of the materials used, plus the extra cost.</p>
          <div className="wide form-actions"><button disabled={!produced} onClick={() => act('complete', { date: today(), produced_qty: produced, used: usedBody, extra_cost: extra || 0, extra_cost_account_id: extraAcct || null }, 'Production completed.')}>Complete</button></div>
        </div>
      )}
      {sheet && (
        <div className="card">
          <h3>Cost sheet — {sheet.batch_no}</h3>
          <Table columns={[{ key: 'product', title: 'Material' }, { key: 'standard', title: 'Standard', num: true }, { key: 'used', title: 'Used', num: true }, { key: 'variance', title: 'Variance', num: true }, { key: 'cost', title: 'Cost', num: true, render: (r) => money(r.cost) }]} rows={sheet.rows.map((r: Row, i: number) => ({ ...r, id: i }))} />
          <p>Materials {money(sheet.materials_cost)} + extra {money(sheet.extra_cost)} = <b>{money(sheet.total_cost)}</b> for {sheet.produced_qty} → unit cost <b>{money(sheet.unit_cost)}</b></p>
        </div>
      )}
    </Modal>
  );
}

// ----------------------------------------------------------- daily + summary
export function DailyProduction() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`production/daily?page=${page}`);
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [f, setF] = useState({ date: today(), product_id: '', quantity: '', note: '' });
  const { run, notice } = useAction();
  const add = (e: FormEvent) => { e.preventDefault(); run(() => api.post('production/daily', { ...f, note: f.note || null }), 'Saved.').then((ok) => ok && (setF({ ...f, quantity: '', note: '' }), reload())); };
  return (
    <>
      <Header title="Daily production log" />
      <p className="muted">This is a record only. Stock changes only through completed production batches.</p>
      {notice}{error && <div className="notice error">{error}</div>}
      <form className="form" onSubmit={add}>
        <label><span>Date</span><input type="date" required value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></label>
        <label><span>Product</span><select required value={f.product_id} onChange={(e) => setF({ ...f, product_id: e.target.value })}><option value="">— Select —</option>{opts(products.data?.data, productText)}</select></label>
        <label><span>Quantity</span><input type="number" step="any" min="0.001" required value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} /></label>
        <label><span>Note</span><input value={f.note} onChange={(e) => setF({ ...f, note: e.target.value })} /></label>
        <div className="wide form-actions"><button>Add entry</button></div>
      </form>
      <Table columns={[{ key: 'production_no', title: 'No.' }, { key: 'date', title: 'Date' }, { key: 'p', title: 'Product', render: (r) => r.product?.name }, { key: 'quantity', title: 'Quantity', num: true }, { key: 'note', title: 'Note' }]} rows={data?.data}
        actions={(r) => <button className="ghost danger" onClick={() => window.confirm('Delete this entry?') && run(() => api.del(`production/daily/${r.id}`), 'Deleted.').then(reload)}>Delete</button>} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  );
}

export function ProductionSummary() {
  const [from, setFrom] = useState(`${today().slice(0, 8)}01`);
  const [to, setTo] = useState(today());
  const { data, error } = useLoad<Row>(`production/reports/summary?from=${from}&to=${to}`);
  return (
    <>
      <Header title="Production summary"><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" /><input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label="To" /></Header>
      {error && <div className="notice error">{error}</div>}
      <Table columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Product' }, { key: 'batches', title: 'Batches', num: true }, { key: 'qty', title: 'Produced', num: true }, { key: 'cost', title: 'Cost', num: true, render: (r) => money(r.cost) }, { key: 'unit_cost', title: 'Unit cost', num: true, render: (r) => money(r.unit_cost) }]} rows={data?.rows.map((r: Row, i: number) => ({ ...r, id: i }))} />
      {data && <p><b>Total cost {money(data.total_cost)}</b></p>}
    </>
  );
}
