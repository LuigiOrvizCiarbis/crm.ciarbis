"use client"

import { ChevronLeft, ChevronRight } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useTranslation } from "@/hooks/useTranslation"
import { REPORT_PERIODS, currentMonth, monthLabel, shiftMonth, type ReportPeriodValue, type ReportPeriodo } from "@/lib/report-periods"
import { cn } from "@/lib/utils"

interface ReportPeriodPickerProps {
  value: ReportPeriodValue
  onChange: (value: ReportPeriodValue) => void
  className?: string
}

/**
 * Por defecto navega por mes (‹ Dic. 2026 ›); al lado, opcional, el desplegable estándar de
 * "Períodos". Elegir un período deja la navegación por mes en pausa; las flechas la retoman.
 */
export function ReportPeriodPicker({ value, onChange, className }: ReportPeriodPickerProps) {
  const { t, language } = useTranslation()
  const byMonth = value.periodo === "mes"
  const isCurrentMonth = value.mes >= currentMonth()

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

      <Select value={byMonth ? "" : value.periodo} onValueChange={(periodo) => onChange({ ...value, periodo: periodo as ReportPeriodo })}>
        <SelectTrigger className="h-8 w-[11.5rem]" aria-label={t("reportPeriods.label")}>
          <SelectValue placeholder={t("reportPeriods.label")} />
        </SelectTrigger>
        <SelectContent>
          {REPORT_PERIODS.map((periodo) => (
            <SelectItem key={periodo} value={periodo}>{t(`reportPeriods.options.${periodo}`)}</SelectItem>
          ))}
        </SelectContent>
      </Select>

      {value.periodo === "personalizado" && (
        <div className="flex items-center gap-2">
          <Input
            type="date"
            className="h-8 w-auto"
            aria-label={t("reportPeriods.from")}
            value={value.desde}
            max={value.hasta || undefined}
            onChange={(event) => onChange({ ...value, desde: event.target.value })}
          />
          <Input
            type="date"
            className="h-8 w-auto"
            aria-label={t("reportPeriods.to")}
            value={value.hasta}
            min={value.desde || undefined}
            onChange={(event) => onChange({ ...value, hasta: event.target.value })}
          />
        </div>
      )}
    </div>
  )
}
