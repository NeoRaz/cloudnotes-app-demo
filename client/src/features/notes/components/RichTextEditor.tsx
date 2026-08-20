import React, { useEffect, useRef } from 'react';

interface RichTextEditorProps {
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
}

const toolbarActions = [
  { command: 'bold', icon: 'ti-bold', title: 'Bold' },
  { command: 'italic', icon: 'ti-italic', title: 'Italic' },
  { command: 'underline', icon: 'ti-underline', title: 'Underline' },
  { command: 'insertUnorderedList', icon: 'ti-list', title: 'Bullet List' },
  { command: 'insertOrderedList', icon: 'ti-list-numbers', title: 'Numbered List' },
  { command: 'formatBlock', value: 'blockquote', icon: 'ti-quote', title: 'Quote' },
  { command: 'removeFormat', icon: 'ti-eraser', title: 'Clear Formatting' },
];

export const RichTextEditor: React.FC<RichTextEditorProps> = ({
  value,
  onChange,
  placeholder = 'Write something meaningful...',
}) => {
  const editorRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    const editor = editorRef.current;
    if (!editor) return;

    // A newly mounted contentEditable starts empty even when the controlled
    // value already has content, such as when reopening a draft review.
    if (editor.innerHTML !== value) {
      editor.innerHTML = value || '';
    }
  }, [value]);

  const execCommand = (command: string, commandValue?: string) => {
    editorRef.current?.focus();
    document.execCommand(command, false, commandValue);
    if (editorRef.current) {
      onChange(editorRef.current.innerHTML);
    }
  };

  return (
    <div className="overflow-hidden rounded-2xl border border-border bg-background shadow-sm">
      <div className="flex flex-wrap gap-2 border-b border-border/70 bg-surface/60 px-3 py-2">
        {toolbarActions.map((action) => (
          <button
            key={action.title}
            type="button"
            onClick={() => execCommand(action.command, action.value)}
            className="inline-flex items-center gap-1 rounded-lg border border-transparent px-3 py-1.5 text-xs font-semibold text-text-secondary transition-all hover:border-border hover:bg-background hover:text-text-primary"
            title={action.title}
          >
            <i className={`ti ${action.icon} text-sm`} />
            {action.title}
          </button>
        ))}
      </div>

      <div className="relative">
        {!value && (
          <div className="pointer-events-none absolute left-4 top-3 text-sm text-text-secondary/70">
            {placeholder}
          </div>
        )}
        <div
          ref={editorRef}
          contentEditable
          suppressContentEditableWarning
          onInput={() => {
            const html = editorRef.current?.innerHTML || '';
            onChange(html);
          }}
          onBlur={() => {
            const html = editorRef.current?.innerHTML || '';
            onChange(html);
          }}
          className="min-h-[320px] px-4 py-3 text-sm leading-7 text-text-primary outline-none"
        />
      </div>
    </div>
  );
};
