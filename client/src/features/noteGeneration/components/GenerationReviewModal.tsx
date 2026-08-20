import React, { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import DOMPurify from 'dompurify';
import type { NoteGenerationDraft } from '../../../types';
import { RichTextEditor } from '../../notes/components/RichTextEditor';
import type { GenerationDraftFormState } from '../types';

interface GenerationReviewModalProps {
  draft: NoteGenerationDraft | null;
  onClose: () => void;
  onSave: (form: GenerationDraftFormState) => Promise<void> | void;
  onApprove: (form: GenerationDraftFormState) => Promise<void> | void;
  onReject: () => Promise<void> | void;
  saving: boolean;
}

const toFormState = (draft: NoteGenerationDraft): GenerationDraftFormState => ({
  title: draft.title || '',
  description: draft.description || '',
  summary: draft.summary || '',
  topics: (draft.topics || []).join('\n'),
  keywords: (draft.keywords || []).join('\n'),
  tags: (draft.tags || []).join('\n'),
  source_excerpt: draft.source_excerpt || '',
  control_family: draft.control_family || '',
  control_code: draft.control_code || '',
  confidence: draft.confidence != null ? String(draft.confidence) : '',
  is_selected: !!draft.is_selected,
});

const GenerationReviewModalContent: React.FC<GenerationReviewModalProps & { draft: NoteGenerationDraft }> = ({
  draft,
  onClose,
  onSave,
  onApprove,
  onReject,
  saving,
}) => {
  const [form, setForm] = useState<GenerationDraftFormState>(() => toFormState(draft));

  const relatedNotes = useMemo(() => draft?.related_notes || [], [draft]);
  const qualityNotes = useMemo(() => draft?.quality_notes || [], [draft]);

  const updateListField = (value: string, field: 'topics' | 'keywords' | 'tags') => {
    setForm((prev) => ({ ...prev, [field]: value }));
  };

  const submitSave = async () => {
    await onSave(form);
  };

  const submitApprove = async () => {
    await onApprove(form);
  };

  const submitReject = async () => {
    await onReject();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm">
      <div className="max-h-[92vh] w-full max-w-6xl overflow-hidden rounded-3xl border border-border bg-surface shadow-2xl animate-in fade-in zoom-in-95 duration-200">
        <div className="flex items-center justify-between border-b border-border px-6 py-4">
          <div>
            <h3 className="text-lg font-bold text-text-primary">{draft.title}</h3>
            <p className="text-xs uppercase tracking-[0.18em] text-text-secondary">
              {draft.source_document_name || 'Generated draft'}
            </p>
            <p className="mt-1 text-xs text-text-secondary">
              Title: {draft.title_source === 'source_heading' ? 'source heading' : draft.title_source === 'ai_suggested' ? 'AI suggestion' : 'document fallback'}
            </p>
          </div>
          <button onClick={onClose} className="rounded-xl border border-border bg-background px-3 py-2 text-sm font-semibold text-text-secondary hover:text-text-primary">
            Close
          </button>
        </div>

        <div className="grid max-h-[calc(92vh-72px)] gap-0 overflow-y-auto lg:grid-cols-[minmax(0,1.35fr)_minmax(320px,0.75fr)]">
          <div className="space-y-5 p-6">
            <label className="block space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Title</span>
              <input
                value={form.title}
                onChange={(e) => setForm((prev) => ({ ...prev, title: e.target.value }))}
                className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
              />
            </label>

            <label className="block space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Description</span>
              <RichTextEditor
                value={form.description}
                onChange={(value) => setForm((prev) => ({ ...prev, description: value }))}
                placeholder="Edit the generated note body..."
              />
            </label>

            <div className="grid gap-4 sm:grid-cols-2">
              <label className="block space-y-2 sm:col-span-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Summary</span>
                <textarea
                  value={form.summary}
                  onChange={(e) => setForm((prev) => ({ ...prev, summary: e.target.value }))}
                  rows={3}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                />
              </label>

              <label className="block space-y-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Topics</span>
                <textarea
                  value={form.topics}
                  onChange={(e) => updateListField(e.target.value, 'topics')}
                  rows={4}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                  placeholder="One topic per line"
                />
              </label>

              <label className="block space-y-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Keywords</span>
                <textarea
                  value={form.keywords}
                  onChange={(e) => updateListField(e.target.value, 'keywords')}
                  rows={4}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                  placeholder="One keyword per line"
                />
              </label>

              <label className="block space-y-2 sm:col-span-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Tags</span>
                <textarea
                  value={form.tags}
                  onChange={(e) => updateListField(e.target.value, 'tags')}
                  rows={3}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                  placeholder="One tag per line"
                />
              </label>
            </div>

            <label className="block space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Source excerpt</span>
              <textarea
                value={form.source_excerpt}
                onChange={(e) => setForm((prev) => ({ ...prev, source_excerpt: e.target.value }))}
                rows={4}
                className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
              />
            </label>

            <div className="grid gap-4 sm:grid-cols-2">
              <label className="block space-y-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Control family</span>
                <input
                  value={form.control_family}
                  onChange={(e) => setForm((prev) => ({ ...prev, control_family: e.target.value }))}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                />
              </label>
              <label className="block space-y-2">
                <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Control code</span>
                <input
                  value={form.control_code}
                  onChange={(e) => setForm((prev) => ({ ...prev, control_code: e.target.value }))}
                  className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
                />
              </label>
            </div>

            <label className="flex items-center gap-3 rounded-xl border border-border bg-background px-4 py-3">
              <input
                type="checkbox"
                checked={form.is_selected}
                onChange={(e) => setForm((prev) => ({ ...prev, is_selected: e.target.checked }))}
                className="h-4 w-4 rounded border-border text-accent focus:ring-accent"
              />
              <span className="text-sm text-text-primary">Include in batch approval</span>
            </label>

            <div className="flex flex-wrap gap-3">
              <button
                type="button"
                onClick={submitSave}
                disabled={saving}
                className="rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent disabled:cursor-not-allowed disabled:opacity-60"
              >
                Save draft
              </button>
              <button
                type="button"
                onClick={submitApprove}
                disabled={saving}
                className="rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover disabled:cursor-not-allowed disabled:bg-accent/60"
              >
                Save and approve
              </button>
              <button
                type="button"
                onClick={submitReject}
                disabled={saving}
                className="rounded-xl border border-red-500/30 bg-red-500/5 px-4 py-2.5 text-sm font-semibold text-red-500 transition-all hover:bg-red-500/10 disabled:cursor-not-allowed disabled:opacity-60"
              >
                Reject draft
              </button>
            </div>
          </div>

          <aside className="space-y-4 border-t border-border bg-background p-6 lg:border-l lg:border-t-0">
            <div className="rounded-2xl border border-border bg-surface p-4">
              <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">AI Preview</p>
              <p className="mt-2 text-sm leading-7 text-text-secondary">
                This is the draft output from the generation pipeline. You can edit it before creating the final note.
              </p>
            </div>

            <div className="rounded-2xl border border-border bg-surface p-4">
              <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Review status</p>
              <p className="mt-2 text-sm font-semibold text-text-primary">
                {draft.quality_status === 'ready' ? 'Ready to review' : draft.quality_status === 'poor' ? 'Needs attention' : 'Needs review'}
              </p>
              {qualityNotes.length > 0 && (
                <ul className="mt-2 space-y-1 text-sm leading-6 text-text-secondary">
                  {qualityNotes.map((note) => <li key={note}>{note}</li>)}
                </ul>
              )}
            </div>

            <div className="rounded-2xl border border-border bg-surface p-4">
              <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Related Notes</p>
              <div className="mt-3 space-y-3">
                {relatedNotes.length > 0 ? relatedNotes.map((item) => (
                  <Link key={item.note_id} to={`/notes/${item.note_id}`} className="block rounded-xl border border-border bg-background p-3 transition-all hover:border-accent/30">
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <p className="font-semibold text-text-primary">{item.title}</p>
                        <p className="mt-1 line-clamp-2 text-xs leading-5 text-text-secondary">{item.summary || 'No summary available.'}</p>
                      </div>
                      <span className="rounded-full bg-accent/10 px-2 py-1 text-[0.65rem] font-semibold text-accent">
                        {Math.round((item.score || 0) * 100)}%
                      </span>
                    </div>
                  </Link>
                )) : (
                  <p className="text-sm text-text-secondary">No related notes yet.</p>
                )}
              </div>
            </div>

            <div className="rounded-2xl border border-border bg-surface p-4">
              <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Source Preview</p>
              <div
                className="prose prose-sm mt-3 max-w-none text-text-secondary"
                dangerouslySetInnerHTML={{ __html: DOMPurify.sanitize(form.description || '<p>No content.</p>') }}
              />
            </div>
          </aside>
        </div>
      </div>
    </div>
  );
};

export const GenerationReviewModal: React.FC<GenerationReviewModalProps> = (props) => {
  if (!props.draft) {
    return null;
  }

  return <GenerationReviewModalContent key={props.draft.id} {...props} draft={props.draft} />;
};
