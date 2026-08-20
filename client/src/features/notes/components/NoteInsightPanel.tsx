import React from 'react';
import type { Note } from '../../../types';
import { runtimeConfig } from '../../../config/runtime';

interface NoteInsightPanelProps {
  note: Note;
}

const Chip: React.FC<{ children: React.ReactNode; tone?: 'accent' | 'neutral' | 'soft' }> = ({
  children,
  tone = 'neutral',
}) => {
  const toneClass =
    tone === 'accent'
      ? 'bg-accent/10 text-accent border-accent/20'
      : tone === 'soft'
        ? 'bg-amber-500/10 text-amber-600 border-amber-500/20'
        : 'bg-background text-text-secondary border-border';

  return (
    <span className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-semibold ${toneClass}`}>
      {children}
    </span>
  );
};

export const NoteInsightPanel: React.FC<NoteInsightPanelProps> = ({ note }) => {
  if (!runtimeConfig.enableAI) {
    return null;
  }

  const insight = note.insight;

  if (!insight) {
    return (
      <div className="rounded-2xl border border-dashed border-border bg-surface/40 p-5">
        <h3 className="text-sm font-bold text-text-primary">AI Insights</h3>
        <p className="mt-2 text-sm text-text-secondary">
          This note has not been processed yet. Summary, tags, keywords, topics, and related notes will appear here once the AI pipeline completes.
        </p>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <div className="rounded-2xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h3 className="text-sm font-bold text-text-primary">AI Summary</h3>
          <div className="flex flex-wrap items-center gap-2">
            <Chip tone="accent">Auto generated</Chip>
            {insight.control_family && (
              <Chip tone="soft">
                {insight.control_code || insight.control_family}
              </Chip>
            )}
          </div>
        </div>
        <p className="mt-3 text-sm leading-7 text-text-secondary">
          {insight.summary || 'No summary was generated for this note.'}
        </p>
      </div>

      {insight.control_family && (
        <div className="rounded-2xl border border-border bg-background p-4">
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Control Family</p>
          <p className="mt-2 text-sm font-semibold text-text-primary">
            {insight.control_code || insight.control_family}
          </p>
          <p className="mt-1 text-xs leading-5 text-text-secondary">
            This note participates in the {insight.control_family} control family, which helps the related-notes engine cluster semantically connected controls.
          </p>
        </div>
      )}

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="rounded-2xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
          <h4 className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Topics</h4>
          <div className="mt-3 flex flex-wrap gap-2">
            {(insight.topics || []).length > 0 ? (
              insight.topics?.map((topic) => <Chip key={topic}>{topic}</Chip>)
            ) : (
              <p className="text-sm text-text-secondary">No topics yet.</p>
            )}
          </div>
        </div>

        <div className="rounded-2xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
          <h4 className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Keywords</h4>
          <div className="mt-3 flex flex-wrap gap-2">
            {(insight.keywords || []).length > 0 ? (
              insight.keywords?.map((keyword) => <Chip key={keyword} tone="soft">{keyword}</Chip>)
            ) : (
              <p className="text-sm text-text-secondary">No keywords yet.</p>
            )}
          </div>
        </div>

        <div className="rounded-2xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
          <h4 className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Tags</h4>
          <div className="mt-3 flex flex-wrap gap-2">
            {(insight.tags || []).length > 0 ? (
              insight.tags?.map((tag) => <Chip key={tag} tone="accent">{tag}</Chip>)
            ) : (
              <p className="text-sm text-text-secondary">No tags yet.</p>
            )}
          </div>
        </div>
      </div>

    </div>
  );
};
