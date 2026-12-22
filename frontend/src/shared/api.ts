export class ApiError extends Error {
  constructor(public status: number, message: string, public errors: Record<string, string[]> = {}) {
    super(message);
  }
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const method = (init.method || 'GET').toUpperCase();
  const headers = new Headers(init.headers);
  headers.set('Accept', 'application/json');
  if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
    // Fetch the current synchronizer token; do not persist it or retry writes automatically.
    const csrf = await fetch('/api/v1/csrf', {
      credentials: 'same-origin', cache: 'no-store', redirect: 'error',
      headers: { Accept: 'application/json' },
    });
    if (!csrf.ok) throw new ApiError(csrf.status, 'Не вдалося перевірити сесію.');
    const payload: unknown = await csrf.json().catch(() => null);
    if (!payload || typeof payload !== 'object' || !('token' in payload)
      || typeof payload.token !== 'string' || !payload.token) {
      throw new ApiError(419, 'Не вдалося отримати токен захисту. Спробуйте ще раз.');
    }
    headers.set('X-CSRF-TOKEN', payload.token);
  }
  if (typeof init.body === 'string') headers.set('Content-Type', 'application/json');
  const response = await fetch('/api/v1' + path, { ...init, headers, credentials: 'same-origin', cache: 'no-store', redirect: 'error' });
  if (response.status === 204) return undefined as T;
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    if (response.status === 419) {
      throw new ApiError(419, 'Токен захисту застарів. Повторіть дію.');
    }
    if (response.status === 413) {
      throw new ApiError(413, 'Розмір запиту перевищує дозволений ліміт.');
    }
    if (response.status === 429) {
      const seconds = Number(response.headers.get('Retry-After'));
      const message = Number.isFinite(seconds) && seconds > 0
        ? `Забагато спроб. Спробуйте ще раз через ${Math.ceil(seconds)} с.`
        : 'Забагато спроб. Спробуйте трохи пізніше.';
      throw new ApiError(429, message);
    }
    if (response.status === 401 && path !== '/me') window.dispatchEvent(new Event('session-expired'));
    const errors = payload.errors || {};
    const message = Object.values(errors).flat().join(' ') || payload.message || 'Помилка запиту.';
    throw new ApiError(response.status, message, errors);
  }
  return payload as T;
}
export function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : 'Виникла невідома помилка.';
}
export function json(method: string, data: unknown): RequestInit {
  return { method, body: JSON.stringify(data) };
}
export function duration(seconds: number) {
  const total = Math.max(0, Math.ceil(seconds));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor(total / 60) % 60;
  return [hours ? String(hours).padStart(2, '0') : null, String(minutes).padStart(2, '0'), String(total % 60).padStart(2, '0')].filter(Boolean).join(':');
}
