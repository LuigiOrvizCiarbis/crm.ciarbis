"use client"

import type { RefObject } from "react"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

/** Variables que el back reemplaza al enviar (App\Support\MessageVariables). */
export const MESSAGE_VARIABLES = [
  { token: "{{nombre}}", labelKey: "chats.variables.name" },
  { token: "{{vendedor}}", labelKey: "chats.variables.seller" },
  { token: "{{empresa}}", labelKey: "chats.variables.company" },
] as const

/**
 * Inserta el texto en la posición del cursor del campo (o al final si no tiene
 * foco) y devuelve el valor nuevo y dónde dejar el cursor.
 */
export function insertAtCursor(
  field: HTMLInputElement | HTMLTextAreaElement | null,
  value: string,
  text: string,
): { next: string; cursor: number } {
  const start = field?.selectionStart ?? value.length
  const end = field?.selectionEnd ?? value.length
  const before = value.slice(0, start)
  const after = value.slice(end)
  // Un espacio de separación si la variable queda pegada a una palabra.
  const glue = before && !/\s$/.test(before) ? " " : ""
  const next = `${before}${glue}${text}${after}`
  return { next, cursor: before.length + glue.length + text.length }
}

/** Después de insertar: foco y cursor justo detrás de la variable. */
export function focusAt(field: HTMLInputElement | HTMLTextAreaElement | null, cursor: number) {
  requestAnimationFrame(() => {
    field?.focus()
    field?.setSelectionRange(cursor, cursor)
  })
}

interface VariableButtonsProps {
  /** Recibe la variable con su sintaxis, p. ej. "{{nombre}}". */
  onInsert: (token: string) => void
  disabled?: boolean
  className?: string
}

/**
 * "+ Nombre", "+ Vendedor", "+ Empresa": el vendedor no tiene que escribir {{...}}.
 * Los usan el chat, los atajos y las difusiones.
 */
export function VariableButtons({ onInsert, disabled, className }: VariableButtonsProps) {
  const { t } = useTranslation()

  return (
    <div className={cn("flex flex-wrap items-center gap-1", className)} role="group" aria-label={t("chats.variables.group")}>
      {MESSAGE_VARIABLES.map((variable) => (
        <button
          key={variable.token}
          type="button"
          disabled={disabled}
          // mousedown sin foco: el cursor del campo no se pierde antes de insertar.
          onMouseDown={(event) => event.preventDefault()}
          onClick={() => onInsert(variable.token)}
          title={t("chats.variables.insertHint", { token: variable.token })}
          className="rounded-full border border-dashed border-border px-2 py-0.5 text-xs text-muted-foreground transition-colors hover:border-primary hover:text-primary disabled:pointer-events-none disabled:opacity-50"
        >
          + {t(variable.labelKey)}
        </button>
      ))}
    </div>
  )
}

/** Atajo para campos controlados: inserta en el cursor y actualiza el valor. */
export function useVariableInserter(
  ref: RefObject<HTMLInputElement | HTMLTextAreaElement | null>,
  value: string,
  setValue: (next: string) => void,
) {
  return (token: string) => {
    const { next, cursor } = insertAtCursor(ref.current, value, token)
    setValue(next)
    focusAt(ref.current, cursor)
  }
}
