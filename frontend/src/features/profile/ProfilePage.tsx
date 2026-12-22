import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../auth/AuthContext';
import { QuestCard } from '../quests/QuestCatalog';
import { api, errorMessage } from '../../shared/api';
import { avatarMediaUrl } from '../../shared/mediaUrl';
import { checkMedia, IMAGE_TYPES } from '../../shared/media';
import type { HistoryItem, Item, Page, Quest, User } from '../../shared/types';

export function ProfilePage() {
  const { user, updateUser } = useAuth();
  const avatarUrl = avatarMediaUrl(user?.avatar_url);
  const [history, setHistory] = useState<HistoryItem[]>([]);
  const [authored, setAuthored] = useState<Quest[]>([]);
  const [page, setPage] = useState(1);
  const [ownPage, setOwnPage] = useState(1);
  const [last, setLast] = useState(1);
  const [ownLast, setOwnLast] = useState(1);
  const [name, setName] = useState(user?.name ?? '');
  const [error, setError] = useState('');
  const [loadError, setLoadError] = useState('');
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState(false);
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    const c = new AbortController(); setLoading(true); setLoadError('');
    Promise.all([api<Page<HistoryItem>>('/me/attempts?page=' + page, { signal: c.signal }), api<Page<Quest>>('/quests?mine=1&sort=newest&page=' + ownPage, { signal: c.signal })])
      .then(([h, q]) => { setHistory(h.data); setLast(h.last_page ?? 1); setAuthored(q.data); setOwnLast(q.meta?.last_page ?? 1); })
      .catch(err => { if (!c.signal.aborted) setLoadError(errorMessage(err)); })
      .finally(() => { if (!c.signal.aborted) setLoading(false); });
    return () => c.abort();
  }, [page, ownPage]);
  async function save(e: FormEvent<HTMLFormElement>) {
    e.preventDefault(); setBusy(true); setError(''); setSaved(false);
    const data = new FormData(e.currentTarget);
    const avatar = data.get('avatar');
    if (avatar instanceof File && !avatar.size) data.delete('avatar');
    try { if (avatar instanceof File && avatar.name) checkMedia(avatar, 'avatar'); updateUser((await api<Item<User>>('/me', { method: 'POST', body: data })).data); setSaved(true); }
    catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
  }
  return <><h1>Мій профіль</h1><section className="panel profile-panel"><div className="avatar">{avatarUrl ? <img src={avatarUrl} alt="Ваш аватар" /> : user?.name[0]?.toUpperCase()}</div><form className="form-stack grow" onSubmit={save}>
    <label>Ім’я<input name="name" value={name} onChange={e => setName(e.target.value)} required minLength={3} maxLength={50} /></label><p className="muted">{user?.email}</p><label>Аватар<input type="file" name="avatar" accept={IMAGE_TYPES} /><span className="muted">JPEG, PNG, WebP · до 4 МіБ · до 2048 × 2048</span></label><button disabled={busy}>{busy ? 'Зберігаємо…' : 'Зберегти профіль'}</button>{saved && <p className="success" role="status">Профіль збережено.</p>}{error && <p className="error" role="alert">{error}</p>}</form></section>
    {loading ? <p>Завантаження…</p> : loadError ? <p className="error" role="alert">{loadError}</p> : <><section className="panel"><h2>Мої проходження</h2>{history.length ? history.map(item => <Link className="result-row" to={'/attempts/' + item.id} key={item.id}><div><strong>{item.title}</strong><p className="muted">{item.finished_at ? new Date(item.finished_at).toLocaleDateString('uk-UA') : 'Триває'}</p></div><strong>{item.finished_at ? item.score + ' / 10' : 'Продовжити →'}</strong></Link>) : <p className="muted">Ви ще не проходили квести.</p>}{last > 1 && <div className="pagination"><button disabled={page <= 1} onClick={() => setPage(p => p - 1)}>Назад</button><span>{page} / {last}</span><button disabled={page >= last} onClick={() => setPage(p => p + 1)}>Далі</button></div>}</section><div className="section-head"><h2>Мої квести</h2><Link className="button" to="/create">Створити</Link></div>{authored.length ? <div className="quest-grid">{authored.map(q => <QuestCard key={q.id} quest={q} />)}</div> : <p className="muted">Ви ще не створили квестів.</p>}{ownLast > 1 && <div className="pagination"><button disabled={ownPage <= 1} onClick={() => setOwnPage(p => p - 1)}>Назад</button><span>{ownPage} / {ownLast}</span><button disabled={ownPage >= ownLast} onClick={() => setOwnPage(p => p + 1)}>Далі</button></div>}</>}
  </>;
}
