import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api, type Page, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Header, Pager, Table, money, thisMonth, useAction, useLoad, type Column } from '../ui';

const num = (key: string, title: string): Column => ({ key, title, num: true, render: (r) => money(r[key]) });

export function PayrollRuns() {
  const [month, setMonth] = useState(thisMonth());
  const [page, setPage] = useState(1);
  const { data } = useLoad<Page<Row>>(`payroll?page=${page}`);
  const { run, notice, busy } = useAction();
  const navigate = useNavigate();
  const generate = () => run(async () => navigate(`/payroll/${(await api.post('payroll/generate', { month })).id}`));

  return (
    <>
      <Header title="Payroll">
        <input type="month" aria-label="Payroll month" value={month} onChange={(e) => setMonth(e.target.value)} />
        <button disabled={busy || !month} onClick={generate}>{busy ? 'Calculating…' : 'Generate payroll'}</button>
      </Header>
      {notice}
      <Table
        rows={data?.data}
        columns={[
          { key: 'month', title: 'Month', render: (r) => <Link to={`/payroll/${r.id}`}>{r.month}</Link> },
          { key: 'employee_count', title: 'Employees', num: true },
          num('total_gross', 'Gross'),
          num('total_deductions', 'Deductions'),
          num('total_net', 'Net payable'),
          { key: 'status', title: 'Status', render: (r) => <Badge value={r.status} /> },
        ]}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  );
}

export function PayrollRun() {
  const { id } = useParams();
  const { user } = useUser();
  const { data, reload, error } = useLoad<Row>(`payroll/${id}`);
  const { run, notice, busy } = useAction();
  const navigate = useNavigate();
  const act = async (fn: () => Promise<unknown>, ok: string) => {
    if (await run(fn, ok)) reload();
  };
  if (error) return <div className="notice error">{error}</div>;

  return (
    <>
      <Header title={`Payroll ${data?.month ?? ''}`}>
        {data && <Badge value={data.status} />}
        {data?.status === 'draft' && (
          <>
            <button className="ghost" disabled={busy} onClick={() => act(() => api.post('payroll/generate', { month: data.month }), 'Recalculated.')}>Recalculate</button>
            <button className="ghost danger" disabled={busy} onClick={async () => window.confirm('Delete this draft?') && (await run(() => api.del(`payroll/${id}`))) && navigate('/payroll')}>Delete</button>
            <button disabled={busy} onClick={() => window.confirm('Approve and lock this payroll?') && act(() => api.post(`payroll/${id}/approve`), 'Approved. Employees can now see their payslips.')}>Approve</button>
          </>
        )}
        {data?.status === 'approved' && <button disabled={busy} onClick={() => window.confirm('Mark salaries as paid? This cannot be undone.') && act(() => api.post(`payroll/${id}/pay`), 'Marked as paid.')}>Mark as paid</button>}
        {data && <button className="ghost" onClick={() => run(() => api.download(`payroll/${id}/export`, `payroll-${data.month}.csv`), 'Bank sheet downloaded.')}>Bank sheet (CSV)</button>}
      </Header>
      {notice}
      {data && (
        <section className="stats">
          <div className="card"><span>Gross ({user.currency})</span><strong>{money(data.total_gross)}</strong></div>
          <div className="card"><span>Deductions</span><strong>{money(data.total_deductions)}</strong></div>
          <div className="card"><span>Net payable</span><strong>{money(data.total_net)}</strong></div>
        </section>
      )}
      <Table
        rows={data?.payslips}
        columns={[
          { key: 'employee', title: 'Employee', render: (r) => <Link to={`/payslips/${r.id}`}>{r.employee?.name}</Link> },
          num('basic', 'Basic'), num('allowances', 'Allowances'), num('overtime', 'Overtime'), num('bonus', 'Bonus'),
          num('reimbursement', 'Reimb.'), num('absence_deduction', 'Absence'), num('tax', 'Tax'), num('provident_fund', 'PF'),
          num('loan_deduction', 'Loan'), num('other_deduction', 'Other'), num('net', 'Net'),
        ]}
      />
    </>
  );
}

export function MyPayslips() {
  const [page, setPage] = useState(1);
  const { data } = useLoad<Page<Row>>(`payslips?page=${page}`);
  return (
    <>
      <Header title="My payslips" />
      <Table
        rows={data?.data}
        columns={[
          { key: 'month', title: 'Month', render: (r) => <Link to={`/payslips/${r.id}`}>{r.payroll_run?.month}</Link> },
          num('gross', 'Gross'), num('total_deductions', 'Deductions'), num('net', 'Net'),
          { key: 'status', title: 'Status', render: (r) => <Badge value={r.payroll_run?.status} /> },
        ]}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  );
}

export function Payslip() {
  const { id } = useParams();
  const { user } = useUser();
  const { data: p, error } = useLoad<Row>(`payslips/${id}`);
  if (error) return <div className="notice error">{error}</div>;
  if (!p) return <p className="muted">Loading…</p>;

  const b = p.breakdown ?? {};
  const earnings: [string, number][] = [
    ['Basic salary', p.basic], ['House rent', b.house_rent], ['Medical', b.medical_allowance], ['Transport', b.transport_allowance],
    ['Other allowance', b.other_allowance], ['Overtime', p.overtime], ['Bonus', p.bonus], ['Expense reimbursement', p.reimbursement],
  ];
  const deductions: [string, number][] = [
    [`Absence / unpaid (${p.unpaid_days} day)`, p.absence_deduction], ['Income tax (TDS)', p.tax], ['Provident fund', p.provident_fund],
    ['Loan installment', p.loan_deduction], ['Other deductions', p.other_deduction],
  ];
  const lines = (title: string, rows: [string, number][], total: number) => (
    <table>
      <thead><tr><th>{title}</th><th className="num">{user.currency}</th></tr></thead>
      <tbody>{rows.map(([name, v]) => <tr key={name}><td>{name}</td><td className="num">{money(v)}</td></tr>)}</tbody>
      <tfoot><tr><td>Total</td><td className="num">{money(total)}</td></tr></tfoot>
    </table>
  );

  return (
    <>
      <Header title="Payslip"><button onClick={() => window.print()}>Print / save PDF</button></Header>
      <article className="card payslip">
        <h2>{p.company.name}</h2>
        <p className="muted">{p.company.address}</p>
        <p><b>{p.employee.name}</b> ({p.employee.code}) · {p.employee.designation?.title ?? '—'} · {p.employee.department?.name ?? '—'}</p>
        <p>Pay period: {p.payroll_run.month} · Working days: {p.working_days} · Status: {p.payroll_run.status}</p>
        <div className="two">{lines('Earnings', earnings, p.gross)}{lines('Deductions', deductions, p.total_deductions)}</div>
        <h3 className="net">Net pay: {user.currency} {money(p.net)}</h3>
        <p className="muted">Employer provident fund contribution: {money(p.employer_pf)}</p>
      </article>
    </>
  );
}
