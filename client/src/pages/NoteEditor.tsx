import React, { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import DOMPurify from 'dompurify';
import toast from 'react-hot-toast';
import type { Note, Selection } from '../types';
import { createNote, loadEditorSelections, loadNoteDetail, updateNote } from '../features/notes/notesApi';
import type { NoteFormState } from '../features/notes/types';
import { NoteInsightPanel } from '../features/notes/components/NoteInsightPanel';
import { RichTextEditor } from '../features/notes/components/RichTextEditor';
import { runtimeConfig } from '../config/runtime';

const emptyForm = (): NoteFormState => ({
  title: '',
  description: '',
  statusId: 1,
  dueDate: '',
  isPinned: false,
  attachment: null,
  deleteAttachment: false,
});

export const NoteEditor: React.FC = () => {
  const { noteId } = useParams();
  const navigate = useNavigate();
  const isEditMode = Boolean(noteId);

  const [form, setForm] = useState<NoteFormState>(emptyForm);
  const [currentNote, setCurrentNote] = useState<Note | null>(null);
  const [statuses, setStatuses] = useState<Selection[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [titleTouched, setTitleTouched] = useState(false);

  const titleError = useMemo(() => {
    if (!titleTouched) return '';
    return form.title.trim() ? '' : 'Title is required';
  }, [form.title, titleTouched]);

  useEffect(() => {
    const load = async () => {
      setLoading(true);
      try {
        const [{ statuses }, note] = await Promise.all([
          loadEditorSelections(),
          noteId ? loadNoteDetail(Number(noteId)) : Promise.resolve(null),
        ]);

        setStatuses(statuses);

        const initialStatus = statuses[0]?.id ?? 1;

        if (note) {
          setCurrentNote(note);
          setForm({
            title: note.title || '',
            description: note.description || '',
            statusId: note.status_id || initialStatus,
            dueDate: note.due_date ? new Date(note.due_date).toISOString().split('T')[0] : '',
            isPinned: !!note.is_pinned,
            attachment: null,
            deleteAttachment: false,
          });
        } else {
          setCurrentNote(null);
          setForm({
            ...emptyForm(),
            statusId: initialStatus,
          });
        }
      } catch {
        toast.error('Failed to load editor data');
      } finally {
        setLoading(false);
      }
    };

    load();
  }, [noteId]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setTitleTouched(true);

    if (!form.title.trim()) {
      toast.error('Title is required');
      return;
    }

    setSaving(true);
    try {
      const payload = {
        ...form,
        description: DOMPurify.sanitize(form.description),
      };

      const response = isEditMode && noteId
        ? await updateNote(Number(noteId), payload)
        : await createNote(payload);

      toast.success(isEditMode ? 'Note updated successfully' : 'Note created successfully');
      const nextId = response?.id || noteId;
      if (nextId) {
        navigate(`/notes/${nextId}`);
      } else {
        navigate('/notes');
      }
    } catch {
      toast.error('Failed to save note');
    } finally {
      setSaving(false);
    }
  };

  if (loading) {
    return (
      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.25fr)_minmax(320px,0.75fr)]">
        <div className="h-[680px] animate-pulse rounded-3xl border border-border bg-surface" />
        <div className="h-[680px] animate-pulse rounded-3xl border border-border bg-surface" />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none lg:flex-row lg:items-start lg:justify-between">
        <div className="space-y-2">
          <div className="flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.2em] text-text-secondary">
            <Link to="/notes" className="text-accent hover:underline">
              Notes
            </Link>
            <span>/</span>
            <span>{isEditMode ? 'Edit note' : 'New note'}</span>
          </div>
          <h1 className="text-3xl font-black tracking-tight text-text-primary">
            {isEditMode ? 'Edit note' : 'Create a note'}
          </h1>
          <p className="max-w-2xl text-sm leading-7 text-text-secondary">
            Use the editor to shape the note content, then let the AI pipeline generate summary, topics, keywords, tags, and related notes after save.
          </p>
        </div>

        <div className="flex flex-wrap gap-2">
          {currentNote?.id && (
            <Link
              to={`/notes/${currentNote.id}`}
              className="rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent"
            >
              View note
            </Link>
          )}
          <button
            type="submit"
            form="note-editor-form"
            disabled={saving}
            className="rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover disabled:cursor-not-allowed disabled:bg-accent/60"
          >
            {saving ? 'Saving...' : 'Save note'}
          </button>
        </div>
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(320px,0.85fr)]">
        <form id="note-editor-form" onSubmit={handleSubmit} className="space-y-6 rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="space-y-2 sm:col-span-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Title *</span>
              <input
                type="text"
                value={form.title}
                onChange={(e) => setForm((prev) => ({ ...prev, title: e.target.value }))}
                onBlur={() => setTitleTouched(true)}
                className={`w-full rounded-xl border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all ${
                  titleError ? 'border-red-500 focus:border-red-500' : 'border-border focus:border-accent'
                }`}
                placeholder="Give the note a clear title"
              />
              {titleError && <p className="text-xs text-red-500">{titleError}</p>}
            </label>

            <label className="space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Status</span>
              <select
                value={form.statusId}
                onChange={(e) => setForm((prev) => ({ ...prev, statusId: Number(e.target.value) }))}
                className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
              >
                {statuses.map((status) => (
                  <option key={status.id} value={status.id}>
                    {status.name}
                  </option>
                ))}
              </select>
            </label>

            <label className="space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Due date</span>
              <input
                type="date"
                value={form.dueDate}
                onChange={(e) => setForm((prev) => ({ ...prev, dueDate: e.target.value }))}
                className="w-full rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
              />
            </label>

            <label className="flex items-center gap-3 self-end rounded-xl border border-border bg-background px-4 py-3">
              <input
                type="checkbox"
                checked={form.isPinned}
                onChange={(e) => setForm((prev) => ({ ...prev, isPinned: e.target.checked }))}
                className="h-4 w-4 rounded border-border text-accent focus:ring-accent"
              />
              <span className="text-sm text-text-primary">Pin this note</span>
            </label>
          </div>

          <div className="space-y-3">
            <div className="flex items-center justify-between gap-3">
              <div>
                <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Content</h2>
                <p className="mt-1 text-xs text-text-secondary">
                  The editor keeps structure readable while still saving rich HTML content.
                </p>
              </div>
              {currentNote?.attachment_name && !form.attachment && !form.deleteAttachment && isEditMode && (
                <button
                  type="button"
                  onClick={() => setForm((prev) => ({ ...prev, deleteAttachment: true }))}
                  className="rounded-lg border border-red-500/20 bg-red-500/5 px-3 py-2 text-xs font-semibold text-red-500"
                >
                  Remove attachment
                </button>
              )}
            </div>

            <RichTextEditor
              value={form.description}
              onChange={(value) => setForm((prev) => ({ ...prev, description: value }))}
              placeholder="Compose your note here..."
            />
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <label className="space-y-2">
              <span className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Attachment</span>
              <input
                type="file"
                accept=".pdf"
                onChange={(e) => {
                  const file = e.target.files?.[0] || null;
                  setForm((prev) => ({
                    ...prev,
                    attachment: file,
                    deleteAttachment: file ? false : prev.deleteAttachment,
                  }));
                }}
                className="w-full cursor-pointer rounded-xl border border-border bg-background px-4 py-3 text-sm text-text-primary file:mr-3 file:rounded-lg file:border-0 file:bg-accent/10 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-accent"
              />
              {isEditMode && currentNote?.attachment_name && !form.attachment && !form.deleteAttachment && (
                <p className="text-xs text-text-secondary">
                  Current file: {currentNote.attachment_name}
                </p>
              )}
              {form.deleteAttachment && (
                <p className="text-xs text-red-500">The existing attachment will be removed on save.</p>
              )}
            </label>
          </div>
        </form>

        {runtimeConfig.enableAI && (
          <aside className="space-y-4">
            {isEditMode && currentNote ? (
              <NoteInsightPanel note={currentNote} />
            ) : (
              <div className="rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
                <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">AI Preview</h2>
                <p className="mt-3 text-sm leading-7 text-text-secondary">
                  After you save, the note will be processed into chunked embeddings, summary, topics, keywords, tags, and related-note suggestions.
                </p>
                <div className="mt-4 rounded-2xl border border-dashed border-border bg-background p-4">
                  <p className="text-sm font-semibold text-text-primary">What gets generated</p>
                  <ul className="mt-3 space-y-2 text-sm text-text-secondary">
                    <li>Summary</li>
                    <li>Tags</li>
                    <li>Keywords</li>
                    <li>Topics</li>
                    <li>Suggested related notes</li>
                  </ul>
                </div>
              </div>
            )}
          </aside>
        )}
      </div>
    </div>
  );
};
