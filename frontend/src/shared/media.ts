// Client hints only. The backend validates actual bytes, dimensions and quotas.
const mib = 1024 * 1024;
export const IMAGE_TYPES = 'image/jpeg,image/png,image/webp';
export const MEDIA_TYPES = IMAGE_TYPES + ',video/mp4,video/webm';
export const MAX_QUEST_MEDIA_BYTES = 40 * mib;

export function checkMedia(file: File, kind: 'avatar' | 'image' | 'task'): void {
  const image = IMAGE_TYPES.split(',').includes(file.type);
  const video = ['video/mp4', 'video/webm'].includes(file.type);
  if (!image && !(kind === 'task' && video)) throw new Error('Оберіть дозволений формат медіафайлу.');
  const max = kind === 'avatar' ? 4 : image ? 8 : 20;
  if (!file.size || file.size > max * mib) throw new Error(`Медіафайл має бути непорожнім і не перевищувати ${max} МіБ.`);
}
