import React from 'react';

interface GenerationUploadPanelProps {
  files: File[];
  onFilesChange: (files: File[]) => void;
  onGenerate: () => void;
  loading: boolean;
}

export const GenerationUploadPanel: React.FC<GenerationUploadPanelProps> = ({
  files,
  onFilesChange,
  onGenerate,
  loading,
}) => {
  return (
    <div className="rounded-3xl border border-border bg-surface p-6 shadow-light-card dark:shadow-none">
      <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div>
          <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Document Upload</h2>
          <p className="mt-2 max-w-2xl text-sm leading-7 text-text-secondary">
            Upload one or more PDFs. CloudNotes will extract the text, generate draft notes, and let you review the results before anything is saved.
          </p>
        </div>

        <button
          type="button"
          onClick={onGenerate}
          disabled={loading || files.length === 0}
          className="rounded-xl bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-all hover:bg-accent-hover disabled:cursor-not-allowed disabled:bg-accent/60"
        >
          {loading ? 'Generating...' : 'Generate drafts'}
        </button>
      </div>

      <label className="mt-5 block rounded-3xl border border-dashed border-border bg-background p-6 text-center transition-all hover:border-accent/40">
        <input
          type="file"
          multiple
          accept=".pdf"
          onChange={(event) => onFilesChange(Array.from(event.target.files || []))}
          className="sr-only"
        />
        <i className="ti ti-file-upload text-3xl text-accent" />
        <p className="mt-3 text-sm font-semibold text-text-primary">Drop PDFs here or click to choose files</p>
        <p className="mt-1 text-xs text-text-secondary">Multiple documents are supported.</p>
      </label>

      {files.length > 0 && (
        <div className="mt-4 flex flex-wrap gap-2">
          {files.map((file) => (
            <span key={file.name} className="rounded-full border border-border bg-background px-3 py-1 text-xs font-semibold text-text-secondary">
              {file.name}
            </span>
          ))}
        </div>
      )}
    </div>
  );
};
