import { useEffect, useState, type FormEvent, type PointerEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, errorMessage } from '../../shared/api';
import { checkMedia, IMAGE_TYPES, MEDIA_TYPES, MAX_QUEST_MEDIA_BYTES } from '../../shared/media';
import type { AnswerType, Item, Point, Quest, Region, TaskDraft } from '../../shared/types';

function newTask(): TaskDraft {
  return { key: crypto.randomUUID(), title: '', question: '', answer_type: 'choice', options: ['', ''], value: '', region: null, media: null };
}
function normalized(e: PointerEvent<HTMLElement>): Point {
  const r = e.currentTarget.getBoundingClientRect();
  return { x: Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)), y: Math.min(1, Math.max(0, (e.clientY - r.top) / r.height)) };
}
function RegionPicker({ file, region, onChange }: { file: File; region: Region | null; onChange: (r: Region | null) => void }) {
  const [url, setUrl] = useState('');
  const [start, setStart] = useState<Point | null>(null);
  useEffect(() => { const path = URL.createObjectURL(file); setUrl(path); return () => URL.revokeObjectURL(path); }, [file]);
  const update = (a: Point, b: Point) => onChange({ x1: Math.min(a.x, b.x), y1: Math.min(a.y, b.y), x2: Math.max(a.x, b.x), y2: Math.max(a.y, b.y) });
  return <div><p className="muted">Виділіть правильну область на зображенні.</p><div className="image-picker" onPointerDown={e => { const p = normalized(e); setStart(p); update(p, p); e.currentTarget.setPointerCapture(e.pointerId); }} onPointerMove={e => { if (start) update(start, normalized(e)); }} onPointerUp={e => { if (start) update(start, normalized(e)); setStart(null); }} onPointerCancel={() => setStart(null)}>
    {url && <img src={url} alt="Зображення завдання" draggable={false} />}
    {region && <span className="region" style={{ left: region.x1 * 100 + '%', top: region.y1 * 100 + '%', width: (region.x2 - region.x1) * 100 + '%', height: (region.y2 - region.y1) * 100 + '%' }} />}
  </div></div>;
}
function TaskEditor({ task, index, onChange, onRemove, removable }: { task: TaskDraft; index: number; onChange: (next: TaskDraft) => void; onRemove: () => void; removable: boolean }) {
  const [mediaError, setMediaError] = useState('');
  function patch(fields: Partial<TaskDraft>) { onChange({ ...task, ...fields }); }
  return <section className="panel form-stack">
    <div className="section-head"><h2>Завдання {index + 1}</h2><button type="button" className="ghost danger" disabled={!removable} onClick={onRemove}>Видалити</button></div>
    <label>Назва<input required maxLength={120} value={task.title} onChange={e => patch({ title: e.target.value })} /></label>
    <label>Запитання<textarea required maxLength={2000} value={task.question} onChange={e => patch({ question: e.target.value })} /></label>
    <label>Тип відповіді<select value={task.answer_type} onChange={e => { const type = e.target.value as AnswerType; setMediaError(''); patch({ answer_type: type, value: type === 'boolean' ? true : '', region: null, media: null }); }}>
      <option value="choice">Вибір відповіді</option><option value="text">Вільна відповідь</option><option value="boolean">Так / Ні</option><option value="image_point">Пошук на зображенні</option>
    </select></label>
    <label>Медіафайл {task.answer_type === 'image_point' ? '(обов’язково зображення)' : '(необов’язково)'}
      <input key={task.answer_type} type="file" accept={task.answer_type === 'image_point' ? IMAGE_TYPES : MEDIA_TYPES} onChange={e => {
        setMediaError('');
        const file = e.target.files?.[0] ?? null;
        try {
          if (file) checkMedia(file, task.answer_type === 'image_point' ? 'image' : 'task');
          patch({ media: file, region: null });
        } catch (err) {
          e.target.value = '';
          setMediaError(errorMessage(err));
          patch({ media: null, region: null });
        }
      }} />
      <span className="muted">Зображення до 8 МіБ, 4096 × 4096 (до 12 Мп); одне відео на квест до 20 МіБ і 30 с. Разом до 40 МіБ на квест.</span>
    </label>
    {mediaError && <p className="error" role="alert">{mediaError}</p>}
    {task.media && <div className="muted">{task.media.name} <button type="button" className="ghost" onClick={() => patch({ media: null, region: null })}>Прибрати</button></div>}
    {task.answer_type === 'choice' && <fieldset><legend>Варіанти — виберіть правильний</legend>{task.options.map((option, i) => <div key={i} className="option-row">
      <input aria-label={'Правильний варіант ' + (i + 1)} type="radio" name={'correct-' + task.key} checked={task.value === String(i)} onChange={() => patch({ value: String(i) })} required />
      <input aria-label={'Варіант ' + (i + 1)} value={option} required maxLength={250} onChange={e => patch({ options: task.options.map((o, j) => i === j ? e.target.value : o) })} />
      <button type="button" className="ghost" disabled={task.options.length <= 2} onClick={() => patch({ options: task.options.filter((_, j) => i !== j), value: '' })}>×</button>
    </div>)}<button type="button" className="ghost" disabled={task.options.length >= 6} onClick={() => patch({ options: [...task.options, ''] })}>+ Додати варіант</button></fieldset>}
    {task.answer_type === 'text' && <label>Правильна відповідь<input required maxLength={1000} value={String(task.value)} onChange={e => patch({ value: e.target.value })} /></label>}
    {task.answer_type === 'boolean' && <label>Правильна відповідь<select value={String(task.value)} onChange={e => patch({ value: e.target.value === 'true' })}><option value="true">Так</option><option value="false">Ні</option></select></label>}
    {task.answer_type === 'image_point' && task.media?.type.startsWith('image/') && <RegionPicker file={task.media} region={task.region} onChange={region => patch({ region })} />}
  </section>;
}
export function QuestBuilder() {
  const navigate = useNavigate();
  const [tasks, setTasks] = useState<TaskDraft[]>([newTask()]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault(); setError(''); setBusy(true);
    try {
      const form = new FormData(e.currentTarget);
      const body = new FormData();
      ['title', 'description', 'time_limit_seconds'].forEach(k => body.append(k, String(form.get(k))));
      const total = tasks.reduce((sum, task) => sum + (task.media?.size ?? 0), 0);
      if (total > MAX_QUEST_MEDIA_BYTES) throw new Error('Загальний розмір медіа перевищує 40 МіБ.');
      if (tasks.filter(task => task.media?.type.startsWith('video/')).length > 1) throw new Error('Дозволено лише одне відео на квест.');
      for (const [i, task] of tasks.entries()) {
        const prefix = 'tasks[' + i + ']';
        body.append(prefix + '[title]', task.title); body.append(prefix + '[question]', task.question);
        body.append(prefix + '[answer_type]', task.answer_type);
        if (task.media) { checkMedia(task.media, task.answer_type === 'image_point' ? 'image' : 'task'); body.append(prefix + '[media]', task.media); }
        if (task.answer_type === 'choice') {
          const choice = task.value === '' ? -1 : Number(task.value);
          if (!task.options[choice] || new Set(task.options.map(o => o.trim())).size !== task.options.length) throw new Error('Виберіть правильну відповідь та унікальні варіанти.');
          task.options.forEach(o => body.append(prefix + '[options][]', o.trim()));
          body.append(prefix + '[solution][value]', task.options[choice].trim());
        } else if (task.answer_type === 'image_point') {
          if (!task.region || !task.media?.type.startsWith('image/') || task.region.x1 === task.region.x2 || task.region.y1 === task.region.y2) throw new Error('Виділіть область на зображенні.');
          for (const [k, v] of Object.entries(task.region)) body.append(prefix + '[solution][' + k + ']', String(v));
        } else body.append(prefix + '[solution][value]', String(task.value));
      }
      const quest = (await api<Item<Quest>>('/quests', { method: 'POST', body })).data;
      navigate('/quests/' + quest.id);
    } catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
  }
  return <><Link className="back-link" to="/">← До квестів</Link><h1>Створити квест</h1><form className="form-stack" onSubmit={submit}>
    <section className="panel form-stack"><h2>Про квест</h2><label>Назва<input name="title" required maxLength={120} /></label><label>Опис<textarea name="description" required maxLength={3000} rows={4} /></label><label>Час на проходження (секунд)<input type="number" name="time_limit_seconds" required min={10} max={86400} defaultValue={300} /></label></section>
    {tasks.map((task, index) => <TaskEditor task={task} key={task.key} index={index} removable={tasks.length > 1} onChange={next => setTasks(list => list.map(t => t.key === next.key ? next : t))} onRemove={() => setTasks(list => list.filter(t => t.key !== task.key))} />)}
    {error && <p role="alert" className="error">{error}</p>}
    <div className="section-head"><button type="button" className="secondary" disabled={tasks.length >= 30 || busy} onClick={() => setTasks(list => [...list, newTask()])}>+ Додати завдання</button><button disabled={busy}>{busy ? 'Зберігаємо…' : 'Опублікувати квест'}</button></div>
  </form></>;
}
