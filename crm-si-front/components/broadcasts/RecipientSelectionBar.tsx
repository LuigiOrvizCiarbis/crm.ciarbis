"use client"

import { useEffect } from "react"
import { Columns3, Tags, X } from "lucide-react"
import { Button } from "@/components/ui/button"

interface RecipientSelectionBarProps {
  count: number
  /** La selección es "todos los que coinciden", no sólo los marcados a mano. */
  allMatching: boolean
  /** Total que coincide con los filtros, cuando se puede ampliar la selección a todos; si no, null. */
  selectAllCount: number | null
  filtered: boolean
  onSelectAll: () => void
  onClear: () => void
  onTag?: () => void
  onStage?: () => void
}

const formatCount = (value: number) => value.toLocaleString("es-AR")

/**
 * Acciones sobre los destinatarios marcados. En escritorio es una franja del
 * marco de la tabla, entre los filtros y los encabezados; en mobile queda fija
 * arriba de la barra de navegación, al alcance del pulgar.
 */
export function RecipientSelectionBar({ count, allMatching, selectAllCount, filtered, onSelectAll, onClear, onTag, onStage }: RecipientSelectionBarProps) {
  // En mobile la barra ocupa el lugar del botón flotante del asistente, que se oculta mientras está (ver AssistantWidget).
  useEffect(() => {
    document.documentElement.setAttribute("data-bulk-selection", "")
    return () => document.documentElement.removeAttribute("data-bulk-selection")
  }, [])

  return (
    <div
      role="region"
      aria-label="Acciones sobre los seleccionados"
      // Mobile: pegada al borde inferior y con relleno del alto de la barra de navegación, que la tapa por debajo; así no queda una rendija con filas asomando.
      className="flex flex-wrap items-center gap-1 motion-safe:animate-in motion-safe:fade-in motion-safe:duration-200 max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:z-40 max-md:border-t max-md:bg-card max-md:px-2 max-md:pt-2 max-md:pb-[calc(4rem+env(safe-area-inset-bottom))] max-md:shadow-lg max-md:motion-safe:slide-in-from-bottom-2 md:-mx-4 md:-mb-3 md:mt-3 md:border-t md:px-2 md:py-1.5"
    >
      <Button variant="ghost" size="sm" className="size-8 p-0" onClick={onClear} aria-label="Limpiar selección" title="Limpiar selección">
        <X className="h-4 w-4" aria-hidden="true" />
      </Button>
      <p className="px-1 text-sm tabular-nums" aria-live="polite">
        <span className="font-medium">{count === 1 ? "1 seleccionado" : `${formatCount(count)} seleccionados`}</span>
        {allMatching && <span className="text-muted-foreground">{filtered ? " · todos los que coinciden" : " · toda la difusión"}</span>}
      </p>
      {selectAllCount !== null && (
        <Button variant="ghost" size="sm" className="text-primary hover:text-primary" onClick={onSelectAll}>
          {filtered ? `Seleccionar los ${formatCount(selectAllCount)} que coinciden` : `Seleccionar los ${formatCount(selectAllCount)} destinatarios`}
        </Button>
      )}
      <span aria-hidden="true" className="mx-1 h-5 w-px bg-border max-md:hidden" />
      <div className="flex gap-1 max-md:grid max-md:w-full max-md:grid-cols-2">
        {onTag && (
          <Button variant="ghost" size="sm" className="gap-1.5" onClick={onTag}>
            <Tags className="h-4 w-4" aria-hidden="true" />
            Etiquetar
          </Button>
        )}
        {onStage && (
          <Button variant="ghost" size="sm" className="gap-1.5" onClick={onStage}>
            <Columns3 className="h-4 w-4" aria-hidden="true" />
            Mover a etapa
          </Button>
        )}
      </div>
    </div>
  )
}
