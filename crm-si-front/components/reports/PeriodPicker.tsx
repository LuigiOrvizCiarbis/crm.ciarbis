"use client"

import { useId, useState, type ReactNode } from "react"
import { differenceInCalendarDays, parseISO } from "date-fns"
import { CalendarDays, ChevronDown } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet"
import { useIsMobile } from "@/hooks/use-mobile"
import { useTranslation } from "@/hooks/useTranslation"
import { useTenantTimezone } from "@/hooks/useTenantTimezone"
import {
  FUTURE_PERIOD_GROUP,
  PAST_PERIOD_GROUPS,
  shortDate,
  todayInZone,
  type Period,
} from "@/lib/report-periods"
import { cn } from "@/lib/utils"

export interface PeriodSelection {
  periodo: Period
  /** AAAA-MM-DD; sólo cuentan con "personalizado". */
  desde: string
  hasta: string
}

/** Opción propia de una pantalla, fuera de la lista estándar (p. ej. "Sin fecha" en Tareas). */
export interface PeriodExtraOption {
  value: string
  label: string
  selected: boolean
  onSelect: () => void
}

interface PeriodPickerProps {
  /** null = ningún período elegido (el botón dice "Períodos"). */
  value: PeriodSelection | null
  onChange: (value: PeriodSelection) => void
  /** Suma Mañana · Próxima semana · Próximo mes · Vencidas (tareas, cumpleaños, recordatorios). */
  future?: boolean
  extras?: PeriodExtraOption[]
  /** Personalizado exige las dos fechas (si no, alcanza con una). */
  requireBothDates?: boolean
  /** Rango máximo de Personalizado, en días (el Panel acepta hasta 366). */
  maxDays?: number
  /** Arriba de la grilla, p. ej. "sobre qué fecha" en Contactos. */
  header?: ReactNode
  /** Antes del nombre del período en el botón (p. ej. "Alta: "). */
  labelPrefix?: string
  /**
   * Para filas angostas (Chats): sin filtro (Histórico) el botón es sólo el
   * ícono; con filtro muestra el nombre del período, recortado. "icon": sólo
   * el ícono siempre, resaltado si filtra (fila del buscador en el celular).
   */
  compact?: boolean | "icon"
  /** Alineación del popover de escritorio respecto del botón. */
  align?: "start" | "center" | "end"
  id?: string
  className?: string
}

/** Etiqueta del botón: el nombre del período, o el rango en Personalizado. */
export function usePeriodLabel() {
  const { t } = useTranslation()
  const timezone = useTenantTimezone()
  return (value: PeriodSelection | null, extras?: PeriodExtraOption[]): string => {
    const extra = extras?.find((option) => option.selected)
    if (extra) return extra.label
    if (!value) return t("reportPeriods.label")
    if (value.periodo !== "personalizado") {
      const long = `reportPeriods.buttonLabels.${value.periodo}`
      const label = t(long)
      return label === long ? t(`reportPeriods.options.${value.periodo}`) : label
    }
    const today = todayInZone(timezone)
    if (value.desde && value.hasta) {
      return t("reportPeriods.range", { from: shortDate(value.desde, today), to: shortDate(value.hasta, today) })
    }
    if (value.desde) return t("reportPeriods.since", { from: shortDate(value.desde, today) })
    if (value.hasta) return t("reportPeriods.until", { to: shortDate(value.hasta, today) })
    return t("reportPeriods.options.personalizado")
  }
}

/**
 * Selector estándar de "Períodos" del CRM: un botón con el nombre del período y, al abrirlo, la
 * grilla agrupada (Días, Últimos, Semana, Quincena, Mes, Año…). En el celular la grilla sube en
 * una hoja desde abajo. Personalizado pide Desde/Hasta y se aplica con un botón.
 */
export function PeriodPicker({ value, onChange, future = false, extras, requireBothDates = true, maxDays, header, labelPrefix, compact = false, align = "start", id, className }: PeriodPickerProps) {
  const { t } = useTranslation()
  const isMobile = useIsMobile()
  const labelFor = usePeriodLabel()
  const [open, setOpen] = useState(false)
  const [customOpen, setCustomOpen] = useState(false)
  const [draft, setDraft] = useState({ desde: value?.desde ?? "", hasta: value?.hasta ?? "" })
  const fieldId = useId()

  // Al abrir, Personalizado arranca con el rango vigente.
  const handleOpenChange = (next: boolean) => {
    if (next) {
      setDraft({ desde: value?.desde ?? "", hasta: value?.hasta ?? "" })
      setCustomOpen(value?.periodo === "personalizado")
    }
    setOpen(next)
  }

  const groups = future ? [FUTURE_PERIOD_GROUP, ...PAST_PERIOD_GROUPS] : PAST_PERIOD_GROUPS
  const hasExtraSelected = extras?.some((option) => option.selected) ?? false
  const selected = hasExtraSelected ? null : value?.periodo ?? null

  const draftFilled = requireBothDates ? draft.desde !== "" && draft.hasta !== "" : draft.desde !== "" || draft.hasta !== ""
  const draftOrdered = !draft.desde || !draft.hasta || draft.desde <= draft.hasta
  const draftShort = !maxDays || !draft.desde || !draft.hasta || differenceInCalendarDays(parseISO(draft.hasta), parseISO(draft.desde)) < maxDays
  const draftValid = draftFilled && draftOrdered && draftShort

  const pick = (periodo: Period) => {
    if (periodo === "personalizado") {
      setCustomOpen(true)
      return
    }
    onChange({ periodo, desde: value?.desde ?? "", hasta: value?.hasta ?? "" })
    setOpen(false)
  }

  const applyCustom = () => {
    if (!draftValid) return
    onChange({ periodo: "personalizado", desde: draft.desde, hasta: draft.hasta })
    setOpen(false)
  }

  const optionClass = cn("h-8 px-2.5 text-xs font-medium sm:text-sm", isMobile && "h-10 w-full text-sm")

  const grid = (
    <div className="space-y-3" role="group" aria-label={t("reportPeriods.label")}>
      {header}
      {groups.map((group) => (
        <div key={group.key} className={cn("gap-x-3 gap-y-1.5", isMobile ? "space-y-1.5" : "grid grid-cols-[5rem_1fr] items-start")}>
          <p className={cn("text-xs font-medium text-muted-foreground", !isMobile && "pt-2")}>{t(`reportPeriods.groups.${group.key}`)}</p>
          <div className={cn(isMobile ? (group.periods.length === 3 ? "grid grid-cols-3 gap-2" : "grid grid-cols-2 gap-2") : "flex flex-wrap gap-1.5")}>
            {group.periods.map((periodo) => {
              const active = periodo === "personalizado" ? customOpen || selected === periodo : selected === periodo && !customOpen
              return (
                <Button
                  key={periodo}
                  type="button"
                  size="sm"
                  variant={active ? "default" : "outline"}
                  aria-pressed={active}
                  className={optionClass}
                  onClick={() => pick(periodo)}
                >
                  {t(`reportPeriods.options.${periodo}`)}
                </Button>
              )
            })}
          </div>
        </div>
      ))}

      {extras && extras.length > 0 && (
        <div className={cn("gap-x-3 gap-y-1.5", isMobile ? "space-y-1.5" : "grid grid-cols-[5rem_1fr] items-start")}>
          <p className={cn("text-xs font-medium text-muted-foreground", !isMobile && "pt-2")}>{t("reportPeriods.groups.extra")}</p>
          <div className={cn(isMobile ? "grid grid-cols-2 gap-2" : "flex flex-wrap gap-1.5")}>
            {extras.map((option) => (
              <Button
                key={option.value}
                type="button"
                size="sm"
                variant={option.selected && !customOpen ? "default" : "outline"}
                aria-pressed={option.selected}
                className={optionClass}
                onClick={() => {
                  option.onSelect()
                  setOpen(false)
                }}
              >
                {option.label}
              </Button>
            ))}
          </div>
        </div>
      )}

      {customOpen && (
        <div className="space-y-2 rounded-md border border-border bg-muted/40 p-3">
          <div className="grid grid-cols-2 gap-2">
            <div className="min-w-0 space-y-1">
              <label htmlFor={`${fieldId}-from`} className="text-xs text-muted-foreground">{t("reportPeriods.from")}</label>
              <Input
                id={`${fieldId}-from`}
                type="date"
                className="h-9 min-w-0 text-base md:text-sm"
                value={draft.desde}
                max={draft.hasta || undefined}
                aria-invalid={!draftOrdered || !draftShort || undefined}
                onChange={(event) => setDraft((current) => ({ ...current, desde: event.target.value }))}
              />
            </div>
            <div className="min-w-0 space-y-1">
              <label htmlFor={`${fieldId}-to`} className="text-xs text-muted-foreground">{t("reportPeriods.to")}</label>
              <Input
                id={`${fieldId}-to`}
                type="date"
                className="h-9 min-w-0 text-base md:text-sm"
                value={draft.hasta}
                min={draft.desde || undefined}
                aria-invalid={!draftOrdered || !draftShort || undefined}
                onChange={(event) => setDraft((current) => ({ ...current, hasta: event.target.value }))}
              />
            </div>
          </div>
          {!draftOrdered && <p role="alert" className="text-xs text-destructive">{t("reportPeriods.invalidRange")}</p>}
          {draftOrdered && !draftShort && <p role="alert" className="text-xs text-destructive">{t("dashboard.filters.invalidRange")}</p>}
          <Button type="button" size="sm" className={cn("w-full", isMobile && "h-10")} disabled={!draftValid} onClick={applyCustom}>
            {t("reportPeriods.apply")}
          </Button>
        </div>
      )}
    </div>
  )

  const label = `${labelPrefix ?? ""}${labelFor(value, extras)}`
  const filtering = hasExtraSelected || (value !== null && value.periodo !== "historico")
  const iconOnly = compact === "icon" || (compact && !filtering)
  const trigger = (
    <Button
      id={id}
      type="button"
      variant="outline"
      size="sm"
      className={cn(
        "h-8 max-w-full justify-between gap-1.5 px-2.5 font-normal",
        compact && filtering && "border-primary/50 bg-primary/5 text-primary",
        iconOnly && "px-2",
        className,
      )}
      title={compact ? label : undefined}
      aria-label={value || hasExtraSelected ? `${t("reportPeriods.label")}: ${label}` : t("reportPeriods.label")}
    >
      <CalendarDays className={cn("size-4", compact && filtering ? "text-primary" : "text-muted-foreground")} aria-hidden="true" />
      {!iconOnly && <span className={cn("truncate", compact && "max-w-[9rem]")}>{label}</span>}
      {!iconOnly && <ChevronDown className="size-3.5 opacity-60" aria-hidden="true" />}
    </Button>
  )

  if (isMobile) {
    return (
      <Sheet open={open} onOpenChange={handleOpenChange}>
        <SheetTrigger asChild>{trigger}</SheetTrigger>
        <SheetContent side="bottom" className="max-h-[90dvh] gap-3 overflow-y-auto px-4 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
          <SheetHeader className="p-0 pr-10 text-left">
            <SheetTitle>{t("reportPeriods.chooseTitle")}</SheetTitle>
            <SheetDescription className="sr-only">{t("reportPeriods.label")}</SheetDescription>
          </SheetHeader>
          {grid}
        </SheetContent>
      </Sheet>
    )
  }

  return (
    <Popover open={open} onOpenChange={handleOpenChange}>
      <PopoverTrigger asChild>{trigger}</PopoverTrigger>
      <PopoverContent align={align} collisionPadding={8} className="w-[min(34rem,calc(100vw-1rem))] p-3">
        {grid}
      </PopoverContent>
    </Popover>
  )
}
