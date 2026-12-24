"use client"

import { useMemo, useState } from "react"
import { ListFilter } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from "@/components/ui/command"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"
import { isFilterableField, withCustomFilter, type CustomFieldFilters, type FilterableField } from "./customFieldFilters"
import { CustomFieldFilterEditor, FieldTypeIcon, FilterSurface, summarizeCustomFilter } from "./CustomFieldFilterEditor"

const FIELD_SEARCH_THRESHOLD = 7

interface CustomFieldFilterMenuProps {
  fields: FilterableField[]
  value: CustomFieldFilters
  onChange: (value: CustomFieldFilters) => void
  /** La barra de filtros activos devuelve el foco a este id al quitar el último chip. */
  triggerId: string
  align?: "start" | "center" | "end"
  /** Teléfono: botón de ícono de 44px junto al buscador. */
  compact?: boolean
  triggerClassName?: string
}

/** "Campos": elegir un campo y editar su filtro, en dos pasos dentro del mismo popover. */
export function CustomFieldFilterMenu({
  fields,
  value,
  onChange,
  triggerId,
  align = "end",
  compact = false,
  triggerClassName,
}: CustomFieldFilterMenuProps) {
  const { t, language } = useTranslation()
  const [open, setOpen] = useState(false)
  const [activeKey, setActiveKey] = useState<string | null>(null)

  const filterableFields = useMemo(() => fields.filter(isFilterableField), [fields])

  if (filterableFields.length === 0) return null

  const activeCount = Object.keys(value).length
  const activeField = filterableFields.find((field) => field.key === activeKey)

  const handleOpenChange = (next: boolean) => {
    setOpen(next)
    if (!next) setActiveKey(null)
  }

  const label = t("fieldFilters.label")
  const accessibleLabel = activeCount > 0 ? t("fieldFilters.labelActive", { count: activeCount }) : label

  const trigger = compact ? (
    <Button
      id={triggerId}
      variant="outline"
      className={cn("relative size-11 shrink-0 bg-transparent", triggerClassName)}
      aria-label={accessibleLabel}
      title={label}
    >
      <ListFilter className="size-4" aria-hidden="true" />
      {activeCount > 0 && (
        <span
          className="absolute -right-1.5 -top-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-medium tabular-nums text-primary-foreground"
          aria-hidden="true"
        >
          {activeCount}
        </span>
      )}
    </Button>
  ) : (
    <Button
      id={triggerId}
      variant="outline"
      size="sm"
      className={cn("gap-2 bg-transparent", triggerClassName)}
      aria-label={accessibleLabel}
    >
      <ListFilter className="h-4 w-4" aria-hidden="true" />
      {label}
      {activeCount > 0 && (
        <span className="rounded-full bg-primary px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-primary-foreground" aria-hidden="true">
          {activeCount}
        </span>
      )}
    </Button>
  )

  return (
    <FilterSurface
      open={open}
      onOpenChange={handleOpenChange}
      trigger={trigger}
      title={t("fieldFilters.menuTitle")}
      align={align}
      onEscapeKeyDown={(event) => {
        // Esc primero vuelve a la lista; recién desde la lista cierra.
        if (activeKey === null) return
        event.preventDefault()
        setActiveKey(null)
      }}
    >
      {activeField ? (
        <CustomFieldFilterEditor
          key={activeField.key}
          field={activeField}
          value={value[activeField.key]}
          onChange={(filter) => onChange(withCustomFilter(value, activeField.key, filter))}
          onBack={() => setActiveKey(null)}
        />
      ) : (
        <Command>
          {filterableFields.length > FIELD_SEARCH_THRESHOLD && <CommandInput placeholder={t("fieldFilters.search")} />}
          <CommandList>
            <CommandEmpty>{t("fieldFilters.noFields")}</CommandEmpty>
            <CommandGroup heading={t("fieldFilters.menuTitle")}>
              {filterableFields.map((field) => {
                const filter = value[field.key]
                return (
                  <CommandItem
                    key={field.key}
                    value={`${field.label} ${field.key}`}
                    onSelect={() => setActiveKey(field.key)}
                    className="gap-2.5 pointer-coarse:min-h-11"
                  >
                    <FieldTypeIcon type={field.type} className="size-4 text-muted-foreground" />
                    <span className="min-w-0 flex-1 truncate">{field.label}</span>
                    {filter && (
                      <span className="max-w-[45%] truncate text-xs font-medium text-foreground">
                        {summarizeCustomFilter(filter, field, t, language)}
                      </span>
                    )}
                  </CommandItem>
                )
              })}
            </CommandGroup>
          </CommandList>
        </Command>
      )}
    </FilterSurface>
  )
}
