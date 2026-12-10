import { throwApiError } from "./api-error"

/** Por qué la IA dejó una sugerencia en vez de mover el lead. */
export type SuggestReason =
  | "locked"
  | "no_criteria"
  | "mode_suggest"
  | "backfill"
  | "human_owned"
  | "multiple_opportunities"
  | "unverified_evidence"
  | "needs_high_confidence"
  | "recent_ai_move"

export type QualifierMode = "suggest" | "auto"

/** Sugerencia pendiente de la IA sobre una oportunidad. */
export interface AiSuggestion {
  id: number
  opportunity_id: number
  to_stage_id: number
  /** `outcome`: aceptar hacia una etapa Ganado pide el monto de la venta. */
  to_stage: { id: number; name: string; outcome: "won" | "lost" | null } | null
  reason: string
  evidence: string | null
  evidence_source: "contact" | "seller" | "fact" | "none" | null
  confidence: "low" | "medium" | "high"
  suggest_reason: SuggestReason | null
  created_at: string | null
}

/** Una sugerencia de la cola de revisión, con el lead al que pertenece. */
export interface ReviewQueueItem extends AiSuggestion {
  opportunity: {
    id: number
    title: string
    value: number | string | null
    status: "open" | "won" | "lost" | "archived"
    conversation_id: number | null
    pipeline_id: number
    pipeline_stage_id: number | null
    contact: { id: number; name: string; avatar_url?: string | null } | null
    pipeline_stage: { id: number; name: string; color: string | null } | null
  }
}

/** Cómo quedó la oportunidad después de aceptar o rechazar. */
export interface SuggestionResolution {
  opportunity_id: number
  pipeline_stage_id: number | null
  status: "open" | "won" | "lost" | "archived"
  value: number | string | null
  suggestion_status: "accepted" | "rejected"
}

export interface QualifierStats {
  available: boolean
  has_ai_config: boolean
  mode: QualifierMode | null
  auto_validated: boolean
  reviewed: number
  accepted: number
  rejected: number
  pending: number
  auto_moves: number
  corrected: number
  /** 0..1; null sin revisiones. */
  accept_rate: number | null
  auto_min_reviewed: number
  auto_min_accept_rate: number
  ready_for_auto: boolean
}

export interface BackfillEstimate {
  opportunities: number
  contacts: number
  estimated_cost_usd: number | null
  model: string | null
  running_until: string | null
}

/** Error del backend con su código de negocio (p. ej. `suggestion_not_pending`). */
export class QualifierApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null,
    readonly retryAfter: number | null,
    readonly runningUntil: string | null,
  ) {
    super(message)
  }
}

/** El event `lead-qualification.updated` del canal del workspace. */
export interface LeadQualificationEvent {
  opportunity_id: number
  pipeline_id: number
  pipeline_stage_id: number | null
  conversation_id: number | null
  status: "open" | "won" | "lost" | "archived"
  stage_set_by: "user" | "ai" | "ai_accepted" | "system" | null
  pending_ai_suggestion: AiSuggestion | null
}

async function request<T>(url: string, init: RequestInit, fallback: string): Promise<T> {
  const response = await fetch(url, { ...init, headers: { "Content-Type": "application/json", Accept: "application/json" }, cache: "no-store" })
  const payload = await response.json().catch(() => ({}))
  if (response.ok) return payload.data as T

  // Los conflictos de negocio llevan un código que la pantalla resuelve; el resto va al manejo común.
  if (typeof payload?.code === "string") {
    throw new QualifierApiError(payload.message ?? fallback, response.status, payload.code, payload.retry_after ?? null, payload.running_until ?? null)
  }
  throwApiError(response.status, payload, fallback)
}

export function getQualifierStats(pipelineId: number): Promise<QualifierStats> {
  return request(`/api/pipelines/${pipelineId}/ai-qualifier/stats`, {}, "No se pudo cargar el acierto de la IA")
}

export function getBackfillEstimate(pipelineId: number): Promise<BackfillEstimate> {
  return request(`/api/pipelines/${pipelineId}/ai-qualifier/backfill`, {}, "No se pudo estimar el análisis inicial")
}

export function startBackfill(pipelineId: number): Promise<{ queued_contacts: number }> {
  return request(`/api/pipelines/${pipelineId}/ai-qualifier/backfill`, { method: "POST" }, "No se pudo iniciar el análisis")
}

/** Borrador del contexto del negocio (prompt del asistente, web, catálogo). No lo guarda. */
export async function draftQualifierContext(pipelineId: number): Promise<string> {
  const data = await request<{ context: string }>(`/api/pipelines/${pipelineId}/ai-qualifier/context-draft`, { method: "POST" }, "No se pudo generar el contexto")
  return data.context
}

/** Borrador del criterio de una etapa, mirando el resto del embudo. No lo guarda. */
export async function draftStageCriteria(stageId: number): Promise<string> {
  const data = await request<{ criteria: string }>(`/api/pipeline-stages/${stageId}/ai-criteria-draft`, { method: "POST" }, "No se pudo sugerir el criterio")
  return data.criteria
}

/** `saleValue`: el monto pedido al aceptar hacia Ganado; el backend lo guarda sólo si la oportunidad no tenía. */
export function acceptSuggestion(suggestionId: number, saleValue?: number): Promise<SuggestionResolution> {
  return request(
    `/api/lead-qualifications/${suggestionId}/accept`,
    { method: "POST", body: JSON.stringify(saleValue !== undefined ? { sale_value: saleValue } : {}) },
    "No se pudo aceptar la sugerencia",
  )
}

export function rejectSuggestion(suggestionId: number): Promise<SuggestionResolution> {
  return request(`/api/lead-qualifications/${suggestionId}/reject`, { method: "POST" }, "No se pudo rechazar la sugerencia")
}

export async function getPendingSuggestions(pipelineId: number, perPage?: number): Promise<{ items: ReviewQueueItem[]; total: number }> {
  const params = new URLSearchParams({ pipeline_id: String(pipelineId) })
  if (perPage) params.set("per_page", String(perPage))
  const response = await fetch(`/api/lead-qualifications?${params}`, { headers: { Accept: "application/json" }, cache: "no-store" })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "No se pudieron cargar las sugerencias")
  return { items: payload.data ?? [], total: payload.meta?.total ?? 0 }
}
