import type { Note, Selection } from '../../types';

export interface NoteFormState {
  title: string;
  description: string;
  statusId: number;
  dueDate: string;
  isPinned: boolean;
  attachment: File | null;
  deleteAttachment: boolean;
}

export interface NotesDirectory {
  notes: Note[];
  statuses: Selection[];
}
