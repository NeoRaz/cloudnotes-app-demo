import React from 'react';
import { Link } from 'react-router-dom';
import type { ProcessingTask } from '../../../types';

interface ProcessingTaskCardProps {
  task: ProcessingTask;
}

const statusTone = (status: string) => {
  switch (status) {
    case 'completed':
      return 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20';
    case 'failed':
      return 'bg-red-500/10 text-red-500 border-red-500/20';
    case 'running':
      return 'bg-accent/10 text-accent border-accent/20';
    default:
      return 'bg-amber-500/10 text-amber-600 border-amber-500/20';
  }
};

export const ProcessingTaskCard: React.FC<ProcessingTaskCardProps> = ({ task }) => {
  const progress = Math.max(0, Math.min(100, task.progress ?? 0));
  const isFailed = task.status === 'failed';
  const currentDocument = task.metadata && typeof task.metadata.current_document === 'string'
    ? task.metadata.current_document
    : null;
  const failureDetail = task.metadata && typeof task.metadata.error === 'string'
    ? task.metadata.error
    : null;
  const draftsGenerated = task.metadata && typeof task.metadata.drafts_generated === 'number'
    ? task.metadata.drafts_generated
    : task.metadata && typeof task.metadata.draft_count === 'number'
      ? task.metadata.draft_count
      : null;
  const chunkCount = task.metadata && typeof task.metadata.chunk_count === 'number'
    ? task.metadata.chunk_count
    : null;
  const relatedLink = task.related_type === 'note' && task.related_id
    ? `/notes/${task.related_id}`
    : task.related_type === 'batch' && task.related_id
      ? `/generate-notes/${task.related_id}`
      : null;
  const isCompletedGeneration = task.type === 'note_generation' && task.status === 'completed' && Boolean(task.related_id);
  const isReadyPreview = isCompletedGeneration && draftsGenerated !== 0;
  const actionLabel =
    task.type === 'note_generation'
      ? task.status === 'completed'
        ? isReadyPreview
          ? 'Open preview'
          : 'View batch'
        : 'View queue'
      : task.type === 'note_enrichment'
        ? 'Open note'
      : task.type === 'related_notes_refresh'
          ? 'Open note'
          : 'Open related item';

  return (
    <div
      className={`rounded-3xl border bg-surface p-5 shadow-light-card dark:shadow-none ${
        isReadyPreview ? 'border-emerald-500/30 ring-1 ring-emerald-500/10' : 'border-border'
      }`}
    >
      <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div className="space-y-2">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-base font-bold text-text-primary">
              {task.type.replaceAll('_', ' ')}
            </h3>
            <span className={`rounded-full border px-2.5 py-1 text-[0.68rem] font-semibold uppercase tracking-[0.18em] ${statusTone(task.status)}`}>
              {task.status}
            </span>
            {isReadyPreview && (
              <span className="rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-1 text-[0.68rem] font-semibold uppercase tracking-[0.18em] text-emerald-600">
                Ready for preview
              </span>
            )}
          </div>
          <p className="text-sm leading-6 text-text-secondary">
            {task.message || 'Working in the background.'}
          </p>
          {isReadyPreview && (
            <p className="text-sm font-medium text-emerald-600">
              The draft notes are ready. Open the preview to review them now.
            </p>
          )}
        </div>

        <div className="text-right">
          {isFailed ? (
            <p className="text-xs font-semibold uppercase tracking-[0.18em] text-red-500">
              Failed
            </p>
          ) : (
            <p className="text-xs font-semibold uppercase tracking-[0.18em] text-text-secondary">
              {progress}%
            </p>
          )}
          {relatedLink && (
            <Link to={relatedLink} className="mt-1 inline-block text-xs font-semibold text-accent hover:underline">
              {actionLabel}
            </Link>
          )}
        </div>
      </div>

      {isFailed ? (
        <div className="mt-4 rounded-2xl border border-red-500/20 bg-red-500/5 px-3 py-2.5 text-sm leading-6 text-red-600">
          {failureDetail || 'This background task stopped before it could finish. You can start it again when ready.'}
        </div>
      ) : (
        <div className="mt-4 h-2 overflow-hidden rounded-full bg-background">
          <div
            className={`h-full rounded-full transition-all duration-300 ${
              task.status === 'completed' ? 'bg-emerald-500' : 'bg-accent'
            }`}
            style={{ width: `${progress}%` }}
          />
        </div>
      )}

      {task.metadata && Object.keys(task.metadata).length > 0 && (
        <div className="mt-4 flex flex-wrap gap-2">
          {currentDocument && (
            <span className="rounded-full border border-border bg-background px-2.5 py-1 text-[0.68rem] font-semibold text-text-secondary">
              {currentDocument}
            </span>
          )}
          {draftsGenerated !== null && (
            <span className="rounded-full border border-border bg-background px-2.5 py-1 text-[0.68rem] font-semibold text-text-secondary">
              {draftsGenerated} draft(s)
            </span>
          )}
          {chunkCount !== null && (
            <span className="rounded-full border border-border bg-background px-2.5 py-1 text-[0.68rem] font-semibold text-text-secondary">
              {chunkCount} chunk(s)
            </span>
          )}
        </div>
      )}
    </div>
  );
};
