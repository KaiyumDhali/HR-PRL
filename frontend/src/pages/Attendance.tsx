import { useState } from 'react';
import { api, type Page, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Field, Form, Header, Modal, Pager, Table, thisMonth, today, useAction, useLoad } from '../ui';

const fields: Field[] = [
  { name: 'employee_id', label: 'Employee', type: 'select', required: true, source: { path: 'employees', label: (e) => `${e.code} — ${e.name}` } },
  { name: 'date', label: 'Date', type: 'date', required: true, default: today() },
  { name: 'status', label: 'Status', type: 'select', required: true, default: 'present', options: ['present', 'late', 'absent', 'half_day', 'leave'] },
  { name: 'check_in', label: 'Check in', type: 'time' },
  { name: 'check_out', label: 'Check out', type: 'time' },
  { name: 'note', label: 'Note', wide: true },
];

export default function Attendance() {
  const { isHr } = useUser();
  const [month, setMonth] = useState(thisMonth());
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Row | 'new'>();
  const [absentDate, setAbsentDate] = useState(today());
  const { data, reload, error } = useLoad<Page<Row>>(`attendance?month=${month}&page=${page}&per_page=30`);
  const { run, notice, busy } = useAction();

  const act = async (fn: () => Promise<unknown>, ok?: string) => {
    if (await run(fn, ok)) reload();
  };
  const importCsv = (file?: File) => {
    if (!file) return;
    const form = new FormData();
    form.append('file', file);
    act(() => api.post('attendance/import', form));
  };

  return (
    <>
      <Header title="Attendance">
        <input type="month" aria-label="Month" value={month} onChange={(e) => { setMonth(e.target.value); setPage(1); }} />
        {isHr && <button onClick={() => setEditing('new')}>Add entry</button>}
      </Header>
      {isHr && (
        <div className="toolbar card">
          <label>Mark absentees for <input type="date" value={absentDate} max={today()} onChange={(e) => setAbsentDate(e.target.value)} /></label>
          <button className="ghost" disabled={busy} onClick={() => window.confirm(`Mark everyone without a record on ${absentDate} as absent?`) && act(() => api.post('attendance/mark-absent', { date: absentDate }))}>Mark absent</button>
          <label>Import device CSV (code,date,in,out) <input type="file" accept=".csv" onChange={(e) => { importCsv(e.target.files?.[0]); e.target.value = ''; }} /></label>
        </div>
      )}
      {notice}
      {error && <div className="notice error">{error}</div>}
      <Table
        rows={data?.data}
        columns={[
          { key: 'date', title: 'Date' },
          { key: 'employee', title: 'Employee', render: (r) => r.employee?.name },
          { key: 'check_in', title: 'In' },
          { key: 'check_out', title: 'Out' },
          { key: 'late_minutes', title: 'Late (min)', num: true },
          { key: 'overtime_minutes', title: 'Overtime (min)', num: true },
          { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> },
        ]}
        actions={isHr ? (r) => (
          <>
            <button className="ghost" onClick={() => setEditing(r)}>Edit</button>
            <button className="ghost danger" onClick={() => window.confirm('Delete this entry?') && act(() => api.del(`attendance/${r.id}`), 'Deleted.')}>Delete</button>
          </>
        ) : undefined}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && (
        <Modal title="Attendance entry" onClose={() => setEditing(undefined)}>
          <Form fields={fields} initial={editing === 'new' ? undefined : editing} onSubmit={async (v) => { await api.post('attendance', v); setEditing(undefined); reload(); }} />
        </Modal>
      )}
    </>
  );
}
