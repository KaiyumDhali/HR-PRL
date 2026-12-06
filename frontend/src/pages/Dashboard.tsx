import { api, type Row } from '../api';
import { useUser } from '../auth';
import { Header, label, money, useAction, useLoad } from '../ui';

export function Bars({ rows }: { rows: { name: string; value: number; text?: string }[] }) {
  const max = Math.max(1, ...rows.map((r) => r.value));
  if (!rows.length) return <p className="muted">No data yet.</p>;
  return (
    <ul className="bars">
      {rows.map((r) => (
        <li key={r.name}>
          <span>{r.name}</span>
          <div><i style={{ width: `${(r.value / max) * 100}%` }} /></div>
          <b>{r.text ?? r.value}</b>
        </li>
      ))}
    </ul>
  );
}

export default function Dashboard() {
  const { user, isHr } = useUser();
  const { data, error } = useLoad<Row>('dashboard');
  const today = useLoad<{ record: Row | null }>(user.employee_id ? 'attendance/today' : null);
  const { run, notice, busy } = useAction();
  const record = today.data?.record;
  const punch = async (type: 'check-in' | 'check-out') => {
    if (await run(() => api.post(`attendance/${type}`), type === 'check-in' ? 'Checked in.' : 'Checked out.')) today.reload();
  };

  return (
    <>
      <Header title={`Welcome, ${user.name}`}>
        {user.employee_id && (
          <>
            <span className="muted">In: {record?.check_in ?? '—'} · Out: {record?.check_out ?? '—'}</span>
            <button disabled={busy || !!record?.check_in} onClick={() => punch('check-in')}>Check in</button>
            <button className="ghost" disabled={busy || !!record?.check_out} onClick={() => punch('check-out')}>Check out</button>
          </>
        )}
      </Header>
      {notice}
      {error && <div className="notice error">{error}</div>}
      <section className="stats">
        {data && Object.entries(data.stats as Record<string, number>).map(([k, v]) => (
          <div key={k} className="card"><span>{label(k)}</span><strong>{v}</strong></div>
        ))}
      </section>
      <section className="grid">
        {isHr && (
          <>
            <div className="card">
              <h2>Headcount by department</h2>
              <Bars rows={(data?.departments ?? []).map((d: Row) => ({ name: d.department, value: d.employees }))} />
            </div>
            <div className="card">
              <h2>Net payroll ({user.currency})</h2>
              <Bars rows={(data?.payroll ?? []).map((p: Row) => ({ name: p.month, value: p.total_net, text: money(p.total_net) }))} />
            </div>
          </>
        )}
        <div className="card">
          <h2>Announcements</h2>
          {data?.announcements.map((a: Row) => (
            <article key={a.id}><h3>{a.title}</h3><p className="pre">{a.body}</p></article>
          ))}
          {data?.announcements.length === 0 && <p className="muted">Nothing announced yet.</p>}
        </div>
      </section>
    </>
  );
}
