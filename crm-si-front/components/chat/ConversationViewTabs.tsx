"use client"

import { useCallback, useEffect, useLayoutEffect, useRef, useState } from "react"
import { ChevronLeft, ChevronRight } from "lucide-react"
import type { ConversationView } from "@/data/types"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

export interface ConversationViewOption {
  key: ConversationView
  label: string
  title: string
  count: number | null
}

interface ConversationViewTabsProps {
  options: ConversationViewOption[]
  value: ConversationView
  onChange: (view: ConversationView) => void
  className?: string
}

/**
 * Vistas de la bandeja en una sola fila con scroll horizontal: etiquetas
 * completas (sin "Prioritari…"), contador al lado y la activa siempre a la
 * vista. Si sobran pestañas, los bordes se esfuman y aparece una flecha.
 */
export function ConversationViewTabs({ options, value, onChange, className }: ConversationViewTabsProps) {
  const { t, language } = useTranslation()
  const scrollerRef = useRef<HTMLDivElement>(null)
  const [edges, setEdges] = useState({ left: false, right: false })

  const updateEdges = useCallback(() => {
    const el = scrollerRef.current
    if (!el) return
    const left = el.scrollLeft > 1
    const right = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
    setEdges((prev) => (prev.left === left && prev.right === right ? prev : { left, right }))
  }, [])

  useLayoutEffect(() => {
    const el = scrollerRef.current
    if (!el) return
    updateEdges()
    const observer = new ResizeObserver(updateEdges)
    observer.observe(el)
    return () => observer.disconnect()
  }, [updateEdges, options.length])

  // La pestaña activa entra en vista (sin mover la página en vertical).
  useEffect(() => {
    const el = scrollerRef.current
    const tab = el?.querySelector<HTMLElement>(`[data-view="${value}"]`)
    if (!el || !tab) return
    const margin = 24
    const tabLeft = tab.offsetLeft
    const tabRight = tabLeft + tab.offsetWidth
    if (tabLeft - margin < el.scrollLeft) {
      el.scrollTo({ left: Math.max(tabLeft - margin, 0), behavior: "smooth" })
    } else if (tabRight + margin > el.scrollLeft + el.clientWidth) {
      el.scrollTo({ left: tabRight + margin - el.clientWidth, behavior: "smooth" })
    }
  }, [value])

  const scrollBy = (direction: -1 | 1) => {
    const el = scrollerRef.current
    if (!el) return
    el.scrollBy({ left: direction * Math.max(el.clientWidth * 0.6, 120), behavior: "smooth" })
  }

  return (
    <div className={cn("relative shrink-0 border-b border-border bg-card", className)}>
      <div
        ref={scrollerRef}
        role="tablist"
        aria-label={t("chats.views.label")}
        onScroll={updateEdges}
        className="flex h-11 items-stretch gap-0.5 overflow-x-auto overscroll-x-contain px-2 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      >
        {options.map((item) => {
          const isActive = value === item.key
          const hasUnreadCount = item.key === "unread" && (item.count ?? 0) > 0
          // Que haya derivadas esperando es lo urgente de la bandeja: el contador va en ámbar.
          const hasWaiting = item.key === "waiting" && (item.count ?? 0) > 0
          return (
            <button
              key={item.key}
              type="button"
              role="tab"
              data-view={item.key}
              aria-selected={isActive}
              onClick={() => onChange(item.key)}
              title={item.title}
              aria-label={item.count === null ? item.label : `${item.label}: ${item.count}`}
              className={cn(
                "group relative flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-xs font-medium tracking-[-0.01em] transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-inset focus-visible:ring-ring/50",
                isActive ? "text-primary" : "text-muted-foreground hover:text-foreground",
              )}
            >
              <span>{item.label}</span>
              <span
                className={cn(
                  "inline-flex h-5 min-w-5 items-center justify-center rounded-full border px-1.5 text-[11px] font-semibold tabular-nums transition-colors",
                  isActive
                    ? "border-primary/35 bg-primary/10 text-primary"
                    : hasWaiting
                      ? "border-warning/30 bg-warning/10 text-warning"
                      : hasUnreadCount
                        ? "border-primary/25 bg-primary/10 text-primary"
                        : "border-border bg-background/80 text-muted-foreground",
                )}
              >
                {/* Siempre el total exacto (nada de "99+"), con separador de miles. */}
                {item.count === null ? "–" : new Intl.NumberFormat(language).format(item.count)}
              </span>
              <span
                aria-hidden="true"
                className={cn(
                  "absolute inset-x-1.5 bottom-0 h-0.5 rounded-full origin-left transition-transform duration-200 ease-out",
                  isActive ? "scale-x-100 bg-primary" : "scale-x-0 bg-transparent",
                )}
              />
            </button>
          )
        })}
      </div>

      {/* Bordes esfumados con flecha: avisan que hay más pestañas y las acercan con un clic. */}
      {edges.left && (
        <div className="pointer-events-none absolute inset-y-0 left-0 flex w-10 items-center bg-gradient-to-r from-card via-card/90 to-transparent">
          <button
            type="button"
            tabIndex={-1}
            aria-label={t("chats.views.scrollLeft")}
            onClick={() => scrollBy(-1)}
            className="pointer-events-auto ml-0.5 flex size-6 items-center justify-center rounded-full text-muted-foreground hover:bg-accent hover:text-foreground"
          >
            <ChevronLeft className="size-4" aria-hidden="true" />
          </button>
        </div>
      )}
      {edges.right && (
        <div className="pointer-events-none absolute inset-y-0 right-0 flex w-10 items-center justify-end bg-gradient-to-l from-card via-card/90 to-transparent">
          <button
            type="button"
            tabIndex={-1}
            aria-label={t("chats.views.scrollRight")}
            onClick={() => scrollBy(1)}
            className="pointer-events-auto mr-0.5 flex size-6 items-center justify-center rounded-full text-muted-foreground hover:bg-accent hover:text-foreground"
          >
            <ChevronRight className="size-4" aria-hidden="true" />
          </button>
        </div>
      )}
    </div>
  )
}
