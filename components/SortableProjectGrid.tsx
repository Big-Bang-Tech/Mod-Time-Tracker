import React, { useEffect, useRef, useState } from 'react';
import {
  DndContext,
  DragOverlay,
  KeyboardSensor,
  MouseSensor,
  TouchSensor,
  closestCenter,
  useSensor,
  useSensors,
  type Announcements,
  type DragEndEvent,
  type DragStartEvent,
} from '@dnd-kit/core';
import {
  SortableContext,
  arrayMove,
  rectSortingStrategy,
  sortableKeyboardCoordinates,
  useSortable,
} from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { Project } from '../types';

export interface ProjectStats {
  totalSeconds: number;
  userCount: number;
  ownerName?: string;
}

interface SortableProjectGridProps {
  projects: Project[];
  statsFor: (project: Project) => ProjectStats;
  onSelect: (project: Project) => void;
  onReorder: (next: Project[]) => void;
}

const formatTime = (seconds: number) => {
  const h = Math.floor(seconds / 3600);
  const m = Math.floor((seconds % 3600) / 60);
  return `${h}h ${m}m`;
};

const usePrefersReducedMotion = () => {
  const [reduced, setReduced] = useState(
    () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
  );
  useEffect(() => {
    const mq = window.matchMedia('(prefers-reduced-motion: reduce)');
    const onChange = () => setReduced(mq.matches);
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);
  return reduced;
};

// Presentational card (also rendered inside the DragOverlay)
const ProjectCard: React.FC<{ project: Project; stats: ProjectStats; className?: string }> = ({ project, stats, className = '' }) => (
  <div
    className={`bg-mod-card border border-mod-border group transition-colors duration-300 ${!project.isActive ? 'grayscale opacity-70' : ''} ${className}`}
  >
    <div className="p-6 flex flex-col gap-4">
      <div className="flex items-start gap-4">
        <div className={`w-12 h-12 flex-shrink-0 ${project.color} border border-mod-fg/20 flex items-center justify-center`}>
          <span className="material-symbols-outlined text-mod-fg/50 text-xl">layers</span>
        </div>
        <div className="flex-1 min-w-0">
          <h3 className={`text-lg font-black text-mod-fg uppercase tracking-tighter truncate ${!project.isActive ? 'line-through opacity-50' : ''}`}>{project.name}</h3>
          <p className="text-[9px] text-slate-500 uppercase tracking-widest mt-1">{project.category}</p>
          {!project.isActive && <p className="text-[8px] text-red-500 font-black uppercase mt-1">INACTIVO</p>}
        </div>
        <span className="material-symbols-outlined text-slate-600 group-hover:text-mod-blue transition-colors">chevron_right</span>
      </div>
      <div className="flex items-center justify-between pt-3 border-t border-mod-border">
        <div>
          <p className="text-slate-500 text-[8px] font-black uppercase tracking-widest mb-0.5">Tiempo total</p>
          <p className="text-mod-blue font-mono font-bold text-sm">{formatTime(stats.totalSeconds)}</p>
        </div>
        <div className="text-right">
          <p className="text-slate-500 text-[8px] font-black uppercase tracking-widest mb-0.5">Operadores</p>
          <p className="text-mod-fg font-mono font-bold text-sm">{stats.userCount}</p>
        </div>
        <div className="text-right">
          <p className="text-slate-500 text-[8px] font-black uppercase tracking-widest mb-0.5">Propietario</p>
          <p className="text-mod-fg font-bold text-[10px] uppercase truncate max-w-[80px]">{stats.ownerName ?? '—'}</p>
        </div>
      </div>
    </div>
  </div>
);

const SortableItem: React.FC<{
  project: Project;
  stats: ProjectStats;
  reducedMotion: boolean;
  onClick: () => void;
}> = ({ project, stats, reducedMotion, onClick }) => {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({
    id: project.id,
    transition: reducedMotion ? null : { duration: 200, easing: 'cubic-bezier(0.25, 1, 0.5, 1)' },
  });
  return (
    <div
      ref={setNodeRef}
      style={{ transform: CSS.Translate.toString(transform), transition }}
      onClick={onClick}
      className="cursor-pointer touch-manipulation focus:outline-none focus-visible:ring-2 focus-visible:ring-mod-blue"
      {...attributes}
      {...listeners}
      onKeyDown={e => {
        listeners?.onKeyDown?.(e);
        if (e.key === 'Enter') onClick();
      }}
    >
      <ProjectCard
        project={project}
        stats={stats}
        className={
          isDragging
            ? 'opacity-30 border-dashed border-mod-blue'
            : 'hover:border-mod-blue hover:bg-mod-fg/[0.02]'
        }
      />
    </div>
  );
};

const SortableProjectGrid: React.FC<SortableProjectGridProps> = ({ projects, statsFor, onSelect, onReorder }) => {
  const reducedMotion = usePrefersReducedMotion();
  const [activeId, setActiveId] = useState<string | null>(null);
  const [lifted, setLifted] = useState(false);
  const justDraggedRef = useRef(false);

  const sensors = useSensors(
    useSensor(MouseSensor, { activationConstraint: { distance: 6 } }),
    useSensor(TouchSensor, { activationConstraint: { delay: 200, tolerance: 6 } }),
    useSensor(KeyboardSensor, {
      coordinateGetter: sortableKeyboardCoordinates,
      keyboardCodes: { start: ['Space'], cancel: ['Escape'], end: ['Space'] },
    })
  );

  useEffect(() => {
    if (!activeId) { setLifted(false); return; }
    const raf = requestAnimationFrame(() => setLifted(true));
    return () => cancelAnimationFrame(raf);
  }, [activeId]);

  const nameOf = (id: unknown) => projects.find(p => p.id === id)?.name ?? '';
  const posOf = (id: unknown) => projects.findIndex(p => p.id === id) + 1;
  const total = projects.length;

  const announcements: Announcements = {
    onDragStart: ({ active }) => `Proyecto ${nameOf(active.id)} levantado, posición ${posOf(active.id)} de ${total}.`,
    onDragOver: ({ active, over }) =>
      over ? `Proyecto ${nameOf(active.id)} movido a la posición ${posOf(over.id)} de ${total}.` : undefined,
    onDragEnd: ({ active, over }) =>
      over ? `Proyecto ${nameOf(active.id)} soltado en la posición ${posOf(over.id)} de ${total}.` : `Proyecto ${nameOf(active.id)} soltado.`,
    onDragCancel: ({ active }) => `Movimiento cancelado. Proyecto ${nameOf(active.id)} vuelve a su posición original.`,
  };

  const handleDragStart = (e: DragStartEvent) => setActiveId(String(e.active.id));

  const handleDragEnd = (e: DragEndEvent) => {
    setActiveId(null);
    justDraggedRef.current = true;
    setTimeout(() => { justDraggedRef.current = false; }, 0);
    const { active, over } = e;
    if (!over || active.id === over.id) return;
    const from = projects.findIndex(p => p.id === active.id);
    const to = projects.findIndex(p => p.id === over.id);
    if (from < 0 || to < 0 || from === to) return;
    onReorder(arrayMove(projects, from, to));
  };

  const handleDragCancel = () => {
    setActiveId(null);
    justDraggedRef.current = true;
    setTimeout(() => { justDraggedRef.current = false; }, 0);
  };

  const activeProject = activeId ? projects.find(p => p.id === activeId) : undefined;

  return (
    <DndContext
      sensors={sensors}
      collisionDetection={closestCenter}
      onDragStart={handleDragStart}
      onDragEnd={handleDragEnd}
      onDragCancel={handleDragCancel}
      accessibility={{
        announcements,
        screenReaderInstructions: {
          draggable:
            'Para reordenar este proyecto, pulsa Espacio, muévelo con las flechas y vuelve a pulsar Espacio para soltarlo. Escape cancela. Enter abre el detalle.',
        },
      }}
    >
      <SortableContext items={projects.map(p => p.id)} strategy={rectSortingStrategy}>
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          {projects.map(project => (
            <SortableItem
              key={project.id}
              project={project}
              stats={statsFor(project)}
              reducedMotion={reducedMotion}
              onClick={() => { if (!justDraggedRef.current) onSelect(project); }}
            />
          ))}
        </div>
      </SortableContext>
      <DragOverlay dropAnimation={reducedMotion ? null : undefined} zIndex={999}>
        {activeProject && (
          <ProjectCard
            project={activeProject}
            stats={statsFor(activeProject)}
            className={`cursor-grabbing ring-2 ring-mod-blue shadow-[0_20px_50px_rgba(0,0,0,0.6)] ${
              reducedMotion ? '' : 'transition-transform duration-200'
            } ${lifted && !reducedMotion ? 'scale-[1.03] rotate-[0.6deg]' : ''}`}
          />
        )}
      </DragOverlay>
    </DndContext>
  );
};

export default SortableProjectGrid;
