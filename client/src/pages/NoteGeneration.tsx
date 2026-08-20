import React, { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import Swal from 'sweetalert2';
import toast from 'react-hot-toast';
import type { NoteGenerationBatch, NoteGenerationDraft } from '../types';
import { runtimeConfig } from '../config/runtime';
import {
  approveGenerationDraft,
  approveSelectedGenerationDrafts,
  createGenerationBatch,
  loadGenerationBatch,
  rejectGenerationDraft,
  rejectSelectedGenerationDrafts,
  updateGenerationDraft,
} from '../features/noteGeneration/noteGenerationApi';
import { GenerationUploadPanel } from '../features/noteGeneration/components/GenerationUploadPanel';
import { GenerationDraftCard } from '../features/noteGeneration/components/GenerationDraftCard';
import { GenerationReviewModal } from '../features/noteGeneration/components/GenerationReviewModal';
import type { GenerationDraftFormState } from '../features/noteGeneration/types';

export const NoteGeneration: React.FC = () => {
  const { batchId } = useParams();
  const navigate = useNavigate();

  const [batch, setBatch] = useState<NoteGenerationBatch | null>(null);
  const [files, setFiles] = useState<File[]>([]);
  const [loadingBatch, setLoadingBatch] = useState(true);
  const [generating, setGenerating] = useState(false);
  const [savingDraft, setSavingDraft] = useState(false);
  const [selectedDraftIds, setSelectedDraftIds] = useState<number[]>([]);
  const [activeDraft, setActiveDraft] = useState<NoteGenerationDraft | null>(null);

  const drafts = useMemo(() => batch?.drafts || [], [batch?.drafts]);
  const pendingDrafts = useMemo(
    () => drafts.filter((draft) => !draft.is_approved && !draft.is_rejected),
    [drafts]
  );

  useEffect(() => {
    const load = async () => {
      setLoadingBatch(true);
      try {
        const result = batchId ? await loadGenerationBatch(Number(batchId)) : null;
        setBatch(result);
        setSelectedDraftIds((result?.drafts || []).filter((draft) => draft.is_selected && !draft.is_approved && !draft.is_rejected).map((draft) => draft.id));
      } catch {
        toast.error('Failed to load note generation workspace');
      } finally {
        setLoadingBatch(false);
      }
    };

    load();
  }, [batchId]);

  const stats = useMemo(() => ({
    docs: batch?.documents?.length || batch?.source_documents_count || 0,
    awaitingReview: pendingDrafts.length,
    approved: drafts.filter((draft) => draft.is_approved).length,
    rejected: drafts.filter((draft) => draft.is_rejected).length,
    errors: batch?.error_count || 0,
  }), [batch, drafts, pendingDrafts.length]);

  const refreshBatch = async (targetBatchId?: number) => {
    if (!targetBatchId) {
      setBatch(null);
      setSelectedDraftIds([]);
      return null;
    }

    const result = await loadGenerationBatch(targetBatchId);
    setBatch(result);
    setSelectedDraftIds((result?.drafts || []).filter((draft) => draft.is_selected && !draft.is_approved && !draft.is_rejected).map((draft) => draft.id));
    return result;
  };

  const clearCompletedBatch = (updatedBatch: NoteGenerationBatch | null) => {
    const hasPendingDrafts = (updatedBatch?.drafts || []).some((draft) => !draft.is_approved && !draft.is_rejected);
    if (hasPendingDrafts) {
      return false;
    }

    setBatch(null);
    setSelectedDraftIds([]);
    setActiveDraft(null);
    navigate('/generate-notes', { replace: true });
    return true;
  };

  const handleGenerate = async () => {
    if (files.length === 0) {
      toast.error('Please choose at least one PDF');
      return;
    }

    setGenerating(true);
    toast.loading('Generating draft notes...', { id: 'generate-notes' });
    try {
      const result = await createGenerationBatch(files);
      setBatch(result);
      setSelectedDraftIds((result?.drafts || []).filter((draft) => draft.is_selected && !draft.is_approved && !draft.is_rejected).map((draft) => draft.id));
      setFiles([]);
      toast.success('Upload queued. Check Activity for progress.', { id: 'generate-notes' });
      navigate('/activity');
    } catch {
      toast.error('Failed to generate drafts', { id: 'generate-notes' });
    } finally {
      setGenerating(false);
    }
  };

  const handleToggleSelect = (draftId: number) => {
    setSelectedDraftIds((current) =>
      current.includes(draftId) ? current.filter((id) => id !== draftId) : [...current, draftId]
    );
  };

  const handleOpenDraft = (draft: NoteGenerationDraft) => {
    setActiveDraft(draft);
  };

  const handleSaveDraft = async (form: GenerationDraftFormState) => {
    if (!activeDraft) return;
    setSavingDraft(true);
    try {
      const updated = await updateGenerationDraft(activeDraft.id, form);
      setActiveDraft(updated as NoteGenerationDraft);
      await refreshBatch(batch?.id);
      toast.success('Draft saved');
    } catch {
      toast.error('Failed to save draft');
    } finally {
      setSavingDraft(false);
    }
  };

  const handleApproveDraft = async (form: GenerationDraftFormState) => {
    if (!activeDraft) return;
    setSavingDraft(true);
    try {
      await updateGenerationDraft(activeDraft.id, form);
      await approveGenerationDraft(activeDraft.id);
      const updatedBatch = await refreshBatch(batch?.id);
      setActiveDraft(null);
      toast.success(clearCompletedBatch(updatedBatch) ? 'Draft approved. This batch is complete.' : 'Draft approved');
    } catch {
      toast.error('Failed to approve draft');
    } finally {
      setSavingDraft(false);
    }
  };

  const handleRejectDraft = async () => {
    if (!activeDraft) return;
    const confirmation = await Swal.fire({
      title: 'Reject draft?',
      text: 'It will be removed from this batch review queue.',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Reject draft',
      confirmButtonColor: '#EF4444',
      cancelButtonColor: '#64748B',
      background: 'var(--bg-secondary)',
      color: 'var(--text-primary)',
    });
    if (!confirmation.isConfirmed) return;

    setSavingDraft(true);
    try {
      await rejectGenerationDraft(activeDraft.id);
      const updatedBatch = await refreshBatch(batch?.id);
      setActiveDraft(null);
      toast.success(clearCompletedBatch(updatedBatch) ? 'Draft rejected. This batch is complete.' : 'Draft rejected');
    } catch {
      toast.error('Failed to reject draft');
    } finally {
      setSavingDraft(false);
    }
  };

  const handleApproveSelected = async () => {
    if (!batch?.id || selectedDraftIds.length === 0) {
      toast.error('Select at least one draft');
      return;
    }

    setSavingDraft(true);
    toast.loading('Approving selected drafts...', { id: 'approve-drafts' });
    try {
      await approveSelectedGenerationDrafts(batch.id, selectedDraftIds);
      const updatedBatch = await refreshBatch(batch.id);
      toast.success(clearCompletedBatch(updatedBatch) ? 'Selected drafts approved. This batch is complete.' : 'Selected drafts approved', { id: 'approve-drafts' });
    } catch {
      toast.error('Failed to approve selected drafts', { id: 'approve-drafts' });
    } finally {
      setSavingDraft(false);
    }
  };

  const handleRejectSelected = async () => {
    if (!batch?.id || selectedDraftIds.length === 0) {
      toast.error('Select at least one draft');
      return;
    }

    const confirmation = await Swal.fire({
      title: `Reject ${selectedDraftIds.length} draft${selectedDraftIds.length === 1 ? '' : 's'}?`,
      text: 'Rejected drafts will be removed from this batch review queue.',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Reject selected',
      confirmButtonColor: '#EF4444',
      cancelButtonColor: '#64748B',
      background: 'var(--bg-secondary)',
      color: 'var(--text-primary)',
    });
    if (!confirmation.isConfirmed) return;

    setSavingDraft(true);
    toast.loading('Rejecting selected drafts...', { id: 'reject-drafts' });
    try {
      await rejectSelectedGenerationDrafts(batch.id, selectedDraftIds);
      const updatedBatch = await refreshBatch(batch.id);
      toast.success(clearCompletedBatch(updatedBatch) ? 'Selected drafts rejected. This batch is complete.' : 'Selected drafts rejected', { id: 'reject-drafts' });
    } catch {
      toast.error('Failed to reject selected drafts', { id: 'reject-drafts' });
    } finally {
      setSavingDraft(false);
    }
  };

  const handleSelectAll = () => {
    const selectableIds = pendingDrafts.map((draft) => draft.id);
    setSelectedDraftIds((current) => current.length === selectableIds.length ? [] : selectableIds);
  };

  if (!runtimeConfig.enableAI) {
    return (
      <div className="rounded-3xl border border-dashed border-border bg-surface/40 p-10 text-center">
        <h2 className="text-2xl font-bold text-text-primary">Note generation is disabled</h2>
        <p className="mt-2 text-sm text-text-secondary">
          This workspace is only available when AI is enabled in the current environment.
        </p>
      </div>
    );
  }

  if (loadingBatch) {
    return (
      <div className="space-y-6">
        <div className="h-40 animate-pulse rounded-3xl border border-border bg-surface" />
        <div className="grid gap-4 lg:grid-cols-2">
          <div className="h-64 animate-pulse rounded-3xl border border-border bg-surface" />
          <div className="h-64 animate-pulse rounded-3xl border border-border bg-surface" />
        </div>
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
              <span>Generate Notes</span>
            </div>
            <h1 className="text-3xl font-black tracking-tight text-text-primary">Generate notes from documents</h1>
            <p className="max-w-3xl text-sm leading-7 text-text-secondary">
              Upload PDFs, let CloudNotes draft candidate notes, and review each draft before it becomes a real note.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <span className="mr-1 text-xs font-semibold uppercase tracking-[0.16em] text-text-secondary">
              {batch ? `This batch #${batch.id}` : 'New batch'}
            </span>
            <span className="rounded-full border border-border bg-background px-3 py-1 text-xs font-semibold text-text-secondary">Source PDFs: {stats.docs}</span>
            <span className="rounded-full border border-amber-500/20 bg-amber-500/10 px-3 py-1 text-xs font-semibold text-amber-600">Awaiting review: {stats.awaitingReview}</span>
            <span className="rounded-full border border-emerald-500/20 bg-emerald-500/10 px-3 py-1 text-xs font-semibold text-emerald-600">Approved: {stats.approved}</span>
            {stats.rejected > 0 && (
              <span className="rounded-full border border-red-500/20 bg-red-500/10 px-3 py-1 text-xs font-semibold text-red-500">Rejected: {stats.rejected}</span>
            )}
            {stats.errors > 0 && (
              <span className="rounded-full border border-red-500/20 bg-red-500/10 px-3 py-1 text-xs font-semibold text-red-500">Errors: {stats.errors}</span>
            )}
          </div>
        </div>
      </div>

      <GenerationUploadPanel files={files} onFilesChange={setFiles} onGenerate={handleGenerate} loading={generating} />

      {batch && (
        <div className="rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
            <div>
              <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Draft Review Queue</h2>
              <p className="mt-1 text-sm text-text-secondary">
                Review, edit, approve, or reject the drafts that are still awaiting a decision.
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                onClick={handleSelectAll}
                disabled={pendingDrafts.length === 0}
                className="rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent disabled:cursor-not-allowed disabled:opacity-60"
              >
                {pendingDrafts.length > 0 && selectedDraftIds.length === pendingDrafts.length ? 'Clear selection' : 'Select all'}
              </button>
              <button
                type="button"
                onClick={handleApproveSelected}
                disabled={selectedDraftIds.length === 0 || savingDraft}
                className="rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover disabled:cursor-not-allowed disabled:bg-accent/60"
              >
                Approve selected ({selectedDraftIds.length})
              </button>
              <button
                type="button"
                onClick={handleRejectSelected}
                disabled={selectedDraftIds.length === 0 || savingDraft}
                className="rounded-xl border border-red-500/30 bg-red-500/5 px-4 py-2.5 text-sm font-semibold text-red-500 transition-all hover:bg-red-500/10 disabled:cursor-not-allowed disabled:opacity-60"
              >
                Reject selected ({selectedDraftIds.length})
              </button>
            </div>
          </div>

          {batch.status !== 'ready' && batch.status !== 'partial' && batch.status !== 'failed' && (
            <div className="mt-5 rounded-2xl border border-border bg-background p-4">
              <p className="text-sm font-semibold text-text-primary">Generation is still in progress.</p>
              <p className="mt-1 text-sm text-text-secondary">
                You can watch the queue in Activity and come back here when the drafts are ready.
              </p>
              <Link
                to="/activity"
                className="mt-3 inline-flex rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover"
              >
                Go to Activity
              </Link>
            </div>
          )}

          <div className="mt-5 grid gap-4 xl:grid-cols-2">
            {pendingDrafts.length > 0 ? pendingDrafts.map((draft) => (
              <GenerationDraftCard
                key={draft.id}
                draft={draft}
                selected={selectedDraftIds.includes(draft.id)}
                onToggleSelect={handleToggleSelect}
                onOpen={handleOpenDraft}
              />
            )) : (
              <div className="col-span-full rounded-3xl border border-dashed border-border bg-background p-8 text-center text-text-secondary">
                All generated drafts in this batch have been reviewed.
              </div>
            )}
          </div>
        </div>
      )}

      <GenerationReviewModal
        draft={activeDraft}
        onClose={() => setActiveDraft(null)}
        onSave={handleSaveDraft}
        onApprove={handleApproveDraft}
        onReject={handleRejectDraft}
        saving={savingDraft}
      />
    </div>
  );
};
