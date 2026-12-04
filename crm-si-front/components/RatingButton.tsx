"use client"

import type { LucideIcon } from "lucide-react"
import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

/**
 * Botón de calificación (👍/👎) para respuestas generadas por la IA.
 * Mientras hay una calificación en vuelo queda aria-disabled y no `disabled`:
 * un botón `disabled` pierde el foco, y quien califica con teclado quedaría
 * en el body después de cada voto.
 */
export function RatingButton({
  label,
  active,
  disabled = false,
  onClick,
  icon: Icon,
}: {
  label: string
  active: boolean
  disabled?: boolean
  onClick: () => void
  icon: LucideIcon
}) {
  return (
    <Button
      type="button"
      variant="ghost"
      size="icon"
      aria-label={label}
      aria-pressed={active}
      aria-disabled={disabled}
      title={label}
      onClick={disabled ? undefined : onClick}
      className={cn(
        "size-7 pointer-coarse:size-10 aria-disabled:cursor-not-allowed aria-disabled:opacity-50",
        active ? "text-primary" : "text-muted-foreground hover:text-foreground",
      )}
    >
      <Icon className={cn("size-3.5", active && "fill-current/20")} aria-hidden="true" />
    </Button>
  )
}
