"use client"

import { PeriodPicker } from "@/components/reports/PeriodPicker"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useTranslation } from "@/hooks/useTranslation"
import { isListPeriodActive, type ListPeriod } from "@/lib/report-periods"
import type { ContactDateBasis } from "./contactFilters"

interface ContactDateFilterProps {
  period: ListPeriod
  dateBasis: ContactDateBasis
  onChange: (next: { period: ListPeriod; dateBasis: ContactDateBasis }) => void
  /** Fila del buscador en el celular: sólo el ícono. */
  iconOnly?: boolean
  className?: string
}

/**
 * Filtro de fecha de Contactos (V5.28): el selector estándar de Períodos y,
 * arriba de la grilla, sobre qué fecha corre: Alta (por defecto) o Último
 * mensaje. Histórico = sin filtro. Lo filtra el back, así funciona con la
 * paginación recordada y con "Saltar a".
 */
export function ContactDateFilter({ period, dateBasis, onChange, iconOnly = false, className }: ContactDateFilterProps) {
  const { t } = useTranslation()
  const active = isListPeriodActive(period)

  const basisToggle = (
    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
      <span className="text-xs font-medium text-muted-foreground" id="contacts-date-basis-label">
        {t("contactsPage.filters.date.basisLabel")}
      </span>
      <ToggleGroup
        type="single"
        size="sm"
        value={dateBasis}
        // ToggleGroup deja deseleccionar y devuelve "": se ignora.
        onValueChange={(value) => {
          if (value) onChange({ period, dateBasis: value as ContactDateBasis })
        }}
        aria-labelledby="contacts-date-basis-label"
        className="gap-1"
      >
        <ToggleGroupItem value="alta" className="h-8 px-3 text-xs">
          {t("contactsPage.filters.date.alta")}
        </ToggleGroupItem>
        <ToggleGroupItem value="mensaje" className="h-8 px-3 text-xs">
          {t("contactsPage.filters.date.mensaje")}
        </ToggleGroupItem>
      </ToggleGroup>
    </div>
  )

  return (
    <PeriodPicker
      id="contacts-date-filter"
      value={period}
      onChange={(next) => onChange({ period: next, dateBasis })}
      requireBothDates={false}
      header={basisToggle}
      labelPrefix={active ? `${t(`contactsPage.filters.date.${dateBasis}`)}: ` : undefined}
      compact={iconOnly ? "icon" : true}
      align="end"
      className={className}
    />
  )
}
