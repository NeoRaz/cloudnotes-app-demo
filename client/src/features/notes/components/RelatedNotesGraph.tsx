import React, { useMemo } from 'react';
import { Link } from 'react-router-dom';
import type { NoteGraph, NoteGraphNode } from '../../../types';
import { runtimeConfig } from '../../../config/runtime';

interface RelatedNotesGraphProps {
  graph: NoteGraph | null;
  onTogglePinRelationship?: (targetNoteId: number, pinned: boolean) => Promise<void> | void;
}

interface PositionedNode extends NoteGraphNode {
  x: number;
  y: number;
  ring: 'inner' | 'outer';
}

const getEdgeTone = (relationshipType: string) => {
  switch (relationshipType) {
    case 'same_control':
      return 'text-violet-300';
    case 'family_related':
    case 'family_semantic_related':
      return 'text-fuchsia-300';
    case 'topic_related':
      return 'text-sky-300';
    case 'keyword_related':
      return 'text-amber-300';
    case 'tag_related':
      return 'text-emerald-300';
    case 'composite_related':
      return 'text-fuchsia-300';
    case 'bridge_related':
      return 'text-cyan-300';
    default:
      return 'text-cyan-300';
  }
};

const getNodeTone = (kind: PositionedNode['kind']) => {
  switch (kind) {
    case 'center':
      return 'border-accent/30 bg-accent text-white shadow-accent/20';
    case 'bridge':
      return 'border-cyan-400/25 bg-cyan-500/5 text-text-primary hover:border-cyan-400/40';
    default:
      return 'border-border bg-surface text-text-primary hover:border-accent/30';
  }
};

export const RelatedNotesGraph: React.FC<RelatedNotesGraphProps> = ({ graph, onTogglePinRelationship }) => {
  const layout = useMemo(() => {
    if (!graph) {
      return null;
    }

    const center = graph.nodes.find((node) => node.kind === 'center') || graph.nodes[0];
    const related = graph.nodes.filter((node) => node.kind === 'related');
    const bridge = graph.nodes.filter((node) => node.kind === 'bridge');
    const centerPosition = { ...center, x: 50, y: 50, ring: 'inner' } as PositionedNode;

    const positions: PositionedNode[] = [centerPosition];
    const placeNodes = (nodes: NoteGraphNode[], radius: number, ring: 'inner' | 'outer', angleOffset = 0) => {
      const angleStep = nodes.length > 0 ? (Math.PI * 2) / nodes.length : 0;
      nodes.forEach((node, index) => {
        const angle = angleStep * index - Math.PI / 2 + angleOffset;
        const x = 50 + radius * Math.cos(angle);
        const y = 50 + radius * Math.sin(angle);
        positions.push({ ...node, x, y, ring });
      });
    };

    placeNodes(related, related.length <= 3 ? 24 : related.length <= 6 ? 29 : 33, 'inner');
    placeNodes(bridge, bridge.length <= 3 ? 40 : bridge.length <= 6 ? 44 : 47, 'outer', Math.PI / Math.max(bridge.length || 1, 1));

    const positionMap = new Map<number, PositionedNode>();
    positions.forEach((node) => positionMap.set(node.id, node));

    return {
      nodes: positions,
      positionMap,
    };
  }, [graph]);

  if (!runtimeConfig.enableAI || !graph || !layout) {
    return null;
  }

  const edges = graph.edges
    .map((edge) => {
      const source = layout.positionMap.get(edge.source);
      const target = layout.positionMap.get(edge.target);
      if (!source || !target) return null;
      return { ...edge, sourceNode: source, targetNode: target };
    })
    .filter(Boolean) as Array<
    NoteGraph['edges'][number] & {
      sourceNode: PositionedNode;
      targetNode: PositionedNode;
    }
  >;

  const recommendations = graph.recommendations || [];
  const centerNoteId = graph.center_note?.id;

  return (
    <div className="rounded-3xl border border-border bg-surface p-5 shadow-light-card dark:shadow-none">
      <div className="flex items-center justify-between gap-3">
        <div>
          <h2 className="text-sm font-bold uppercase tracking-[0.2em] text-text-secondary">Related Notes Graph</h2>
          <p className="mt-1 text-xs text-text-secondary">
            Network view of the current note, its direct neighbors, and second-hop bridge notes.
          </p>
        </div>
        <span className="rounded-full border border-border bg-background px-3 py-1 text-xs font-semibold text-text-secondary">
          {edges.length} edge{edges.length === 1 ? '' : 's'}
        </span>
      </div>

      <div className="mt-3 flex flex-wrap gap-2 text-[0.68rem] font-semibold uppercase tracking-[0.18em] text-text-secondary">
        <span className="rounded-full border border-border bg-background px-2.5 py-1">Inner ring: direct links</span>
        <span className="rounded-full border border-border bg-background px-2.5 py-1">Outer ring: bridge links</span>
        <span className="rounded-full border border-border bg-background px-2.5 py-1">Pinned edges stay fixed</span>
      </div>

      <div className="mt-5 rounded-3xl border border-border bg-background p-4">
        <div className="relative aspect-square w-full overflow-hidden rounded-2xl bg-[radial-gradient(circle_at_center,rgba(59,130,246,0.15),transparent_55%),linear-gradient(135deg,rgba(15,23,42,0.02),rgba(255,255,255,0))]">
          <svg className="absolute inset-0 h-full w-full">
            {edges.map((edge, index) => {
              const strokeClass = getEdgeTone(edge.relationship_type);
              const x1 = edge.sourceNode.x;
              const y1 = edge.sourceNode.y;
              const x2 = edge.targetNode.x;
              const y2 = edge.targetNode.y;

              return (
                <line
                  key={`${edge.source}-${edge.target}-${index}`}
                  x1={`${x1}%`}
                  y1={`${y1}%`}
                  x2={`${x2}%`}
                  y2={`${y2}%`}
                  stroke="currentColor"
                  className={strokeClass}
                  strokeOpacity={edge.is_pinned ? '0.95' : '0.55'}
                  strokeWidth={edge.is_pinned || edge.sourceNode.kind === 'center' || edge.targetNode.kind === 'center' ? 2.5 : 1.4}
                  strokeDasharray={edge.relationship_type === 'semantic_related' || edge.relationship_type === 'same_control' ? '0' : '4 3'}
                >
                  <title>
                    {edge.relationship_type} - {edge.explanation || `Score ${(edge.score * 100).toFixed(0)}%`}
                  </title>
                </line>
              );
            })}
          </svg>

          {layout.nodes.map((node) => {
            const isCenter = node.kind === 'center';
            const sizeClass = isCenter ? 'w-[220px]' : node.kind === 'bridge' ? 'w-[170px]' : 'w-[180px]';

            return (
              <Link
                key={node.id}
                to={`/notes/${node.id}`}
                className={`absolute -translate-x-1/2 -translate-y-1/2 rounded-2xl border px-3 py-2 text-left shadow-md transition-all hover:scale-105 ${getNodeTone(node.kind)} ${sizeClass} ${isCenter ? 'z-20' : 'z-10'}`}
                style={{
                  left: `${node.x}%`,
                  top: `${node.y}%`,
                }}
                title={node.explanation || node.summary || node.title}
              >
                <div className="flex items-center justify-between gap-2">
                  <p className="line-clamp-1 text-sm font-bold">{node.title}</p>
                  <div className="flex items-center gap-1">
                    {node.is_pinned && (
                      <span className="rounded-full bg-white/15 px-2 py-0.5 text-[0.65rem] font-semibold">Pinned</span>
                    )}
                    {typeof node.score === 'number' && !isCenter && (
                      <span className="rounded-full bg-white/15 px-2 py-0.5 text-[0.65rem] font-semibold">
                        {Math.round(node.score * 100)}%
                      </span>
                    )}
                  </div>
                </div>

                <div className="mt-1 flex flex-wrap gap-1">
                  {node.control_code && (
                    <span className="rounded-full bg-white/10 px-2 py-0.5 text-[0.62rem] font-semibold uppercase tracking-[0.12em]">
                      {node.control_code}
                    </span>
                  )}
                  {!isCenter && node.hop_count === 2 && (
                    <span className="rounded-full bg-white/10 px-2 py-0.5 text-[0.62rem] font-semibold uppercase tracking-[0.12em]">
                      Bridge
                    </span>
                  )}
                  {!isCenter && node.relationship_type && (
                    <span className="rounded-full bg-white/10 px-2 py-0.5 text-[0.62rem] font-semibold uppercase tracking-[0.12em]">
                      {node.relationship_type.replaceAll('_', ' ')}
                    </span>
                  )}
                </div>

                {node.summary && (
                  <p className={`mt-1 line-clamp-2 text-[0.72rem] leading-5 ${isCenter ? 'text-white/80' : 'text-text-secondary'}`}>
                    {node.summary}
                  </p>
                )}

                {!isCenter && node.via_note_title && node.hop_count === 2 && (
                  <p className="mt-2 text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-text-secondary">
                    via {node.via_note_title}
                  </p>
                )}
              </Link>
            );
          })}
        </div>
      </div>

      {recommendations.length > 0 && (
        <div className="mt-5 space-y-3">
          <div className="flex items-center justify-between">
            <h3 className="text-sm font-bold text-text-primary">Recommended Notes</h3>
            <span className="text-xs text-text-secondary">Direct links and bridge paths</span>
          </div>
          {recommendations.map((item) => {
            const pinned = !!item.is_pinned;

            return (
              <div
                key={item.note_id}
                className="rounded-2xl border border-border bg-background p-4 transition-all hover:border-accent/30 hover:shadow-md"
              >
                <Link to={`/notes/${item.note_id}`} className="block">
                  <div className="flex items-start justify-between gap-3">
                    <div>
                      <p className="font-semibold text-text-primary">{item.title || `Note #${item.note_id}`}</p>
                      <p className="mt-1 line-clamp-2 text-sm leading-6 text-text-secondary">
                        {item.summary || 'No summary available.'}
                      </p>
                    </div>
                    <div className="flex flex-col items-end gap-1">
                      <span className="rounded-full bg-accent/10 px-2.5 py-1 text-[0.7rem] font-semibold text-accent">
                        {Math.round((item.score || 0) * 100)}%
                      </span>
                      <span className="text-[0.65rem] uppercase tracking-[0.18em] text-text-secondary">
                        {item.relationship_type?.replaceAll('_', ' ') || 'related'}
                      </span>
                    </div>
                  </div>

                  {item.explanation && (
                    <p className="mt-3 text-xs leading-5 text-text-secondary">
                      {item.explanation}
                    </p>
                  )}

                  <div className="mt-3 flex flex-wrap items-center gap-2 text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-text-secondary">
                    {item.hop_count === 2 && item.via_note_title && (
                      <span className="rounded-full border border-border bg-surface px-2 py-1">
                        via {item.via_note_title}
                      </span>
                    )}
                    {item.is_manual && (
                      <span className="rounded-full border border-border bg-surface px-2 py-1">Manual</span>
                    )}
                    {item.is_pinned && (
                      <span className="rounded-full border border-amber-500/20 bg-amber-500/10 px-2 py-1 text-amber-600">
                        Pinned
                      </span>
                    )}
                  </div>
                </Link>

                {onTogglePinRelationship && centerNoteId && (
                  <div className="mt-3 flex justify-end">
                    <button
                      type="button"
                      onClick={async (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        await onTogglePinRelationship(item.note_id, !pinned);
                      }}
                      className="rounded-xl border border-border bg-surface px-3 py-2 text-xs font-semibold text-text-primary transition-all hover:border-accent/30 hover:text-accent"
                    >
                      {pinned ? 'Unpin relationship' : 'Pin relationship'}
                    </button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
};
