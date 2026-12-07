import { type ReactNode, useState } from 'react';
import { api, type Page, type Row } from './api';
import { Column, Field, Form, Header, Modal, Pager, Table, useAction, useLoad } from './ui';

export interface CrudConfig {
  title: string;
  endpoint: string;
  columns: Column[];
  fields?: Field[];
  canCreate?: boolean;
  canEdit?: boolean | ((row: Row) => boolean);
  canDelete?: boolean | ((row: Row) => boolean);
  createLabel?: string;
  rowActions?: (row: Row, tools: { run: (fn: () => Promise<unknown>, ok?: string) => Promise<boolean>; reload: () => void }) => ReactNode;
  toolbar?: ReactNode;
  searchable?: boolean;
  /** Extra query string for the list call, e.g. `kind=customer`. */
  query?: string;
  /** Values merged into every create/update body. */
  extra?: Row;
}

export default function CrudPage(c: CrudConfig) {
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [editing, setEditing] = useState<Row | 'new'>();
  const { data, error, reload } = useLoad<Page<Row>>(`${c.endpoint}?page=${page}&search=${encodeURIComponent(search)}${c.query ? `&${c.query}` : ''}`);
  const { run, notice } = useAction();
  const allowed = (rule: CrudConfig['canEdit'], row: Row) => (typeof rule === 'function' ? rule(row) : Boolean(rule));

  const act = async (fn: () => Promise<unknown>, ok?: string) => {
    const done = await run(fn, ok);
    if (done) reload();
    return done;
  };

  const save = async (values: Row) => {
    if (editing === 'new') await api.post(c.endpoint, { ...values, ...c.extra });
    else await api.put(`${c.endpoint}/${editing!.id}`, { ...values, ...c.extra });
    setEditing(undefined);
    reload();
  };

  const hasActions = c.canEdit || c.canDelete || c.rowActions;

  return (
    <>
      <Header title={c.title}>
        {c.searchable !== false && (
          <input type="search" placeholder="Search…" aria-label="Search" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        )}
        {c.toolbar}
        {c.canCreate && <button onClick={() => setEditing('new')}>{c.createLabel ?? 'Add new'}</button>}
      </Header>
      {notice}
      {error && <div className="notice error">{error}</div>}
      <Table
        columns={c.columns}
        rows={data?.data}
        actions={hasActions ? (row) => (
          <>
            {c.rowActions?.(row, { run: act, reload })}
            {allowed(c.canEdit, row) && <button className="ghost" onClick={() => setEditing(row)}>Edit</button>}
            {allowed(c.canDelete, row) && (
              <button className="ghost danger" onClick={() => window.confirm('Delete this record?') && act(() => api.del(`${c.endpoint}/${row.id}`), 'Deleted.')}>Delete</button>
            )}
          </>
        ) : undefined}
      />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && c.fields && (
        <Modal title={editing === 'new' ? (c.createLabel ?? `Add — ${c.title}`) : `Edit — ${c.title}`} onClose={() => setEditing(undefined)}>
          <Form fields={c.fields} initial={editing === 'new' ? undefined : editing} onSubmit={save} />
        </Modal>
      )}
    </>
  );
}
