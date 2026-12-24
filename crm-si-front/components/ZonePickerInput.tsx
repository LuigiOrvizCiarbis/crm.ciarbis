"use client"

import { useEffect, useMemo, useState } from "react"
import { CheckIcon, ChevronDownIcon, XIcon } from "lucide-react"

import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from "@/components/ui/command"
import { cn } from "@/lib/utils"
import { NeighborhoodPanel } from "@/components/zone/NeighborhoodPanel"
import { useTranslation } from "@/hooks/useTranslation"
import {
  formatZone,
  getLocalities,
  parseZone,
  type Locality,
} from "@/lib/api/localities"

interface ZonePickerInputProps {
  id: string
  value: unknown
  onChange: (next: string | null) => void
  disabled?: boolean
  autoOpen?: boolean
  onPickerClose?: () => void
}

/**
 * Campo de texto con selector de zona: primero la ciudad y después el barrio
 * de esa ciudad (panel con Favs | Relevantes | A-Z | Z-A y "+" para sumar un
 * barrio que falta). Si la ciudad se tipeó a mano, el barrio también.
 * Guarda "Barrio, Ciudad" como texto, así el valor se filtra, exporta e
 * importa como cualquier campo de texto.
 */
export function ZonePickerInput({ id, value, onChange, disabled, autoOpen, onPickerClose }: ZonePickerInputProps) {
  const { t } = useTranslation()
  const [localities, setLocalities] = useState<Locality[]>([])
  const [cityOpen, setCityOpen] = useState(Boolean(autoOpen))
  const [hoodOpen, setHoodOpen] = useState(false)
  const [cityQuery, setCityQuery] = useState("")

  useEffect(() => {
    let alive = true
    getLocalities().then((list) => { if (alive) setLocalities(list) }).catch(() => {})
    return () => { alive = false }
  }, [])

  const { city, neighborhood } = useMemo(
    () => parseZone(value, localities.map((l) => l.name)),
    [value, localities],
  )
  const locality = localities.find((l) => l.name === city) ?? null
  const emit = (nextCity: string, nextHood: string) => {
    const formatted = nextCity.trim() ? formatZone(nextCity, nextHood) : ""
    onChange(formatted === "" ? null : formatted)
  }

  const pickCity = (name: string) => {
    // Cambiar de ciudad borra el barrio: el de la anterior no aplica.
    emit(name, name === city ? neighborhood : "")
    setCityOpen(false)
    setCityQuery("")
    const picked = localities.find((l) => l.name === name)
    // Con la ciudad en la tabla se abre el panel de barrios (favoritos, lista o "+").
    if (picked) setHoodOpen(true)
    else onPickerClose?.()
  }

  const pickHood = (name: string) => {
    emit(city, name)
    setHoodOpen(false)
    onPickerClose?.()
  }

  const typedCity = cityQuery.trim()
  const typedCityIsNew = typedCity !== "" && !localities.some((l) => l.name.toLowerCase() === typedCity.toLowerCase())

  const triggerClass = cn(
    "border-input data-[placeholder]:text-muted-foreground flex h-9 w-full min-w-0 items-center justify-between gap-2 rounded-md border bg-transparent px-3 py-2 text-left text-sm shadow-xs outline-none",
    "focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50",
  )

  return (
    // Apilados: entra igual en una celda angosta de la tabla y en un diálogo.
    <div className="grid min-w-56 grid-cols-1 gap-1.5">
      <Popover
        open={cityOpen}
        onOpenChange={(open) => {
          setCityOpen(open)
          if (!open && !hoodOpen) onPickerClose?.()
        }}
      >
        <PopoverTrigger asChild>
          <button id={id} type="button" className={triggerClass} disabled={disabled} aria-label={t("fields.zone.city")}>
            <span className={cn("truncate", !city && "text-muted-foreground")}>{city || t("fields.zone.pickCity")}</span>
            <ChevronDownIcon className="size-4 shrink-0 opacity-50" />
          </button>
        </PopoverTrigger>
        <PopoverContent className="w-[var(--radix-popover-trigger-width)] min-w-64 p-0" align="start">
          <Command>
            <CommandInput placeholder={t("fields.zone.searchCity")} value={cityQuery} onValueChange={setCityQuery} />
            <CommandList>
              <CommandEmpty>{t("fields.zone.noResults")}</CommandEmpty>
              <CommandGroup>
                {localities.map((l) => (
                  <CommandItem key={l.id} value={`${l.name} ${l.province ?? ""}`} onSelect={() => pickCity(l.name)}>
                    <CheckIcon className={cn("size-4", l.name === city ? "opacity-100" : "opacity-0")} />
                    <span className="truncate">{l.name}</span>
                    {l.province && l.province !== l.name ? (
                      <span className="ml-auto truncate text-xs text-muted-foreground">{l.province}</span>
                    ) : null}
                  </CommandItem>
                ))}
                {typedCityIsNew ? (
                  <CommandItem value={`__typed__ ${typedCity}`} onSelect={() => pickCity(typedCity)}>
                    {t("fields.zone.useTyped", { value: typedCity })}
                  </CommandItem>
                ) : null}
              </CommandGroup>
            </CommandList>
          </Command>
        </PopoverContent>
      </Popover>

      {locality ? (
        <Popover
          open={hoodOpen}
          onOpenChange={(open) => {
            setHoodOpen(open)
            if (!open) onPickerClose?.()
          }}
        >
          <PopoverTrigger asChild>
            <button type="button" className={triggerClass} disabled={disabled || !city} aria-label={t("fields.zone.neighborhood")}>
              <span className={cn("truncate", !neighborhood && "text-muted-foreground")}>
                {neighborhood || t("fields.zone.pickNeighborhood")}
              </span>
              <ChevronDownIcon className="size-4 shrink-0 opacity-50" />
            </button>
          </PopoverTrigger>
          <PopoverContent className="w-[var(--radix-popover-trigger-width)] min-w-72 p-0" align="start">
            <NeighborhoodPanel localityId={locality.id} selected={neighborhood} onPick={pickHood} />
          </PopoverContent>
        </Popover>
      ) : (
        // Ciudad tipeada a mano (no está en la tabla): el barrio también se escribe.
        <div className="relative">
          <Input
            aria-label={t("fields.zone.neighborhood")}
            placeholder={t("fields.zone.typeNeighborhood")}
            value={neighborhood}
            onChange={(e) => emit(city, e.target.value)}
            onBlur={() => { if (neighborhood !== neighborhood.trim()) emit(city, neighborhood.trim()) }}
            disabled={disabled || !city}
          />
        </div>
      )}

      {city && !disabled ? (
        <button
          type="button"
          onClick={() => onChange(null)}
          className="inline-flex w-fit items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
        >
          <XIcon className="size-3" />
          {t("fields.zone.clear")}
        </button>
      ) : null}
    </div>
  )
}
