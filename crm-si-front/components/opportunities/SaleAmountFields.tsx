"use client"

import { useId } from "react"
import { CurrencyInput } from "@/components/CurrencyInput"
import { Input } from "@/components/ui/input"
import { CurrencyToggle } from "@/components/opportunities/CurrencyToggle"
import type { CurrencyCode } from "@/lib/currency"

/** Prefijo del título que el sistema pone solo ("Oportunidad - Juan"): no es lo que compra. */
const AUTO_TITLE_PREFIX = "Oportunidad - "

/** El título para editar: vacío si es el automático, así el campo invita a escribir qué compra. */
export function editableOpportunityTitle(title: string | null | undefined): string {
  const trimmed = (title ?? "").trim()
  return trimmed.startsWith(AUTO_TITLE_PREFIX) ? "" : trimmed
}

/**
 * Qué compra, cuánto y en qué moneda: lo mismo en la tarjeta del embudo y en el
 * diálogo de monto (Chats, Contactos y "Mover a Ganado").
 */
export function SaleAmountFields({
  title,
  onTitleChange,
  amount,
  onAmountChange,
  currency,
  onCurrencyChange,
  amountRef,
  disabled,
}: {
  title: string
  onTitleChange: (title: string) => void
  amount: number | null
  onAmountChange: (amount: number | null) => void
  currency: CurrencyCode
  onCurrencyChange: (currency: CurrencyCode) => void
  /** Para enfocar el monto al abrir. */
  amountRef?: React.Ref<HTMLDivElement>
  disabled?: boolean
}) {
  const id = useId()

  return (
    <div className="space-y-3">
      <div className="space-y-1.5">
        <label htmlFor={`${id}-title`} className="text-xs font-medium text-muted-foreground">
          Qué compra
        </label>
        <Input
          id={`${id}-title`}
          value={title}
          onChange={(event) => onTitleChange(event.target.value)}
          placeholder="Ej. Depto 2 amb. Güemes"
          maxLength={255}
          autoComplete="off"
          disabled={disabled}
          className="h-9"
        />
      </div>
      <div className="space-y-1.5">
        <span className="text-xs font-medium text-muted-foreground">Monto</span>
        <div className="flex items-center gap-2" ref={amountRef}>
          <div className="min-w-0 flex-1">
            <CurrencyInput value={amount} currency={currency} onChange={onAmountChange} disabled={disabled} className="h-9" />
          </div>
          <CurrencyToggle value={currency} onChange={onCurrencyChange} disabled={disabled} />
        </div>
        <p className="text-xs text-muted-foreground">
          Elegí AR$ o US$. Los montos de cada moneda se suman por separado, sin convertir.
        </p>
      </div>
    </div>
  )
}
