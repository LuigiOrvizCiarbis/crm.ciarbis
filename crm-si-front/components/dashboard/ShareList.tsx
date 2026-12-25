import type { ReactNode } from "react"
import { cn } from "@/lib/utils"

export interface ShareRow {
  key: string | number
  label: ReactNode
  /** Texto chico debajo del nombre (id del anuncio, aclaración). */
  hint?: ReactNode
  /** Ícono o punto de color antes del nombre. */
  marker?: ReactNode
  count: number
  percent: number
  /** Filas "sin dato" (sin etapa, sin valor): barra más tenue para separarlas de las reales. */
  muted?: boolean
  /** Acción a la derecha (enlace al tablero). */
  action?: ReactNode
}

export const formatCount = (value: number) => value.toLocaleString("es-AR")
export const formatPercent = (value: number) => `${value.toLocaleString("es-AR", { maximumFractionDigits: 1 })}%`

interface ShareListProps {
  rows: ShareRow[]
  /** Escala común: así las barras se comparan entre grupos. Por defecto, el máximo de estas filas. */
  max?: number
  /** Para lectores de pantalla: qué representa cada cantidad. */
  caption?: string
  className?: string
}

/** Lista de barras horizontales con cantidad y %: la forma común de los desgloses de Métricas. */
export function ShareList({ rows, max, caption, className }: ShareListProps) {
  const scale = Math.max(1, max ?? Math.max(0, ...rows.map((row) => row.count)))

  return (
    <ul className={cn("space-y-4", className)} aria-label={caption}>
      {rows.map((row) => (
        <li key={row.key}>
          <div className="flex items-center gap-2 text-sm">
            {row.marker}
            <span className="min-w-0 flex-1">
              <span className={cn("block truncate", row.muted && "text-muted-foreground")}>{row.label}</span>
              {row.hint && <span className="block truncate text-xs text-muted-foreground">{row.hint}</span>}
            </span>
            <span className="font-medium tabular-nums">{formatCount(row.count)}</span>
            <span className="w-12 text-right text-xs tabular-nums text-muted-foreground">{formatPercent(row.percent)}</span>
            {row.action}
          </div>
          <div className="mt-1.5 h-1.5 rounded-full bg-muted" aria-hidden="true">
            <div
              className={cn("h-full rounded-full", row.muted ? "bg-muted-foreground/40" : "bg-chart-2")}
              style={{ width: `${(row.count / scale) * 100}%` }}
            />
          </div>
        </li>
      ))}
    </ul>
  )
}

/** Esqueleto de carga con la misma altura aproximada que una lista. */
export function ShareListSkeleton({ rows = 4 }: { rows?: number }) {
  return (
    <div className="space-y-4" aria-hidden="true">
      {Array.from({ length: rows }, (_, index) => (
        <div key={index} className="space-y-1.5">
          <div className="h-4 w-full animate-pulse rounded bg-muted" />
          <div className="h-1.5 w-full rounded-full bg-muted" />
        </div>
      ))}
    </div>
  )
}
