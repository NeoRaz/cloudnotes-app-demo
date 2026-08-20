import React, { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import toast from 'react-hot-toast';
import { runtimeConfig } from '../config/runtime';
import type { ProcessingTask } from '../types';
import { loadProcessingTasks } from '../features/activity/activityApi';
import { ProcessingTaskCard } from '../features/activity/components/ProcessingTaskCard';

const generatedDraftCount = (task: ProcessingTask): number | null => {
  const value = task.metadata?.draft_count ?? task.metadata?.drafts_generated;
  return typeof value === 'number' ? value : null;
};

export const Activity: React.FC = () => {
  const [tasks, setTasks] = useState<ProcessingTask[]>([]);
  const [loading, setLoading] = useState(true);

  const sortedTasks = useMemo(
    () =>
      [...tasks].sort((left, right) => {
        const leftTime = new Date(left.updated_at || left.created_at || 0).getTime();
        const rightTime = new Date(right.updated_at || right.created_at || 0).getTime();
        return rightTime - leftTime;
      }),
    [tasks]
  );

  const latestReadyPreview = useMemo(
    () =>
      sortedTasks.find(
        (task) =>
          task.type === 'note_generation' &&
          task.status === 'completed' &&
          task.related_type === 'batch' &&
          generatedDraftCount(task) !== 0 &&
          Boolean(task.related_id)
      ) || null,
    [sortedTasks]
  );

  useEffect(() => {
    let alive = true;

    const load = async () => {
      try {
        const result = await loadProcessingTasks();
        if (alive) {
          setTasks(result);
        }
      } catch {
        if (alive) {
          toast.error('Failed to load processing activity');
        }
      } finally {
        if (alive) {
          setLoading(false);
        }
      }
    };

    load();
    const timer = window.setInterval(load, 5000);

    return () => {
      alive = false;
      window.clearInterval(timer);
    };
  }, []);

  if (!runtimeConfig.enableAI) {
    return (
      <div className="rounded-3xl border border-dashed border-border bg-surface/40 p-10 text-center">
        <h2 className="text-2xl font-bold text-text-primary">Activity is unavailable</h2>
        <p className="mt-2 text-sm text-text-secondary">The processing activity page only appears when AI is enabled.</p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
        <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
          <div className="space-y-3">
            <div className="flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.2em] text-text-secondary">
              <Link to="/notes" className="text-accent hover:underline">Notes</Link>
              <span>/</span>
              <span>Activity</span>
            </div>
            <h1 className="text-3xl font-black tracking-tight text-text-primary">Processing activity</h1>
            <p className="max-w-3xl text-sm leading-7 text-text-secondary">
              A simple view of the AI work CloudNotes is doing in the background, like note enrichment, related-note rebuilds, and draft generation.
            </p>
          </div>

          <div className="rounded-2xl border border-border bg-background px-4 py-3 text-sm text-text-secondary">
            Showing {tasks.length} task{tasks.length === 1 ? '' : 's'}
          </div>
        </div>
      </div>

      {latestReadyPreview?.related_id && (
        <div className="rounded-3xl border border-emerald-500/20 bg-emerald-500/5 p-5 shadow-light-card dark:shadow-none">
          <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div className="space-y-1">
              <div className="flex flex-wrap items-center gap-2">
                <span className="rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-1 text-[0.68rem] font-semibold uppercase tracking-[0.18em] text-emerald-600">
                  Ready for preview
                </span>
                <span className="text-xs font-semibold uppercase tracking-[0.18em] text-text-secondary">
                  Latest generation batch
                </span>
              </div>
              <h2 className="text-xl font-bold text-text-primary">
                Your newest draft notes are ready to review
              </h2>
              <p className="max-w-2xl text-sm leading-6 text-text-secondary">
                CloudNotes finished generating drafts for the latest upload. Open the preview to review and approve the notes before they are saved.
              </p>
            </div>

            <Link
              to={`/generate-notes/${latestReadyPreview.related_id}`}
              className="inline-flex items-center justify-center rounded-xl bg-emerald-500 px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-emerald-600"
            >
              Open preview
            </Link>
          </div>
        </div>
      )}

      {loading ? (
        <div className="space-y-4">
          <div className="h-28 animate-pulse rounded-3xl border border-border bg-surface" />
          <div className="h-28 animate-pulse rounded-3xl border border-border bg-surface" />
        </div>
      ) : tasks.length > 0 ? (
        <div className="space-y-4">
          {sortedTasks.map((task) => (
            <ProcessingTaskCard key={task.id} task={task} />
          ))}
        </div>
      ) : (
        <div className="rounded-3xl border border-dashed border-border bg-surface/40 p-10 text-center">
          <h2 className="text-xl font-bold text-text-primary">No activity yet</h2>
          <p className="mt-2 text-sm text-text-secondary">
            Once you generate notes or CloudNotes reprocesses a note, the task list will appear here.
          </p>
        </div>
      )}
    </div>
  );
};
