"use client"

import { useMemo } from "react"
import { Flag, Loader2, X } from "lucide-react"

import { Button } from "@/components/ui/button"
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import type { ContactPriority, Conversation } from "@/data/types"
import { effectivePriority, useContactPriorities } from "@/hooks/useContactPriorities"
import { useTranslation } from "@/hooks/useTranslation"

interface PriorityFilterMenuProps {
  /** Ids de prioridad elegidos, como string (van tal cual a `priorities=`). */
  selected: string[]
  onChange: (selected: string[]) => void
}

/**
 * Filtro de la lista de chats por prioridad del cliente. Va en la fila de
 * filtros con Canales, Etiquetas, Etapas y Anuncios. Un cliente sin prioridad
 * cuenta como «Baja».
 */
export function PriorityFilterMenu({ selected, onChange }: PriorityFilterMenuProps) {
  const { t } = useTranslation()
  const { priorities, status, reload } = useContactPriorities()
  const selectedSet = useMemo(() => new Set(selected), [selected])

  const toggle = (priority: ContactPriority) => {
    const key = String(priority.id)
    onChange(selectedSet.has(key) ? selected.filter((item) => item !== key) : [...selected, key])
  }

  return (
    <div className="flex items-center gap-1">
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="outline" size="sm" className={`gap-2 bg-transparent ${selected.length > 0 ? "border-primary/40 text-foreground" : ""}`}>
            <Flag className="h-4 w-4" aria-hidden="true" />
            {t("chats.priorityFilter.label")}
            {selected.length > 0 && (
              <span className="rounded-full bg-primary px-1.5 py-0.5 text-[10px] font-semibold text-primary-foreground">
                {selected.length}
              </span>
            )}
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" className="w-64">
          <DropdownMenuLabel>{t("chats.priorityFilter.title")}</DropdownMenuLabel>
          <DropdownMenuSeparator />
          {status === "loading" || status === "idle" ? (
            <div role="status" className="flex items-center gap-2 px-2 py-6 text-sm text-muted-foreground">
              <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
              {t("chats.priorityFilter.loading")}
            </div>
          ) : status === "error" && priorities.length === 0 ? (
            <div className="flex flex-col items-start gap-2 px-2 py-4 text-sm text-muted-foreground">
              <span>{t("chats.priorityFilter.loadError")}</span>
              <Button variant="outline" size="sm" onClick={() => void reload()}>
                {t("chats.priorityFilter.retry")}
              </Button>
            </div>
          ) : priorities.length === 0 ? (
            <div className="px-2 py-6 text-sm text-muted-foreground">{t("chats.priorityFilter.empty")}</div>
          ) : (
            priorities.map((priority) => (
              <DropdownMenuCheckboxItem
                key={priority.id}
                checked={selectedSet.has(String(priority.id))}
                onCheckedChange={() => toggle(priority)}
                onSelect={(event) => event.preventDefault()}
              >
                <span className="mr-2 h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: priority.color }} aria-hidden="true" />
                <span className="min-w-0 flex-1 truncate">{priority.name}</span>
                {priority.system_key === "baja" && (
                  <span className="ml-2 shrink-0 text-[11px] text-muted-foreground">{t("chats.priorityFilter.lowHint")}</span>
                )}
              </DropdownMenuCheckboxItem>
            ))
          )}
        </DropdownMenuContent>
      </DropdownMenu>
      {selected.length > 0 && (
        <Button
          type="button"
          variant="ghost"
          size="sm"
          className="h-8 px-2 text-muted-foreground"
          onClick={() => onChange([])}
          aria-label={t("chats.priorityFilter.clear")}
        >
          <X className="h-4 w-4" aria-hidden="true" />
        </Button>
      )}
    </div>
  )
}

/** Mismo criterio que el back: sin prioridad cuenta como Baja. Sin selección, entra todo. */
export function matchesPriorityFilter(
  conversation: Pick<Conversation, "kind" | "contact">,
  selected: Set<string>,
  priorities: ContactPriority[],
) {
  if (selected.size === 0) return true
  if (conversation.kind === "group" || !conversation.contact) return false
  const priority = effectivePriority(priorities, conversation.contact.priority_id ?? null)
  return priority ? selected.has(String(priority.id)) : false
}
