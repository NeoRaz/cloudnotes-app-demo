import React, { useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import Swal from 'sweetalert2';
import toast from 'react-hot-toast';
import type { Note } from '../types';
import { deleteNote, loadUserNotes } from '../features/notes/notesApi';
import { NoteCard } from '../features/notes/components/NoteCard';
import { runtimeConfig } from '../config/runtime';

type SortKey = 'date-desc' | 'date-asc' | 'title-asc' | 'title-desc';

export const Notes: React.FC = () => {
  const navigate = useNavigate();
  const [notes, setNotes] = useState<Note[]>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [sortBy, setSortBy] = useState<SortKey>('date-desc');
  const [filterStatus, setFilterStatus] = useState<number | null>(null);
  const [filterPinned, setFilterPinned] = useState<boolean | null>(null);

  useEffect(() => {
    const load = async () => {
      try {
        const data = await loadUserNotes();
        setNotes(data);
      } catch {
        toast.error('Failed to load notes');
      } finally {
        setLoading(false);
      }
    };

    load();
  }, []);

  const statusGroups = useMemo(() => {
    const map = new Map<number, { id: number; name: string; count: number }>();
    notes.forEach((note) => {
      if (!note.status_id) return;
      const existing = map.get(note.status_id);
      const name = note.status?.name || `Status ${note.status_id}`;
      map.set(note.status_id, {
        id: note.status_id,
        name,
        count: (existing?.count || 0) + 1,
      });
    });
    return Array.from(map.values()).sort((a, b) => a.name.localeCompare(b.name));
  }, [notes]);

  const filteredNotes = useMemo(() => {
    let list = [...notes];

    if (filterStatus !== null) {
      list = list.filter((note) => note.status_id === filterStatus);
    }

    if (filterPinned !== null) {
      list = list.filter((note) => !!note.is_pinned === filterPinned);
    }

    if (search.trim()) {
      const query = search.toLowerCase();
      list = list.filter((note) => {
        const insight = runtimeConfig.enableAI ? note.insight : undefined;
        const searchable = [
          note.title,
          note.description,
          insight?.summary,
          ...(insight?.topics || []),
          ...(insight?.keywords || []),
          ...(insight?.tags || []),
        ]
          .filter(Boolean)
          .join(' ')
          .toLowerCase();

        return searchable.includes(query);
      });
    }

    list.sort((a, b) => {
      if (a.is_pinned && !b.is_pinned) return -1;
      if (!a.is_pinned && b.is_pinned) return 1;

      if (sortBy === 'date-desc') return (Number(b.id) || 0) - (Number(a.id) || 0);
      if (sortBy === 'date-asc') return (Number(a.id) || 0) - (Number(b.id) || 0);
      if (sortBy === 'title-asc') return (a.title || '').localeCompare(b.title || '');
      if (sortBy === 'title-desc') return (b.title || '').localeCompare(a.title || '');
      return 0;
    });

    return list;
  }, [notes, search, sortBy, filterStatus, filterPinned]);

  const handleDelete = async (noteId: number) => {
    const result = await Swal.fire({
      title: 'Delete note?',
      text: 'This note and its attachment will be permanently removed.',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonColor: '#3B82F6',
      cancelButtonColor: '#EF4444',
      confirmButtonText: 'Yes, delete',
      background: 'var(--bg-secondary)',
      color: 'var(--text-primary)',
    });

    if (!result.isConfirmed) {
      return;
    }

    try {
      await deleteNote(noteId);
      setNotes((prev) => prev.filter((note) => note.id !== noteId));
      toast.success('Note deleted successfully');
    } catch {
      toast.error('Failed to delete note');
    }
  };

  return (
    <div className="space-y-6 animate-in fade-in duration-300">
      <div className="rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
        <div className="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
          <div className="space-y-2">
            <p className="text-xs font-bold uppercase tracking-[0.24em] text-text-secondary">Notes workspace</p>
            <h1 className="text-3xl font-black tracking-tight text-text-primary">My Notes</h1>
            <p className="max-w-2xl text-sm leading-7 text-text-secondary">
              Browse, search, and open notes as dedicated pages. Each note now carries AI-generated summaries, tags, keywords, topics, and related-note suggestions.
            </p>
          </div>

          <div className="flex flex-wrap gap-3">
            <button
              onClick={() => navigate('/notes/new')}
              className="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover"
            >
              <i className="ti ti-plus" />
              New note
            </button>
          </div>
        </div>
      </div>

      <div className="grid gap-6 xl:grid-cols-[minmax(280px,320px)_minmax(0,1fr)]">
        <aside className="space-y-4">
          <div className="rounded-3xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
            <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Filters</h2>

            <button
              onClick={() => {
                setFilterPinned(null);
                setFilterStatus(null);
              }}
              className="mt-4 flex w-full items-center justify-between rounded-xl border border-border bg-background px-4 py-3 text-sm font-semibold text-text-primary transition-all hover:border-accent/30"
            >
              <span>All notes</span>
              <span className="rounded-full border border-border px-2 py-0.5 text-xs text-text-secondary">{notes.length}</span>
            </button>

            <button
              onClick={() => setFilterPinned(true)}
              className={`mt-3 flex w-full items-center justify-between rounded-xl border px-4 py-3 text-sm font-semibold transition-all ${
                filterPinned === true
                  ? 'border-accent/30 bg-accent/10 text-accent'
                  : 'border-border bg-background text-text-primary hover:border-accent/30'
              }`}
            >
              <span>Pinned</span>
              <span className="rounded-full border border-border px-2 py-0.5 text-xs text-text-secondary">
                {notes.filter((note) => note.is_pinned).length}
              </span>
            </button>

            <div className="mt-5 space-y-2 border-t border-border/70 pt-5">
              <h3 className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Status</h3>
              {statusGroups.map((status) => (
                <button
                  key={status.id}
                  onClick={() => setFilterStatus(filterStatus === status.id ? null : status.id)}
                  className={`flex w-full items-center justify-between rounded-xl px-4 py-3 text-sm font-semibold transition-all ${
                    filterStatus === status.id
                      ? 'bg-accent/10 text-accent'
                      : 'bg-background text-text-primary hover:border-accent/30'
                  } border border-border`}
                >
                  <span>{status.name}</span>
                  <span className="rounded-full border border-border px-2 py-0.5 text-xs text-text-secondary">{status.count}</span>
                </button>
              ))}
            </div>
          </div>
        </aside>

        <section className="space-y-4">
          <div className="flex flex-col gap-3 rounded-3xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none lg:flex-row lg:items-center lg:justify-between">
            <div className="relative flex-1">
              <span className="absolute inset-y-0 left-0 flex items-center pl-3 text-text-secondary">
                <i className="ti ti-search text-lg" />
              </span>
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search note content, AI summary, tags, topics..."
                className="w-full rounded-xl border border-border bg-background py-3 pl-10 pr-4 text-sm text-text-primary outline-none transition-all focus:border-accent"
              />
            </div>

            <div className="flex items-center gap-2">
              <label className="text-xs font-bold uppercase tracking-[0.2em] text-text-secondary">Sort</label>
              <select
                value={sortBy}
                onChange={(e) => setSortBy(e.target.value as SortKey)}
                className="rounded-xl border border-border bg-background px-3 py-3 text-sm text-text-primary outline-none transition-all focus:border-accent"
              >
                <option value="date-desc">Newest first</option>
                <option value="date-asc">Oldest first</option>
                <option value="title-asc">Title A-Z</option>
                <option value="title-desc">Title Z-A</option>
              </select>
            </div>
          </div>

          {loading ? (
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
              {[...Array(6)].map((_, index) => (
                <div key={index} className="h-56 animate-pulse rounded-3xl border border-border bg-surface" />
              ))}
            </div>
          ) : filteredNotes.length === 0 ? (
            <div className="rounded-3xl border border-dashed border-border bg-surface/40 p-10 text-center">
              <i className="ti ti-file-text mb-3 block text-4xl text-text-secondary" />
              <h2 className="text-xl font-bold text-text-primary">No notes match your filters</h2>
              <p className="mt-2 text-sm text-text-secondary">
                Try clearing filters or create a new note to start building your workspace.
              </p>
              <button
                onClick={() => navigate('/notes/new')}
                className="mt-6 inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover"
              >
                <i className="ti ti-plus" />
                New note
              </button>
            </div>
          ) : (
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
              {filteredNotes.map((note) => (
                <NoteCard key={note.id} note={note} onDelete={handleDelete} />
              ))}
            </div>
          )}
        </section>
      </div>
    </div>
  );
};

export default Notes;
