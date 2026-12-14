import React from 'react';
import { arrayMove } from '@dnd-kit/sortable';
import { Project } from '../types';
import SortableGrid from './SortableGrid';
import ProjectScopeIcon from './ProjectScopeIcon';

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

// Presentational card (also rendered inside the DragOverlay)
const ProjectCard: React.FC<{ project: Project; stats: ProjectStats; className?: string }> = ({ project, stats, className = '' }) => (
  <div
    className={`bg-mod-card border border-mod-border group transition-colors duration-300 ${!project.isActive ? 'grayscale opacity-70' : ''} ${className}`}
  >
    <div className="p-6 flex flex-col gap-4">
      <div className="flex items-start gap-4">
        <div className={`w-12 h-12 flex-shrink-0 ${project.color} border border-mod-fg/20 flex items-center justify-center`}>
          <ProjectScopeIcon isGlobal={project.isGlobal} className="text-mod-fg/70 text-xl" />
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

// Admin "Proyectos Global" grid: drag & drop sets the global default order.
const SortableProjectGrid: React.FC<SortableProjectGridProps> = ({ projects, statsFor, onSelect, onReorder }) => {
  const handleReorder = (activeId: string, overId: string) => {
    const from = projects.findIndex(p => p.id === activeId);
    const to = projects.findIndex(p => p.id === overId);
    if (from < 0 || to < 0 || from === to) return;
    onReorder(arrayMove(projects, from, to));
  };

  return (
    <SortableGrid
      items={projects}
      getId={p => p.id}
      getLabel={p => p.name}
      onReorder={handleReorder}
      onActivate={onSelect}
      gridClassName="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6"
      instructions="Para reordenar este proyecto, pulsa Espacio, muévelo con las flechas y vuelve a pulsar Espacio para soltarlo. Escape cancela. Enter abre el detalle."
      renderItem={(project, { isDragging, isOverlay }) => (
        <ProjectCard
          project={project}
          stats={statsFor(project)}
          className={
            isOverlay
              ? ''
              : isDragging
                ? 'opacity-30 border-dashed border-mod-blue'
                : 'cursor-pointer hover:border-mod-blue hover:bg-mod-fg/[0.02]'
          }
        />
      )}
    />
  );
};

export default SortableProjectGrid;
