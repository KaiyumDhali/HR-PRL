import { type FormEvent, useEffect, useRef, useState } from 'react';
import { api } from '../api';
import { useUser } from '../auth';
import { Header, useLoad } from '../ui';

interface Action { id: string; label: string; result?: string; done?: boolean }
interface Message { role: 'user' | 'assistant'; content: string; actions?: Action[]; failed?: boolean }

export default function Assistant() {
  const { isHr } = useUser();
  const status = useLoad<{ enabled: boolean }>('ai/status');
  const [messages, setMessages] = useState<Message[]>([]);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const end = useRef<HTMLDivElement>(null);
  useEffect(() => { end.current?.scrollIntoView({ behavior: 'smooth' }); }, [messages, busy]);

  const send = async (content: string) => {
    if (!content.trim() || busy) return;
    const next: Message[] = [...messages, { role: 'user', content }];
    setMessages(next);
    setText('');
    setBusy(true);
    try {
      // Only recent successful turns are sent, and the history must start with a user turn.
      const history = next.filter((m) => !m.failed && m.content).slice(-20);
      while (history[0]?.role !== 'user') history.shift();
      const res = await api.post<{ reply: string; actions: Action[] }>('ai/chat', { messages: history.map(({ role, content }) => ({ role, content })) });
      setMessages([...next, { role: 'assistant', content: res.reply || 'Please review the action below.', actions: res.actions }]);
    } catch (e) {
      setMessages([...next, { role: 'assistant', content: (e as Error).message, failed: true }]);
    } finally {
      setBusy(false);
    }
  };

  const confirm = async (action: Action) => {
    const update = (patch: Partial<Action>) => setMessages((all) => all.map((m) => ({ ...m, actions: m.actions?.map((a) => (a.id === action.id ? { ...a, ...patch } : a)) })));
    update({ done: true, result: 'Working…' });
    try {
      update({ result: (await api.post<{ message: string }>(`ai/actions/${action.id}/confirm`)).message });
    } catch (e) {
      update({ result: (e as Error).message });
    }
  };

  const suggestions = isHr
    ? ['এই মাসের attendance summary দাও', 'Pending leave request গুলো দেখাও', 'Department অনুযায়ী salary cost কত?', 'এই মাসের payroll generate করো']
    : ['আমার leave balance কত?', 'আগামী রবিবার casual leave apply করো', 'আমার এই মাসের attendance দেখাও'];

  return (
    <>
      <Header title="AI assistant" />
      {status.data?.enabled === false && <div className="notice error">AI is off. Add ANTHROPIC_API_KEY to the backend .env file to turn it on.</div>}
      <div className="card chat">
        <div className="messages" aria-live="polite">
          {messages.length === 0 && (
            <div className="suggestions">
              <p className="muted">Ask in Bangla or English. Changes happen only after you press Confirm.</p>
              {suggestions.map((s) => <button key={s} className="ghost" onClick={() => send(s)}>{s}</button>)}
            </div>
          )}
          {messages.map((m, i) => (
            <div key={i} className={`bubble ${m.role}`}>
              <p className="pre">{m.content}</p>
              {m.actions?.map((a) => (
                <div key={a.id} className="proposal">
                  <span>{a.label}</span>
                  {a.done ? <em>{a.result}</em> : <button onClick={() => confirm(a)}>Confirm</button>}
                </div>
              ))}
            </div>
          ))}
          {busy && <div className="bubble assistant muted">Thinking…</div>}
          <div ref={end} />
        </div>
        <form className="toolbar" onSubmit={(e: FormEvent) => { e.preventDefault(); send(text); }}>
          <input className="grow" value={text} onChange={(e) => setText(e.target.value)} placeholder="Type your question…" aria-label="Message" maxLength={8000} />
          <button disabled={busy || !text.trim()}>Send</button>
        </form>
      </div>
    </>
  );
}
