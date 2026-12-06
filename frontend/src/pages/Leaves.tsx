import { useState } from 'react';
import { api, type Page, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Form, Header, Modal, Pager, Table, today, useAction, useLoad } from '../ui';

export default function Leaves() {
  const { user, isHr, isLead } = useUser();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [open, setOpen] = useState(false);
  const list = useLoad<Page<Row>>(`leaves?page=${page}&status=${status}`);
  const balances = useLoad<Row[]>(user.employee_id ? 'leaves/balances' : null);
  const { run, notice } = useAction();
  const reload = () => { list.reload(); balances.reload(); };
  const act = async (path: string, body: Row, ok: string) => {
    if (await run(() => api.post(path, body), ok)) reload();
  };

  return (
    <>
      <Header title="Leave">
        <select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">All statuses</option>
          {['pending', 'approved', 'rejected', 'cancelled'].map((s) => <option key={s}>{s}</option>)}
        </select>
        {(isHr || user.employee_id) && <button onClick={() => setOpen(true)}>Apply for leave</button>}
      </Header>
      {balances.data && (
        <section className="stats">
          {balances.data.map((b) => (
            <div key={b.leave_type_id} className="card"><span>{b.name}</span><strong>{b.remaining}</strong><small>of {b.entitled} left · {b.pending} pending</small></div>
          ))}
        </section>
      )}
      {notice}
      <Table
        rows={list.data?.data}
        columns={[
          { key: 'employee', title: 'Employee', render: (r) => r.employee?.name },
          { key: 'type', title: 'Type', render: (r) => r.leave_type?.name },
          { key: 'from_date', title: 'From' },
          { key: 'to_date', title: 'To' },
          { key: 'days', title: 'Days', num: true },
          { key: 'reason', title: 'Reason' },
          { key: 'status', title: 'Status', render: (r) => <><Badge value={r.status} />{r.waiting_for && <small className="muted"> waiting for {r.waiting_for}</small>}</> },
        ]}
        actions={(r) => (
          <>
            {r.status === 'pending' && isLead && (r.employee_id !== user.employee_id || user.role === 'admin') && (
              <>
                <button className="ghost" onClick={() => act(`leaves/${r.id}/decide`, { status: 'approved' }, 'Leave approved.')}>Approve</button>
                <button className="ghost danger" onClick={() => act(`leaves/${r.id}/decide`, { status: 'rejected' }, 'Leave rejected.')}>Reject</button>
              </>
            )}
            {((r.status === 'pending' && (isHr || r.employee_id === user.employee_id)) || (r.status === 'approved' && isHr)) && (
              <button className="ghost" onClick={() => window.confirm('Cancel this leave?') && act(`leaves/${r.id}/cancel`, {}, 'Leave cancelled.')}>Cancel</button>
            )}
          </>
        )}
      />
      <Pager page={page} last={list.data?.last_page ?? 1} onPage={setPage} />
      {open && (
        <Modal title="Apply for leave" onClose={() => setOpen(false)}>
          <Form
            submitLabel="Submit"
            fields={[
              ...(isHr ? [{ name: 'employee_id', label: 'Employee (blank = yourself)', type: 'select' as const, source: { path: 'employees', label: (e: Row) => `${e.code} — ${e.name}` } }] : []),
              { name: 'leave_type_id', label: 'Leave type', type: 'select', required: true, source: { path: 'leave-types', label: (t) => t.name } },
              { name: 'from_date', label: 'From', type: 'date', required: true, default: today() },
              { name: 'to_date', label: 'To', type: 'date', required: true, default: today() },
              { name: 'reason', label: 'Reason', type: 'textarea' },
            ]}
            onSubmit={async (v) => { await api.post('leaves', v); setOpen(false); reload(); }}
          />
        </Modal>
      )}
    </>
  );
}
