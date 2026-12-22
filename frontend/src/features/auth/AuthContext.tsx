import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';
import { api, ApiError, errorMessage, json } from '../../shared/api';
import type { Item, User } from '../../shared/types';

interface AuthState {
  user: User | null; loading: boolean; error: string; reload: () => Promise<void>;
  login: (email: string, password: string) => Promise<void>;
  register: (name: string, email: string, password: string) => Promise<void>;
  logout: () => Promise<void>; updateUser: (user: User) => void;
}
const Context = createContext<AuthState | null>(null);
export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  async function reload() {
    setLoading(true); setError('');
    try { setUser((await api<Item<User>>('/me')).data); }
    catch (err) { if (!(err instanceof ApiError && err.status === 401)) setError(errorMessage(err)); setUser(null); }
    finally { setLoading(false); }
  }
  useEffect(() => {
    void reload();
    const expire = () => setUser(null);
    window.addEventListener('session-expired', expire);
    return () => window.removeEventListener('session-expired', expire);
  }, []);
  async function login(email: string, password: string) {
    setUser((await api<Item<User>>('/login', json('POST', { email, password }))).data);
  }
  async function register(name: string, email: string, password: string) {
    setUser((await api<Item<User>>('/register', json('POST', { name, email, password }))).data);
  }
  async function logout() {
    await api('/logout', { method: 'POST' }); setUser(null);
  }
  return <Context.Provider value={{ user, loading, error, reload, login, register, logout, updateUser: setUser }}>{children}</Context.Provider>;
}
export function useAuth() {
  const state = useContext(Context);
  if (!state) throw new Error('AuthProvider missing');
  return state;
}
