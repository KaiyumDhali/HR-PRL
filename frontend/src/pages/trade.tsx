import { type FormEvent, useEffect, useState } from 'react';
import CrudPage from '../CrudPage';
import { api, type Row } from '../api';
import { Badge, Field, Header, Modal, Pager, Table, money, today, useAction, useLoad } from '../ui';

const KINDS: [string, string][] = [['category', 'Categories'], ['subcategory', 'Sub categories'], ['brand', 'Brands'], ['unit', 'Units'], ['type', 'Types'], ['color', 'Colors'], ['size', 'Sizes'], ['fragrance', 'Fragrances']];
const attr = (kind: string, title: string): Field => ({ name: `${kind}_id`, label: title, type: 'select', source: { path: `trade/attributes?kind=${kind}`, label: (r) => r.name } });

export function Products() {
  return (
    <CrudPage
      title="Products" endpoint="trade/products" canCreate canEdit canDelete
      columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Name' }, { key: 'category', title: 'Category', render: (r) => r.category?.name ?? '—' }, { key: 'brand', title: 'Brand', render: (r) => r.brand?.name ?? '—' },
        { key: 'sale_price', title: 'Sale price', num: true, render: (r) => money(r.sale_price) }, { key: 'stock_qty', title: 'Stock', num: true, render: (r) => `${r.stock_qty} ${r.unit?.name ?? ''}` }, { key: 'is_active', title: 'Status', render: (r) => <Badge value={r.is_active ? 'active' : 'inactive'} /> }]}
      fields={[{ name: 'code', label: 'Code', required: true }, { name: 'name', label: 'Name', required: true }, { name: 'barcode', label: 'Barcode' },
        attr('category', 'Category'), attr('subcategory', 'Sub category'), attr('brand', 'Brand'), attr('unit', 'Unit'), attr('type', 'Type'), attr('color', 'Color'), attr('size', 'Size'), attr('fragrance', 'Fragrance'),
        { name: 'purchase_price', label: 'Purchase price', type: 'number', default: 0 }, { name: 'sale_price', label: 'Sale price', type: 'number', default: 0 }, { name: 'reorder_level', label: 'Reorder level', type: 'number', default: 0 },
        { name: 'is_active', label: 'Active', type: 'checkbox', default: true }]}
    />
  );
}

export function ProductMasters() {
  const [kind, setKind] = useState(KINDS[0][0]);
  return (
    <>
      <div className="tabs">{KINDS.map(([k, t]) => <button key={k} className={kind === k ? '' : 'ghost'} onClick={() => setKind(k)}>{t}</button>)}</div>
      <CrudPage key={kind} title={KINDS.find(([k]) => k === kind)![1]} endpoint="trade/attributes" query={`kind=${kind}`} extra={{ kind }} canCreate canEdit canDelete columns={[{ key: 'name', title: 'Name' }]} fields={[{ name: 'name', label: 'Name', required: true }]} />
    </>
  );
}

export function Warehouses() {
  return (
    <CrudPage title="Warehouses" endpoint="warehouses" canCreate canEdit canDelete
      columns={[{ key: 'name', title: 'Name' }, { key: 'address', title: 'Address' }, { key: 'is_active', title: 'Status', render: (r) => <Badge value={r.is_active ? 'active' : 'inactive'} /> }]}
      fields={[{ name: 'name', label: 'Name', required: true }, { name: 'address', label: 'Address' }, { name: 'is_active', label: 'Active', type: 'checkbox', default: true }]} />
  );
}

const TYPE_TITLE: Record<string, string> = { sale: 'Sale', purchase: 'Purchase', sale_return: 'Sale return', purchase_return: 'Purchase return' };

export function Invoices({ kind }: { kind: 'sales' | 'purchases' }) {
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`trade/invoices/${kind}?page=${page}&search=${encodeURIComponent(search)}`);
  const [creating, setCreating] = useState(false);
  const [viewing, setViewing] = useState<Row>();
  const { run, notice } = useAction();
  const open = (id: number) => api.get<Row>(`trade/invoice/${id}`).then(setViewing);
  return (
    <>
      <Header title={kind === 'sales' ? 'Sales' : 'Purchases'}>
        <input type="search" placeholder="Invoice no…" aria-label="Search" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        <button onClick={() => setCreating(true)}>{kind === 'sales' ? 'New sale' : 'New purchase'}</button>
      </Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'invoice_no', title: 'No.' }, { key: 'date', title: 'Date' }, { key: 'type', title: 'Type', render: (r) => TYPE_TITLE[r.type] }, { key: 'party', title: kind === 'sales' ? 'Customer' : 'Supplier', render: (r) => r.party?.name },
          { key: 'total', title: 'Total', num: true, render: (r) => money(r.total) }, { key: 'paid', title: 'Paid', num: true, render: (r) => money(r.paid) }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => open(r.id)}>View</button>
            {r.status === 'posted' && <button className="ghost danger" onClick={() => window.confirm('Void this document? Stock and accounts are reversed.') && run(() => api.post(`trade/invoice/${r.id}/void`), 'Voided.').then(reload)}>Void</button>}
          </>
        )}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <InvoiceForm kind={kind} onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
      {viewing && <InvoiceView inv={viewing} onClose={() => setViewing(undefined)} onChanged={() => { setViewing(undefined); reload(); }} />}
    </>
  );
}

interface Line { product_id: string; qty: string; rate: string }

function CashSelect({ value, onChange, required }: { value: string; onChange: (v: string) => void; required?: boolean }) {
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?active=1&per_page=500');
  return <select value={value} required={required} onChange={(e) => onChange(e.target.value)}><option value="">— Cash / bank account —</option>{accounts.data?.data.filter((a) => ['cash', 'bank'].includes(a.group?.system_key)).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select>;
}

function InvoiceForm({ kind, onClose, onSaved }: { kind: 'sales' | 'purchases'; onClose: () => void; onSaved: () => void }) {
  const sale = kind === 'sales';
  const parties = useLoad<Row[]>(`accounting/parties?kind=${sale ? 'customer' : 'supplier'}&all=1`);
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [head, setHead] = useState({ date: today(), party_id: '', warehouse_id: '', discount: '', vat_rate: '', paid: '', cash_account_id: '', narration: '' });
  const company = useLoad<Row>(sale ? 'company' : null);
  useEffect(() => {
    const rate = company.data?.default_vat_rate;
    if (rate) setHead((h) => (h.vat_rate === '' ? { ...h, vat_rate: String(rate) } : h));
  }, [company.data]);
  const [lines, setLines] = useState<Line[]>([{ product_id: '', qty: '1', rate: '' }]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const h = (k: keyof typeof head, v: string) => setHead((x) => ({ ...x, [k]: v }));
  const setLine = (i: number, p: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...p } : l)));
  const pick = (i: number, id: string) => {
    const p = products.data?.data.find((x) => String(x.id) === id);
    setLine(i, { product_id: id, rate: p ? String(sale ? p.sale_price : p.purchase_price) : '' });
  };
  const sub = lines.reduce((s, l) => s + Number(l.qty || 0) * Number(l.rate || 0), 0);
  const net = Math.max(sub - Number(head.discount || 0), 0);
  const total = net + (sale ? (net * Number(head.vat_rate || 0)) / 100 : 0);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true); setError('');
    try {
      await api.post(`trade/${kind}`, {
        ...head, party_id: head.party_id, warehouse_id: head.warehouse_id, discount: head.discount || 0, vat_rate: sale ? head.vat_rate || 0 : 0, paid: head.paid || 0,
        cash_account_id: head.cash_account_id || null, narration: head.narration || null, lines: lines.map((l) => ({ product_id: l.product_id, qty: l.qty, rate: l.rate })),
      });
      onSaved();
    } catch (err) { setError((err as Error).message); } finally { setBusy(false); }
  };
  return (
    <Modal title={sale ? 'New sale' : 'New purchase'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Date *</span><input type="date" required value={head.date} onChange={(e) => h('date', e.target.value)} /></label>
        <label><span>{sale ? 'Customer' : 'Supplier'} *</span><select required value={head.party_id} onChange={(e) => h('party_id', e.target.value)}><option value="">— Select —</option>{parties.data?.filter((p) => p.is_active).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
        <label><span>Warehouse *</span><select required value={head.warehouse_id} onChange={(e) => h('warehouse_id', e.target.value)}><option value="">— Select —</option>{warehouses.data?.data.filter((w) => w.is_active).map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}</select></label>
        <div className="wide table-wrap"><table>
          <thead><tr><th>Product</th><th className="num">Qty</th><th className="num">Rate</th><th className="num">Amount</th><th /></tr></thead>
          <tbody>{lines.map((l, i) => (
            <tr key={i}>
              <td><select required value={l.product_id} onChange={(e) => pick(i, e.target.value)}><option value="">— Product —</option>{products.data?.data.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}{sale ? ` (stock ${p.stock_qty})` : ''}</option>)}</select></td>
              <td><input type="number" step="any" min="0.001" required value={l.qty} onChange={(e) => setLine(i, { qty: e.target.value })} /></td>
              <td><input type="number" step="any" min="0" required value={l.rate} onChange={(e) => setLine(i, { rate: e.target.value })} /></td>
              <td className="num">{money(Number(l.qty || 0) * Number(l.rate || 0))}</td>
              <td>{lines.length > 1 && <button type="button" className="ghost" onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</button>}</td>
            </tr>
          ))}</tbody>
        </table></div>
        <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, { product_id: '', qty: '1', rate: '' }])}>Add line</button></div>
        <label><span>Discount (amount)</span><input type="number" step="any" min="0" value={head.discount} onChange={(e) => h('discount', e.target.value)} /></label>
        {sale && <label><span>VAT %</span><input type="number" step="any" min="0" max="100" value={head.vat_rate} onChange={(e) => h('vat_rate', e.target.value)} /></label>}
        <label><span>{sale ? 'Received now' : 'Paid now'}</span><input type="number" step="any" min="0" value={head.paid} onChange={(e) => h('paid', e.target.value)} /></label>
        <label><span>Cash / bank {Number(head.paid) > 0 ? '*' : ''}</span><CashSelect value={head.cash_account_id} onChange={(v) => h('cash_account_id', v)} required={Number(head.paid) > 0} /></label>
        <label className="wide"><span>Narration</span><input value={head.narration} onChange={(e) => h('narration', e.target.value)} /></label>
        <div className="wide"><b>Total {money(total)}</b> <span className="muted">(the server recalculates it)</span></div>
        <div className="wide form-actions"><button disabled={busy}>{busy ? 'Posting…' : 'Post'}</button></div>
      </form>
    </Modal>
  );
}

function InvoiceView({ inv, onClose, onChanged }: { inv: Row; onClose: () => void; onChanged: () => void }) {
  const original = inv.type === 'sale' || inv.type === 'purchase';
  const canReturn = original && inv.status === 'posted' && inv.lines.some((l: Row) => l.returnable > 0);
  const [returning, setReturning] = useState(false);
  const [qty, setQty] = useState<Record<number, string>>({});
  const [refund, setRefund] = useState('');
  const [cash, setCash] = useState('');
  const { run, notice } = useAction();
  const items = Object.entries(qty).filter(([, v]) => Number(v) > 0).map(([id, v]) => ({ line_id: Number(id), qty: v }));
  return (
    <Modal title={`${TYPE_TITLE[inv.type]} ${inv.invoice_no} — ${inv.date}`} onClose={onClose}>
      <p>{inv.party?.name} · {inv.warehouse?.name} <Badge value={inv.status} /></p>
      {notice}
      <Table
        columns={[{ key: 'p', title: 'Product', render: (l) => `${l.product?.code} — ${l.product?.name}` }, { key: 'qty', title: 'Qty', num: true }, { key: 'rate', title: 'Rate', num: true, render: (l) => money(l.rate) }, { key: 'net', title: 'Net', num: true, render: (l) => money(l.net) },
          ...(returning ? [{ key: 'ret', title: 'Return qty', render: (l: Row) => (l.returnable > 0 ? <input type="number" step="any" min="0" max={l.returnable} placeholder={`max ${l.returnable}`} value={qty[l.id] ?? ''} onChange={(e) => setQty({ ...qty, [l.id]: e.target.value })} /> : '—') }] : [])]}
        rows={inv.lines}
      />
      <p>Subtotal {money(inv.subtotal)} · Discount {money(inv.discount)} · VAT {money(inv.vat)} · <b>Total {money(inv.total)}</b> · Paid {money(inv.paid)}</p>
      {canReturn && !returning && <button onClick={() => setReturning(true)}>Return items</button>}
      {returning && (
        <div className="form">
          <label><span>{inv.type === 'sale' ? 'Refund to customer' : 'Refund from supplier'}</span><input type="number" step="any" min="0" value={refund} onChange={(e) => setRefund(e.target.value)} /></label>
          <label><span>Cash / bank</span><CashSelect value={cash} onChange={setCash} required={Number(refund) > 0} /></label>
          <div className="wide form-actions"><button disabled={!items.length} onClick={() => run(() => api.post(`trade/invoice/${inv.id}/return`, { date: today(), items, refund: refund || 0, cash_account_id: cash || null }), 'Return posted.').then((ok) => ok && onChanged())}>Post return</button></div>
        </div>
      )}
    </Modal>
  );
}

export function StockReport() {
  const [wh, setWh] = useState('');
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const { data, error } = useLoad<Row>(`trade/reports/stock?warehouse_id=${wh}`);
  return (
    <>
      <Header title="Stock report">
        <select value={wh} onChange={(e) => setWh(e.target.value)} aria-label="Warehouse"><option value="">All warehouses</option>{warehouses.data?.data.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}</select>
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Product', render: (r) => <>{r.name} {r.low && <span className="badge pending">Low</span>}</> }, { key: 'warehouse', title: 'Warehouse' }, { key: 'qty', title: 'Qty', num: true }, { key: 'avg_cost', title: 'Avg cost', num: true, render: (r) => money(r.avg_cost) }, { key: 'value', title: 'Value', num: true, render: (r) => money(r.value) }]}
        rows={data?.rows.map((r: Row, i: number) => ({ ...r, id: i }))}
      />
      {data && <p><b>Total stock value {money(data.total_value)}</b></p>}
    </>
  );
}

export function StockDocs() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`trade/stock-docs?page=${page}`);
  const [type, setType] = useState<'transfer' | 'damage'>();
  return (
    <>
      <Header title="Transfer & damage">
        <button onClick={() => setType('transfer')}>New transfer</button><button className="ghost" onClick={() => setType('damage')}>Record damage</button>
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table columns={[{ key: 'doc_no', title: 'No.' }, { key: 'date', title: 'Date' }, { key: 'type', title: 'Type', render: (r) => <Badge value={r.type} /> }, { key: 'from', title: 'From', render: (r) => r.from?.name }, { key: 'to', title: 'To', render: (r) => r.to?.name ?? '—' }, { key: 'note', title: 'Note' }]} rows={data?.data} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {type && <StockDocForm type={type} onClose={() => setType(undefined)} onSaved={() => { setType(undefined); reload(); }} />}
    </>
  );
}

function StockDocForm({ type, onClose, onSaved }: { type: 'transfer' | 'damage'; onClose: () => void; onSaved: () => void }) {
  const warehouses = useLoad<{ data: Row[] }>('warehouses?per_page=500');
  const products = useLoad<{ data: Row[] }>('trade/products?active=1&per_page=500');
  const [head, setHead] = useState({ date: today(), from_warehouse_id: '', to_warehouse_id: '', note: '' });
  const [lines, setLines] = useState([{ product_id: '', qty: '1' }]);
  const [error, setError] = useState('');
  const h = (k: keyof typeof head, v: string) => setHead((x) => ({ ...x, [k]: v }));
  const wsel = (k: 'from_warehouse_id' | 'to_warehouse_id') => <select required value={head[k]} onChange={(e) => h(k, e.target.value)}><option value="">— Select —</option>{warehouses.data?.data.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}</select>;
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    try {
      await api.post('trade/stock-docs', { type, ...head, to_warehouse_id: type === 'transfer' ? head.to_warehouse_id : null, note: head.note || null, lines });
      onSaved();
    } catch (err) { setError((err as Error).message); }
  };
  return (
    <Modal title={type === 'transfer' ? 'Stock transfer' : 'Damaged stock'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Date *</span><input type="date" required value={head.date} onChange={(e) => h('date', e.target.value)} /></label>
        <label><span>{type === 'transfer' ? 'From' : 'Warehouse'} *</span>{wsel('from_warehouse_id')}</label>
        {type === 'transfer' && <label><span>To *</span>{wsel('to_warehouse_id')}</label>}
        {lines.map((l, i) => (
          <div key={i} className="wide row-between">
            <select required value={l.product_id} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, product_id: e.target.value } : x)))}><option value="">— Product —</option>{products.data?.data.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}</select>
            <input type="number" step="any" min="0.001" required value={l.qty} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, qty: e.target.value } : x)))} />
            {lines.length > 1 && <button type="button" className="ghost" onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</button>}
          </div>
        ))}
        <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, { product_id: '', qty: '1' }])}>Add line</button></div>
        <label className="wide"><span>Note</span><input value={head.note} onChange={(e) => h('note', e.target.value)} /></label>
        <div className="wide form-actions"><button>Post</button></div>
      </form>
    </Modal>
  );
}

export function TradeSummary() {
  const [kind, setKind] = useState<'sales' | 'purchases'>('sales');
  const [from, setFrom] = useState(`${today().slice(0, 8)}01`);
  const [to, setTo] = useState(today());
  const { data, error } = useLoad<Row>(`trade/reports/summary/${kind}?from=${from}&to=${to}`);
  return (
    <>
      <Header title="Sales & purchase summary">
        <select value={kind} onChange={(e) => setKind(e.target.value as 'sales' | 'purchases')} aria-label="Kind"><option value="sales">Sales by customer</option><option value="purchases">Purchases by supplier</option></select>
        <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" /><input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label="To" />
      </Header>
      {error && <div className="notice error">{error}</div>}
      <Table columns={[{ key: 'name', title: 'Party' }, { key: 'total', title: 'Net total', num: true, render: (r) => money(r.total) }, { key: 'paid', title: 'Paid', num: true, render: (r) => money(r.paid) }]} rows={data?.rows.map((r: Row, i: number) => ({ ...r, id: i }))} />
      {data && <p><b>Total {money(data.total)} · Paid {money(data.paid)}</b> <span className="muted">(returns are subtracted)</span></p>}
    </>
  );
}
