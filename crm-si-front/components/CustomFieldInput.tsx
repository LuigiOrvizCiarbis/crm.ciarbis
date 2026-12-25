"use client"

import { useMemo, useState } from "react"

import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Switch } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { CheckIcon, ChevronDownIcon, XIcon } from "lucide-react"
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import {
  Command,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
} from "@/components/ui/command"
import { cn } from "@/lib/utils"
import { uploadMediaAsset } from "@/lib/api/media-assets"
import type { ContactField } from "@/lib/api/contact-fields"
import type { ProductField } from "@/lib/api/product-fields"
import { RepeaterFieldInput } from "@/components/RepeaterFieldInput"
import { CurrencyInput } from "@/components/CurrencyInput"
import { ZonePickerInput } from "@/components/ZonePickerInput"
import { CityPickerInput } from "@/components/CityPickerInput"

/** Keeps the stored choice value stable while presenting a readable label. */
export function formatCustomChoice(value: string): string {
  const readable = value.replace(/[_-]+/g, " ").replace(/\s+/g, " ").trim()
  return readable ? readable.charAt(0).toUpperCase() + readable.slice(1) : value
}

function safeChoiceColor(color: unknown): string | undefined {
  return typeof color === "string" && /^#[0-9A-Fa-f]{6}$/.test(color) ? color : undefined
}

function choiceColor(field: ContactField | ProductField, choice: string): string | undefined {
  return safeChoiceColor(field.options?.choice_colors?.[choice])
}

function ChoiceMarker({ color }: { color?: string }) {
  return <span aria-hidden className="size-2.5 shrink-0 rounded-full border border-black/10 bg-muted-foreground/40" style={color ? { backgroundColor: color } : undefined} />
}

export function CustomChoiceBadge({ choice, color }: { choice: string; color?: string }) {
  return (
    <Badge
      variant="outline"
      className="max-w-full gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium"
      style={color ? { borderColor: `${color}80`, backgroundColor: `${color}1f` } : undefined}
    >
      <ChoiceMarker color={color} />
      <span className="truncate">{formatCustomChoice(choice)}</span>
    </Badge>
  )
}

interface CustomFieldInputProps {
  /** Contact and product fields share the same shape; either works here. */
  field: ContactField | ProductField
  value: unknown
  onChange: (next: unknown) => void
  disabled?: boolean
  className?: string
  /** Abre los pickers desplegables al montar (edición inline en celdas). */
  autoOpen?: boolean
  /** Se llama al cerrar un picker desplegable (para finalizar la edición inline). */
  onPickerClose?: () => void
  /** Usa una superficie más compacta para editores complejos dentro de tablas. */
  compact?: boolean
}

export function CustomFieldInput({ field, value, onChange, disabled, className, autoOpen, onPickerClose, compact }: CustomFieldInputProps) {
  const id = `cf-${field.key}`
  // Las opciones desactivadas no se ofrecen, salvo la que el contacto ya tiene.
  const disabledChoices = field.options?.disabled_choices ?? []
  const choices = (field.options?.choices ?? []).filter((choice) =>
    !disabledChoices.includes(choice) || (Array.isArray(value) ? value.includes(choice) : value === choice))

  const handleText = (e: React.ChangeEvent<HTMLInputElement>) => onChange(e.target.value)
  const handleNumber = (e: React.ChangeEvent<HTMLInputElement>) => {
    const raw = e.target.value
    onChange(raw === "" ? null : Number(raw))
  }

  const labelNode = field.type === "repeater" ? null : (
    <Label htmlFor={id} className="text-sm">
      {field.label}
      {field.is_required ? <span className="text-destructive ml-1">*</span> : null}
    </Label>
  )

  const inputNode = useMemo(() => {
    switch (field.type) {
      case "text":
        // Campo de zona (sugerido "busca zona"): ciudad y después barrio.
        if (field.options?.picker === "zone") {
          return <ZonePickerInput id={id} value={value} onChange={onChange} disabled={disabled} autoOpen={autoOpen} onPickerClose={onPickerClose} />
        }
        // Campo fijo "Ciudad": lista de ciudades de referencia o texto a mano.
        if (field.options?.picker === "city") {
          return <CityPickerInput id={id} value={value} onChange={onChange} disabled={disabled} autoOpen={autoOpen} onPickerClose={onPickerClose} />
        }
        return (
          <Input
            id={id}
            type="text"
            value={(value as string | null | undefined) ?? ""}
            onChange={handleText}
            disabled={disabled}
          />
        )
      case "number":
        return (
          <Input
            id={id}
            type="number"
            value={value === null || value === undefined ? "" : String(value)}
            onChange={handleNumber}
            disabled={disabled}
          />
        )
      case "currency":
        return (
          <CurrencyInput
            id={id}
            value={value}
            currency={field.options?.currency}
            onChange={onChange}
            disabled={disabled}
          />
        )
      case "date":
        return (
          <Input
            id={id}
            type="date"
            value={(value as string | null | undefined) ?? ""}
            onChange={handleText}
            disabled={disabled}
          />
        )
      case "boolean":
        return (
          <Switch
            id={id}
            checked={Boolean(value)}
            onCheckedChange={(checked) => onChange(checked)}
            disabled={disabled}
          />
        )
      case "select": {
        const selectedChoice = typeof value === "string" && value ? value : null
        return (
          <Select
            value={(value as string | null | undefined) ?? ""}
            onValueChange={(next) => onChange(next === "__none__" ? null : next)}
            disabled={disabled}
          >
            <SelectTrigger id={id}>
              <span className="min-w-0 flex-1 text-left">
                {selectedChoice
                  ? <CustomChoiceBadge choice={selectedChoice} color={choiceColor(field, selectedChoice)} />
                  : <SelectValue placeholder="—" />}
              </span>
            </SelectTrigger>
            <SelectContent>
              {choices.map((choice) => (
                <SelectItem key={choice} value={choice}>
                  <span className="flex items-center gap-2"><ChoiceMarker color={choiceColor(field, choice)} />{formatCustomChoice(choice)}</span>
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )
      }
      case "multi_select": {
        const selected = Array.isArray(value) ? (value as string[]) : []
        return (
          <MultiSelectField
            id={id}
            label={field.label}
            choices={choices}
            choiceColors={field.options?.choice_colors}
            selected={selected}
            disabled={disabled}
            autoOpen={autoOpen}
            onPickerClose={onPickerClose}
            onChange={(next) => onChange(next)}
          />
        )
      }
      case "email":
        return (
          <Input
            id={id}
            type="email"
            value={(value as string | null | undefined) ?? ""}
            onChange={handleText}
            disabled={disabled}
          />
        )
      case "url":
        return (
          <Input
            id={id}
            type="url"
            value={(value as string | null | undefined) ?? ""}
            onChange={handleText}
            disabled={disabled}
          />
        )
      case "phone":
        return (
          <Input
            id={id}
            type="tel"
            inputMode="tel"
            value={(value as string | null | undefined) ?? ""}
            onChange={handleText}
            disabled={disabled}
          />
        )
      case "file":
        return (
          <FileField
            id={id}
            value={typeof value === "number" ? value : null}
            disabled={disabled}
            onChange={(assetId) => onChange(assetId)}
          />
        )
      case "repeater":
        return (
          <RepeaterFieldInput
            field={field}
            value={value}
            disabled={disabled}
            onChange={onChange}
            compact={compact}
          />
        )
      default:
        return null
    }
  }, [field.type, field.label, field.options?.currency, field.options?.picker, value, choices, disabled, id, autoOpen, onPickerClose, compact])

  return (
    <div className={`space-y-1 ${className ?? ""}`}>
      {labelNode}
      {inputNode}
    </div>
  )
}

interface FileFieldProps {
  id: string
  value: number | null
  disabled?: boolean
  onChange: (assetId: number | null) => void
}

// El valor de un campo tipo archivo es un media_asset_id: el PDF se sube a la
// app, que lo aloja y lo sirve por una URL pública (la que Meta descarga). Al
// subir uno nuevo se reemplaza el id guardado.
function FileField({ id, value, disabled, onChange }: FileFieldProps) {
  const [uploading, setUploading] = useState(false)
  const [name, setName] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const handleFile = async (file: File | undefined) => {
    if (!file) return
    setUploading(true)
    setError(null)
    try {
      const asset = await uploadMediaAsset(file)
      setName(asset.name)
      onChange(asset.id)
    } catch (err) {
      setError(err instanceof Error ? err.message : "Error al subir el archivo")
    } finally {
      setUploading(false)
    }
  }

  return (
    <div className="space-y-1">
      <Input
        id={id}
        type="file"
        accept="application/pdf"
        disabled={disabled || uploading}
        onChange={(e) => void handleFile(e.target.files?.[0])}
      />
      <p className="text-xs text-muted-foreground">
        {uploading
          ? "Subiendo…"
          : error
            ? <span className="text-destructive">{error}</span>
            : name
              ? name
              : value
                ? "Archivo cargado"
                : "Ningún archivo"}
      </p>
    </div>
  )
}

interface MultiSelectFieldProps {
  id: string
  label: string
  choices: string[]
  choiceColors?: Record<string, string>
  selected: string[]
  disabled?: boolean
  autoOpen?: boolean
  onPickerClose?: () => void
  onChange: (next: string[]) => void
}

function MultiSelectField({ id, label, choices, choiceColors, selected, disabled, autoOpen, onPickerClose, onChange }: MultiSelectFieldProps) {
  const [open, setOpen] = useState(Boolean(autoOpen))

  const handleOpenChange = (next: boolean) => {
    setOpen(next)
    if (!next) onPickerClose?.()
  }

  const toggle = (choice: string) => {
    const next = selected.includes(choice)
      ? selected.filter((c) => c !== choice)
      : Array.from(new Set([...selected, choice]))
    onChange(next)
  }

  const remove = (choice: string, e: React.MouseEvent) => {
    e.stopPropagation()
    onChange(selected.filter((c) => c !== choice))
  }

  return (
    <Popover open={open} onOpenChange={handleOpenChange}>
      <PopoverTrigger asChild>
        <button
          id={id}
          type="button"
          role="combobox"
          aria-expanded={open}
          aria-label={label || undefined}
          disabled={disabled}
          className={cn(
            "flex min-h-9 w-full items-center gap-1.5 rounded-md border border-input bg-transparent px-2.5 py-1.5 text-left text-sm shadow-xs transition-[color,box-shadow] outline-none",
            "hover:bg-muted/40 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50",
            "disabled:cursor-not-allowed disabled:opacity-50",
          )}
        >
          <span className="flex flex-1 flex-wrap items-center gap-1 overflow-hidden">
            {selected.length === 0 ? (
              <span className="text-muted-foreground">Seleccionar…</span>
            ) : (
              selected.map((choice) => (
                <Badge
                  key={choice}
                  variant="secondary"
                  className="h-5 gap-1 rounded-sm px-1.5 font-normal"
                >
                  <ChoiceMarker color={safeChoiceColor(choiceColors?.[choice])} />
                  <span className="truncate">{formatCustomChoice(choice)}</span>
                  <span
                    role="button"
                    tabIndex={-1}
                    aria-label={`Quitar ${choice}`}
                    onClick={(e) => remove(choice, e)}
                    className="-mr-0.5 flex size-3.5 items-center justify-center rounded-sm text-muted-foreground transition-colors hover:bg-foreground/10 hover:text-foreground"
                  >
                    <XIcon className="size-3" />
                  </span>
                </Badge>
              ))
            )}
          </span>
          <ChevronDownIcon className="size-4 shrink-0 text-muted-foreground" />
        </button>
      </PopoverTrigger>
      <PopoverContent
        align="start"
        className="w-(--radix-popover-trigger-width) min-w-56 p-0"
        onOpenAutoFocus={(e) => choices.length > 8 ? undefined : e.preventDefault()}
      >
        <Command>
          {choices.length > 8 ? <CommandInput placeholder="Buscar…" className="h-9" /> : null}
          <CommandList>
            <CommandEmpty>Sin resultados</CommandEmpty>
            <CommandGroup>
              {choices.map((choice) => {
                const checked = selected.includes(choice)
                return (
                  <CommandItem
                    key={choice}
                    value={choice}
                    onSelect={() => toggle(choice)}
                    className="gap-2.5"
                  >
                    <span
                      aria-hidden
                      className={cn(
                        "flex size-4 shrink-0 items-center justify-center rounded-[4px] border transition-all duration-150",
                        checked
                          ? "border-primary bg-primary text-primary-foreground"
                          : "border-input bg-input/30 text-transparent",
                      )}
                    >
                      <CheckIcon className="size-3.5" />
                    </span>
                    <ChoiceMarker color={safeChoiceColor(choiceColors?.[choice])} />
                    <span className="truncate">{formatCustomChoice(choice)}</span>
                  </CommandItem>
                )
              })}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}
