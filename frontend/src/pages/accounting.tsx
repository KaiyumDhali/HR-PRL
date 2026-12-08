import { useState } from 'react';
import CrudPage from '../CrudPage';
import { api, type Row } from '../api';
import { Badge, Field, Form, Header, Modal, Table, money, today, useAction, useLoad } from '../ui';

const natures = ['asset', 'liability', 'equity', 'income', 'expense'];

export function ChartOfAccounts() {
  const [tab, setTab] = useState<'accounts' | 'groups'>('accounts');
  return (
    <>
      <div className="tabs">
        <button className={tab === 'accounts' ? '' : 'ghost'} onClick={() => setTab('accounts')}>Accounts</button>
        <button className={tab === 'groups' ? '' : 'ghost'} onClick={() => setTab('groups')}>Groups</button>
      </div>
      {tab === 'accounts' ? (
        <CrudPage
          title="Accounts" endpoint="accounting/accounts" canCreate canEdit canDelete
          columns={[{ key: 'name', title: 'Name' }, { key: 'group', title: 'Group', render: (r) => r.group?.name }, { key: 'mobile', title: 'Mobile' }, { key: 'is_active', title: 'Status', render: (r) => <Badge value={r.is_active ? 'active' : 'inactive'} /> }]}
          fields={[{ name: 'name', label: 'Name', required: true }, { name: 'group_id', label: 'Group', type: 'select', required: true, source: { path: 'accounting/groups', label: (g) => `${g.code} ${g.name}` } }, { name: 'mobile', label: 'Mobile' }, { name: 'email', label: 'Email', type: 'email' }, { name: 'address', label: 'Address', wide: true }, { name: 'is_active', label: 'Active', type: 'checkbox', default: true }]}
        />
      ) : <Groups />}
    </>
  );
}

function Groups() {
  const { data, error, reload } = useLoad<{ data: Row[] }>('accounting/groups');
  const [editing, setEditing] = useState<Row | 'new'>();
  const { run, notice } = useAction();
  const fields: Field[] = [
    { name: 'code', label: 'Code', required: true }, { name: 'name', label: 'Name', required: true },
    { name: 'parent_id', label: 'Parent group', type: 'select', options: (data?.data ?? []).map((g) => ({ value: g.id, label: `${g.code} ${g.name}` })) },
    { name: 'nature', label: 'Nature', type: 'select', required: true, options: natures },
  ];
  return (
    <>
      <Header title="Account groups"><button onClick={() => setEditing('new')}>Add group</button></Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Name' }, { key: 'parent', title: 'Parent', render: (r) => r.parent?.name ?? '—' }, { key: 'nature', title: 'Nature', render: (r) => <Badge value={r.nature} /> }, { key: 'accounts_count', title: 'Accounts', num: true }]}
        rows={data?.data}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => setEditing(r)}>Edit</button>
            {!r.system_key && <button className="ghost danger" onClick={() => window.confirm('Delete this group?') && run(() => api.del(`accounting/groups/${r.id}`), 'Deleted.').then(reload)}>Delete</button>}
          </>
        )}
      />
      {editing && (
        <Modal title="Account group" onClose={() => setEditing(undefined)}>
          <Form fields={fields} initial={editing === 'new' ? undefined : editing} onSubmit={async (v) => {
            if (editing === 'new') await api.post('accounting/groups', v); else await api.put(`accounting/groups/${editing.id}`, v);
            setEditing(undefined); reload();
          }} />
        </Modal>
      )}
    </>
  );
}

export function Parties({ kind }: { kind: 'customer' | 'supplier' }) {
  const title = kind === 'customer' ? 'Customers' : 'Suppliers';
  const fields: Field[] = [
    { name: 'name', label: 'Name', required: true }, { name: 'code', label: 'Code' }, { name: 'contact_person', label: 'Contact person' },
    { name: 'mobile', label: 'Mobile' }, { name: 'email', label: 'Email', type: 'email' },
    ...(kind === 'customer' ? [{ name: 'customer_type_id', label: 'Customer type', type: 'select', source: { path: 'customer-types', label: (t: Row) => t.name } } as Field] : []),
    { name: 'address', label: 'Address', type: 'textarea' }, { name: 'shipping_address', label: 'Shipping address', type: 'textarea' },
    { name: 'nid', label: 'NID' }, { name: 'tin_no', label: 'TIN' }, { name: 'vat_reg_no', label: 'VAT reg. no' }, { name: 'trade_license', label: 'Trade licence' },
    { name: 'discount_rate', label: 'Discount %', type: 'number', default: 0 }, { name: 'credit_limit', label: 'Credit limit', type: 'number', default: 0 },
    { name: 'is_active', label: 'Active', type: 'checkbox', default: true },
  ];
  return (
    <CrudPage
      key={kind} title={title} endpoint="accounting/parties" query={`kind=${kind}`} extra={{ kind }} canCreate canEdit canDelete createLabel={`Add ${kind}`}
      columns={[{ key: 'code', title: 'Code' }, { key: 'name', title: 'Name' }, { key: 'mobile', title: 'Mobile' }, { key: 'discount_rate', title: 'Discount %', num: true }, { key: 'credit_limit', title: 'Credit limit', num: true, render: (r) => money(r.credit_limit) }, { key: 'is_active', title: 'Status', render: (r) => <Badge value={r.is_active ? 'active' : 'inactive'} /> }]}
      fields={fields}
    />
  );
}

interface Line { account_id: string; amount: string; debit: string; credit: string; memo: string }
const blank = (): Line => ({ account_id: '', amount: '', debit: '', credit: '', memo: '' });

export function Vouchers() {
  const [page, setPage] = useState(1);
  const [type, setType] = useState('');
  const { data, error, reload } = useLoad<{ data: Row[]; last_page: number }>(`accounting/vouchers?page=${page}&type=${type}`);
  const [creating, setCreating] = useState<string>();
  const [viewing, setViewing] = useState<Row>();
  const { run, notice } = useAction();
  const kinds: [string, string][] = [['CR', 'Receipt'], ['CP', 'Payment'], ['JV', 'Journal']];
  return (
    <>
      <Header title="Vouchers">
        <select value={type} onChange={(e) => { setType(e.target.value); setPage(1); }} aria-label="Type"><option value="">All types</option>{kinds.map(([k, t]) => <option key={k} value={k}>{t}</option>)}</select>
        {kinds.map(([k, t]) => <button key={k} onClick={() => setCreating(k)}>New {t.toLowerCase()}</button>)}
      </Header>
      {notice}{error && <div className="notice error">{error}</div>}
      <Table
        columns={[{ key: 'voucher_no', title: 'No.' }, { key: 'date', title: 'Date' }, { key: 'type', title: 'Type' }, { key: 'narration', title: 'Narration' }, { key: 'amount', title: 'Amount', num: true, render: (r) => money(r.amount) }, { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> }]}
        rows={data?.data}
        actions={(r) => (
          <>
            <button className="ghost" onClick={() => api.get<Row>(`accounting/vouchers/${r.id}`).then(setViewing)}>View</button>
            {r.status === 'posted' && <button className="ghost danger" onClick={() => window.confirm('Void this voucher? Its effect is removed from the books.') && run(() => api.post(`accounting/vouchers/${r.id}/void`), 'Voided.').then(reload)}>Void</button>}
          </>
        )}
      />
      <div className="pager"><button className="ghost" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button><span>Page {page} of {data?.last_page ?? 1}</span><button className="ghost" disabled={page >= (data?.last_page ?? 1)} onClick={() => setPage(page + 1)}>Next</button></div>
      {viewing && (
        <Modal title={`${viewing.voucher_no} — ${viewing.date}`} onClose={() => setViewing(undefined)}>
          <p>{viewing.narration}</p>
          <Table columns={[{ key: 'a', title: 'Account', render: (l) => l.account?.name }, { key: 'memo', title: 'Memo' }, { key: 'debit', title: 'Debit', num: true, render: (l) => money(l.debit) }, { key: 'credit', title: 'Credit', num: true, render: (l) => money(l.credit) }]} rows={viewing.lines} />
        </Modal>
      )}
      {creating && <VoucherForm type={creating} onClose={() => setCreating(undefined)} onSaved={() => { setCreating(undefined); reload(); }} />}
    </>
  );
}

function VoucherForm({ type, onClose, onSaved }: { type: string; onClose: () => void; onSaved: () => void }) {
  const jv = type === 'JV';
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?active=1&per_page=500');
  const [date, setDate] = useState(today());
  const [cash, setCash] = useState('');
  const [narration, setNarration] = useState('');
  const [lines, setLines] = useState<Line[]>([blank(), blank()]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const dr = lines.reduce((s, l) => s + Number(l.debit || 0), 0);
  const cr = lines.reduce((s, l) => s + Number(l.credit || 0), 0);
  const options = accounts.data?.data ?? [];
  const sel = (v: string, on: (v: string) => void) => (
    <select value={v} onChange={(e) => on(e.target.value)} required><option value="">— Account —</option>{options.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select>
  );
  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true); setError('');
    try {
      await api.post('accounting/vouchers', {
        type, date, narration: narration || null, cash_account_id: jv ? null : cash,
        lines: lines.map((l) => (jv ? { account_id: l.account_id, debit: l.debit || 0, credit: l.credit || 0, memo: l.memo || null } : { account_id: l.account_id, amount: l.amount, memo: l.memo || null })),
      });
      onSaved();
    } catch (err) { setError((err as Error).message); } finally { setBusy(false); }
  };
  return (
    <Modal title={type === 'CR' ? 'Receipt voucher' : type === 'CP' ? 'Payment voucher' : 'Journal voucher'} onClose={onClose}>
      <form className="form" onSubmit={submit}>
        {error && <div className="notice error wide" role="alert">{error}</div>}
        <label><span>Date *</span><input type="date" required value={date} onChange={(e) => setDate(e.target.value)} /></label>
        {!jv && <label><span>{type === 'CR' ? 'Received into' : 'Paid from'} (cash/bank) *</span>{sel(cash, setCash)}</label>}
        <label className="wide"><span>Narration</span><input value={narration} onChange={(e) => setNarration(e.target.value)} /></label>
        <div className="wide table-wrap"><table>
          <thead><tr><th>{jv ? 'Account' : type === 'CR' ? 'Received from' : 'Paid to'}</th>{jv ? <><th className="num">Debit</th><th className="num">Credit</th></> : <th className="num">Amount</th>}<th>Memo</th><th /></tr></thead>
          <tbody>{lines.map((l, i) => (
            <tr key={i}>
              <td>{sel(l.account_id, (v) => set(i, { account_id: v }))}</td>
              {jv ? <><td><input type="number" step="any" min="0" value={l.debit} onChange={(e) => set(i, { debit: e.target.value, credit: '' })} /></td><td><input type="number" step="any" min="0" value={l.credit} onChange={(e) => set(i, { credit: e.target.value, debit: '' })} /></td></>
                : <td><input type="number" step="any" min="0.01" required value={l.amount} onChange={(e) => set(i, { amount: e.target.value })} /></td>}
              <td><input value={l.memo} onChange={(e) => set(i, { memo: e.target.value })} /></td>
              <td>{lines.length > 2 || (!jv && lines.length > 1) ? <button type="button" className="ghost" onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</button> : null}</td>
            </tr>
          ))}</tbody>
        </table></div>
        <div className="wide"><button type="button" className="ghost" onClick={() => setLines([...lines, blank()])}>Add line</button>{' '}
          {jv ? <span className={Math.round(dr * 100) === Math.round(cr * 100) && dr > 0 ? 'muted' : 'error-text'}>Debit {money(dr)} · Credit {money(cr)}</span>
            : <span className="muted">Total {money(lines.reduce((s, l) => s + Number(l.amount || 0), 0))}</span>}</div>
        <div className="wide form-actions"><button disabled={busy}>{busy ? 'Posting…' : 'Post voucher'}</button></div>
      </form>
    </Modal>
  );
}

export function Ledger() {
  const [account, setAccount] = useState('');
  const [from, setFrom] = useState(`${today().slice(0, 4)}-01-01`);
  const [to, setTo] = useState(today());
  const accounts = useLoad<{ data: Row[] }>('accounting/accounts?per_page=500');
  const { data, error } = useLoad<Row>(account ? `accounting/reports/ledger?account_id=${account}&from=${from}&to=${to}` : null);
  return (
    <>
      <Header title="Ledger">
        <select value={account} onChange={(e) => setAccount(e.target.value)} aria-label="Account"><option value="">— Select account —</option>{accounts.data?.data.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select>
        <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" />
        <input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label="To" />
      </Header>
      {error && <div className="notice error">{error}</div>}
      {data && (
        <>
          <p className="muted">Opening balance: <b>{money(data.opening)}</b> (positive = debit). Closing: <b>{money(data.closing)}</b></p>
          <Table
            columns={[{ key: 'date', title: 'Date' }, { key: 'voucher_no', title: 'Voucher' }, { key: 'narration', title: 'Narration' }, { key: 'debit', title: 'Debit', num: true, render: (r) => money(r.debit) }, { key: 'credit', title: 'Credit', num: true, render: (r) => money(r.credit) }, { key: 'balance', title: 'Balance', num: true, render: (r) => money(r.balance) }]}
            rows={data.rows.map((r: Row, i: number) => ({ ...r, id: i }))}
          />
        </>
      )}
    </>
  );
}

export function Financials() {
  const [tab, setTab] = useState('trial-balance');
  const [from, setFrom] = useState(`${today().slice(0, 4)}-01-01`);
  const [to, setTo] = useState(today());
  const tabs: [string, string][] = [['trial-balance', 'Trial balance'], ['balance-sheet', 'Balance sheet'], ['profit-loss', 'Profit & loss'], ['outstanding/customer', 'Receivables'], ['outstanding/supplier', 'Payables']];
  const q = tab === 'profit-loss' ? `from=${from}&to=${to}` : `as_on=${to}`;
  const { data, error } = useLoad<Row>(`accounting/reports/${tab}?${q}`);
  const side = (title: string, groups: Row[] = [], total: number) => (
    <div className="card"><h3>{title}</h3>
      {groups.map((g) => <div key={g.group}>{g.group !== title && <b>{g.group}</b>}{g.items.map((i: Row) => <div key={i.name} className="row-between"><span>{i.name}</span><span>{money(i.amount)}</span></div>)}</div>)}
      <div className="row-between"><b>Total</b><b>{money(total)}</b></div></div>
  );
  return (
    <>
      <Header title="Financial reports">
        {tab === 'profit-loss' && <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" />}
        <input type="date" value={to} onChange={(e) => setTo(e.target.value)} aria-label={tab === 'profit-loss' ? 'To' : 'As on'} />
      </Header>
      <div className="tabs">{tabs.map(([k, t]) => <button key={k} className={tab === k ? '' : 'ghost'} onClick={() => setTab(k)}>{t}</button>)}</div>
      {error && <div className="notice error">{error}</div>}
      {data && tab === 'trial-balance' && (
        <>
          <Table columns={[{ key: 'name', title: 'Account' }, { key: 'group', title: 'Group' }, { key: 'debit', title: 'Debit', num: true, render: (r) => money(r.debit) }, { key: 'credit', title: 'Credit', num: true, render: (r) => money(r.credit) }]} rows={data.rows.map((r: Row) => ({ ...r, id: r.account_id }))} />
          <p><b>Total debit {money(data.total_debit)} · Total credit {money(data.total_credit)}</b></p>
        </>
      )}
      {data && tab === 'balance-sheet' && (
        <>
          <div className="grid2">{side('Assets', data.assets, data.total_assets)}<div>{side('Liabilities', data.liabilities, data.total_liabilities)}
            <div className="card"><h3>Equity</h3>{data.equity.map((g: Row) => g.items.map((i: Row) => <div key={i.name} className="row-between"><span>{i.name}</span><span>{money(i.amount)}</span></div>))}
              <div className="row-between"><span>Net profit to date</span><span>{money(data.net_profit)}</span></div><div className="row-between"><b>Total</b><b>{money(data.total_equity)}</b></div></div></div></div>
          <p className={data.difference === 0 ? 'muted' : 'error-text'}>Difference (should be 0): {money(data.difference)}</p>
        </>
      )}
      {data && tab === 'profit-loss' && (
        <div className="grid2">
          <div className="card"><h3>Income</h3>{data.income.map((i: Row) => <div key={i.name} className="row-between"><span>{i.name}</span><span>{money(i.amount)}</span></div>)}<div className="row-between"><b>Total</b><b>{money(data.total_income)}</b></div></div>
          <div className="card"><h3>Expenses</h3>{data.expense.map((i: Row) => <div key={i.name} className="row-between"><span>{i.name}</span><span>{money(i.amount)}</span></div>)}<div className="row-between"><b>Total</b><b>{money(data.total_expense)}</b></div>
            <hr /><div className="row-between"><b>Net profit</b><b>{money(data.net_profit)}</b></div></div>
        </div>
      )}
      {data && tab.startsWith('outstanding') && (
        <>
          <Table columns={[{ key: 'name', title: 'Name' }, { key: 'mobile', title: 'Mobile' }, { key: 'balance', title: 'Outstanding', num: true, render: (r) => money(r.balance) }]} rows={data.rows.map((r: Row) => ({ ...r, id: r.account_id }))} />
          <p><b>Total {money(data.total)}</b></p>
        </>
      )}
    </>
  );
}

export function CustomerTypes() {
  return <CrudPage title="Customer types" endpoint="customer-types" canCreate canEdit canDelete columns={[{ key: 'name', title: 'Name' }]} fields={[{ name: 'name', label: 'Name', required: true }]} />;
}
