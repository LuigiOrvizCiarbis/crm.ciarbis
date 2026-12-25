"use client"

import { useLayoutEffect, useRef, useState, type CSSProperties } from "react"

import type { Tag } from "@/lib/api/tags"
import { cn } from "@/lib/utils"
import { useTagColorsStore } from "@/store/useTagColorsStore"

const GAP_PX = 4
/** Lugar que se reserva para el «+N» mientras se calcula cuántas entran. */
const MORE_PX = 30

interface FitTagChipsProps {
  tags: Tag[]
  className?: string
}

/**
 * Etiquetas de una fila de la lista de chats: muestra las que entran a lo ancho
 * y un «+N» con el resto (el tooltip las nombra). Texto en el color del tema y
 * el color de la etiqueta en el punto y el tinte de fondo: así se lee con
 * cualquier color de la paleta, en claro y en oscuro.
 */
export function FitTagChips({ tags, className }: FitTagChipsProps) {
  const colorOverrides = useTagColorsStore((state) => state.colors)
  const containerRef = useRef<HTMLDivElement>(null)
  const measureRef = useRef<HTMLDivElement>(null)
  const [visibleCount, setVisibleCount] = useState(tags.length)

  useLayoutEffect(() => {
    const container = containerRef.current
    const measure = measureRef.current
    if (!container || !measure) return

    const compute = () => {
      const available = container.clientWidth
      const widths = Array.from(measure.children).map((child) => (child as HTMLElement).offsetWidth)
      let used = 0
      let count = 0
      for (let index = 0; index < widths.length; index += 1) {
        const width = widths[index] + (index > 0 ? GAP_PX : 0)
        const rest = widths.length - index - 1
        if (used + width + (rest > 0 ? GAP_PX + MORE_PX : 0) > available) break
        used += width
        count += 1
      }
      setVisibleCount(count)
    }

    compute()
    const observer = new ResizeObserver(compute)
    observer.observe(container)
    return () => observer.disconnect()
  }, [tags])

  if (tags.length === 0) return null

  const hidden = tags.slice(visibleCount)
  const chip = (tag: Tag) => {
    const color = colorOverrides[tag.id] ?? tag.color
    return (
      <span
        key={tag.id}
        className="inline-flex h-5 max-w-[9rem] shrink-0 items-center gap-1 rounded-full border px-1.5 text-[11px] font-medium leading-none text-foreground/85"
        style={{
          borderColor: `color-mix(in srgb, ${color} 45%, transparent)`,
          backgroundColor: `color-mix(in srgb, ${color} 12%, transparent)`,
        } as CSSProperties}
        title={tag.name}
      >
        <span aria-hidden="true" className="size-2 shrink-0 rounded-full" style={{ backgroundColor: color }} />
        <span className="truncate">{tag.name}</span>
      </span>
    )
  }

  return (
    <div ref={containerRef} className={cn("relative flex min-w-0 flex-1 items-center gap-1 overflow-hidden", className)}>
      {/* Copia invisible para medir el ancho de cada etiqueta. */}
      <div ref={measureRef} aria-hidden="true" className="pointer-events-none invisible absolute left-0 top-0 flex gap-1 whitespace-nowrap">
        {tags.map(chip)}
      </div>
      {tags.slice(0, visibleCount).map(chip)}
      {hidden.length > 0 && (
        <span
          className="inline-flex h-5 shrink-0 items-center rounded-full border border-border bg-muted px-1.5 text-[11px] font-semibold tabular-nums text-muted-foreground"
          title={hidden.map((tag) => tag.name).join(", ")}
          aria-label={hidden.map((tag) => tag.name).join(", ")}
        >
          +{hidden.length}
        </span>
      )}
    </div>
  )
}
