import { throwApiError } from "./api-error"
import type { ContactType } from "./contacts"
import { appendListPeriod, type ListPeriod } from "@/lib/report-periods"

export type BroadcastStatus = "scheduled" | "processing" | "completed" | "partial" | "failed" | "cancelled"

export type BroadcastFilterOperator = "equals" | "not_equals" | "contains" | "between" | "greater_or_equal" | "less_or_equal"

export interface BroadcastFilterRangeValue {
  from?: string
  to?: string
}

export interface BroadcastFilter {
  field: string
  operator: BroadcastFilterOperator
  // "between" manda {from, to}; greater_or_equal/less_or_equal y el resto de
  // los operadores mandan un único valor. Ver
  // BroadcastAudienceService::applyContactFilter en el backend.
  value: string | BroadcastFilterRangeValue
}

export interface BroadcastAudienceFilters {
  pipeline_stage_id?: number
  tag_ids?: number[]
  excluded_tag_ids?: number[]
  /** Vacío/ausente = todos los tipos. */
  contact_types?: ContactType[]
  custom_filters?: BroadcastFilter[]
}

/** Etiqueta que recibe el contacto al tocar el botón de respuesta rápida `button_index` de la plantilla. */
export interface BroadcastReplyTag {
  button_index: number
  tag_id: number
}

export interface BroadcastCampaign {
  id: number
  name: string
  status: BroadcastStatus
  channel: { id: number; name: string; type: number }
  template: { id: number; name: string; language: string }
  audience_filters: BroadcastAudienceFilters
  reply_tags: BroadcastReplyTag[]
  audience_count: number
  sent_count: number
  error_count: number
  pending_count: number
  estimated_cost_usd: number
  actual_cost_usd: number
  interval_seconds: number
  scheduled_at: string
  started_at: string | null
  completed_at: string | null
  created_at: string
  results_tracking_version?: number | null
}

export type BroadcastRecipientResultStatus = "pending" | "accepted_unconfirmed" | "delivered" | "read" | "failed"
export interface BroadcastRecipientResult {
  id: number
  /** null cuando el destinatario todavía no tiene conversación resuelta (se crea recién al enviar). */
  conversation_id: number | null
  contact: { id: number; name: string; phone: string }
  status: BroadcastRecipientResultStatus
  status_label: string
  queued_at: string | null
  sent_at: string | null
  delivered_at: string | null
  read_at: string | null
  failure: { message: string; code: string | null; details: unknown } | null
  interaction: { type: string; value: string | null; content: string | null; occurred_at: string } | null
}
export interface BroadcastResultsSummary {
  audience_count: number
  accepted_count: number
  delivered_count: number
  read_count: number
  failed_count: number
  pending_count: number
  unconfirmed_count: number
  interacted_count: number
}
export interface BroadcastResults {
  results_available: boolean
  campaign_id?: number
  campaign?: BroadcastCampaign
  summary?: BroadcastResultsSummary
  /** Textos de los botones de respuesta rápida de la plantilla, para filtrar por botón tocado. */
  reply_buttons?: string[]
}

/** Filtros de la tabla de destinatarios. `interaction`: "any", "none" o "button:<texto del botón>". */
export interface BroadcastRecipientFilters {
  search?: string
  status?: string
  interaction?: string
}

export interface BroadcastPayload {
  name: string
  channel_id: number
  template_id: number
  components: unknown[]
  filters: BroadcastAudienceFilters
  reply_tags?: BroadcastReplyTag[]
  launch: "now" | "scheduled"
  scheduled_at?: string
  interval_seconds: 0 | 15 | 30 | 60 | 120
  /** Suma los contactos sin consentimiento registrado a la audiencia de marketing. */
  include_without_consent?: boolean
  /** Confirma explícitamente el riesgo de bloqueo de Meta al incluirlos (el wizard lo envía junto con include_without_consent). */
  acknowledge_consent_risk?: boolean
  /** Confirma envíos por encima del umbral de volumen (broadcasts.confirmation_threshold). */
  acknowledge_audience_size?: boolean
  /** Confirma envíos por encima del messaging limit de la cartera. */
  acknowledge_messaging_limit?: boolean
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(path, {
    ...options,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...options.headers,
    },
    cache: "no-store",
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al procesar la difusión")
  return payload as T
}

/** period: fecha de envío (o la programada si todavía no salió); Histórico = todas. */
export async function getBroadcasts(period?: ListPeriod | null): Promise<BroadcastCampaign[]> {
  const params = new URLSearchParams({ per_page: "100" })
  appendListPeriod(params, period)
  const payload = await request<{ data: BroadcastCampaign[] }>(`/api/broadcasts?${params.toString()}`)
  return payload.data
}

/**
 * Techo de Meta para envíos fuera de la ventana de atención en 24h.
 * Se comparte entre todos los números de la cartera, así que `limit` es un
 * máximo compartido y no un cupo exclusivo de este canal.
 * `known: false` significa que no se pudo leer, no que no haya límite.
 */
export interface BroadcastMessagingLimit {
  known: boolean
  tier: string | null
  limit: number | null
  unlimited: boolean
  exceeded: boolean
}

export interface BroadcastEstimate {
  audience_count: number
  /** Total de contactos del tenant con teléfono, sin aplicar filtros de audiencia. Sirve para explicar un audience_count chico ("196 de 3312"). */
  total_contacts_with_phone: number
  /** Contactos que cumplen los filtros con consentimiento de marketing registrado. */
  consented_count: number
  /** Contactos que cumplen los filtros SIN consentimiento: solo cuentan en audience_count si include_without_consent. */
  without_consent_count: number
  /** Cuántos de la audiencia no tienen conversación en el canal emisor: se les va a crear una al enviar. */
  contacts_without_conversation_count: number
  /** Contactos de EE.UU. descartados: Meta no entrega marketing a ese país. */
  excluded_us_count: number
  /** Contactos con el mismo teléfono normalizado descartados para no enviar dos veces. */
  excluded_duplicate_count: number
  filters_applied: {
    /** true si el filtro de etapa de pipeline está dejando fuera a los contactos sin conversación (pipeline_stage_id vive en Conversation). */
    pipeline_stage_restricts_to_existing_conversations: boolean
  }
  estimated_cost_usd: number
  /** Tarifa por mensaje que usó el back para la estimación (config broadcasts.cost_per_message_usd). */
  cost_per_message_usd: number
  capped: boolean
  messaging_limit: BroadcastMessagingLimit
}

export async function estimateBroadcast(payload: BroadcastPayload): Promise<BroadcastEstimate> {
  const result = await request<{ data: BroadcastEstimate }>("/api/broadcasts/estimate", {
    method: "POST",
    body: JSON.stringify(payload),
  })
  return result.data
}

/**
 * store() puede rechazar con 422 por motivos que requieren una confirmación
 * explícita del usuario (no un simple error): messaging limit o volumen.
 * Se distingue del Error genérico de throwApiError para que el wizard pueda
 * mostrar el detalle estructurado en vez de un toast.
 */
export class BroadcastConfirmationRequiredError extends Error {
  messagingLimit?: BroadcastMessagingLimit
  audienceCount?: number

  constructor(message: string, extra: { messaging_limit?: BroadcastMessagingLimit; audience_count?: number }) {
    super(message)
    this.name = "BroadcastConfirmationRequiredError"
    this.messagingLimit = extra.messaging_limit
    this.audienceCount = extra.audience_count
  }
}

export async function createBroadcast(payload: BroadcastPayload): Promise<BroadcastCampaign> {
  const response = await fetch("/api/broadcasts", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    cache: "no-store",
    body: JSON.stringify(payload),
  })
  const body = await response.json().catch(() => ({}))

  if (response.status === 422 && (body?.messaging_limit || typeof body?.audience_count === "number")) {
    throw new BroadcastConfirmationRequiredError(body.message ?? "Confirmá esta difusión antes de continuar", body)
  }

  if (!response.ok) throwApiError(response.status, body, "Error al procesar la difusión")

  return (body as { data: BroadcastCampaign }).data
}

export async function getBroadcastResults(id: number): Promise<BroadcastResults> {
  const result = await request<{ data: BroadcastResults }>(`/api/broadcasts/${id}/results`)
  return result.data
}

export async function getBroadcastRecipients(
  id: number,
  params: BroadcastRecipientFilters & { page?: number; sort_by?: string; sort_dir?: "asc" | "desc" } = {},
) {
  return request<{ data: BroadcastRecipientResult[]; meta: { current_page: number; last_page: number; total: number } }>(`/api/broadcasts/${id}/recipients?${toQuery(params)}`)
}

/** Contactos de todos los destinatarios que pasan los filtros, no sólo los de la página visible. */
export async function getBroadcastRecipientContactIds(id: number, filters: BroadcastRecipientFilters): Promise<number[]> {
  const result = await request<{ data: number[] }>(`/api/broadcasts/${id}/recipients/contact-ids?${toQuery(filters)}`)
  return result.data
}

function toQuery(params: object) {
  const query = new URLSearchParams()
  Object.entries(params).forEach(([key, value]) => value !== undefined && value !== "" && query.set(key, String(value)))
  return query
}

export async function getBroadcastRecipient(id: number, recipientId: number) {
  return request<{ data: BroadcastRecipientResult; history: Array<{ type: string; value: string | null; content: string | null; occurred_at: string }> }>(`/api/broadcasts/${id}/recipients/${recipientId}`)
}
