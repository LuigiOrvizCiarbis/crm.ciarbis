import { throwApiError } from "./api-error";

export interface OpportunityPayload {
  contact_id: number
  pipeline_id?: number
  conversation_id?: number | null
  pipeline_stage_id?: number | null
  assigned_to?: number | null
  title?: string
  status?: "open" | "won" | "lost" | "archived"
  source_type?: "manual" | "conversation"
  value?: number | null
  /** Moneda del valor; sin ella el backend asume ARS. */
  currency?: "ARS" | "USD"
  /** Producto del catálogo; con texto libre va sólo product_name. */
  product_id?: number | null
  product_name?: string | null
  notes?: string | null
}

interface GetOpportunitiesOptions {
  contactId?: number
  conversationId?: number
  pipelineId?: number
  status?: "open" | "won" | "lost" | "archived"
}

export interface OpportunitySummary {
  total_opportunities: number
  pipeline_value: number
  weighted_value: number
  avg_value: number
  won_value: number
  won_count: number
}

export async function getOpportunities(options: GetOpportunitiesOptions = {}) {
  const params = new URLSearchParams({ per_page: "100" });

  if (options.contactId) {
    params.set("contact_id", String(options.contactId));
  }

  if (options.conversationId) params.set("conversation_id", String(options.conversationId))
  if (options.pipelineId) params.set("pipeline_id", String(options.pipelineId))

  if (options.status) {
    params.set("status", options.status);
  }

  const response = await fetch(`/api/opportunities?${params.toString()}`, {
    headers: {
      Accept: "application/json",
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar oportunidades");
  }

  return payload.data || [];
}

/** Filtros del encabezado del tablero, ya como parámetros de la API; "all" o vacío no filtra. */
export interface OpportunityBoardFilters {
  search: string
  /** Ids de canal separados por coma; vacío = todos los canales. */
  channel_ids: string
  /** Origen del contacto de la oportunidad, como en Contactos: tipos, canales y orígenes manuales. */
  origin_types: string
  origin_channels: string
  origins: string
  assignee: string
  currency: string
  /** Rango de cada moneda; con "Ambas" cada uno recorta sólo lo suyo. */
  value_min_ars: string
  value_max_ars: string
  value_min_usd: string
  value_max_usd: string
  period: string
  date_from: string
  date_to: string
}

/** Mínimo, máximo, promedio y cuartiles (p25, p50, p75) reales del valor en el embudo, por moneda. */
export type OpportunityValueBounds = Record<
  "ARS" | "USD",
  { min: number; max: number; count: number; avg?: number; quantiles?: number[] }
>

export interface OpportunityBoardColumn<T> {
  /** 0 = "Sin asignar": sin etapa de este embudo. */
  stage_id: number
  total: number
  value_sum: number
  /** Suma por moneda: AR$ y US$ no se suman entre sí. */
  value_by_currency?: Partial<Record<"ARS" | "USD", number>>
  won_count: number
  opportunities: T[]
}

export interface OpportunityBoard<T> {
  columns: OpportunityBoardColumn<T>[]
  summary: {
    total: number
    value_sum: number
    value_by_currency?: Partial<Record<"ARS" | "USD", number>>
    /** Promedio por moneda, sólo entre las oportunidades con monto. */
    value_avg_by_currency?: Partial<Record<"ARS" | "USD", number>>
  }
  value_bounds?: OpportunityValueBounds
}

function boardParams(pipelineId: number, filters: OpportunityBoardFilters): URLSearchParams {
  const params = new URLSearchParams({ pipeline_id: String(pipelineId) })
  Object.entries(filters).forEach(([key, value]) => {
    const trimmed = value.trim()
    if (trimmed && trimmed !== "all") params.set(key, trimmed)
  })
  return params
}

async function fetchBoard<R>(path: string, params: URLSearchParams, signal?: AbortSignal): Promise<R> {
  const response = await fetch(`/api/opportunities/${path}?${params.toString()}`, {
    headers: { Accept: "application/json" },
    cache: "no-store",
    signal,
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al cargar el embudo")
  return payload.data
}

/** Totales reales de cada columna (contados en la base) y sus primeras tarjetas. */
export function getOpportunityBoard<T>(pipelineId: number, filters: OpportunityBoardFilters, signal?: AbortSignal) {
  return fetchBoard<OpportunityBoard<T>>("board", boardParams(pipelineId, filters), signal)
}

/** Las tarjetas siguientes de una columna, a partir de las `offset` ya cargadas. */
export function getOpportunityBoardColumn<T>(pipelineId: number, stageId: number, offset: number, filters: OpportunityBoardFilters) {
  const params = boardParams(pipelineId, filters)
  params.set("stage_id", String(stageId))
  params.set("offset", String(offset))
  return fetchBoard<T[]>("board/column", params)
}

export async function createOpportunity(body: OpportunityPayload) {
  const response = await fetch("/api/opportunities", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al crear oportunidad");
  }

  return payload.data;
}

export async function getOpportunitySummary(pipelineId?: number): Promise<OpportunitySummary> {
  const query = pipelineId ? `?pipeline_id=${pipelineId}` : ""
  const response = await fetch(`/api/opportunities/summary${query}`, {
    headers: {
      Accept: "application/json",
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar resumen del embudo");
  }

  return payload as OpportunitySummary;
}

/** `value` viaja en el mismo guardado: al ganar, la venta que se informa a Meta ya lo lleva. */
/** `title`: qué compra, cargado en el diálogo de monto; vacío deja el que tenía. */
export async function updateOpportunityStage(opportunityId: number, stageId: number, pipelineId?: number, value?: number, currency?: "ARS" | "USD", title?: string) {
  const response = await fetch(`/api/opportunities/${opportunityId}/stage`, {
    method: "PATCH",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify({
      pipeline_stage_id: stageId,
      ...(pipelineId ? { pipeline_id: pipelineId } : {}),
      ...(value !== undefined ? { value } : {}),
      ...(currency ? { currency } : {}),
      ...(title ? { title } : {}),
    }),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al actualizar etapa");
  }

  return payload.data;
}

/** Producto y precio de la oportunidad (PUT parcial: sólo lo que se manda cambia). */
export async function updateOpportunityProduct(
  opportunityId: number,
  body: { product_id: number | null; product_name: string | null; value: number | null; currency?: "ARS" | "USD" },
) {
  const response = await fetch(`/api/opportunities/${opportunityId}`, {
    method: "PUT",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify(body),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al guardar producto y precio")
  return payload.data as { id: number; product_id: number | null; product_name: string | null; value: number | string | null; currency?: "ARS" | "USD" }
}

export async function deleteOpportunity(opportunityId: number): Promise<void> {
  const response = await fetch(`/api/opportunities/${opportunityId}`, {
    method: "DELETE",
    headers: { Accept: "application/json" },
  });

  if (!response.ok) {
    throwApiError(response.status, await response.json().catch(() => ({})), "Error al eliminar la oportunidad");
  }
}

/** Valor estimado y su moneda (PUT parcial). */
export async function updateOpportunityValue(opportunityId: number, body: { value: number | null; currency: "ARS" | "USD"; title?: string }) {
  const response = await fetch(`/api/opportunities/${opportunityId}`, {
    method: "PUT",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify(body),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al guardar el valor")
  return payload.data as { id: number; value: number | string | null; currency: "ARS" | "USD"; title?: string }
}
