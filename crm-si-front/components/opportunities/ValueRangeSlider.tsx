"use client"

import { cn } from "@/lib/utils"

/** Pasos del deslizador: suficiente resolución sin depender del rango de montos. */
const STEPS = 1000

/** Con más dispersión que esto (máximo / mínimo) la escala pasa a logarítmica. */
const LOG_RATIO = 20

/** Redondeo "humano" a 2 cifras significativas: 48.317 → 48.000, 6.240 → 6.200. */
export function niceRound(value: number): number {
  if (value <= 0) return 0
  const magnitude = 10 ** Math.max(0, Math.floor(Math.log10(value)) - 1)
  return Math.round(value / magnitude) * magnitude
}

export interface ValueScale {
  min: number
  max: number
  log: boolean
}

/** La escala de cada tenant y moneda: lineal, o logarítmica si los montos van de 5k a 5M. */
export function valueScale(min: number, max: number): ValueScale {
  const safeMin = Math.max(min, 1)
  return { min: safeMin, max: Math.max(max, safeMin), log: max / safeMin >= LOG_RATIO }
}

export function positionToValue(position: number, scale: ValueScale): number {
  const ratio = position / STEPS
  if (scale.max === scale.min) return scale.min
  const raw = scale.log
    ? Math.exp(Math.log(scale.min) + (Math.log(scale.max) - Math.log(scale.min)) * ratio)
    : scale.min + (scale.max - scale.min) * ratio
  return raw
}

export function valueToPosition(value: number, scale: ValueScale): number {
  if (scale.max === scale.min) return 0
  const clamped = Math.min(Math.max(value, scale.min), scale.max)
  const ratio = scale.log
    ? (Math.log(clamped) - Math.log(scale.min)) / (Math.log(scale.max) - Math.log(scale.min))
    : (clamped - scale.min) / (scale.max - scale.min)
  return Math.round(ratio * STEPS)
}

// Dos inputs range superpuestos: la pista no recibe el puntero, sólo las puntas.
const thumbClass = cn(
  "pointer-events-none absolute inset-x-0 top-1/2 h-0 w-full -translate-y-1/2 appearance-none bg-transparent outline-none",
  "[&::-webkit-slider-thumb]:pointer-events-auto [&::-webkit-slider-thumb]:size-5 [&::-webkit-slider-thumb]:cursor-grab [&::-webkit-slider-thumb]:appearance-none [&::-webkit-slider-thumb]:rounded-full [&::-webkit-slider-thumb]:border-2 [&::-webkit-slider-thumb]:border-primary [&::-webkit-slider-thumb]:bg-background [&::-webkit-slider-thumb]:shadow-sm",
  "[&::-moz-range-thumb]:pointer-events-auto [&::-moz-range-thumb]:size-5 [&::-moz-range-thumb]:cursor-grab [&::-moz-range-thumb]:rounded-full [&::-moz-range-thumb]:border-2 [&::-moz-range-thumb]:border-primary [&::-moz-range-thumb]:bg-background",
  "focus-visible:[&::-webkit-slider-thumb]:ring-[3px] focus-visible:[&::-webkit-slider-thumb]:ring-ring/50",
)

/**
 * Deslizador de dos puntas para un rango de montos, como el filtro de precios
 * de una tienda. `low`/`high` en null = sin límite de ese lado (punta en el extremo).
 */
export function ValueRangeSlider({
  scale,
  low,
  high,
  onChange,
  format,
  labelLow,
  labelHigh,
}: {
  scale: ValueScale
  low: number | null
  high: number | null
  onChange: (low: number | null, high: number | null) => void
  format: (value: number) => string
  labelLow: string
  labelHigh: string
}) {
  const lowPos = low === null ? 0 : valueToPosition(low, scale)
  const highPos = high === null ? STEPS : valueToPosition(high, scale)

  const emit = (nextLow: number, nextHigh: number) => {
    onChange(
      nextLow <= 0 ? null : niceRound(positionToValue(nextLow, scale)),
      nextHigh >= STEPS ? null : niceRound(positionToValue(nextHigh, scale)),
    )
  }

  return (
    <div className="space-y-1.5">
      <div className="relative h-6">
        <div className="absolute inset-x-0 top-1/2 h-1.5 -translate-y-1/2 rounded-full bg-muted" />
        <div
          className="absolute top-1/2 h-1.5 -translate-y-1/2 rounded-full bg-primary"
          style={{ left: `${(lowPos / STEPS) * 100}%`, right: `${100 - (highPos / STEPS) * 100}%` }}
        />
        <input
          type="range"
          min={0}
          max={STEPS}
          value={lowPos}
          aria-label={labelLow}
          aria-valuetext={low === null ? "Sin mínimo" : format(low)}
          onChange={(event) => emit(Math.min(Number(event.target.value), highPos), highPos)}
          className={cn(thumbClass, lowPos > STEPS - 10 && "z-10")}
        />
        <input
          type="range"
          min={0}
          max={STEPS}
          value={highPos}
          aria-label={labelHigh}
          aria-valuetext={high === null ? "Sin máximo" : format(high)}
          onChange={(event) => emit(lowPos, Math.max(Number(event.target.value), lowPos))}
          className={thumbClass}
        />
      </div>
      <div className="flex justify-between text-xs tabular-nums text-muted-foreground">
        <span>{format(low ?? scale.min)}</span>
        <span>{format(high ?? scale.max)}</span>
      </div>
    </div>
  )
}
