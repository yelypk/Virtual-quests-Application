import { useState } from 'react';
import { BrowserRouter, Link, NavLink, Navigate, Outlet, Route, Routes } from 'react-router-dom';
import { AuthProvider, useAuth } from '../features/auth/AuthContext';
import { AuthPage } from '../features/auth/AuthPage';
import { QuestCatalog } from '../features/quests/QuestCatalog';
import { QuestBuilder } from '../features/quests/QuestBuilder';
import { QuestPage, AttemptPage } from '../features/attempts/QuestPage';
import { ProfilePage } from '../features/profile/ProfilePage';
import { errorMessage } from '../shared/api';

function Layout() {
  const { user, logout } = useAuth();
  const [error, setError] = useState('');
  if (!user) return <Navigate to="/auth" replace />;
  return <><header><div className="shell nav"><Link className="brand" to="/"><span aria-hidden="true">✦</span> Virtual Quests</Link><nav><NavLink to="/" end>Квести</NavLink><NavLink to="/create">Створити</NavLink><NavLink to="/profile">Профіль</NavLink></nav><button className="ghost signout" onClick={() => { setError(''); logout().catch(e => setError(errorMessage(e))); }}>Вийти</button></div></header><main className="shell workspace">{error && <p role="alert" className="error">{error}</p>}<Outlet /></main></>;
}
function AppRoutes() {
  const { loading, error, reload } = useAuth();
  if (loading) return <main className="shell workspace" role="status">Завантаження…</main>;
  if (error) return <main className="shell workspace"><p role="alert" className="error">{error}</p><button onClick={() => void reload()}>Спробувати ще раз</button></main>;
  return <Routes><Route path="/auth" element={<AuthPage />} /><Route element={<Layout />}><Route index element={<QuestCatalog />} /><Route path="/create" element={<QuestBuilder />} /><Route path="/quests/:questId" element={<QuestPage />} /><Route path="/attempts/:attemptId" element={<AttemptPage />} /><Route path="/profile" element={<ProfilePage />} /></Route><Route path="*" element={<Navigate to="/" replace />} /></Routes>;
}
export function App() { return <BrowserRouter><AuthProvider><AppRoutes /></AuthProvider></BrowserRouter>; }
