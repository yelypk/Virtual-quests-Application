import { useEffect, useState, type FormEvent, type MouseEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api, ApiError, duration, errorMessage, json } from '../../shared/api';
import { taskMediaUrl } from '../../shared/mediaUrl';
import type { AnswerValue, Attempt, Item, Point, Quest, Task } from '../../shared/types';

function pretty(value: AnswerValue | null): string {
  if (typeof value === 'boolean') return value ? 'Так' : 'Ні';
  if (value && typeof value === 'object') return 'Точка на зображенні';
  return value ?? 'Без відповіді';
}
function TaskInput({ task, value, setValue, disabled }: { task: Task; value: AnswerValue | null; setValue: (v: AnswerValue) => void; disabled: boolean }) {
  function selectPoint(event: MouseEvent<HTMLImageElement>) {
    if (disabled || task.answer_type !== 'image_point') return;
    const r = event.currentTarget.getBoundingClientRect();
    setValue({ x: (event.clientX - r.left) / r.width, y: (event.clientY - r.top) / r.height });
  }
  const point = value && typeof value === 'object' ? value as Point : null;
  const mediaUrl = taskMediaUrl(task.media_url, task.id);
  return <>
    {!mediaUrl && task.media_type?.startsWith('video/') && <p className="error" role="status">Відео недоступне: автору потрібно повторно завантажити його.</p>}
    {mediaUrl && (task.media_type?.startsWith('video/') ? <video className="task-media" src={mediaUrl} controls /> : <div className={'task-image ' + (task.answer_type === 'image_point' ? 'clickable' : '')}>
      <img className="task-media" src={mediaUrl} alt="Ілюстрація завдання" onClick={selectPoint} />
      {point && <span className="point" style={{ left: point.x * 100 + '%', top: point.y * 100 + '%' }} />}
    </div>)}
    {task.answer_type === 'choice' && <fieldset className="answers" disabled={disabled}><legend>Виберіть відповідь</legend>{task.options?.map(o => <label className={value === o ? 'answer selected' : 'answer'} key={o}><input type="radio" name="answer" checked={value === o} onChange={() => setValue(o)} />{o}</label>)}</fieldset>}
    {task.answer_type === 'boolean' && <fieldset className="answers" disabled={disabled}><legend>Виберіть відповідь</legend>{[true, false].map(v => <label className={value === v ? 'answer selected' : 'answer'} key={String(v)}><input type="radio" name="answer" checked={value === v} onChange={() => setValue(v)} />{v ? 'Так' : 'Ні'}</label>)}</fieldset>}
    {task.answer_type === 'text' && <label>Ваша відповідь<input disabled={disabled} maxLength={1000} value={typeof value === 'string' ? value : ''} onChange={e => setValue(e.target.value)} /></label>}
    {task.answer_type === 'image_point' && <><p className="muted">Натисніть на потрібне місце на зображенні або введіть координати (0–100%).</p><div className="option-row"><label>X (%)<input type="number" min={0} max={100} step="any" disabled={disabled} value={point ? Number((point.x * 100).toFixed(2)) : ''} onChange={e => setValue({ x: Math.max(0, Math.min(100, Number(e.target.value))) / 100, y: point?.y ?? 0 })} /></label><label>Y (%)<input type="number" min={0} max={100} step="any" disabled={disabled} value={point ? Number((point.y * 100).toFixed(2)) : ''} onChange={e => setValue({ x: point?.x ?? 0, y: Math.max(0, Math.min(100, Number(e.target.value))) / 100 })} /></label></div></>}
  </>;
}
function Results({ attempt, onChange }: { attempt: Attempt; onChange: (attempt: Attempt) => void }) {
  const [rating, setRating] = useState(attempt.rating ?? 5);
  const [review, setReview] = useState(attempt.review ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function rate(e: FormEvent) {
    e.preventDefault(); setBusy(true); setError('');
    try { onChange((await api<Item<Attempt>>('/attempts/' + attempt.id + '/review', json('PUT', { rating, review }))).data); }
    catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
  }
  return <>
    <section className="panel result-panel"><p className="kicker">Квест завершено</p><h1>{attempt.score?.toFixed(2) ?? '0'} / 10</h1><p>{attempt.tasks.filter(t => t.is_correct).length} правильних відповідей із {attempt.tasks.length}</p></section>
    <section className="panel form-stack"><h2>Результати завдань</h2>{attempt.tasks.map(t => <div className="result-row" key={t.id}><div><strong>{t.position}. {t.title}</strong><p>{pretty(t.answer)}</p>{t.solution && 'value' in t.solution && <p className="muted">Правильна відповідь: {pretty(t.solution.value)}</p>}</div><span className={t.is_correct ? 'success' : 'muted'}>{t.is_correct ? '✓ Правильно' : t.answered ? 'Неправильно' : 'Пропущено'}</span></div>)}</section>
    <form onSubmit={rate} className="panel form-stack"><h2>Оцініть квест</h2><div className="stars" role="group" aria-label="Оцінка від 1 до 5">{[1,2,3,4,5].map(n => <button type="button" className={'star ' + (n <= rating ? 'filled' : '')} onClick={() => setRating(n)} key={n} aria-label={n + ' зірок'} aria-pressed={n === rating}>★</button>)}</div><label>Відгук<textarea value={review} maxLength={1000} onChange={e => setReview(e.target.value)} /></label>{error && <p className="error" role="alert">{error}</p>}<button disabled={busy}>{busy ? 'Зберігаємо…' : attempt.rating ? 'Оновити оцінку' : 'Залишити оцінку'}</button>{attempt.rating !== null && <p className="success" role="status">Збережена оцінка: {attempt.rating} / 5</p>}</form>
    <Link className="button secondary" to="/">До інших квестів</Link>
  </>;
}
function AttemptPlayer({ attempt, onChange }: { attempt: Attempt; onChange: (attempt: Attempt) => void }) {
  const [index, setIndex] = useState(() => Math.max(0, attempt.tasks.findIndex(t => !t.answered)));
  const task = attempt.tasks[index];
  const [value, setValue] = useState<AnswerValue | null>(task?.answer ?? null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [finishConfirm, setFinishConfirm] = useState(false);
  const [seconds, setSeconds] = useState<number | null>(null);
  const [syncError, setSyncError] = useState(false);
  useEffect(() => {
    const receivedAt = Date.now();
    const remaining = Date.parse(attempt.expires_at) - Date.parse(attempt.server_time);
    function tick() { setSeconds(Math.max(0, Math.ceil((remaining - (Date.now() - receivedAt)) / 1000))); }
    tick(); const timer = window.setInterval(tick, 250); return () => window.clearInterval(timer);
  }, [attempt]);
  useEffect(() => { setValue(task?.answer ?? null); }, [task?.id]);
  useEffect(() => {
    if (seconds !== 0 || busy || syncError || attempt.finished_at) return;
    let cancelled = false;
    api<Item<Attempt>>('/attempts/' + attempt.id).then(result => { if (!cancelled) onChange(result.data); }).catch(err => { if (!cancelled) { setError(errorMessage(err)); setSyncError(true); } });
    return () => { cancelled = true; };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [seconds, busy, syncError, attempt.id, attempt.finished_at]);
  if (attempt.finished_at) return <Results attempt={attempt} onChange={onChange} />;
  if (!task) return <p role="alert">Немає завдань.</p>;
  const answered = attempt.tasks.filter(t => t.answered).length;
  function changeTask(next: number) { setIndex(next); setValue(attempt.tasks[next].answer); setError(''); setFinishConfirm(false); }
  async function save(event: FormEvent) {
    event.preventDefault(); if (value === null || (typeof value === 'string' && !value.trim())) return;
    setBusy(true); setError('');
    try {
      const result = (await api<Item<Attempt>>('/attempts/' + attempt.id + '/answers/' + task.id, json('PUT', { value }))).data;
      onChange(result);
      if (index < result.tasks.length - 1) { setIndex(index + 1); setValue(result.tasks[index + 1].answer); }
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) {
        try { onChange((await api<Item<Attempt>>('/attempts/' + attempt.id)).data); } catch (syncErr) { setError(errorMessage(syncErr)); }
      } else setError(errorMessage(err));
    } finally { setBusy(false); }
  }
  async function finish() {
    setBusy(true); setError('');
    try { onChange((await api<Item<Attempt>>('/attempts/' + attempt.id + '/finish', { method: 'POST' })).data); }
    catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
  }
  return <>
    <section className="panel progress-panel"><div><span className="muted">Прогрес</span><h2>{answered} / {attempt.tasks.length}</h2></div><div className="timer"><span className="muted">Залишилось</span><strong>{duration(seconds ?? 0)}</strong></div><progress max={attempt.tasks.length} value={answered} /><nav className="task-nav" aria-label="Завдання">{attempt.tasks.map((t,i) => <button type="button" disabled={busy} className={(i === index ? 'active ' : '') + (t.answered ? 'done' : '')} aria-current={i === index ? 'step' : undefined} onClick={() => changeTask(i)} key={t.id}>{i+1}</button>)}</nav></section>
    <form onSubmit={save} className="panel form-stack"><p className="kicker">Завдання {task.position}</p><h2>{task.title}</h2><p>{task.question}</p><TaskInput task={task} value={value} setValue={setValue} disabled={busy || (seconds ?? 0) === 0} /><button disabled={busy || value === null || (seconds ?? 0) === 0 || (typeof value === 'string' && !value.trim())}>Зберегти відповідь{index < attempt.tasks.length - 1 ? ' і далі' : ''}</button></form>
    {error && <p role="alert" className="error">{error}</p>}{syncError && <button onClick={() => { setSyncError(false); setError(''); }}>Перевірити стан квесту</button>}
    <div className="section-head"><button disabled={busy} className="secondary" onClick={() => setFinishConfirm(true)}>Завершити квест</button>{finishConfirm && <div><p>Завершити? Незбережені відповіді не врахуються.</p><button disabled={busy} onClick={finish}>Підтвердити</button> <button className="ghost" onClick={() => setFinishConfirm(false)}>Скасувати</button></div>}</div>
  </>;
}
export function QuestPage() {
  const { questId } = useParams();
  const navigate = useNavigate();
  const [quest, setQuest] = useState<Quest | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    const c = new AbortController(); setQuest(null); setError('');
    api<Item<Quest>>('/quests/' + questId, { signal: c.signal }).then(r => setQuest(r.data)).catch(err => { if (!c.signal.aborted) setError(errorMessage(err)); });
    return () => c.abort();
  }, [questId]);
  async function start() {
    setBusy(true); setError('');
    try { const response = await api<Item<Attempt>>('/quests/' + questId + '/attempt', { method: 'POST' }); navigate('/attempts/' + response.data.id); }
    catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
  }
  return <><Link to="/" className="back-link">← До квестів</Link>{error && <p className="error" role="alert">{error}</p>}{quest ? <section className="panel quest-preview"><p className="kicker">{quest.author}</p><h1>{quest.title}</h1><p>{quest.description}</p><div className="meta"><span>{quest.task_count} завдань</span><span>Час: {duration(quest.time_limit_seconds)}</span><span>★ {quest.rating ?? '—'}</span></div><button disabled={busy} onClick={start}>{busy ? 'Зачекайте…' : 'Розпочати / продовжити'}</button><p className="muted">Після старту час обмежений. Повторне відкриття продовжує ту саму спробу.</p></section> : !error && <p>Завантаження…</p>}</>;
}
export function AttemptPage() {
  const { attemptId } = useParams();
  const [attempt, setAttempt] = useState<Attempt | null>(null);
  const [error, setError] = useState('');
  useEffect(() => {
    const c = new AbortController(); setAttempt(null); setError('');
    api<Item<Attempt>>('/attempts/' + attemptId, { signal: c.signal }).then(r => setAttempt(r.data)).catch(err => { if (!c.signal.aborted) setError(errorMessage(err)); });
    return () => c.abort();
  }, [attemptId]);
  return <><Link className="back-link" to="/">← До квестів</Link>{error ? <p className="error" role="alert">{error}</p> : attempt ? <AttemptPlayer key={attempt.id} attempt={attempt} onChange={setAttempt} /> : <p>Завантаження…</p>}</>;
}
