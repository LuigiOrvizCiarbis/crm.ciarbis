"use client"

import { useState, type ReactNode } from "react"
import {
  DndContext,
  DragOverlay,
  KeyboardSensor,
  PointerSensor,
  closestCenter,
  pointerWithin,
  useSensor,
  useSensors,
  type DragEndEvent,
  type DragStartEvent,
  type CollisionDetection,
  type KeyboardCoordinateGetter,
  type UniqueIdentifier,
} from "@dnd-kit/core"
import { SortableContext, useSortable, type SortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { GripVertical } from "lucide-react"
import { DashboardModuleHandleContext } from "@/components/dashboard/DashboardModuleHandle"
import { useDndAccessibility } from "@/hooks/useDndAccessibility"
import { useTranslation } from "@/hooks/useTranslation"
import { DASHBOARD_MODULES, spanFor, type DashboardModuleId } from "@/lib/dashboard-layout"
import { cn } from "@/lib/utils"

interface SortableDashboardProps {
  order: DashboardModuleId[]
  /** Sólo las secciones visibles; las demás conservan su lugar en `order` sin ocupar la grilla. */
  modules: Partial<Record<DashboardModuleId, ReactNode>>
  onMove: (activeId: DashboardModuleId, overId: DashboardModuleId) => void
}

/**
 * Con el mouse o el dedo, el destino es la sección bajo el puntero (o la más cercana a él si cae en
 * un hueco), no la más cercana al centro de la sección arrastrada: las secciones miden cientos de
 * píxeles y se toman desde la agarradera, arriba a la izquierda. Con el teclado no hay puntero.
 */
const collisionDetection: CollisionDetection = (args) => {
  const pointer = args.pointerCoordinates
  if (!pointer) return closestCenter(args)
  const under = pointerWithin(args)
  if (under.length > 0) return under
  const { x, y } = pointer
  return closestCenter({ ...args, collisionRect: { top: y, bottom: y, left: x, right: x, width: 0, height: 0 } })
}

const KEY_STEP: Record<string, number> = { ArrowUp: -1, ArrowLeft: -1, ArrowDown: 1, ArrowRight: 1 }

/**
 * Con el teclado, cada flecha pasa a la sección anterior o siguiente del orden y centra lo arrastrado
 * sobre ella. sortableKeyboardCoordinates alinea esquinas, y con anchos y altos tan distintos el
 * centro más cercano seguía siendo el lugar de origen: la sección no se movía.
 */
const keyboardCoordinates: KeyboardCoordinateGetter = (event, { context: { active, over, collisionRect, droppableContainers } }) => {
  const step = KEY_STEP[event.code]
  if (!step || !active || !collisionRect) return undefined
  const items: UniqueIdentifier[] = active.data.current?.sortable?.items ?? []
  const target = items[items.indexOf(over?.id ?? active.id) + step]
  const rect = target === undefined ? null : droppableContainers.get(target)?.rect.current
  if (!rect) return undefined
  event.preventDefault()
  return {
    x: rect.left + rect.width / 2 - collisionRect.width / 2,
    y: rect.top + rect.height / 2 - collisionRect.height / 2,
  }
}

/**
 * Las secciones no se corren mientras se arrastra: con alturas tan distintas (una tira de números al
 * lado de una tabla) el desplazamiento de rectSortingStrategy las solapaba y dejaba huecos. El
 * destino se marca con un anillo y el orden se aplica al soltar.
 */
const keepInPlace: SortingStrategy = () => null

/** Grilla del Panel: cada sección se reordena arrastrando su agarradera (o con el teclado). */
export function SortableDashboard({ order, modules, onMove }: SortableDashboardProps) {
  const { t } = useTranslation()
  const [activeId, setActiveId] = useState<DashboardModuleId | null>(null)
  const [reducedMotion] = useState(() => typeof window !== "undefined" && window.matchMedia("(prefers-reduced-motion: reduce)").matches)

  const visible = order.filter((id) => modules[id] != null)
  const spans = spanFor(visible)

  const labelOf = (id: UniqueIdentifier) => {
    const titleKey = DASHBOARD_MODULES.find((item) => item.id === id)?.titleKey
    return titleKey ? t(titleKey) : undefined
  }

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
    useSensor(KeyboardSensor, { coordinateGetter: keyboardCoordinates })
  )
  const accessibility = useDndAccessibility(labelOf, (id) => {
    const name = labelOf(id)
    return name ? t("dashboard.layout.target", { name }) : undefined
  })

  const handleDragEnd = ({ active, over }: DragEndEvent) => {
    setActiveId(null)
    if (over && over.id !== active.id) onMove(active.id as DashboardModuleId, over.id as DashboardModuleId)
  }

  return (
    <DndContext
      sensors={sensors}
      collisionDetection={collisionDetection}
      accessibility={accessibility}
      onDragStart={({ active }: DragStartEvent) => setActiveId(active.id as DashboardModuleId)}
      onDragEnd={handleDragEnd}
      onDragCancel={() => setActiveId(null)}
    >
      <SortableContext items={visible} strategy={keepInPlace}>
        <div className="grid items-start gap-6 xl:grid-cols-2">
          {visible.map((id) => (
            <SortableModule key={id} id={id} label={labelOf(id) ?? id} fullWidth={spans[id] === "full"} reducedMotion={reducedMotion}>
              {modules[id]}
            </SortableModule>
          ))}
        </div>
      </SortableContext>
      <DragOverlay dropAnimation={null}>
        {activeId && (
          <div className="inline-flex items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-2 text-sm font-medium text-card-foreground shadow-lg dark:shadow-none">
            <GripVertical className="size-4 text-muted-foreground" aria-hidden="true" />
            {labelOf(activeId)}
          </div>
        )}
      </DragOverlay>
    </DndContext>
  )
}

interface SortableModuleProps {
  id: DashboardModuleId
  label: string
  fullWidth: boolean
  reducedMotion: boolean
  children: ReactNode
}

function SortableModule({ id, label, fullWidth, reducedMotion, children }: SortableModuleProps) {
  const { attributes, listeners, setNodeRef, setActivatorNodeRef, transform, transition, isDragging, isOver } = useSortable({
    id,
    transition: reducedMotion ? null : undefined,
  })

  return (
    <div
      ref={setNodeRef}
      // Sólo se mueve al reacomodarse después de soltar. Translate y no Transform: el reacomodo
      // escala según la diferencia de tamaños, y escalar una sección alta la deforma.
      style={{ transform: CSS.Translate.toString(transform), transition }}
      className={cn(
        "min-w-0 rounded-xl",
        fullWidth && "xl:col-span-2",
        isDragging && "opacity-40",
        isOver && !isDragging && "ring-2 ring-primary/50 ring-offset-4 ring-offset-background"
      )}
    >
      <DashboardModuleHandleContext.Provider value={{ label, attributes, listeners, setActivator: setActivatorNodeRef }}>
        {children}
      </DashboardModuleHandleContext.Provider>
    </div>
  )
}
