import React, { useState, useMemo, useCallback } from 'react';
import { DailyLog, Project, User } from '../types';

interface WeeklyKanbanProps {
  logs: (DailyLog & { created_at?: string })[];
  projects: Project[];
  users: User[];
  filterUser?: string;
  filterProject?: string;
  isAdmin: boolean;
  canModify: boolean;
  onCardClick?: (entry: DailyLog & { created_at?: string }) => void;
  onRefresh?: () => void;
  compact?: boolean;
  showHeader?: boolean;
}

const DAY_NAMES = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

function getMonday(d: Date): Date {
  const date = new Date(d);
  const day = date.getDay();
  const diff = date.getDate() - day + (day === 0 ? -6 : 1);
  date.setDate(diff);
  date.setHours(0, 0, 0, 0);
  return date;
}

function getWeekDays(monday: Date): Date[] {
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(monday);
    d.setDate(monday.getDate() + i);
    return d;
  });
}

function sameDateStr(a: string, b: string): boolean {
  return new Date(a).toDateString() === new Date(b).toDateString();
}

function formatHHMM(seconds: number): string {
  const h = Math.floor(seconds / 3600).toString().padStart(2, '0');
  const m = Math.floor((seconds % 3600) / 60).toString().padStart(2, '0');
  return `${h}:${m}`;
}

function formatTimeFromSeconds(seconds: number): string {
  const h = Math.floor(seconds / 3600).toString().padStart(2, '0');
  const m = Math.floor((seconds % 3600) / 60).toString().padStart(2, '0');
  const s = Math.floor(seconds % 60).toString().padStart(2, '0');
  return `${h}:${m}:${s}`;
}

const WeeklyKanban: React.FC<WeeklyKanbanProps> = ({
  logs,
  projects,
  users,
  filterUser = 'ALL',
  filterProject = 'ALL',
  isAdmin,
  canModify,
  onCardClick,
  onRefresh,
  compact = false,
  showHeader = true,
}) => {
  const [weekMonday, setWeekMonday] = useState<Date>(getMonday(new Date()));

  const weekDays = useMemo(() => getWeekDays(weekMonday), [weekMonday]);

  const formatDateShort = (d: Date) => {
    const day = d.getDate();
    const month = d.toLocaleDateString('es-ES', { month: 'short' }).replace('.', '');
    return `${DAY_NAMES[d.getDay() === 0 ? 6 : d.getDay() - 1]} ${day} ${month}`;
  };

  const kanbanData = useMemo(() => {
    const days: { date: Date; dateStr: string; entries: (DailyLog & { created_at?: string })[]; total: number }[] = [];
    weekDays.forEach(d => {
      const dateStr = d.toDateString();
      const dayEntries = logs.filter(log => {
        const userMatch = filterUser === 'ALL' ? true : log.userId === filterUser;
        const projectMatch = filterProject === 'ALL' ? true : log.projectId === filterProject;
        const dateMatch = sameDateStr(log.date, dateStr);
        return userMatch && projectMatch && dateMatch;
      });
      days.push({
        date: d,
        dateStr,
        entries: dayEntries,
        total: dayEntries.reduce((acc, e) => acc + e.durationSeconds, 0),
      });
    });
    return days;
  }, [logs, weekDays, filterUser, filterProject]);

  const goPrevWeek = useCallback(() => {
    const d = new Date(weekMonday);
    d.setDate(d.getDate() - 7);
    setWeekMonday(d);
  }, [weekMonday]);

  const goNextWeek = useCallback(() => {
    const d = new Date(weekMonday);
    d.setDate(d.getDate() + 7);
    setWeekMonday(d);
  }, [weekMonday]);

  const goThisWeek = useCallback(() => {
    setWeekMonday(getMonday(new Date()));
  }, []);

  const isCurrentWeek = useMemo(() => {
    const today = getMonday(new Date());
    return weekMonday.toDateString() === today.toDateString();
  }, [weekMonday]);

  const formatWeekRange = () => {
    const end = new Date(weekMonday);
    end.setDate(weekMonday.getDate() + 6);
    const months = ['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic'];
    const sm = months[weekMonday.getMonth()];
    const em = months[end.getMonth()];
    if (sm === em) return `${weekMonday.getDate()} - ${end.getDate()} ${em} ${end.getFullYear()}`;
    return `${weekMonday.getDate()} ${sm} - ${end.getDate()} ${em} ${end.getFullYear()}`;
  };

  const weekTotal = kanbanData.reduce((acc, d) => acc + d.total, 0);

  const header = (
    <div className="flex items-center justify-between mb-3">
      <div className="flex items-center gap-2">
        <button
          onClick={goPrevWeek}
          className={`border border-mod-border text-slate-400 hover:text-mod-fg hover:border-mod-fg flex items-center justify-center transition-all ${compact ? 'w-7 h-7' : 'w-9 h-9'}`}
        >
          <span className={`material-symbols-outlined ${compact ? 'text-sm' : 'text-base'}`}>chevron_left</span>
        </button>
        <div>
          <h3 className={`text-mod-fg font-black uppercase tracking-widest ${compact ? 'text-[10px]' : 'text-xs'}`}>{formatWeekRange()}</h3>
          {!isCurrentWeek && (
            <button onClick={goThisWeek} className="text-mod-blue text-[8px] font-bold uppercase tracking-widest hover:underline mt-0.5 block">
              Ir a esta semana
            </button>
          )}
        </div>
        <button
          onClick={goNextWeek}
          className={`border border-mod-border text-slate-400 hover:text-mod-fg hover:border-mod-fg flex items-center justify-center transition-all ${compact ? 'w-7 h-7' : 'w-9 h-9'}`}
        >
          <span className={`material-symbols-outlined ${compact ? 'text-sm' : 'text-base'}`}>chevron_right</span>
        </button>
      </div>
      <div className={`text-slate-500 font-mono uppercase ${compact ? 'text-[8px]' : 'text-[9px]'}`}>
        Total: <span className="text-mod-blue font-black">{formatTimeFromSeconds(weekTotal)}</span>
      </div>
    </div>
  );

  const colHeight = compact ? 'max-h-[280px]' : 'max-h-[60vh]';

  return (
    <div>
      {showHeader && header}

      <div className="grid grid-cols-7 gap-1.5">
        {kanbanData.map((day, idx) => {
          const isToday = day.date.toDateString() === new Date().toDateString();
          const isWeekend = idx >= 5;
          const pad = compact ? 'p-1.5' : 'p-2';

          return (
            <div
              key={day.dateStr}
              className={`flex flex-col min-h-[120px] ${isToday ? 'ring-1 ring-mod-blue/50' : ''}`}
            >
              <div className={`${pad} border border-mod-border text-center mb-1.5 ${
                isToday ? 'bg-mod-blue/10 border-mod-blue/30' : 'bg-mod-card'
              } ${isWeekend ? 'opacity-70' : ''}`}>
                <div className={`${compact ? 'text-[9px]' : 'text-[10px]'} font-black uppercase tracking-widest ${
                  isToday ? 'text-mod-blue' : 'text-slate-400'
                }`}>
                  {compact ? formatDateShort(day.date).split(' ')[0] : formatDateShort(day.date)}
                </div>
                <div className={`text-mod-blue font-mono font-bold ${compact ? 'text-[8px] mt-0.5' : 'text-[10px] mt-1'}`}>
                  {day.total > 0 ? formatHHMM(day.total) : '—'}
                </div>
              </div>

              <div className={`flex-1 flex flex-col gap-1 overflow-y-auto pr-0.5 ${colHeight}`}>
                {day.entries.length === 0 && (
                  <div className="flex-1 flex items-center justify-center text-slate-600 text-[8px] italic uppercase tracking-widest border border-dashed border-mod-border/30 bg-mod-card/30 min-h-[60px]">
                    vacío
                  </div>
                )}
                {day.entries.map((entry) => {
                  const project = projects.find(p => p.id === entry.projectId);
                  const entryUser = users.find(u => u.id === entry.userId);
                  const clickable = canModify && !!onCardClick;

                  return (
                    <div
                      key={entry.id}
                      onClick={() => clickable ? onCardClick!(entry) : undefined}
                      className={`group bg-mod-card border border-mod-border transition-all relative ${
                        clickable ? 'cursor-pointer hover:border-mod-blue/40 hover:bg-mod-fg/[0.03]' : ''
                      }`}
                    >
                      <div className={`${compact ? 'h-0.5' : 'h-1'} ${project?.color || 'vibrant-blue'}`} />
                      <div className={compact ? 'p-1.5' : 'p-2'}>
                        <div className="flex items-center justify-between gap-1">
                          <span className={`text-mod-fg font-black uppercase tracking-tight truncate leading-tight ${compact ? 'text-[8px]' : 'text-[9px]'}`}>
                            {entry.projectName}
                          </span>
                          {isAdmin && entryUser && (
                            <span className="text-[7px] text-slate-500 font-bold uppercase truncate">
                              {entryUser.username}
                            </span>
                          )}
                        </div>
                        <div className={`flex items-center justify-between ${compact ? 'mt-1' : 'mt-1.5'}`}>
                          <span className={`text-mod-blue font-mono font-bold ${compact ? 'text-[10px]' : 'text-[11px]'}`}>
                            {formatHHMM(entry.durationSeconds)}
                          </span>
                          <span className="text-[7px] font-black uppercase tracking-widest rounded-full px-1.5 py-0.5 border border-mod-border/50 bg-mod-dark text-slate-500">
                            {entry.status}
                          </span>
                        </div>
                        {entry.comment && (
                          <div className={`text-slate-500 truncate italic border-t border-mod-border/30 pt-1 ${compact ? 'mt-1 text-[7px]' : 'mt-1 text-[8px]'}`}>
                            💬 {entry.comment}
                          </div>
                        )}
                        {clickable && (
                          <div className="absolute top-0 right-0 opacity-0 group-hover:opacity-100 transition-opacity p-1">
                            <span className="material-symbols-outlined text-[10px] text-mod-blue">edit</span>
                          </div>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
};

export default WeeklyKanban;
