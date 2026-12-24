"use client"

import { useEffect, useState } from "react"
import { CheckIcon, ChevronDownIcon, XIcon } from "lucide-react"

import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from "@/components/ui/command"
import { cn } from "@/lib/utils"
import { useTranslation } from "@/hooks/useTranslation"
import { getLocalities, type Locality } from "@/lib/api/localities"

interface CityPickerInputProps {
  id: string
  value: unknown
  onChange: (next: string | null) => void
  disabled?: boolean
  autoOpen?: boolean
  onPickerClose?: () => void
}

/**
 * Campo fijo "Ciudad" del contacto: se elige de la lista de ciudades de
 * referencia (GET /api/localities) o se escribe a mano si no está. Guarda solo
 * el nombre de la ciudad como texto; el barrio va en el campo de zona.
 */
export function CityPickerInput({ id, value, onChange, disabled, autoOpen, onPickerClose }: CityPickerInputProps) {
  const { t } = useTranslation()
  const [localities, setLocalities] = useState<Locality[]>([])
  const [open, setOpen] = useState(Boolean(autoOpen))
  const [query, setQuery] = useState("")
  const city = typeof value === "string" ? value.trim() : ""

  useEffect(() => {
    let alive = true
    getLocalities().then((list) => { if (alive) setLocalities(list) }).catch(() => {})
    return () => { alive = false }
  }, [])

  const pick = (name: string) => {
    onChange(name.trim() === "" ? null : name.trim())
    setOpen(false)
    setQuery("")
    onPickerClose?.()
  }

  const typed = query.trim()
  const typedIsNew = typed !== "" && !localities.some((l) => l.name.toLowerCase() === typed.toLowerCase())

  return (
    <div className="flex min-w-48 items-center gap-1">
      <Popover
        open={open}
        onOpenChange={(next) => {
          setOpen(next)
          if (!next) onPickerClose?.()
        }}
      >
        <PopoverTrigger asChild>
          <button
            id={id}
            type="button"
            disabled={disabled}
            aria-label={t("fields.zone.city")}
            className={cn(
              "border-input flex h-9 w-full min-w-0 items-center justify-between gap-2 rounded-md border bg-transparent px-3 py-2 text-left text-sm shadow-xs outline-none",
              "focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50",
            )}
          >
            <span className={cn("truncate", !city && "text-muted-foreground")}>{city || t("fields.zone.pickCity")}</span>
            <ChevronDownIcon className="size-4 shrink-0 opacity-50" />
          </button>
        </PopoverTrigger>
        <PopoverContent className="w-[var(--radix-popover-trigger-width)] min-w-64 p-0" align="start">
          <Command>
            <CommandInput placeholder={t("fields.zone.searchCity")} value={query} onValueChange={setQuery} />
            <CommandList>
              <CommandEmpty>{t("fields.zone.noResults")}</CommandEmpty>
              <CommandGroup>
                {localities.map((l) => (
                  <CommandItem key={l.id} value={`${l.name} ${l.province ?? ""}`} onSelect={() => pick(l.name)}>
                    <CheckIcon className={cn("size-4", l.name === city ? "opacity-100" : "opacity-0")} />
                    <span className="truncate">{l.name}</span>
                    {l.province && l.province !== l.name ? (
                      <span className="ml-auto truncate text-xs text-muted-foreground">{l.province}</span>
                    ) : null}
                  </CommandItem>
                ))}
                {typedIsNew ? (
                  <CommandItem value={`__typed__ ${typed}`} onSelect={() => pick(typed)}>
                    {t("fields.zone.useTyped", { value: typed })}
                  </CommandItem>
                ) : null}
              </CommandGroup>
            </CommandList>
          </Command>
        </PopoverContent>
      </Popover>
      {city && !disabled ? (
        <button
          type="button"
          onClick={() => onChange(null)}
          aria-label={t("fields.zone.clear")}
          className="inline-flex size-7 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
        >
          <XIcon className="size-3.5" />
        </button>
      ) : null}
    </div>
  )
}
