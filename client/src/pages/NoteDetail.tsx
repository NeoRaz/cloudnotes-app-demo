import React, { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import DOMPurify from 'dompurify';
import toast from 'react-hot-toast';
import type { Note } from '../types';
import {
  downloadNoteAttachment,
  loadNoteDetail,
  loadNoteGraph,
  pinNoteRelationship,
  unpinNoteRelationship,
} from '../features/notes/notesApi';
import { NoteInsightPanel } from '../features/notes/components/NoteInsightPanel';
import { RelatedNotesGraph } from '../features/notes/components/RelatedNotesGraph';
import { runtimeConfig } from '../config/runtime';
import type { NoteGraph } from '../types';

export const NoteDetail: React.FC = () => {
  const { noteId } = useParams();
  const navigate = useNavigate();
  const [note, setNote] = useState<Note | null>(null);
  const [graph, setGraph] = useState<NoteGraph | null>(null);
  const [loading, setLoading] = useState(true);
  const [graphLoading, setGraphLoading] = useState(runtimeConfig.enableAI);

  useEffect(() => {
    const load = async () => {
      if (!noteId) {
        setLoading(false);
        return;
      }

      try {
        const [result, graphResult] = await Promise.all([
          loadNoteDetail(Number(noteId)),
          runtimeConfig.enableAI ? loadNoteGraph(Number(noteId)) : Promise.resolve(null),
        ]);
        setNote(result);
        setGraph(graphResult);
      } catch {
        toast.error('Failed to load note');
      } finally {
        setLoading(false);
        setGraphLoading(false);
      }
    };

    load();
  }, [noteId]);

  const handleDownload = async () => {
    if (!note?.id || !note.attachment_name) return;
    toast.loading('Downloading attachment...', { id: 'download-note' });
    try {
      await downloadNoteAttachment(note.id, note.attachment_name || 'document.pdf');
      toast.success('Download complete', { id: 'download-note' });
    } catch {
      toast.error('Failed to download attachment', { id: 'download-note' });
    }
  };

  const reloadGraph = async () => {
    if (!note?.id || !runtimeConfig.enableAI) {
      return;
    }

    const graphResult = await loadNoteGraph(note.id);
    setGraph(graphResult);
  };

  const handleTogglePinRelationship = async (targetNoteId: number, pinned: boolean) => {
    if (!note?.id) {
      return;
    }

    const toastId = `relationship-${note.id}-${targetNoteId}`;
    toast.loading(pinned ? 'Pinning relationship...' : 'Unpinning relationship...', { id: toastId });

    try {
      if (pinned) {
        await pinNoteRelationship(note.id, targetNoteId);
      } else {
        await unpinNoteRelationship(note.id, targetNoteId);
      }

      await reloadGraph();
      toast.success(pinned ? 'Relationship pinned' : 'Relationship unpinned', { id: toastId });
    } catch {
      toast.error('Failed to update relationship', { id: toastId });
    }
  };

  if (loading) {
    return (
      <div className="space-y-4">
        <div className="h-10 w-48 animate-pulse rounded-2xl bg-surface" />
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(320px,0.8fr)]">
          <div className="h-[520px] animate-pulse rounded-3xl border border-border bg-surface" />
          <div className="h-[520px] animate-pulse rounded-3xl border border-border bg-surface" />
        </div>
      </div>
    );
  }

  if (!note) {
    return (
      <div className="rounded-3xl border border-dashed border-border bg-surface/40 p-10 text-center">
        <h2 className="text-2xl font-bold text-text-primary">Note not found</h2>
        <p className="mt-2 text-sm text-text-secondary">The note may have been deleted or you may not have access to it.</p>
        <button
          onClick={() => navigate('/notes')}
          className="mt-6 rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover"
        >
          Back to notes
        </button>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none lg:flex-row lg:items-start lg:justify-between">
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2 text-xs font-semibold uppercase tracking-[0.2em] text-text-secondary">
            <Link to="/notes" className="text-accent hover:underline">
              Notes
            </Link>
            <span>/</span>
            <span>Detail</span>
          </div>
          <div>
            <h1 className="text-3xl font-black tracking-tight text-text-primary">{note.title}</h1>
            <div className="mt-3 flex flex-wrap gap-2">
              <span className="rounded-full border border-accent/20 bg-accent/10 px-3 py-1 text-xs font-semibold text-accent">
                {note.status?.name || 'Draft'}
              </span>
              {note.is_pinned && (
                <span className="rounded-full border border-amber-500/20 bg-amber-500/10 px-3 py-1 text-xs font-semibold text-amber-600">
                  Pinned
                </span>
              )}
            </div>
          </div>
          <div className="flex flex-wrap gap-3 text-sm text-text-secondary">
            <span>Due: {note.due_date ? new Date(note.due_date).toLocaleDateString() : 'No deadline'}</span>
            {note.attachment_path && <span>Attachment: {note.attachment_name || 'PDF'}</span>}
          </div>
        </div>

        <div className="flex flex-wrap gap-2">
          <Link
            to={`/notes/${note.id}/edit`}
            className="rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent"
          >
            Edit note
          </Link>
          <Link
            to="/notes/new"
            className="rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent"
          >
            New note
          </Link>
        </div>
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(320px,0.85fr)]">
        <section className="space-y-4 rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
          <div className="flex items-center justify-between">
            <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Content</h2>
            {note.attachment_path && (
              <button
                onClick={handleDownload}
                className="inline-flex items-center gap-2 rounded-xl border border-border bg-background px-3 py-2 text-xs font-semibold text-text-secondary transition-all hover:border-accent/30 hover:text-accent"
              >
                <i className="ti ti-download" />
                Download attachment
              </button>
            )}
          </div>

          <div
            className="prose prose-sm max-w-none text-text-primary prose-headings:text-text-primary prose-p:text-text-secondary prose-strong:text-text-primary"
            dangerouslySetInnerHTML={{
              __html: DOMPurify.sanitize(note.description || '<p class="text-text-secondary">No content yet.</p>'),
            }}
          />

          {note.attachment_path && (
            <div className="rounded-2xl border border-border bg-background p-4">
              <p className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Attachment</p>
              <p className="mt-2 text-sm text-text-primary">{note.attachment_name || 'Document.pdf'}</p>
              <p className="mt-1 text-xs text-text-secondary">This attachment is included in the AI enrichment pipeline.</p>
            </div>
          )}
        </section>

        {runtimeConfig.enableAI && (
          <aside className="space-y-4">
            {graphLoading ? (
              <div className="h-[420px] animate-pulse rounded-3xl border border-border bg-surface" />
            ) : (
            <RelatedNotesGraph graph={graph} onTogglePinRelationship={handleTogglePinRelationship} />
          )}
          <NoteInsightPanel note={note} />
        </aside>
        )}
      </div>
    </div>
  );
};
