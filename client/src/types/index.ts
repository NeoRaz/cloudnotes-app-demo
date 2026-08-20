export interface User {
  id?: number;
  first_name: string;
  last_name: string;
  name?: string;
  email: string;
  email_verified_at?: string;
  created_at?: string;
  updated_at?: string;
}

export interface Selection {
  id: number;
  name: string;
  type: string;
}

export interface RelatedNoteSuggestion {
  note_id: number;
  title?: string;
  summary?: string;
  score?: number | null;
  relationship_type?: string;
  explanation?: string;
  shared_topics?: string[];
  shared_keywords?: string[];
  shared_tags?: string[];
  is_pinned?: boolean;
  is_manual?: boolean;
  hop_count?: number;
  via_note_id?: number | null;
  via_note_title?: string | null;
}

export interface NoteInsight {
  id?: number;
  note_id: number;
  user_id?: number;
  note_title?: string;
  control_family?: string | null;
  control_code?: string | null;
  summary?: string;
  topics?: string[];
  keywords?: string[];
  tags?: string[];
  suggested_related_notes?: RelatedNoteSuggestion[];
  note_embedding?: number[];
  source_hash?: string;
  chunk_count?: number;
  created_at?: string;
  updated_at?: string;
}

export interface NoteGraphNode {
  id: number;
  title: string;
  summary?: string;
  kind: 'center' | 'related' | 'bridge';
  score?: number;
  relationship_type?: string;
  explanation?: string;
  control_family?: string | null;
  control_code?: string | null;
  hop_count?: number;
  is_pinned?: boolean;
  is_manual?: boolean;
  via_note_id?: number | null;
  via_note_title?: string | null;
}

export interface NoteGraphEdge {
  source: number;
  target: number;
  relationship_type: string;
  score: number;
  explanation?: string;
  signals?: Record<string, number>;
  shared_topics?: string[];
  shared_keywords?: string[];
  shared_tags?: string[];
  is_pinned?: boolean;
  is_manual?: boolean;
  hop_count?: number;
}

export interface NoteGraph {
  center_note: Note;
  nodes: NoteGraphNode[];
  edges: NoteGraphEdge[];
  recommendations: RelatedNoteSuggestion[];
}

export interface Note {
  id?: number;
  title: string;
  description: string;
  user_id?: number;
  status_id?: number;
  status?: Selection;
  due_date?: string;
  is_pinned?: boolean;
  attachment_path?: string;
  attachment_name?: string;
  insight?: NoteInsight;
  created_at?: string;
  updated_at?: string;
}

export interface Source {
  note_id: number;
  chunk_index: number;
  chunk_text: string;
  retrieval?: 'semantic' | 'graph_related';
  graph_seed_note_id?: number;
  graph_seed_title?: string;
  relationship_type?: string;
  relationship_score?: number;
  relationship_explanation?: string;
  is_pinned?: boolean;
  is_manual?: boolean;
  metadata?: {
    title?: string;
    user_id?: number;
  };
}

export interface Message {
  id?: number;
  role: 'user' | 'assistant';
  content: string;
  sources?: Source[];
  model?: string;
  loading?: boolean;
}

export interface Conversation {
  id: number;
  title: string;
  updated_at: string;
}

export interface ProcessingTask {
  id: number;
  user_id?: number | null;
  type: string;
  status: 'queued' | 'running' | 'completed' | 'failed' | string;
  progress?: number;
  message?: string | null;
  related_type?: string | null;
  related_id?: number | null;
  batch_id?: number | null;
  note_id?: number | null;
  metadata?: Record<string, unknown> | null;
  started_at?: string | null;
  completed_at?: string | null;
  failed_at?: string | null;
  created_at?: string;
  updated_at?: string;
}

export interface NoteGenerationRelatedNote {
  note_id: number;
  title: string;
  summary?: string;
  score?: number;
  shared_topics?: string[];
  shared_keywords?: string[];
  shared_tags?: string[];
}

export interface NoteGenerationDraft {
  id: number;
  batch_id: number;
  document_id?: number | null;
  approved_note_id?: number | null;
  source_document_name?: string | null;
  title: string;
  description?: string | null;
  summary?: string | null;
  topics?: string[];
  keywords?: string[];
  tags?: string[];
  related_notes?: NoteGenerationRelatedNote[];
  control_family?: string | null;
  control_code?: string | null;
  source_excerpt?: string | null;
  confidence?: number | null;
  title_source?: 'source_heading' | 'ai_suggested' | 'fallback' | string;
  quality_status?: 'ready' | 'needs_review' | 'poor' | string;
  quality_notes?: string[];
  is_selected?: boolean;
  is_approved?: boolean;
  is_rejected?: boolean;
  rejected_at?: string | null;
  sort_order?: number;
  created_at?: string;
  updated_at?: string;
}

export interface NoteGenerationDocument {
  id: number;
  batch_id: number;
  original_name: string;
  stored_path: string;
  mime_type?: string | null;
  source_hash?: string | null;
  extracted_text?: string | null;
  extraction_error?: string | null;
  page_count?: number | null;
  created_at?: string;
  updated_at?: string;
}

export interface NoteGenerationBatch {
  id: number;
  user_id?: number | null;
  status: 'pending' | 'processing' | 'ready' | 'partial' | 'failed' | string;
  source_documents_count?: number;
  draft_count?: number;
  approved_count?: number;
  error_count?: number;
  documents?: NoteGenerationDocument[];
  drafts?: NoteGenerationDraft[];
  created_at?: string;
  updated_at?: string;
}
