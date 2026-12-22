import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, errorMessage, duration } from '../../shared/api';
import type { Page, Quest } from '../../shared/types';

export function QuestCard({ quest }: { quest: Quest }) {
  return <Link className="quest-card panel" to={'/quests/' + quest.id}>
    <div className="card-head"><span className="quest-symbol" aria-hidden="true">✦</span><span className="rating">★ {quest.rating ?? '—'}</span></div>
    <h2>{quest.title}</h2><p>{quest.description}</p>
    <div className="muted">Автор: {quest.author}</div>
    <div className="meta"><span>{quest.task_count} завд.</span><span>{duration(quest.time_limit_seconds)}</span><span className="card-arrow" aria-hidden="true">→</span></div>
  </Link>;
}
export function QuestCatalog() {
  const [quests, setQuests] = useState<Quest[]>([]);
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [sort, setSort] = useState('rating');
  const [page, setPage] = useState(1);
  const [last, setLast] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  useEffect(() => {
    const controller = new AbortController(); setLoading(true); setError('');
    api<Page<Quest>>('/quests?' + new URLSearchParams({ search: query, sort, page: String(page) }), { signal: controller.signal })
      .then(result => { setQuests(result.data); setLast(result.meta?.last_page ?? 1); })
      .catch(err => { if (!controller.signal.aborted) setError(errorMessage(err)); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [query, sort, page]);
  function submit(e: FormEvent) { e.preventDefault(); setPage(1); setQuery(search); }
  return <>
    <section className="hero"><div><p className="kicker">Мандрівка починається тут</p><h1>Знайди свій квест</h1><p>Обирай завдання спільноти та перевіряй свої знання.</p></div><Link className="button" to="/create">+ Створити квест</Link></section>
    <form className="filters" onSubmit={submit}>
      <label className="grow">Пошук<input value={search} onChange={e => setSearch(e.target.value)} placeholder="Назва квесту" /></label><button>Знайти</button>
      <label>Сортування<select value={sort} onChange={e => { setPage(1); setSort(e.target.value); }}><option value="rating">Найкращі</option><option value="rating_asc">Найнижчий рейтинг</option><option value="newest">Нові</option><option value="title">За назвою</option></select></label>
    </form>
    {loading ? <p role="status">Завантаження…</p> : error ? <p role="alert" className="error">{error}</p> : quests.length ? <div className="quest-grid">{quests.map(q => <QuestCard quest={q} key={q.id} />)}</div> : <section className="panel empty"><h2>Квестів поки немає</h2><p>Змініть пошук або створіть власний квест.</p><Link className="button" to="/create">Створити квест</Link></section>}
    {last > 1 && <div className="pagination"><button disabled={page <= 1 || loading} onClick={() => setPage(p => p - 1)}>Назад</button><span>{page} / {last}</span><button disabled={page >= last || loading} onClick={() => setPage(p => p + 1)}>Далі</button></div>}
  </>;
}
