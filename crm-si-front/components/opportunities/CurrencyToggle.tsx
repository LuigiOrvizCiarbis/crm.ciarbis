"use client"

import { CURRENCIES, type CurrencyCode } from "@/lib/currency"
import { cn } from "@/lib/utils"

const LABEL: Record<CurrencyCode, string> = { ARS: "AR$", USD: "US$" }

/** Elige la moneda de un valor: AR$ o US$. Sin conversión entre ellas. */
export function CurrencyToggle({
  value,
  onChange,
  disabled,
  className,
  label = "Moneda",
}: {
  value: CurrencyCode
  onChange: (currency: CurrencyCode) => void
  disabled?: boolean
  className?: string
  label?: string
}) {
  return (
    <div role="radiogroup" aria-label={label} className={cn("inline-flex h-9 shrink-0 rounded-md border border-input p-0.5", className)}>
      {CURRENCIES.map((code) => (
        <button
          key={code}
          type="button"
          role="radio"
          aria-checked={value === code}
          disabled={disabled}
          onClick={() => onChange(code)}
          className={cn(
            "min-w-11 rounded-sm px-2 text-xs font-semibold tabular-nums transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50",
            value === code ? "bg-primary text-primary-foreground" : "text-muted-foreground hover:bg-muted hover:text-foreground",
          )}
        >
          {LABEL[code]}
        </button>
      ))}
    </div>
  )
}
