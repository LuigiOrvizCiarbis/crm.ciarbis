"use client"

import type { CSSProperties } from "react"
import { X } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import type { Tag } from "@/lib/api/tags"
import { cn } from "@/lib/utils"
import { useTagColorsStore } from "@/store/useTagColorsStore"

interface TagChipsProps {
  tags?: Tag[]
  maxVisible?: number
  removable?: boolean
  onRemove?: (tag: Tag) => void
  className?: string
  emptyLabel?: string
  /** "sm": pills de 20px para filas densas (la bandeja de chats). */
  size?: "default" | "sm"
}

export function TagChips({
  tags = [],
  maxVisible,
  removable = false,
  onRemove,
  className,
  emptyLabel,
  size = "default",
}: TagChipsProps) {
  const pillSize = size === "sm" ? "h-5 px-2" : "h-6 px-2.5"
  const colorOverrides = useTagColorsStore((state) => state.colors)
  const visibleTags = typeof maxVisible === "number" ? tags.slice(0, maxVisible) : tags
  const hiddenCount = typeof maxVisible === "number" ? Math.max(tags.length - maxVisible, 0) : 0

  if (tags.length === 0) {
    return emptyLabel ? <span className="text-xs text-muted-foreground">{emptyLabel}</span> : null
  }

  return (
    <div className={cn("flex flex-wrap items-center gap-1.5", className)}>
      {visibleTags.map((tag) => {
        const color = colorOverrides[tag.id] ?? tag.color
        return (
          <Badge
            key={tag.id}
            variant="outline"
            // Pill rellena como en BIMS Projects: tinte ~15 %, borde ~40 % y
            // texto en el mismo tono, oscurecido en claro y aclarado en oscuro
            // para que cualquier hex de la paleta se lea en los dos temas.
            className={cn("max-w-[10rem] gap-1 rounded-full border text-[11px]", pillSize, "font-medium text-[color:color-mix(in_oklab,var(--tag-color)_62%,black)] dark:text-[color:color-mix(in_oklab,var(--tag-color)_55%,white)]")}
            style={{
              "--tag-color": color,
              borderColor: `color-mix(in srgb, ${color} 40%, transparent)`,
              backgroundColor: `color-mix(in srgb, ${color} 15%, transparent)`,
            } as CSSProperties}
            title={tag.name}
          >
            <span className="truncate">{tag.name}</span>
            {removable && (
              <button
                type="button"
                className="rounded-sm outline-none transition-colors hover:bg-foreground/10 focus-visible:ring-[3px] focus-visible:ring-ring/50"
                onClick={(event) => {
                  event.stopPropagation()
                  onRemove?.(tag)
                }}
                aria-label={`Quitar ${tag.name}`}
              >
                <X className="h-3 w-3" aria-hidden="true" />
              </button>
            )}
          </Badge>
        )
      })}
      {hiddenCount > 0 && (
        <Badge variant="outline" className={cn("rounded-full bg-muted/60 text-[11px]", size === "sm" ? "h-5 px-1.5" : "h-6 px-2", "font-medium text-muted-foreground")}>
          +{hiddenCount}
        </Badge>
      )}
    </div>
  )
}
