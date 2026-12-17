"use client"

import { createContext, useContext } from "react"
import type { DraggableAttributes, DraggableSyntheticListeners } from "@dnd-kit/core"
import { GripVertical } from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"

interface DashboardModuleHandleValue {
  label: string
  attributes: DraggableAttributes
  listeners: DraggableSyntheticListeners
  /** setActivatorNodeRef de useSortable: sin sufijo "Ref" porque viaja en contexto, no es un ref de React. */
  setActivator: (element: HTMLElement | null) => void
}

export const DashboardModuleHandleContext = createContext<DashboardModuleHandleValue | null>(null)

/**
 * Agarradera para reordenar la sección dentro del Panel. Fuera del Panel ordenable no hay contexto y
 * no se dibuja, así la sección se puede usar en otro lado sin cambios.
 */
export function DashboardModuleHandle() {
  const { t } = useTranslation()
  const handle = useContext(DashboardModuleHandleContext)
  if (!handle) return null
  const { label, attributes, listeners, setActivator } = handle

  return (
    <button
      type="button"
      ref={setActivator}
      {...attributes}
      {...listeners}
      aria-label={t("dashboard.layout.moveSection", { name: label })}
      className="-ml-1.5 inline-flex size-6 shrink-0 cursor-grab touch-none items-center justify-center rounded-md text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 active:cursor-grabbing"
    >
      <GripVertical className="size-4" aria-hidden="true" />
    </button>
  )
}
