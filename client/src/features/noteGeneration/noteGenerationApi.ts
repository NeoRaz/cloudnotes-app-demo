import { getRequest, patchRequest, postRequest } from '../../api/api';
import type { NoteGenerationBatch, NoteGenerationDraft } from '../../types';
import type { GenerationDraftFormState } from './types';

export async function loadGenerationBatch(batchId: number): Promise<NoteGenerationBatch | null> {
  const batch = await getRequest(`/note-generation/${batchId}`);
  return batch || null;
}

export async function createGenerationBatch(files: File[]): Promise<NoteGenerationBatch> {
  const formData = new FormData();
  files.forEach((file) => {
    formData.append('documents[]', file);
  });

  const response = await postRequest('/note-generation', formData);
  return response || null;
}

export async function updateGenerationDraft(draftId: number, form: GenerationDraftFormState): Promise<NoteGenerationDraft> {
  const payload = {
    title: form.title,
    description: form.description,
    summary: form.summary,
    topics: form.topics.split('\n').map((item) => item.trim()).filter(Boolean),
    keywords: form.keywords.split('\n').map((item) => item.trim()).filter(Boolean),
    tags: form.tags.split('\n').map((item) => item.trim()).filter(Boolean),
    source_excerpt: form.source_excerpt,
    control_family: form.control_family || null,
    control_code: form.control_code || null,
    confidence: form.confidence ? Number(form.confidence) : null,
    is_selected: form.is_selected,
  };

  const draft = await patchRequest(`/note-generation/drafts/${draftId}`, payload);
  return draft;
}

export async function approveGenerationDraft(draftId: number) {
  return postRequest(`/note-generation/drafts/${draftId}/approve`);
}

export async function rejectGenerationDraft(draftId: number): Promise<NoteGenerationDraft> {
  return postRequest(`/note-generation/drafts/${draftId}/reject`);
}

export async function rejectSelectedGenerationDrafts(batchId: number, draftIds: number[]) {
  return postRequest(`/note-generation/${batchId}/reject-selected`, { draft_ids: draftIds });
}

export async function approveSelectedGenerationDrafts(batchId: number, draftIds: number[]) {
  return postRequest(`/note-generation/${batchId}/approve-selected`, { draft_ids: draftIds });
}
