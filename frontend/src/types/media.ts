/** Media library (folder picker) — GET /media */
export type MediaScope = 'branch' | 'shared';
export type MediaKind = 'image' | 'pdf';

export interface MediaFolderItem {
  id: number; name: string; parent_id: number | null;
  count: number; files: number; folders: number; thumbs: string[]; path: string | null;
}
export interface MediaFileItem {
  id: number; name: string; url: string | null; kind: MediaKind; mime: string; size: number; folder_id: number | null; created_at: string | null;
}
export interface MediaListing {
  scope: MediaScope;
  folder: { id: number; name: string; parent_id: number | null } | null;
  breadcrumb: { id: number; name: string }[];
  folders: MediaFolderItem[];
  files: MediaFileItem[];
  can: { upload: boolean; manage: boolean };
}
/** What a field receives from the picker. */
export interface MediaPick { id: number; name: string; url: string | null; kind: MediaKind }
