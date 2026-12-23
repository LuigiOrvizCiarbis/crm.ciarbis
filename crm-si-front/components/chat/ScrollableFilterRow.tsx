"use client"

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react"
import { ChevronLeft, ChevronRight } from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

interface ScrollableFilterRowProps {
  children: ReactNode
  /** Clases de la fila que se desliza (flex, gaps, estilos de los botones). */
  className?: string
  /** Clases del contenedor (borde, fondo). */
  outerClassName?: string
}

/** Cuánto corre la fila cada clic: casi todo el ancho visible, dejando ver el último filtro. */
const STEP_RATIO = 0.75

/**
 * Fila de filtros de Chats que se desliza en horizontal. En escritorio no hay
 * gesto para eso: aparecen flechas a cada lado sólo si hay filtros ocultos de
 * ese lado, cada clic corre la fila un tramo, y la rueda vertical del mouse
 * también la desliza.
 */
export function ScrollableFilterRow({ children, className, outerClassName }: ScrollableFilterRowProps) {
  const { t } = useTranslation()
  const rowRef = useRef<HTMLDivElement>(null)
  const [canLeft, setCanLeft] = useState(false)
  const [canRight, setCanRight] = useState(false)

  const update = useCallback(() => {
    const row = rowRef.current
    if (!row) return
    const max = row.scrollWidth - row.clientWidth
    setCanLeft(row.scrollLeft > 1)
    setCanRight(max > 1 && row.scrollLeft < max - 1)
  }, [])

  useEffect(() => {
    const row = rowRef.current
    if (!row) return
    update()
    row.addEventListener("scroll", update, { passive: true })
    const resize = new ResizeObserver(update)
    resize.observe(row)
    Array.from(row.children).forEach((child) => resize.observe(child))

    // La rueda vertical desliza la fila; listener nativo porque React registra wheel como pasivo.
    const onWheel = (event: WheelEvent) => {
      if (row.scrollWidth <= row.clientWidth || Math.abs(event.deltaX) >= Math.abs(event.deltaY)) return
      event.preventDefault()
      row.scrollLeft += event.deltaY
    }
    row.addEventListener("wheel", onWheel, { passive: false })

    return () => {
      row.removeEventListener("scroll", update)
      row.removeEventListener("wheel", onWheel)
      resize.disconnect()
    }
  }, [update])

  const scrollBy = (direction: 1 | -1) => {
    const row = rowRef.current
    if (!row) return
    row.scrollBy({ left: direction * Math.max(120, row.clientWidth * STEP_RATIO), behavior: "smooth" })
  }

  return (
    <div className={cn("relative", outerClassName)}>
      <div ref={rowRef} className={className}>
        {children}
      </div>
      {canLeft && (
        <button
          type="button"
          onClick={() => scrollBy(-1)}
          aria-label={t("chats.filtersScrollLeft")}
          className="absolute inset-y-0 left-0 z-10 hidden w-8 items-center justify-start bg-gradient-to-r from-card via-card/90 to-transparent pl-1 text-muted-foreground hover:text-foreground md:flex"
        >
          <ChevronLeft className="h-4 w-4" aria-hidden="true" />
        </button>
      )}
      {canRight && (
        <button
          type="button"
          onClick={() => scrollBy(1)}
          aria-label={t("chats.filtersScrollRight")}
          className="absolute inset-y-0 right-0 z-10 hidden w-8 items-center justify-end bg-gradient-to-l from-card via-card/90 to-transparent pr-1 text-muted-foreground hover:text-foreground md:flex"
        >
          <ChevronRight className="h-4 w-4" aria-hidden="true" />
        </button>
      )}
    </div>
  )
}
