"use client"

import { useState } from "react"
import { useTranslation } from "@/hooks/useTranslation"
import { DASHBOARD_SECTIONS, isDashboardSectionId, type DashboardSectionId } from "@/lib/dashboard-layout"
import { cn } from "@/lib/utils"

export type DashboardSectionFilter = DashboardSectionId | "all"

const STORAGE_KEY = "dashboard.section"

/** Subsección elegida, recordada en este navegador para volver a la misma al entrar. */
export function useDashboardSection(): [DashboardSectionFilter, (value: DashboardSectionFilter) => void] {
  const [section, setSection] = useState<DashboardSectionFilter>(() => {
    if (typeof window === "undefined") return "all"
    const saved = window.localStorage.getItem(STORAGE_KEY)
    return isDashboardSectionId(saved) ? saved : "all"
  })
  const choose = (value: DashboardSectionFilter) => {
    setSection(value)
    try {
      window.localStorage.setItem(STORAGE_KEY, value)
    } catch {
      // Sin almacenamiento (modo privado): la elección dura lo que la página.
    }
  }
  return [section, choose]
}

interface DashboardSectionTabsProps {
  value: DashboardSectionFilter
  onChange: (value: DashboardSectionFilter) => void
  /** Subsecciones con algo para mostrar; las demás no llevan pestaña. */
  available: readonly DashboardSectionId[]
}

/**
 * Pestañas de subsecciones del Panel. "Todo" deja la vista completa con un título por bloque; cada
 * pestaña muestra sólo su bloque. Se desliza en horizontal en pantallas angostas.
 */
export function DashboardSectionTabs({ value, onChange, available }: DashboardSectionTabsProps) {
  const { t } = useTranslation()
  const items: { id: DashboardSectionFilter; label: string }[] = [
    { id: "all", label: t("dashboard.sections.all") },
    ...DASHBOARD_SECTIONS.filter((section) => available.includes(section.id)).map((section) => ({ id: section.id, label: t(section.titleKey) })),
  ]

  return (
    <nav aria-label={t("dashboard.sections.label")} className="-mx-1 overflow-x-auto px-1 pb-1">
      <div className="inline-flex min-w-max items-center gap-1 rounded-lg bg-muted p-1">
        {items.map((item) => {
          const active = item.id === value
          return (
            <button
              key={item.id}
              type="button"
              aria-pressed={active}
              onClick={() => onChange(item.id)}
              className={cn(
                "whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50",
                active ? "bg-background text-foreground shadow-xs" : "text-muted-foreground hover:text-foreground"
              )}
            >
              {item.label}
            </button>
          )
        })}
      </div>
    </nav>
  )
}
