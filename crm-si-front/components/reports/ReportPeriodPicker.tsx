"use client"

import { ChevronLeft, ChevronRight } from "lucide-react"
import { Button } from "@/components/ui/button"
import { PeriodPicker } from "@/components/reports/PeriodPicker"
import { useTenantTimezone } from "@/hooks/useTenantTimezone"
import { useTranslation } from "@/hooks/useTranslation"
import { currentMonth, monthLabel, shiftMonth, type PastPeriod, type ReportPeriodValue } from "@/lib/report-periods"
import { cn } from "@/lib/utils"

interface ReportPeriodPickerProps {
  value: ReportPeriodValue
  onChange: (value: ReportPeriodValue) => void
  className?: string
}

/**
 * Por defecto navega por mes (‹ Dic. 2026 ›); al lado, el selector estándar de "Períodos".
 * Elegir un período deja la navegación por mes en pausa; las flechas la retoman.
 */
export function ReportPeriodPicker({ value, onChange, className }: ReportPeriodPickerProps) {
  const { t, language } = useTranslation()
  const timezone = useTenantTimezone()
  const byMonth = value.periodo === "mes"
  const isCurrentMonth = value.mes >= currentMonth(timezone)

  const goMonth = (delta: number) => onChange({ ...value, periodo: "mes", mes: shiftMonth(value.mes, delta) })

  return (
    <div className={cn("flex flex-wrap items-center gap-2", className)}>
      <div
        role="group"
        aria-label={t("reportPeriods.monthNav")}
        className={cn("flex items-center rounded-md border border-border", !byMonth && "opacity-60")}
      >
        <Button variant="ghost" size="icon" className="size-8" onClick={() => goMonth(-1)} aria-label={t("reportPeriods.previousMonth")}>
          <ChevronLeft className="size-4" aria-hidden="true" />
        </Button>
        <button
          type="button"
          className="min-w-[6.5rem] px-1 text-center text-sm font-medium tabular-nums"
          onClick={() => onChange({ ...value, periodo: "mes" })}
          aria-pressed={byMonth}
        >
          {monthLabel(value.mes, language)}
        </button>
        <Button
          variant="ghost"
          size="icon"
          className="size-8"
          onClick={() => goMonth(1)}
          disabled={byMonth && isCurrentMonth}
          aria-label={t("reportPeriods.nextMonth")}
        >
          <ChevronRight className="size-4" aria-hidden="true" />
        </Button>
      </div>

      <PeriodPicker
        value={byMonth ? null : { periodo: value.periodo as PastPeriod, desde: value.desde, hasta: value.hasta }}
        onChange={(next) => onChange({ ...value, periodo: next.periodo as PastPeriod, desde: next.desde, hasta: next.hasta })}
      />
    </div>
  )
}
