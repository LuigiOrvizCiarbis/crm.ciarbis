"use client"

import { GitBranch, ListTodo, Loader2, MessageCircle, Phone, StickyNote } from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"
import type { TimelineEvent } from "@/lib/api/timeline"
import { ACTIVITY_TYPE_LABEL, OUTCOME_LABEL } from "@/lib/api/activities"
import { ACTIVITY_ICON } from "@/components/chat/timeline/TimelineEvent"
import { cn } from "@/lib/utils"

const pad = (n: number) => String(n).padStart(2, "0")

/** 17/12/2026: el encabezado de cada día. */
export function historyDayLabel(iso: string): string {
  const date = new Date(iso)
  return `${pad(date.getDate())}/${pad(date.getMonth() + 1)}/${date.getFullYear()}`
}

function historyTime(iso: string): string {
  const date = new Date(iso)
  return `${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** Más nuevo primero, agrupado por día. */
export function groupHistoryByDay(events: TimelineEvent[]): Array<[string, TimelineEvent[]]> {
  const sorted = [...events].sort((a, b) => b.occurredAt.localeCompare(a.occurredAt))
  const groups = new Map<string, TimelineEvent[]>()
  for (const event of sorted) {
    const key = historyDayLabel(event.occurredAt)
    groups.set(key, [...(groups.get(key) ?? []), event])
  }
  return Array.from(groups.entries())
}

function iconFor(event: TimelineEvent) {
  switch (event.type) {
    case "note":
      return { Icon: StickyNote, tone: "text-warning bg-warning/10" }
    case "activity":
      // Llamada, reunión o videollamada, cada una con su ícono.
      return { Icon: ACTIVITY_ICON[event.activityType] ?? Phone, tone: "text-success bg-success/10" }
    case "task":
      return { Icon: ListTodo, tone: "text-info bg-info/10" }
    case "message":
      return { Icon: MessageCircle, tone: "text-muted-foreground bg-muted" }
    case "stage":
    default:
      return { Icon: GitBranch, tone: "text-primary bg-primary/10" }
  }
}

interface ContactHistoryListProps {
  events: TimelineEvent[]
  isLoading: boolean
  error: string | null
  emptyText: string
  contactName: string
  onRetry?: () => void
}

/**
 * Historial acumulativo del contacto, como lo pidió el equipo:
 *
 *   17/12/2026
 *   17:15 - Marcos
 *   Cambio etapa de pipeline: Lead → Interesado
 *
 * Cada entrada es un registro propio (nada se pisa) con quién y cuándo.
 */
export function ContactHistoryList({ events, isLoading, error, emptyText, contactName, onRetry }: ContactHistoryListProps) {
  const { t } = useTranslation()

  if (isLoading) {
    return (
      <div role="status" aria-label={t("chats.loading")} className="flex items-center justify-center py-16 text-muted-foreground">
        <Loader2 className="size-5 animate-spin" aria-hidden="true" />
      </div>
    )
  }
  if (error) {
    return (
      <div className="flex flex-col items-center gap-2 px-4 py-16 text-center">
        <p className="text-sm text-destructive">{error}</p>
        {onRetry && (
          <button type="button" onClick={onRetry} className="text-sm font-medium underline underline-offset-2">
            {t("chats.retry")}
          </button>
        )}
      </div>
    )
  }
  if (events.length === 0) {
    return <p className="py-16 text-center text-sm text-muted-foreground">{emptyText}</p>
  }

  const authorOf = (event: TimelineEvent): string => {
    switch (event.type) {
      case "note":
      case "activity":
        return event.author ?? t("contactProfile.history.unknownAuthor")
      case "task":
        return event.author ?? event.assignee ?? t("contactProfile.history.unknownAuthor")
      case "message":
        return event.direction === "inbound" ? contactName : t("contactProfile.history.team")
      case "stage":
        if (event.author) return event.author
        if (event.source === "ai" || event.source === "ai_accepted") return t("contactProfile.history.ai")
        return t("contactProfile.history.system")
    }
  }

  const describe = (event: TimelineEvent) => {
    switch (event.type) {
      case "note":
        return { label: t("contactProfile.history.note"), text: event.body }
      case "activity": {
        // "Llamada: No atendió · 3 min — Le dejé mensaje"
        const head = [event.outcome ? OUTCOME_LABEL[event.outcome] ?? event.outcome : null, event.durationMinutes ? `${event.durationMinutes} min` : null]
          .filter(Boolean)
          .join(" · ")
        const text = [head, event.comment].filter(Boolean).join(" — ") || "—"
        return { label: ACTIVITY_TYPE_LABEL[event.activityType] ?? event.activityType, text }
      }
      case "task": {
        const type = event.taskType ? t(`contactProfile.taskTypes.${event.taskType}`) : null
        const assignee = event.assignee ? ` · ${t("contactProfile.history.assignee", { name: event.assignee })}` : ""
        return { label: type ? t("contactProfile.history.taskOfType", { type }) : t("contactProfile.history.task"), text: `${event.name}${assignee}` }
      }
      case "message":
        return {
          label: t(event.direction === "inbound" ? "contactProfile.history.messageIn" : "contactProfile.history.messageOut", { channel: event.channel ?? "" }).trim(),
          text: event.content,
        }
      case "stage":
        return event.action === "changed"
          ? { label: t("contactProfile.history.stageChange"), text: `${event.fromStage ?? "—"} → ${event.toStage ?? "—"}` }
          : { label: t("contactProfile.history.stageCreated", { pipeline: event.pipeline ?? event.title }), text: event.toStage ?? "—" }
    }
  }

  return (
    <ol className="space-y-5 p-4" aria-label={t("contactProfile.tabs.timeline")}>
      {groupHistoryByDay(events).map(([day, dayEvents]) => (
        <li key={day} className="space-y-2">
          <p className="text-xs font-semibold tabular-nums text-foreground" data-testid="history-day">{day}</p>
          <ol className="space-y-2">
            {dayEvents.map((event) => {
              const { Icon, tone } = iconFor(event)
              const { label, text } = describe(event)
              return (
                <li key={event.id} className="flex gap-2.5" data-testid="history-entry" data-type={event.type === "activity" ? event.activityType : event.type}>
                  <span className={cn("mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full", tone)} aria-hidden="true">
                    <Icon className="size-3.5" />
                  </span>
                  <div className="min-w-0 flex-1 border-b border-border/60 pb-2">
                    <p className="text-xs tabular-nums text-muted-foreground">
                      <time dateTime={event.occurredAt}>{historyTime(event.occurredAt)}</time> - <span className="font-medium text-foreground/80">{authorOf(event)}</span>
                    </p>
                    <p className="mt-0.5 whitespace-pre-line break-words text-sm">
                      <span className="font-medium">{label}:</span> {text}
                    </p>
                  </div>
                </li>
              )
            })}
          </ol>
        </li>
      ))}
    </ol>
  )
}
