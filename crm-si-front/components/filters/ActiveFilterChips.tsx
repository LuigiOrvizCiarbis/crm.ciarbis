"use client"

import { useRef, useState } from "react"
import type React from "react"
import { X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"
import { withCustomFilter, type CustomFieldFilter, type CustomFieldFilters, type FilterableField } from "./customFieldFilters"
import { CustomFieldFilterEditor, FilterSurface, summarizeCustomFilter } from "./CustomFieldFilterEditor"

const CHIP_REMOVE_SELECTOR = "[data-chip-remove]"

function isRemoveKey(event: React.KeyboardEvent): boolean {
  return event.key === "Backspace" || event.key === "Delete"
}

const chipClass =
  "inline-flex h-7 max-w-full items-center rounded-full border border-border bg-background text-xs animate-in fade-in-0 duration-150 motion-reduce:animate-none pointer-coarse:h-9"
const chipPartClass =
  "flex h-full items-center outline-none transition-colors hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50"

function ChipContent({ label, summary }: { label: string; summary: string }) {
  return (
    <>
      <span className="shrink-0 text-muted-foreground">{label}:</span>
      <span className="min-w-0 truncate font-medium text-foreground">{summary}</span>
    </>
  )
}

function RemoveButton({ label, onRemove }: { label: string; onRemove: () => void }) {
  return (
    <button
      type="button"
      data-chip-remove
      className={`${chipPartClass} shrink-0 rounded-r-full pl-1 pr-2 text-muted-foreground hover:text-foreground`}
      onClick={onRemove}
      onKeyDown={(event) => {
        if (isRemoveKey(event)) onRemove()
      }}
      aria-label={label}
    >
      <X className="size-3.5" aria-hidden="true" />
    </button>
  )
}

/** Filtros que se editan en otro control (selects, menús propios): acá solo se leen y se quitan. */
export interface StaticFilterChip {
  id: string
  label: string
  summary: string
  onRemove: () => void
}

function StaticChip({ label, summary, onRemove }: StaticFilterChip) {
  const { t } = useTranslation()
  return (
    <div className={chipClass}>
      <span className="flex min-w-0 items-center gap-1 pl-3 pr-1.5">
        <ChipContent label={label} summary={summary} />
      </span>
      <RemoveButton label={t("fieldFilters.active.remove", { field: label })} onRemove={onRemove} />
    </div>
  )
}

interface CustomChipProps {
  field: FilterableField
  filter: CustomFieldFilter
  onChange: (filter: CustomFieldFilter | undefined) => void
  onRemove: () => void
}

function CustomChip({ field, filter, onChange, onRemove }: CustomChipProps) {
  const { t, language } = useTranslation()
  const [open, setOpen] = useState(false)
  const summary = summarizeCustomFilter(filter, field, t, language)

  const trigger = (
    <button
      type="button"
      className={`${chipPartClass} min-w-0 gap-1 rounded-l-full pl-3 pr-1.5`}
      onKeyDown={(event) => {
        if (isRemoveKey(event)) onRemove()
      }}
      aria-label={t("fieldFilters.active.edit", { field: field.label, value: summary })}
    >
      <ChipContent label={field.label} summary={summary} />
    </button>
  )

  return (
    <div className={chipClass}>
      <FilterSurface open={open} onOpenChange={setOpen} trigger={trigger} title={field.label}>
        <CustomFieldFilterEditor
          field={field}
          value={filter}
          onChange={(next) => {
            onChange(next)
            if (!next) setOpen(false)
          }}
        />
      </FilterSurface>
      <RemoveButton label={t("fieldFilters.active.remove", { field: field.label })} onRemove={onRemove} />
    </div>
  )
}

interface ActiveFilterChipsProps {
  staticChips: StaticFilterChip[]
  fields: FilterableField[]
  custom: CustomFieldFilters
  onCustomChange: (custom: CustomFieldFilters) => void
  onClearAll: () => void
  /** Sin chips, el foco vuelve a este id (el botón "Campos") para seguir filtrando con teclado. */
  fallbackFocusId: string
  /** Total de resultados para lectores de pantalla; vacío mientras carga. */
  resultsAnnouncement: string
}

/** Todos los filtros aplicados en un solo renglón legible, arriba de la tabla. */
export function ActiveFilterChips({
  staticChips,
  fields,
  custom,
  onCustomChange,
  onClearAll,
  fallbackFocusId,
  resultsAnnouncement,
}: ActiveFilterChipsProps) {
  const { t } = useTranslation()
  const containerRef = useRef<HTMLDivElement>(null)
  const fieldsByKey = new Map(fields.map((field) => [field.key, field]))

  // Tras quitar un chip, el foco pasa al que ocupó su lugar (o al anterior).
  const removeAndRefocus = (chipIndex: number, apply: () => void) => {
    apply()
    requestAnimationFrame(() => {
      const removeButtons = containerRef.current?.querySelectorAll<HTMLElement>(CHIP_REMOVE_SELECTOR)
      const next = removeButtons?.[chipIndex] ?? removeButtons?.[chipIndex - 1]
      if (next) next.focus()
      else document.getElementById(fallbackFocusId)?.focus()
    })
  }

  const chips: React.ReactNode[] = staticChips.map((chip, index) => (
    <StaticChip key={chip.id} {...chip} onRemove={() => removeAndRefocus(index, chip.onRemove)} />
  ))

  for (const [key, filter] of Object.entries(custom)) {
    const field = fieldsByKey.get(key)
    if (!field) continue
    const index = chips.length
    const setFilter = (next: CustomFieldFilter | undefined) => onCustomChange(withCustomFilter(custom, key, next))
    chips.push(
      <CustomChip
        key={`custom:${key}`}
        field={field}
        filter={filter}
        onChange={setFilter}
        onRemove={() => removeAndRefocus(index, () => setFilter(undefined))}
      />,
    )
  }

  if (chips.length === 0) return null

  return (
    <div ref={containerRef} className="flex flex-wrap items-center gap-1.5" role="group" aria-label={t("fieldFilters.active.label")}>
      {chips}
      <Button
        type="button"
        variant="ghost"
        size="sm"
        className="h-7 px-2 text-xs text-muted-foreground pointer-coarse:h-9"
        onClick={() => {
          onClearAll()
          requestAnimationFrame(() => document.getElementById(fallbackFocusId)?.focus())
        }}
      >
        {t("fieldFilters.active.clearAll")}
      </Button>
      <span className="sr-only" aria-live="polite">
        {resultsAnnouncement}
      </span>
    </div>
  )
}
