import React from 'react';
import DOMPurify from 'dompurify';
import type { NoteGenerationDraft } from '../../../types';

interface GenerationDraftCardProps {
  draft: NoteGenerationDraft;
  selected: boolean;
  onToggleSelect: (draftId: number) => void;
  onOpen: (draft: NoteGenerationDraft) => void;
}

export const GenerationDraftCard: React.FC<GenerationDraftCardProps> = ({
  draft,
  selected,
  onToggleSelect,
  onOpen,
}) => {
  const quality = draft.quality_status || 'needs_review';
  const qualityClass = quality === 'ready'
    ? 'bg-emerald-500/10 text-emerald-600'
    : quality === 'poor'
      ? 'bg-red-500/10 text-red-500'
      : 'bg-amber-500/10 text-amber-600';

  return (
    <div className={`rounded-3xl border bg-surface p-5 shadow-light-card transition-all dark:shadow-none ${selected ? 'border-accent/40 ring-2 ring-accent/15' : 'border-border hover:border-accent/30'}`}>
      <div className="flex items-start gap-3">
        <input
          type="checkbox"
          checked={selected}
          disabled={draft.is_approved}
          onChange={() => onToggleSelect(draft.id)}
          className="mt-1 h-4 w-4 rounded border-border text-accent focus:ring-accent"
        />
        <button type="button" onClick={() => onOpen(draft)} className="flex-1 text-left">
          <div className="flex items-start justify-between gap-3">
            <div>
              <h3 className="line-clamp-1 text-lg font-bold text-text-primary">{draft.title}</h3>
              <p className="mt-1 text-xs uppercase tracking-[0.18em] text-text-secondary">
                {draft.source_document_name || 'Generated draft'}
              </p>
            </div>
            <div className="flex items-center gap-2">
              <span className={`rounded-full px-2.5 py-1 text-[0.7rem] font-semibold ${qualityClass}`}>
                {quality === 'ready' ? 'Ready' : quality === 'poor' ? 'Needs attention' : 'Review'}
              </span>
              {typeof draft.confidence === 'number' && (
                <span className="rounded-full bg-accent/10 px-2.5 py-1 text-[0.7rem] font-semibold text-accent">
                  {Math.round(draft.confidence * 100)}%
                </span>
              )}
              {draft.is_approved && (
                <span className="rounded-full bg-emerald-500/10 px-2.5 py-1 text-[0.7rem] font-semibold text-emerald-600">
                  Approved
                </span>
              )}
            </div>
          </div>

          <div
            className="mt-3 line-clamp-3 text-sm leading-7 text-text-secondary"
            dangerouslySetInnerHTML={{ __html: DOMPurify.sanitize(draft.description || '') }}
          />

          <div className="mt-4 flex flex-wrap gap-2">
            {(draft.tags || []).slice(0, 4).map((tag) => (
              <span key={tag} className="rounded-full border border-border bg-background px-2.5 py-1 text-[0.68rem] font-semibold text-text-secondary">
                {tag}
              </span>
            ))}
            {(draft.control_code || draft.control_family) && (
              <span className="rounded-full border border-accent/20 bg-accent/10 px-2.5 py-1 text-[0.68rem] font-semibold text-accent">
                {draft.control_code || draft.control_family}
              </span>
            )}
          </div>

          <div className="mt-4 flex items-center justify-between text-xs text-text-secondary">
            <span>{draft.related_notes?.length || 0} related note preview{(draft.related_notes?.length || 0) === 1 ? '' : 's'}</span>
            <span>Click to review</span>
          </div>
        </button>
      </div>
    </div>
  );
};
