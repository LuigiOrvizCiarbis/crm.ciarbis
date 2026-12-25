"use client"

import { useState } from "react"
import { Check, SlidersHorizontal } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from "@/components/ui/sheet"

export interface MobileFilterGroup {
  name: string
  legend: string
  value: string
  /** El valor "sin filtro" del grupo: no cuenta como activo y es al que vuelve "Limpiar". */
  defaultValue: string
  options: ReadonlyArray<{ value: string; label: string }>
  onChange: (value: string) => void
}

function OptionGroup({ name, legend, value, options, onChange }: MobileFilterGroup) {
  return (
    <fieldset className="space-y-1">
      <legend className="mb-2 text-sm font-medium text-muted-foreground">{legend}</legend>
      {options.map((option) => {
        const checked = option.value === value
        return (
          <label
            key={option.value}
            className="flex min-h-12 cursor-pointer items-center gap-3 rounded-md border border-transparent px-3 text-base transition-colors hover:bg-accent has-[:checked]:border-primary has-[:checked]:font-semibold has-[:checked]:text-primary has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring/50"
          >
            <input
              type="radio"
              name={name}
              value={option.value}
              checked={checked}
              onChange={() => onChange(option.value)}
              className="sr-only"
            />
            <span className="flex-1">{option.label}</span>
            {checked && <Check className="size-4 shrink-0" aria-hidden="true" />}
          </label>
        )
      })}
    </fieldset>
  )
}

interface MobileFilterSheetProps {
  groups: MobileFilterGroup[]
  title: string
  description: string
  buttonLabel: string
  buttonActiveLabel: (count: number) => string
  clearLabel: string
  doneLabel: string
  /** Desde qué ancho desaparece el botón (ahí el header muestra los selects). */
  hideFromClassName?: "sm:hidden" | "md:hidden"
}

/** Pantallas chicas: los filtros de opción única que el header oculta se exponen en una hoja inferior. */
export function MobileFilterSheet({
  groups,
  title,
  description,
  buttonLabel,
  buttonActiveLabel,
  clearLabel,
  doneLabel,
  hideFromClassName = "sm:hidden",
}: MobileFilterSheetProps) {
  const [open, setOpen] = useState(false)
  const activeCount = groups.filter((group) => group.value !== group.defaultValue).length

  return (
    <>
      <Button
        type="button"
        variant="outline"
        className={`relative size-11 shrink-0 bg-transparent ${hideFromClassName}`}
        onClick={() => setOpen(true)}
        aria-haspopup="dialog"
        aria-label={activeCount > 0 ? buttonActiveLabel(activeCount) : buttonLabel}
      >
        <SlidersHorizontal className="size-4" aria-hidden="true" />
        {activeCount > 0 && (
          <span
            className="absolute -right-1.5 -top-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-medium tabular-nums text-primary-foreground"
            aria-hidden="true"
          >
            {activeCount}
          </span>
        )}
      </Button>

      <Sheet open={open} onOpenChange={setOpen}>
        <SheetContent side="bottom">
          <SheetHeader>
            <SheetTitle>{title}</SheetTitle>
            <SheetDescription>{description}</SheetDescription>
          </SheetHeader>

          <div className="space-y-6 px-4">
            {groups.map((group) => (
              <OptionGroup key={group.name} {...group} />
            ))}
          </div>

          <SheetFooter className="flex-row gap-2">
            <Button
              type="button"
              variant="outline"
              className="h-11 flex-1 text-base"
              disabled={activeCount === 0}
              onClick={() => {
                for (const group of groups) group.onChange(group.defaultValue)
              }}
            >
              {clearLabel}
            </Button>
            <Button type="button" className="h-11 flex-1 text-base" onClick={() => setOpen(false)}>
              {doneLabel}
            </Button>
          </SheetFooter>
        </SheetContent>
      </Sheet>
    </>
  )
}
