import { useState, type FormEvent } from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from './AuthContext';
import { errorMessage } from '../../shared/api';

export function AuthPage() {
  const { user, login, register } = useAuth();
  const [signup, setSignup] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  if (user) return <Navigate to="/" replace />;
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setBusy(true); setError('');
    const form = new FormData(event.currentTarget);
    try {
      const password = String(form.get('password'));
      const length = Array.from(password).length;
      if (length > 256 || (signup && length < 15)) {
        throw new Error(signup ? 'Пароль має містити від 15 до 256 символів.' : 'Пароль має містити не більше 256 символів.');
      }
      if (signup) await register(String(form.get('name')), String(form.get('email')), password);
      else await login(String(form.get('email')), password);
    } catch (err) { setError(errorMessage(err)); }
    finally { setBusy(false); }
  }
  return <main className="auth-layout">
    <section className="auth-hero"><p className="kicker">VIRTUAL QUESTS</p><h1>Відкрий новий<br />світ завдань.</h1><p>Створюй інтерактивні квести, проходь випробування друзів та відкривай щось нове.</p></section>
    <section className="panel auth-panel">
      <h2>{signup ? 'Створити акаунт' : 'З поверненням!'}</h2>
      <form onSubmit={submit} className="form-stack">
        {signup && <label>Ім’я<input name="name" required minLength={3} maxLength={50} autoComplete="nickname" /></label>}
        <label>Електронна пошта<input name="email" type="email" required autoComplete="email" placeholder="you@example.com" /></label>
        <label>Пароль<input name="password" type="password" required autoComplete={signup ? 'new-password' : 'current-password'} />{signup && <span className="muted">Від 15 до 256 символів</span>}</label>
        {error && <p className="error" role="alert">{error}</p>}
        <button disabled={busy}>{busy ? 'Зачекайте…' : signup ? 'Зареєструватися' : 'Увійти'}</button>
      </form>
      <button className="ghost" disabled={busy} onClick={() => { setSignup(!signup); setError(''); }}>{signup ? 'Вже маєте акаунт? Увійти' : 'Немає акаунта? Зареєструватися'}</button>
    </section>
  </main>;
}
