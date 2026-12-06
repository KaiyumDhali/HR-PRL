import { useState } from 'react';
import CrudPage from '../CrudPage';
import { api, type Row } from '../api';
import { useUser } from '../auth';
import { Badge, Field, Form, Modal, money, today, thisMonth, useLoad } from '../ui';
import { ProfileExtras } from './more';

const employeeName = { key: 'employee', title: 'Employee', render: (r: Row) => r.employee?.name ?? '—' };
const status = { key: 'status', title: 'Status', render: (r: Row) => <Badge value={r.status} /> };
const amount = (key: string, title: string) => ({ key, title, num: true, render: (r: Row) => money(r[key]) });
const employeeSelect: Field = { name: 'employee_id', label: 'Employee', type: 'select', source: { path: 'employees', label: (e) => `${e.code} — ${e.name}` } };
const employeeRequired: Field = { ...employeeSelect, required: true };
const departmentSelect: Field = { name: 'department_id', label: 'Department', type: 'select', source: { path: 'departments', label: (d) => d.name } };

function EmployeeProfile({ id, onClose }: { id: number; onClose: () => void }) {
  const { isHr } = useUser();
  const { data: row, error } = useLoad<Row>(`employees/${id}`);
  const skip = ['id', 'user_id', 'department_id', 'designation_id', 'shift_id', 'manager_id', 'branch_id', 'section_id', 'line_id', 'grade_id', 'employee_type_id', 'salary_section_id', 'created_at', 'updated_at'];
  return (
    <Modal title={row?.name ?? 'Profile'} onClose={onClose}>
      <button className="ghost" onClick={() => window.print()}>Print profile</button>
      {error && <div className="notice error">{error}</div>}
      <dl className="details">
        {row && Object.entries(row).filter(([k]) => !skip.includes(k)).map(([k, v]) => (
          <div key={k}>
            <dt>{k.replace(/_/g, ' ')}</dt>
            <dd>{v === null ? '—' : typeof v === 'object' ? ((v as Row).name ?? (v as Row).title) : String(v)}</dd>
          </div>
        ))}
      </dl>
      <ProfileExtras id={id} canEdit={isHr} />
    </Modal>
  );
}

export function Employees() {
  const { isHr } = useUser();
  const [view, setView] = useState<number>();
  const num = (name: string, label: string): Field => ({ name, label, type: 'number', required: true, default: 0 });
  return (
    <>
      <CrudPage
        title="Employees"
        endpoint="employees"
        canCreate={isHr}
        canEdit={isHr}
        createLabel="Add employee"
        columns={[
          { key: 'code', title: 'Code' },
          { key: 'name', title: 'Name' },
          { key: 'email', title: 'Email' },
          { key: 'department', title: 'Department', render: (r) => r.department?.name ?? '—' },
          { key: 'designation', title: 'Designation', render: (r) => r.designation?.title ?? '—' },
          status,
        ]}
        rowActions={(r) => <button className="ghost" onClick={() => setView(r.id)}>View</button>}
        fields={[
          { name: 'code', label: 'Employee code', required: true },
          { name: 'name', label: 'Full name', required: true },
          { name: 'email', label: 'Email', type: 'email', required: true },
          { name: 'phone', label: 'Phone' },
          { name: 'password', label: 'Login password (new employee only, min 8)', type: 'password' },
          { name: 'gender', label: 'Gender', type: 'select', options: ['male', 'female', 'other'] },
          { name: 'date_of_birth', label: 'Date of birth', type: 'date' },
          { name: 'join_date', label: 'Joining date', type: 'date', required: true, default: today() },
          departmentSelect,
          { name: 'designation_id', label: 'Designation', type: 'select', source: { path: 'designations', label: (d) => d.title } },
          { name: 'shift_id', label: 'Shift', type: 'select', source: { path: 'shifts', label: (s) => `${s.name} (${s.start_time}–${s.end_time})` } },
          { name: 'manager_id', label: 'Reports to', type: 'select', source: { path: 'employees', label: (e) => e.name } },
          { name: 'employment_type', label: 'Employment type', type: 'select', options: ['permanent', 'probation', 'contract', 'intern'], required: true, default: 'permanent' },
          { name: 'status', label: 'Status', type: 'select', options: ['active', 'inactive', 'terminated'], required: true, default: 'active' },
          { name: 'exit_date', label: 'Exit date (if terminated)', type: 'date' },
          { name: 'branch_id', label: 'Branch', type: 'select', source: { path: 'branches', label: (d) => d.name } },
          { name: 'section_id', label: 'Section', type: 'select', source: { path: 'sections', label: (d) => d.name } },
          { name: 'line_id', label: 'Line', type: 'select', source: { path: 'lines', label: (d) => d.name } },
          { name: 'grade_id', label: 'Grade', type: 'select', source: { path: 'grades', label: (d) => d.name } },
          { name: 'employee_type_id', label: 'Employee type', type: 'select', source: { path: 'employee-types', label: (d) => d.name } },
          { name: 'salary_section_id', label: 'Salary section', type: 'select', source: { path: 'salary-sections', label: (d) => d.name } },
          { name: 'father_name', label: "Father's name" }, { name: 'mother_name', label: "Mother's name" },
          { name: 'blood_group', label: 'Blood group' }, { name: 'religion', label: 'Religion' },
          { name: 'marital_status', label: 'Marital status', type: 'select', options: ['single', 'married', 'divorced', 'widowed'] }, { name: 'spouse_name', label: 'Spouse name' },
          { name: 'emergency_contact_name', label: 'Emergency contact' }, { name: 'emergency_contact_phone', label: 'Emergency phone' },
          { name: 'highest_education', label: 'Highest education' }, { name: 'permanent_address', label: 'Permanent address', wide: true },
          { name: 'nid', label: 'NID' },
          { name: 'address', label: 'Address', wide: true },
          { name: 'bank_name', label: 'Bank name' },
          { name: 'bank_account', label: 'Bank account' },
          num('basic_salary', 'Basic salary (monthly)'),
          num('house_rent', 'House rent'),
          num('medical_allowance', 'Medical allowance'),
          num('transport_allowance', 'Transport allowance'),
          num('other_allowance', 'Other allowance'),
          num('pf_percent', 'Provident fund % of basic'),
          { name: 'tax_enabled', label: 'Deduct income tax', type: 'checkbox', default: true },
          { name: 'overtime_enabled', label: 'Eligible for overtime', type: 'checkbox' },
          { name: 'salary_held_up', label: 'Hold salary (skip in payroll)', type: 'checkbox' },
        ]}
      />
      {view && <EmployeeProfile id={view} onClose={() => setView(undefined)} />}
    </>
  );
}

export function Departments() {
  const { isHr } = useUser();
  return <CrudPage title="Departments" endpoint="departments" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'name', title: 'Name' }, { key: 'code', title: 'Code' }, { key: 'employees_count', title: 'Employees', num: true }]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'code', label: 'Code' }, { name: 'description', label: 'Description', type: 'textarea' }]} />;
}

export function Designations() {
  const { isHr } = useUser();
  return <CrudPage title="Designations" endpoint="designations" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'title', title: 'Title' }, { key: 'department', title: 'Department', render: (r) => r.department?.name ?? '—' }, { key: 'grade', title: 'Grade' }]}
    fields={[{ name: 'title', label: 'Title', required: true }, departmentSelect, { name: 'grade', label: 'Grade' }]} />;
}

export function Shifts() {
  const { isHr } = useUser();
  return <CrudPage title="Shifts" endpoint="shifts" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'name', title: 'Name' }, { key: 'start_time', title: 'Start' }, { key: 'end_time', title: 'End' }, { key: 'grace_minutes', title: 'Grace (min)', num: true }, { key: 'break_minutes', title: 'Break (min)', num: true }]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'start_time', label: 'Start', type: 'time', required: true }, { name: 'end_time', label: 'End', type: 'time', required: true }, { name: 'grace_minutes', label: 'Grace minutes', type: 'number', required: true, default: 15 }, { name: 'break_minutes', label: 'Break minutes (not counted as work)', type: 'number', required: true, default: 0 }]} />;
}

export function Holidays() {
  const { isHr } = useUser();
  return <CrudPage title="Holidays" endpoint="holidays" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'date', title: 'From' }, { key: 'end_date', title: 'To' }, { key: 'name', title: 'Name' }, { key: 'type', title: 'Type' }]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'date', label: 'From date', type: 'date', required: true }, { name: 'end_date', label: 'To date (for multi-day)', type: 'date' }, { name: 'type', label: 'Type', type: 'select', options: ['public', 'festival', 'company'], required: true, default: 'public' }]} />;
}

export function LeaveTypes() {
  const { isHr } = useUser();
  return <CrudPage title="Leave types" endpoint="leave-types" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'name', title: 'Name' }, { key: 'days_per_year', title: 'Days per year', num: true }, { key: 'is_paid', title: 'Paid', render: (r) => (r.is_paid ? 'Yes' : 'No') }]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'days_per_year', label: 'Days per year', type: 'number', required: true }, { name: 'is_paid', label: 'Paid leave', type: 'checkbox', default: true }]} />;
}

export function Loans() {
  const { user, isHr } = useUser();
  return <CrudPage title="Loans & advances" endpoint="loans" createLabel="Request loan"
    canCreate={isHr || !!user.employee_id}
    canEdit={(r) => isHr && r.status === 'pending'}
    canDelete={(r) => r.status === 'pending' && (isHr || r.employee_id === user.employee_id)}
    columns={[employeeName, amount('amount', 'Amount'), amount('installment', 'Monthly installment'), amount('paid', 'Repaid'), { key: 'reason', title: 'Reason' }, status]}
    rowActions={(r, { run }) => isHr && r.status === 'pending' && (
      <>
        <button className="ghost" onClick={() => run(() => api.post(`loans/${r.id}/decide`, { status: 'approved' }), 'Loan approved.')}>Approve</button>
        <button className="ghost danger" onClick={() => run(() => api.post(`loans/${r.id}/decide`, { status: 'rejected' }), 'Loan rejected.')}>Reject</button>
      </>
    )}
    fields={[...(isHr ? [employeeRequired] : []), { name: 'amount', label: 'Amount', type: 'number', required: true }, { name: 'installment', label: 'Monthly installment', type: 'number', required: true }, { name: 'reason', label: 'Reason', wide: true }]} />;
}

export function Expenses() {
  const { user, isHr, isLead } = useUser();
  return <CrudPage title="Expense claims" endpoint="expenses" createLabel="New claim"
    canCreate={isHr || !!user.employee_id}
    canEdit={(r) => isHr && r.status === 'pending'}
    canDelete={(r) => r.status === 'pending' && (isHr || r.employee_id === user.employee_id)}
    columns={[employeeName, { key: 'date', title: 'Date' }, { key: 'title', title: 'Title' }, { key: 'category', title: 'Category' }, amount('amount', 'Amount'), status]}
    rowActions={(r, { run }) => isLead && r.status === 'pending' && (r.employee_id !== user.employee_id || user.role === 'admin') && (
      <>
        <button className="ghost" onClick={() => run(() => api.post(`expenses/${r.id}/decide`, { status: 'approved' }), 'Claim approved. It will be paid with the next payroll.')}>Approve</button>
        <button className="ghost danger" onClick={() => run(() => api.post(`expenses/${r.id}/decide`, { status: 'rejected' }), 'Claim rejected.')}>Reject</button>
      </>
    )}
    fields={[...(isHr ? [employeeRequired] : []), { name: 'title', label: 'Title', required: true }, { name: 'category', label: 'Category', type: 'select', options: ['travel', 'food', 'supplies', 'medical', 'other'], required: true }, { name: 'amount', label: 'Amount', type: 'number', required: true }, { name: 'date', label: 'Date', type: 'date', required: true, default: today() }]} />;
}

export function Adjustments() {
  const { isHr } = useUser();
  return <CrudPage title="Bonus & deductions" endpoint="salary-adjustments" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'month', title: 'Month' }, employeeName, { key: 'type', title: 'Type', render: (r) => <Badge value={r.type} /> }, { key: 'title', title: 'Title' }, amount('amount', 'Amount')]}
    fields={[employeeRequired, { name: 'type', label: 'Type', type: 'select', options: ['bonus', 'deduction'], required: true }, { name: 'title', label: 'Title', required: true }, { name: 'amount', label: 'Amount', type: 'number', required: true }, { name: 'month', label: 'Payroll month', type: 'month', required: true, default: thisMonth() }]} />;
}

function AiButton({ path, label }: { path: string; label: string }) {
  const [text, setText] = useState<string>();
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true);
    try {
      setText((await api.post<{ text: string }>(path)).text);
    } catch (e) {
      setText((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  return (
    <>
      <button className="ghost" disabled={busy} onClick={go}>{busy ? 'Thinking…' : label}</button>
      {text !== undefined && <Modal title={label} onClose={() => setText(undefined)}><p className="pre">{text}</p></Modal>}
    </>
  );
}

export function Jobs() {
  const { isHr } = useUser();
  return <CrudPage title="Job openings" endpoint="job-openings" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'title', title: 'Title' }, { key: 'department', title: 'Department', render: (r) => r.department?.name ?? '—' }, { key: 'vacancies', title: 'Vacancies', num: true }, { key: 'deadline', title: 'Deadline' }, status]}
    fields={[{ name: 'title', label: 'Title', required: true }, departmentSelect, { name: 'vacancies', label: 'Vacancies', type: 'number', required: true, default: 1 }, { name: 'status', label: 'Status', type: 'select', options: ['open', 'on_hold', 'closed'], required: true, default: 'open' }, { name: 'deadline', label: 'Deadline', type: 'date' }, { name: 'description', label: 'Description & requirements', type: 'textarea' }]} />;
}

export function Candidates() {
  return <CrudPage title="Candidates" endpoint="candidates" canCreate canEdit canDelete
    columns={[{ key: 'name', title: 'Name' }, { key: 'email', title: 'Email' }, { key: 'job', title: 'Job', render: (r) => r.job_opening?.title ?? '—' }, { key: 'rating', title: 'Rating', num: true }, { key: 'stage', title: 'Stage', render: (r) => <Badge value={r.stage} /> }]}
    rowActions={(r) => r.cv_text && <AiButton path={`ai/candidates/${r.id}/screen`} label="AI screening" />}
    fields={[{ name: 'job_opening_id', label: 'Job opening', type: 'select', required: true, source: { path: 'job-openings', label: (j) => j.title } }, { name: 'name', label: 'Name', required: true }, { name: 'email', label: 'Email', type: 'email', required: true }, { name: 'phone', label: 'Phone' }, { name: 'stage', label: 'Stage', type: 'select', required: true, default: 'applied', options: ['applied', 'screening', 'interview', 'offer', 'hired', 'rejected'] }, { name: 'rating', label: 'Rating (1–5)', type: 'number' }, { name: 'cv_text', label: 'CV text (used for AI screening)', type: 'textarea' }, { name: 'notes', label: 'Notes', type: 'textarea' }]} />;
}

export function Reviews() {
  const { user, isLead } = useUser();
  const canTouch = (r: Row) => isLead && (r.employee_id !== user.employee_id || user.role === 'admin');
  return <CrudPage title="Performance reviews" endpoint="performance-reviews" canCreate={isLead} canEdit={canTouch} canDelete={canTouch}
    columns={[employeeName, { key: 'period', title: 'Period' }, { key: 'rating', title: 'Rating', num: true, render: (r) => `${r.rating}/5` }, { key: 'strengths', title: 'Strengths' }, { key: 'goals', title: 'Goals' }, { key: 'reviewer', title: 'Reviewer', render: (r) => r.reviewer?.name ?? '—' }]}
    rowActions={(r) => canTouch(r) && <AiButton path={`ai/reviews/${r.id}/draft`} label="AI development plan" />}
    fields={[employeeRequired, { name: 'period', label: 'Period (e.g. 2026 H2)', required: true }, { name: 'rating', label: 'Rating (1–5)', type: 'number', required: true }, { name: 'strengths', label: 'Strengths', type: 'textarea' }, { name: 'improvements', label: 'Areas to improve', type: 'textarea' }, { name: 'goals', label: 'Goals', type: 'textarea' }]} />;
}

export function Assets() {
  const { isHr } = useUser();
  return <CrudPage title="Assets" endpoint="assets" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'tag', title: 'Tag' }, { key: 'name', title: 'Name' }, { key: 'category', title: 'Category' }, employeeName, { key: 'assigned_date', title: 'Assigned on' }, status]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'tag', label: 'Asset tag', required: true }, { name: 'category', label: 'Category' }, employeeSelect, { name: 'status', label: 'Status', type: 'select', options: ['available', 'assigned', 'repair', 'retired'], required: true, default: 'available' }, { name: 'assigned_date', label: 'Assigned date', type: 'date' }]} />;
}

export function Announcements() {
  const { isHr } = useUser();
  return <CrudPage title="Announcements" endpoint="announcements" canCreate={isHr} canEdit={isHr} canDelete={isHr}
    columns={[{ key: 'title', title: 'Title' }, { key: 'body', title: 'Message' }, { key: 'created_at', title: 'Date', render: (r) => r.created_at?.slice(0, 10) }]}
    fields={[{ name: 'title', label: 'Title', required: true, wide: true }, { name: 'body', label: 'Message', type: 'textarea', required: true }]} />;
}

export function Documents() {
  const { isHr } = useUser();
  const [open, setOpen] = useState(false);
  const [version, setVersion] = useState(0);
  const upload = async (v: Row) => {
    const form = new FormData();
    Object.entries(v).forEach(([k, val]) => val !== null && form.append(k, val));
    await api.post('documents', form);
    setOpen(false);
    setVersion((n) => n + 1);
  };
  return (
    <>
      <CrudPage key={version} title="Documents" endpoint="documents" searchable={false} canDelete={isHr}
        toolbar={isHr && <button onClick={() => setOpen(true)}>Upload document</button>}
        columns={[employeeName, { key: 'title', title: 'Title' }, { key: 'original_name', title: 'File' }]}
        rowActions={(r, { run }) => <button className="ghost" onClick={() => run(() => api.download(`documents/${r.id}/download`, r.original_name), 'Downloaded.')}>Download</button>} />
      {open && (
        <Modal title="Upload document" onClose={() => setOpen(false)}>
          <Form fields={[employeeRequired, { name: 'title', label: 'Title', required: true }, { name: 'file', label: 'File (PDF, image or Word, max 5 MB)', type: 'file', required: true, wide: true }]} submitLabel="Upload" onSubmit={upload} />
        </Modal>
      )}
    </>
  );
}

export function Users() {
  return <CrudPage title="User accounts" endpoint="users" canCreate canEdit
    columns={[{ key: 'name', title: 'Name' }, { key: 'email', title: 'Email' }, { key: 'role', title: 'Role', render: (r) => <Badge value={r.role} /> }, { key: 'is_active', title: 'Active', render: (r) => (r.is_active ? 'Yes' : 'No') }]}
    fields={[{ name: 'name', label: 'Name', required: true }, { name: 'email', label: 'Email', type: 'email', required: true }, { name: 'role', label: 'Role', type: 'select', options: ['admin', 'hr', 'manager', 'employee'], required: true, default: 'employee' }, { name: 'password', label: 'Password (leave blank to keep)', type: 'password' }, { name: 'is_active', label: 'Active', type: 'checkbox', default: true }]} />;
}

export function AuditLogs() {
  return <CrudPage title="Audit log" endpoint="audit-logs" searchable={false}
    columns={[{ key: 'created_at', title: 'Time', render: (r) => new Date(r.created_at).toLocaleString() }, { key: 'user', title: 'User', render: (r) => r.user?.name ?? '—' }, { key: 'action', title: 'Action' }, { key: 'subject', title: 'Record' }]} />;
}
