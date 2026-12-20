import { request, requestBlob, uploadWithProgress } from './client';
import { qs } from './admin';
import type { MediaFileItem, MediaFolderItem, MediaListing, MediaScope } from '../types/media';

export const mediaApi = {
  list: (scope: MediaScope, folderId: number | null, search = '', type: 'all' | 'image' | 'pdf' = 'all') =>
    request<MediaListing>('/media' + qs({ scope, folder_id: folderId ?? '', search, type })),
  createFolder: (scope: MediaScope, name: string, parentId: number | null) =>
    request<MediaFolderItem>('/media/folders', { method: 'POST', body: { scope, name, parent_id: parentId } }),
  renameFolder: (id: number, name: string) => request<MediaFolderItem>(`/media/folders/${id}`, { method: 'PATCH', body: { name } }),
  deleteFolder: (id: number) => request<null>(`/media/folders/${id}`, { method: 'DELETE' }),
  /** accept = the calling field's kinds: 'image' makes the server refuse anything but JPG / PNG / WEBP (by content). */
  upload: (scope: MediaScope, folderId: number | null, file: File, onProgress: (pct: number) => void, accept?: 'image' | 'any') => {
    const f = new FormData();
    f.append('scope', scope);
    if (folderId) f.append('folder_id', String(folderId));
    if (accept) f.append('accept', accept);
    f.append('file', file);
    return uploadWithProgress<MediaFileItem>('/media/files', f, onProgress);
  },
  renameFile: (id: number, name: string) => request<MediaFileItem>(`/media/files/${id}`, { method: 'PATCH', body: { name } }),
  deleteFile: (id: number) => request<null>(`/media/files/${id}`, { method: 'DELETE' }),
  raw: (id: number) => requestBlob(`/media/files/${id}/raw`),
};
