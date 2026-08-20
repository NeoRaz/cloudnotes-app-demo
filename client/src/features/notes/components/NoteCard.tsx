import React from 'react';
import { useNavigate } from 'react-router-dom';
import DOMPurify from 'dompurify';
import type { Note } from '../../../types';
import { runtimeConfig } from '../../../config/runtime';

interface NoteCardProps {
  note: Note;
  onDelete: (noteId: number) => void;
}

const chipClass =
  'inline-flex items-center rounded-md border px-2 py-0.5 text-[0.68rem] font-semibold';

export const NoteCard: React.FC<NoteCardProps> = ({ note, onDelete }) => {
  const navigate = useNavigate();
  const insight = runtimeConfig.enableAI ? note.insight : undefined;
  const previewText = insight?.summary || note.description || '';

  return (
    <div
      role="button"
      tabIndex={0}
      onClick={() => note.id && navigate(`/notes/${note.id}`)}
      onKeyDown={(e) => {
        if ((e.key === 'Enter' || e.key === ' ') && note.id) {
          navigate(`/notes/${note.id}`);
        }
      }}
      className="group relative flex h-full cursor-pointer flex-col rounded-2xl border border-border bg-surface p-5 shadow-light-card transition-all hover:border-accent/40 hover:shadow-lg dark:shadow-none"
    >
        <div className="mb-3 flex items-start justify-between gap-3">
          <div>
            <h3 className="line-clamp-1 text-lg font-bold text-text-primary transition-colors group-hover:text-accent">
              {note.title}
            </h3>
            <div className="mt-2 flex flex-wrap gap-2">
              <span className={`${chipClass} border-accent/20 bg-accent/10 text-accent`}>
                {note.status?.name || 'Draft'}
              </span>
            </div>
          </div>

          <div className="flex items-center gap-2 text-text-secondary">
            {note.is_pinned && <span title="Pinned">📌</span>}
            {note.attachment_path && <i className="ti ti-paperclip text-sm" title="Has attachment" />}
          </div>
        </div>

        <div
          className="mb-4 line-clamp-3 text-sm leading-7 text-text-secondary"
          dangerouslySetInnerHTML={{
            __html: DOMPurify.sanitize(previewText),
          }}
        />

        <div className="mt-auto space-y-3 border-t border-border/60 pt-4">
          <div className="flex items-center justify-between gap-3">
            <span className="text-xs font-mono text-text-secondary">
              Due: {note.due_date ? new Date(note.due_date).toLocaleDateString() : 'No deadline'}
            </span>
            {runtimeConfig.enableAI && insight?.topics?.length ? (
              <span className="rounded-full bg-emerald-500/10 px-2 py-1 text-[0.68rem] font-semibold text-emerald-600">
                {insight.topics.length} topic{insight.topics.length > 1 ? 's' : ''}
              </span>
            ) : null}
          </div>

          {runtimeConfig.enableAI && insight?.summary ? (
            <p className="line-clamp-2 text-xs leading-6 text-text-secondary">
              AI summary: {insight.summary}
            </p>
          ) : null}

          <div className="flex items-center justify-end gap-1.5">
            <button
              type="button"
              onClick={(e) => {
                e.stopPropagation();
                if (note.id) navigate(`/notes/${note.id}/edit`);
              }}
              className="rounded-lg border border-transparent p-2 text-text-secondary transition-all hover:border-border hover:bg-background hover:text-text-primary"
              title="Edit note"
            >
              <i className="ti ti-edit text-sm" />
            </button>
            <button
              type="button"
              onClick={(e) => {
                e.stopPropagation();
                if (note.id) onDelete(note.id);
              }}
              className="rounded-lg border border-transparent p-2 text-text-secondary transition-all hover:border-red-500/20 hover:bg-red-500/5 hover:text-red-500"
              title="Delete note"
            >
              <i className="ti ti-trash text-sm" />
            </button>
          </div>
        </div>
    </div>
  );
};
