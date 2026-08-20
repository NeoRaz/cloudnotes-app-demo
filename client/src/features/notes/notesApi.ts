import { getRequest, postRequest, getFileRequest } from '../../api/api';
import type { Note, NoteGraph } from '../../types';
import type { NoteFormState, NotesDirectory } from './types';

export async function loadUserNotes(): Promise<Note[]> {
  const notes = await getRequest('/note/all-user-notes');
  return notes || [];
}

export async function loadEditorSelections(): Promise<Pick<NotesDirectory, 'statuses'>> {
  const statuses = await getRequest('/utility/all-statuses');

  return {
    statuses: statuses || [],
  };
}

export async function loadNoteDetail(noteId: number): Promise<Note | null> {
  const note = await getRequest(`/note/detail/${noteId}`);
  return note || null;
}

export async function loadNoteGraph(noteId: number): Promise<NoteGraph | null> {
  const graph = await getRequest(`/note/graph/${noteId}`);
  return graph || null;
}

export async function pinNoteRelationship(sourceId: number, targetId: number) {
  return postRequest(`/note/relationship/${sourceId}/${targetId}/pin`);
}

export async function unpinNoteRelationship(sourceId: number, targetId: number) {
  return postRequest(`/note/relationship/${sourceId}/${targetId}/unpin`);
}

export function buildNoteFormData(form: NoteFormState): FormData {
  const formData = new FormData();
  formData.append('title', form.title);
  formData.append('description', form.description);
  formData.append('status_id', String(form.statusId));
  formData.append('is_pinned', form.isPinned ? '1' : '0');

  if (form.dueDate) {
    formData.append('due_date', form.dueDate);
  }

  if (form.attachment) {
    formData.append('attachment', form.attachment);
  }

  if (form.deleteAttachment) {
    formData.append('delete_attachment', '1');
  }

  return formData;
}

export async function createNote(form: NoteFormState) {
  return postRequest('/note/create', buildNoteFormData(form));
}

export async function updateNote(noteId: number, form: NoteFormState) {
  return postRequest(`/note/update/${noteId}`, buildNoteFormData(form));
}

export async function deleteNote(noteId: number) {
  return postRequest(`/note/delete/${noteId}`);
}

export async function downloadNoteAttachment(noteId: number, filename: string) {
  return getFileRequest(`note/download/${noteId}`, {}, filename);
}
