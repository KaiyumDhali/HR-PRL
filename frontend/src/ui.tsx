import { type FormEvent, type ReactNode, useCallback, useEffect, useState } from 'react';
import { api, type Row } from './api';

export const money = (v: unknown) => Number(v ?? 0).toLocaleString('en-BD', { maximumFractionDigits: 2 });
export const today = () => new Date().toLocaleDateString('en-CA');
export const thisMonth = () => today().slice(0, 7);
export const label = (s: string) => s.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());

export const Badge = ({ value }: { value: string }) => <span className={`badge ${value}`}>{label(value)}</span>;

/** Load data and expose reload / error state. Stale responses are ignored. */
export function useLoad<T>(path: string | null) {
  const [loaded, setLoaded] = useState<{ path: string; data: T }>();
  const [error, setError] = useState('');
  const [tick, setTick] = useState(0);
  useEffect(() => {
    if (!path) return;
    let live = true;
    setError('');
    api.get<T>(path).then((d) => live && setLoaded({ path, data: d })).catch((e: Error) => live && setError(e.message));
    return () => {
      live = false;
    };
  }, [path, tick]);
  // Data of another path (a stale answer) is never handed out under this one.
  const data = loaded && loaded.path === path ? loaded.data : undefined;
  return { data, error, reload: useCallback(() => setTick((t) => t + 1), []) };
}

/** Run an action and report the outcome. */
export function useAction() {
  const [message, setMessage] = useState<{ ok: boolean; text: string }>();
  const [busy, setBusy] = useState(false);
  const run = async (fn: () => Promise<unknown>, success = 'Done.') => {
    setBusy(true);
    setMessage(undefined);
    try {
      const result = (await fn()) as Row | undefined;
      setMessage({ ok: true, text: typeof result?.message === 'string' ? result.message : success });
      return true;
    } catch (e) {
      setMessage({ ok: false, text: (e as Error).message });
      return false;
    } finally {
      setBusy(false);
    }
  };
  const notice = message && <div className={message.ok ? 'notice ok' : 'notice error'} role="status">{message.text}</div>;
  return { run, notice, busy };
}

export function Header({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <header className="page-header">
      <h1>{title}</h1>
      <div className="actions">{children}</div>
    </header>
  );
}

export function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
  useEffect(() => {
    const esc = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', esc);
    return () => window.removeEventListener('keydown', esc);
  }, [onClose]);
  return (
    <div className="overlay">
      <div className="modal" role="dialog" aria-modal="true" aria-label={title}>
        <header>
          <h2>{title}</h2>
          <button className="ghost" onClick={onClose} aria-label="Close">✕</button>
        </header>
        {children}
      </div>
    </div>
  );
}

export interface Column {
  key: string;
  title: string;
  render?: (row: Row) => ReactNode;
  num?: boolean;
}

export function Table({ columns, rows, actions }: { columns: Column[]; rows?: Row[]; actions?: (row: Row) => ReactNode }) {
  return (
    <div className="table-wrap">
      <table>
        <thead>
          <tr>
            {columns.map((c) => <th key={c.key} className={c.num ? 'num' : ''}>{c.title}</th>)}
            {actions && <th />}
          </tr>
        </thead>
        <tbody>
          {rows?.map((row, i) => (
            <tr key={row.id ?? i}>
              {columns.map((c) => <td key={c.key} className={c.num ? 'num' : ''}>{c.render ? c.render(row) : (row[c.key] ?? '—')}</td>)}
              {actions && <td className="row-actions">{actions(row)}</td>}
            </tr>
          ))}
          {rows?.length === 0 && <tr><td colSpan={columns.length + 1} className="empty">No records yet.</td></tr>}
          {!rows && <tr><td colSpan={columns.length + 1} className="empty">Loading…</td></tr>}
        </tbody>
      </table>
    </div>
  );
}

export function Pager({ page, last, onPage }: { page: number; last: number; onPage: (p: number) => void }) {
  if (last <= 1) return null;
  return (
    <div className="pager">
      <button className="ghost" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</button>
      <span>Page {page} of {last}</span>
      <button className="ghost" disabled={page >= last} onClick={() => onPage(page + 1)}>Next</button>
    </div>
  );
}

export interface Field {
  name: string;
  label: string;
  type?: 'text' | 'number' | 'date' | 'month' | 'time' | 'email' | 'password' | 'textarea' | 'select' | 'checkbox' | 'file';
  required?: boolean;
  options?: string[] | { value: string | number; label: string }[];
  /** Load select options from an API list. */
  source?: { path: string; label: (row: Row) => string };
  default?: unknown;
  wide?: boolean;
}

function SelectInput({ field, value, onChange }: { field: Field; value: unknown; onChange: (v: string) => void }) {
  const remote = useLoad<{ data: Row[] }>(field.source ? `${field.source.path}${field.source.path.includes('?') ? '&' : '?'}per_page=500` : null);
  const options = field.source
    ? (remote.data?.data ?? []).map((r) => ({ value: r.id, label: field.source!.label(r) }))
    : (field.options ?? []).map((o) => (typeof o === 'string' ? { value: o, label: label(o) } : o));
  return (
    <select value={String(value ?? '')} required={field.required} onChange={(e) => onChange(e.target.value)}>
      <option value="">— Select —</option>
      {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
    </select>
  );
}

export function Form({ fields, initial, submitLabel = 'Save', onSubmit }: {
  fields: Field[];
  initial?: Row;
  submitLabel?: string;
  onSubmit: (values: Row) => Promise<unknown>;
}) {
  const [values, setValues] = useState<Row>(() =>
    Object.fromEntries(fields.map((f) => [f.name, initial?.[f.name] ?? f.default ?? (f.type === 'checkbox' ? false : '')])),
  );
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (name: string, value: unknown) => setValues((v) => ({ ...v, [name]: value }));

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      await onSubmit(Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v === '' ? null : v])));
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={submit} className="form">
      {error && <div className="notice error wide" role="alert">{error}</div>}
      {fields.map((f) => (
        <label key={f.name} className={f.wide || f.type === 'textarea' ? 'wide' : f.type === 'checkbox' ? 'check' : ''}>
          <span>{f.label}{f.required ? ' *' : ''}</span>
          {f.type === 'select' ? (
            <SelectInput field={f} value={values[f.name]} onChange={(v) => set(f.name, v)} />
          ) : f.type === 'textarea' ? (
            <textarea rows={4} value={values[f.name] ?? ''} required={f.required} onChange={(e) => set(f.name, e.target.value)} />
          ) : f.type === 'checkbox' ? (
            <input type="checkbox" checked={Boolean(values[f.name])} onChange={(e) => set(f.name, e.target.checked)} />
          ) : f.type === 'file' ? (
            <input type="file" required={f.required} onChange={(e) => set(f.name, e.target.files?.[0] ?? '')} />
          ) : (
            <input type={f.type ?? 'text'} step={f.type === 'number' ? 'any' : undefined} value={values[f.name] ?? ''} required={f.required} onChange={(e) => set(f.name, e.target.value)} />
          )}
        </label>
      ))}
      <div className="wide form-actions"><button disabled={busy}>{busy ? 'Saving…' : submitLabel}</button></div>
    </form>
  );
}
