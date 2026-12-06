const KEY = 'hr_token';

export const token = {
  get: () => localStorage.getItem(KEY),
  set: (value: string | null) => (value ? localStorage.setItem(KEY, value) : localStorage.removeItem(KEY)),
};

export interface Page<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

// Server records are dynamic; screens pick the fields they need.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type Row = Record<string, any>;

async function request(method: string, path: string, body?: unknown): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (token.get()) headers.Authorization = `Bearer ${token.get()}`;
  const isForm = body instanceof FormData;
  if (body && !isForm) headers['Content-Type'] = 'application/json';

  const res = await fetch(`/api/${path}`, { method, headers, body: isForm ? body : body ? JSON.stringify(body) : undefined });
  if (res.status === 401 && path !== 'login') {
    token.set(null);
    window.location.assign(import.meta.env.BASE_URL);
  }
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    const errors = data.errors ? Object.values(data.errors as Record<string, string[]>).flat().join(' ') : '';
    throw new Error(errors || data.message || `Request failed (${res.status})`);
  }
  return res;
}

async function json<T>(method: string, path: string, body?: unknown): Promise<T> {
  const res = await request(method, path, body);
  return (res.status === 204 ? undefined : await res.json()) as T;
}

export const api = {
  get: <T = Row>(path: string) => json<T>('GET', path),
  post: <T = Row>(path: string, body?: unknown) => json<T>('POST', path, body ?? {}),
  put: <T = Row>(path: string, body: unknown) => json<T>('PUT', path, body),
  del: (path: string) => json<void>('DELETE', path),
  /** Download a file that needs the Authorization header. */
  async download(path: string, filename: string) {
    const blob = await (await request('GET', path)).blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
  },
};
