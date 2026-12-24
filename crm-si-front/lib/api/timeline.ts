import { throwApiError } from "./api-error"
import { workspaceHeaders } from "./auth-token"

import type { ActivityType } from "./activities"

export type TimelineEventType = "note" | "activity" | "task" | "message" | "stage"

export interface TimelineBaseEvent {
  id: string
  occurredAt: string
}

export interface TimelineNoteEvent extends TimelineBaseEvent {
  type: "note"
  body: string
  /** Siempre "note" desde V5.24.0: las llamadas son actividades. */
  kind: "note" | "call"
  author: string | null
  opportunityId: number | null
}

/** Llamada, reunión o videollamada registrada. */
export interface TimelineActivityEvent extends TimelineBaseEvent {
  type: "activity"
  activityType: ActivityType
  outcome: string | null
  durationMinutes: number | null
  comment: string | null
  author: string | null
  opportunityId: number | null
}

export interface TimelineTaskEvent extends TimelineBaseEvent {
  type: "task"
  name: string
  taskType: string | null
  status: string | null
  deadline: string | null
  assignee: string | null
  /** Quién la agendó; null en tareas de antes de registrarlo. */
  author: string | null
}

export interface TimelineMessageEvent extends TimelineBaseEvent {
  type: "message"
  direction: string | null
  content: string
  channel: string | null
}

export interface TimelineStageEvent extends TimelineBaseEvent {
  type: "stage"
  title: string
  stage: string | null
  status: string | null
  /** "created": alta en el embudo; "changed": cambio de etapa (de → a). */
  action: "created" | "changed"
  pipeline: string | null
  fromStage: string | null
  toStage: string | null
  author: string | null
  /** user | ai | ai_accepted | system */
  source: string | null
}

export type TimelineEvent =
  | TimelineNoteEvent
  | TimelineActivityEvent
  | TimelineTaskEvent
  | TimelineMessageEvent
  | TimelineStageEvent

function normalizeEvent(raw: any): TimelineEvent {
  const base = { id: String(raw.id), occurredAt: raw.occurred_at }

  switch (raw.type) {
    case "note":
      return { ...base, type: "note", body: raw.body, kind: raw.kind === "call" ? "call" : "note", author: raw.author ?? null, opportunityId: raw.opportunity_id ?? null }
    case "activity":
      return {
        ...base,
        type: "activity",
        activityType: raw.activity_type,
        outcome: raw.outcome ?? null,
        durationMinutes: raw.duration_minutes ?? null,
        comment: raw.comment ?? null,
        author: raw.author ?? null,
        opportunityId: raw.opportunity_id ?? null,
      }
    case "task":
      return {
        ...base,
        type: "task",
        name: raw.name,
        taskType: raw.task_type ?? null,
        status: raw.status ?? null,
        deadline: raw.deadline ?? null,
        assignee: raw.assignee ?? null,
        author: raw.author ?? null,
      }
    case "message":
      return {
        ...base,
        type: "message",
        direction: raw.direction ?? null,
        content: raw.content ?? "",
        channel: raw.channel ?? null,
      }
    case "stage":
    default:
      return {
        ...base,
        type: "stage",
        title: raw.title ?? "",
        stage: raw.stage ?? null,
        status: raw.status ?? null,
        action: raw.action === "changed" ? "changed" : "created",
        pipeline: raw.pipeline ?? null,
        fromStage: raw.from_stage ?? null,
        toStage: raw.to_stage ?? raw.stage ?? null,
        author: raw.author ?? null,
        source: raw.source ?? null,
      }
  }
}

export async function getContactTimeline(
  contactId: number,
  types?: TimelineEventType[],
  /** Sólo lo de esa oportunidad del contacto; sin ella, todo el contacto. */
  opportunityId?: number | null,
): Promise<TimelineEvent[]> {
  const query = new URLSearchParams()
  if (types && types.length > 0) query.set("types", types.join(","))
  if (opportunityId) query.set("opportunity_id", String(opportunityId))

  const suffix = query.toString() ? `?${query.toString()}` : ""

  const response = await fetch(`/api/contacts/${contactId}/timeline${suffix}`, {
    headers: {
      Accept: "application/json",
      ...workspaceHeaders(),
    },
    cache: "no-store",
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar la línea de tiempo")
  }

  return (payload.data ?? []).map(normalizeEvent)
}
