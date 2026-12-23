import { throwApiError } from "./api-error"

/** Llamada, reunión presencial o videollamada (Meet, Zoom…). Las notas van aparte. */
export type ActivityType = "call" | "meeting" | "videocall"

export const ACTIVITY_TYPES: ActivityType[] = ["call", "meeting", "videocall"]

export const ACTIVITY_TYPE_LABEL: Record<ActivityType, string> = {
  call: "Llamada",
  meeting: "Reunión",
  videocall: "Videollamada",
}

/** Resultados por tipo, en el orden del back (Activity::OUTCOMES): códigos estables para Métricas. */
export const ACTIVITY_OUTCOMES: Record<ActivityType, string[]> = {
  call: ["answered", "no_answer", "busy", "call_back", "wrong_number"],
  meeting: ["held", "rescheduled", "no_show", "cancelled"],
  videocall: ["held", "rescheduled", "no_show", "cancelled", "technical_issue"],
}

export const OUTCOME_LABEL: Record<string, string> = {
  answered: "Atendió",
  no_answer: "No atendió",
  busy: "Ocupado",
  call_back: "Volver a llamar",
  wrong_number: "Número equivocado",
  held: "Se hizo",
  rescheduled: "Reprogramada",
  no_show: "No se presentó",
  cancelled: "Cancelada",
  technical_issue: "Problema técnico",
}

export interface Activity {
  id: number
  type: ActivityType
  occurredAt: string
  durationMinutes: number | null
  outcome: string | null
  comment: string | null
  contactId: number | null
  conversationId: number | null
  opportunityId: number | null
  author: string | null
}

export interface CreateActivityPayload {
  type: ActivityType
  /** ISO; sin ella, ahora. */
  occurred_at?: string
  duration_minutes?: number | null
  outcome?: string | null
  comment?: string | null
  contact_id?: number | null
  conversation_id?: number | null
  /** Desde el panel del Embudo. Sin ella, el back la ata a la única oportunidad abierta del contacto. */
  opportunity_id?: number | null
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
function normalizeActivity(raw: any): Activity {
  return {
    id: raw.id,
    type: raw.type,
    occurredAt: raw.occurred_at,
    durationMinutes: raw.duration_minutes ?? null,
    outcome: raw.outcome ?? null,
    comment: raw.comment ?? null,
    contactId: raw.contact_id ?? null,
    conversationId: raw.conversation_id ?? null,
    opportunityId: raw.opportunity_id ?? null,
    author: raw.author?.name ?? null,
  }
}

export async function createActivity(body: CreateActivityPayload): Promise<Activity> {
  const response = await fetch("/api/activities", {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify(body),
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "No se pudo registrar la actividad")
  }

  return normalizeActivity(payload.data)
}

export interface ActivitySummaryRow {
  user_id: number | null
  type: ActivityType
  outcome: string | null
  total: number
  minutes: number
}

/** Cantidad por vendedor, tipo y resultado (base para Métricas; por defecto, últimos 30 días). */
export async function getActivitySummary(params: { from?: string; to?: string; type?: ActivityType; userId?: number } = {}): Promise<ActivitySummaryRow[]> {
  const query = new URLSearchParams()
  if (params.from) query.set("from", params.from)
  if (params.to) query.set("to", params.to)
  if (params.type) query.set("type", params.type)
  if (params.userId) query.set("user_id", String(params.userId))

  const response = await fetch(`/api/activities/summary?${query.toString()}`, {
    headers: { Accept: "application/json" },
    cache: "no-store",
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "No se pudo cargar el resumen de actividades")
  }

  return payload.data ?? []
}
