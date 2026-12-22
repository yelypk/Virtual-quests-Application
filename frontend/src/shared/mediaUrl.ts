// Only accept canonical, server-issued private media URLs. Browser URL
// normalization must not turn untrusted input into an arbitrary fetch.
export function taskMediaUrl(value: unknown, taskId: number): string | null {
  if (!Number.isSafeInteger(taskId) || taskId < 1) return null;
  return value === `/api/v1/tasks/${taskId}/media` ? value : null;
}

export function avatarMediaUrl(value: unknown): string | null {
  if (typeof value !== 'string') return null;
  const match = /^\/api\/v1\/me\/avatar(?:\?v=[0-9]{1,18})?$/.exec(value);
  return match?.[0] === value ? value : null;
}
