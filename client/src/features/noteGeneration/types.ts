import type { NoteGenerationBatch, NoteGenerationDraft } from '../../types';

export interface GenerationDraftFormState {
  title: string;
  description: string;
  summary: string;
  topics: string;
  keywords: string;
  tags: string;
  source_excerpt: string;
  control_family: string;
  control_code: string;
  confidence: string;
  is_selected: boolean;
}

export interface NoteGenerationWorkspaceState {
  batch: NoteGenerationBatch | null;
  selectedDraftIds: number[];
  activeDraft: NoteGenerationDraft | null;
}
