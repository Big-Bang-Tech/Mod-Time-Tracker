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
  rectSortingStrategy,
  sortableKeyboardCoordinates,
  useSortable,
} from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';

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

// Spread on interactive controls inside a sortable item (buttons, inputs) so pressing them
// never starts a drag and keyboard input (e.g. Space in a text field) never reaches the sensor.
export const preventDragStart = {
  onMouseDown: (e: React.SyntheticEvent) => e.stopPropagation(),
  onTouchStart: (e: React.SyntheticEvent) => e.stopPropagation(),
  onKeyDown: (e: React.SyntheticEvent) => e.stopPropagation(),
};

export interface SortableRenderState {
  isDragging: boolean;
  isOverlay: boolean;
}

interface SortableGridProps<T> {
  items: T[];
  getId: (item: T) => string;
  getLabel: (item: T) => string;
  renderItem: (item: T, state: SortableRenderState) => React.ReactNode;
  // Called once on drop with the dragged item and the item it was dropped on.
  onReorder: (activeId: string, overId: string) => void;
  // Click or Enter on an item (suppressed right after a drag).
  onActivate?: (item: T) => void;
  gridClassName: string;
  // Screen reader instructions for the draggable items.
  instructions: string;
  // Rendered inside the grid after the sortable items (not draggable).
  trailing?: React.ReactNode;
}

function SortableItem<T>({
  item,
  id,
  reducedMotion,
  renderItem,
  onActivate,
}: {
  item: T;
  id: string;
  reducedMotion: boolean;
  renderItem: SortableGridProps<T>['renderItem'];
  onActivate: () => void;
}) {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({
    id,
    transition: reducedMotion ? null : { duration: 200, easing: 'cubic-bezier(0.25, 1, 0.5, 1)' },
  });
  return (
    <div
      ref={setNodeRef}
      style={{ transform: CSS.Translate.toString(transform), transition }}
      onClick={onActivate}
      className="touch-manipulation focus:outline-none focus-visible:ring-2 focus-visible:ring-mod-blue"
      {...attributes}
      {...listeners}
      onKeyDown={e => {
        listeners?.onKeyDown?.(e);
        if (e.key === 'Enter') onActivate();
      }}
    >
      {renderItem(item, { isDragging, isOverlay: false })}
    </div>
  );
}

// Generic animated drag & drop grid: the picked item lifts (overlay) and the others reflow.
// Works with mouse, touch (long press) and keyboard (Space to lift/drop, arrows to move, Escape to cancel).
function SortableGrid<T>({
  items,
  getId,
  getLabel,
  renderItem,
  onReorder,
  onActivate,
  gridClassName,
  instructions,
  trailing,
}: SortableGridProps<T>) {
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

  const ids = items.map(getId);
  const labelOf = (id: unknown) => {
    const item = items.find(i => getId(i) === id);
    return item ? getLabel(item) : '';
  };
  const posOf = (id: unknown) => ids.indexOf(String(id)) + 1;
  const total = items.length;

  const announcements: Announcements = {
    onDragStart: ({ active }) => `Proyecto ${labelOf(active.id)} levantado, posición ${posOf(active.id)} de ${total}.`,
    onDragOver: ({ active, over }) =>
      over ? `Proyecto ${labelOf(active.id)} movido a la posición ${posOf(over.id)} de ${total}.` : undefined,
    onDragEnd: ({ active, over }) =>
      over ? `Proyecto ${labelOf(active.id)} soltado en la posición ${posOf(over.id)} de ${total}.` : `Proyecto ${labelOf(active.id)} soltado.`,
    onDragCancel: ({ active }) => `Movimiento cancelado. Proyecto ${labelOf(active.id)} vuelve a su posición original.`,
  };

  const markJustDragged = () => {
    justDraggedRef.current = true;
    setTimeout(() => { justDraggedRef.current = false; }, 0);
  };

  const handleDragStart = (e: DragStartEvent) => setActiveId(String(e.active.id));

  const handleDragEnd = (e: DragEndEvent) => {
    setActiveId(null);
    markJustDragged();
    const { active, over } = e;
    if (!over || active.id === over.id) return;
    onReorder(String(active.id), String(over.id));
  };

  const handleDragCancel = () => {
    setActiveId(null);
    markJustDragged();
  };

  const activeItem = activeId ? items.find(i => getId(i) === activeId) : undefined;

  return (
    <DndContext
      sensors={sensors}
      collisionDetection={closestCenter}
      onDragStart={handleDragStart}
      onDragEnd={handleDragEnd}
      onDragCancel={handleDragCancel}
      accessibility={{ announcements, screenReaderInstructions: { draggable: instructions } }}
    >
      <SortableContext items={ids} strategy={rectSortingStrategy}>
        <div className={gridClassName}>
          {items.map(item => (
            <SortableItem
              key={getId(item)}
              item={item}
              id={getId(item)}
              reducedMotion={reducedMotion}
              renderItem={renderItem}
              onActivate={() => { if (!justDraggedRef.current) onActivate?.(item); }}
            />
          ))}
          {trailing}
        </div>
      </SortableContext>
      <DragOverlay dropAnimation={reducedMotion ? null : undefined} zIndex={999}>
        {activeItem && (
          <div
            className={`cursor-grabbing ring-2 ring-mod-blue shadow-[0_20px_50px_rgba(0,0,0,0.6)] ${
              reducedMotion ? '' : 'transition-transform duration-200'
            } ${lifted && !reducedMotion ? 'scale-[1.03] rotate-[0.6deg]' : ''}`}
          >
            {renderItem(activeItem, { isDragging: false, isOverlay: true })}
          </div>
        )}
      </DragOverlay>
    </DndContext>
  );
}

export default SortableGrid;
