import type { Conversation, ConversationAd, ConversationView, TranslationLanguage } from "@/data/types";
import { throwApiError } from "./api-error";
import { appendListPeriod, type ListPeriod } from "@/lib/report-periods";

function mapConversation(c: any): Conversation {
  return {
    id: c.id,
    channelId: c.channel_id,
    contact: c.contact,
    last_message: c.last_message_preview || c.last_message || "",
    timestamp: c.last_message_at || c.updated_at || c.created_at || "",
    unread: Boolean(c.unread ?? ((c.unread_count && c.unread_count > 0) || c.manual_unread)),
    manual_unread: Boolean(c.manual_unread),
    leadScore: c.lead_score ?? undefined,
    pipeline_stage_id: c.pipeline_stage_id,
    opportunity_stage_ids: c.opportunity_stage_ids ?? [],
    assigneeId: c.assigned_to,
    archived: c.archived,
    aiAutoreplyEnabled: Boolean(c.ai_autoreply_enabled),
    contactLanguage: c.contact_language ?? undefined,
    channel: c.channel,
    last_message_at: c.last_message_at,
    created_at: c.created_at,
    unread_count: c.unread_count,
    messages: c.messages,
    tags: c.tags,
    matchedMessageSnippet: c.matched_message_snippet ?? undefined,
    humanHandoff: c.human_handoff ?? null,
    adReferral: c.ad_referral ?? null,
    adIds: c.ad_ids ?? [],
    awaitingReplySince: c.awaiting_reply_since ?? null,
    lastRepliedAt: c.last_replied_at ?? null,
  };
}

export async function acknowledgeHumanHandoff(conversationId: number) {
  const res = await fetch(`/api/conversations/${conversationId}/human-handoff/acknowledge`, {
    method: "POST", headers: { Accept: "application/json" },
  });
  const payload = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, payload, "No se pudo tomar la derivación");
  return payload.data;
}

async function fetchConversationsPage(params: URLSearchParams) {
  const query = params.toString();
  const response = await fetch(`/api/conversations${query ? `?${query}` : ""}`, {
    method: "GET",
    headers: {
      "Content-Type": "application/json",
    },
    cache: "no-store",
  });

  if (!response.ok) {
    const error = await response.json().catch(() => ({}));
    throwApiError(response.status, error, "Error al cargar conversaciones");
  }

  const json = await response.json();
  return {
    data: (json.data || []).map(mapConversation),
    currentPage: Number(json.meta?.current_page ?? params.get("page") ?? 1),
    lastPage: Number(json.meta?.last_page ?? 1),
  };
}

export type ConversationsCursorPage = {
  data: Conversation[];
  nextCursor: string | null;
  hasMore: boolean;
};

/**
 * Filtros de la bandeja que aplica el backend, así la lista y los conteos
 * cubren todos los chats y no sólo las páginas ya cargadas.
 */
export type ConversationListFilters = {
  tags?: string[];
  /** Ids de etapa o "none" (sin oportunidad con etapa). */
  stages?: string[];
  /** Ids de anuncio o "any". */
  ads?: string[];
  /** Ids de prioridad del cliente; elegir Baja incluye a los clientes sin prioridad. */
  priorities?: string[];
  /** Canales de la bandeja; sin valor, todos los que el usuario puede ver. */
  channelIds?: number[];
  groupsOnly?: boolean;
  /** Nombre o teléfono del contacto, grupo, canal o último mensaje. */
  term?: string;
  /** Selector de Períodos sobre el último mensaje (V5.28); Histórico = sin filtro. */
  period?: ListPeriod;
};

function setListFilters(params: URLSearchParams, filters: ConversationListFilters = {}) {
  if (filters.tags?.length) params.set("tags", filters.tags.join(","));
  if (filters.stages?.length) params.set("stages", filters.stages.join(","));
  if (filters.ads?.length) params.set("ads", filters.ads.join(","));
  if (filters.priorities?.length) params.set("priorities", filters.priorities.join(","));
  if (filters.channelIds?.length) params.set("channel_ids", filters.channelIds.join(","));
  if (filters.groupsOnly) params.set("groups_only", "1");
  if (filters.term) params.set("term", filters.term);
  appendListPeriod(params, filters.period);
}

/** Una página para la bandeja; no descarga todas las conversaciones del tenant. */
export async function getConversationsCursorPage(options: {
  cursor?: string | null;
  perPage?: number;
  /** Vista de la bandeja: sin ella vienen todos los chats, archivados incluidos. Prioritarios y Demorados dependen de la hora: sólo el backend las resuelve. */
  view?: ConversationView;
  /** Sólo las derivadas que todavía esperan a una persona. */
  awaitingHuman?: boolean;
  filters?: ConversationListFilters;
} = {}): Promise<ConversationsCursorPage> {
  const params = new URLSearchParams({
    per_page: String(options.perPage ?? 50),
    cursor_mode: "1",
  });
  // La primera página no debe enviar cursor vacío: Laravel intentaría
  // decodificarlo. cursor_mode selecciona CursorPaginator explícitamente.
  if (options.cursor) params.set("cursor", options.cursor);
  if (options.view) params.set("view", options.view);
  if (options.awaitingHuman) params.set("awaiting_human", "1");
  setListFilters(params, options.filters);

  const query = params.toString();
  const response = await fetch(`/api/conversations?${query}`, {
    method: "GET",
    headers: { "Content-Type": "application/json" },
    cache: "no-store",
  });
  if (!response.ok) {
    const error = await response.json().catch(() => ({}));
    throwApiError(response.status, error, "Error al cargar conversaciones");
  }

  const json = await response.json();
  return {
    data: (json.data || []).map(mapConversation),
    nextCursor: json.meta?.next_cursor ?? null,
    hasMore: Boolean(json.meta?.has_more),
  };
}

export type ConversationViewCounts = {
  inbox: number;
  unread: number;
  waiting: number;
  priority: number;
  delayed: number;
  archived: number;
};

/** Los números de la bandeja; cada grupo ignora su propio filtro (lo que mostraría elegir esa opción). */
export type ConversationCounts = {
  /** Por id de etapa, más "none": sin oportunidad con etapa. */
  stages: Map<string, number>;
  /** Por id de anuncio, más "any": vinieron de algún anuncio. */
  ads: Map<string, number>;
  views: ConversationViewCounts;
  /** Chats sin leer por id de canal, sin contar la selección de canales ni la vista. */
  channels: Map<number, number>;
};

/** Cuenta en el backend sobre todos los chats, no sobre las páginas cargadas. */
export async function getConversationCounts(options: {
  view: string;
  filters?: ConversationListFilters;
}, signal?: AbortSignal): Promise<ConversationCounts> {
  const params = new URLSearchParams({ view: options.view });
  setListFilters(params, options.filters);

  const response = await fetch(`/api/conversations/counts?${params.toString()}`, {
    headers: { Accept: "application/json" },
    cache: "no-store",
    signal,
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "Error al contar los chats");

  const data = payload.data ?? {};
  return {
    stages: new Map(Object.entries((data.stages ?? {}) as Record<string, number>)),
    ads: new Map(Object.entries((data.ads ?? {}) as Record<string, number>)),
    views: { inbox: 0, unread: 0, waiting: 0, priority: 0, delayed: 0, archived: 0, ...data.views },
    channels: new Map(Object.entries((data.channels ?? {}) as Record<string, number>).map(([id, count]) => [Number(id), count])),
  };
}

async function getAllConversations(params: URLSearchParams = new URLSearchParams()): Promise<Conversation[]> {
  const perPage = params.get("per_page") || "100";
  const firstPageParams = new URLSearchParams(params);

  firstPageParams.set("page", firstPageParams.get("page") || "1");
  firstPageParams.set("per_page", perPage);

  const firstPage = await fetchConversationsPage(firstPageParams);
  if (firstPage.lastPage <= firstPage.currentPage) return firstPage.data;

  const remainingPages = Array.from(
    { length: firstPage.lastPage - firstPage.currentPage },
    (_, index) => firstPage.currentPage + index + 1
  );

  const remaining = await Promise.all(
    remainingPages.map((page) => {
      const pageParams = new URLSearchParams(params);
      pageParams.set("page", String(page));
      pageParams.set("per_page", perPage);
      return fetchConversationsPage(pageParams);
    })
  );

  return [firstPage, ...remaining].flatMap((page) => page.data);
}

export async function getConversations(): Promise<Conversation[]> {
  return getAllConversations();
}

/**
 * Chats cuyo historial de mensajes contiene el texto, con los filtros de la
 * bandeja. Deja afuera los que ya encuentra la búsqueda de la lista (`term`).
 */
export async function searchConversationsByContent(
  query: string,
  options: { view: string; filters?: ConversationListFilters },
): Promise<Conversation[]> {
  const params = new URLSearchParams({ search: query, per_page: "50", view: options.view, exclude_term: query });
  setListFilters(params, { ...options.filters, term: undefined });
  const { data } = await fetchConversationsPage(params);
  return data;
}

export async function getConversationUnreadCount(): Promise<number> {
  const response = await fetch("/api/conversations?summary=unread_count", {
    method: "GET",
    headers: {
      "Content-Type": "application/json",
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar conversaciones no leídas");
  }

  return Number(payload.data?.unread_count ?? 0);
}

/** Anuncios de Meta por los que entraron los chats visibles, del más reciente al más viejo. */
export async function getConversationAds(): Promise<ConversationAd[]> {
  const response = await fetch("/api/conversations/ads", {
    headers: { Accept: "application/json" },
    cache: "no-store",
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "Error al cargar anuncios");
  return payload.data ?? [];
}

export async function markConversationAsRead(conversationId: number): Promise<number> {
  const response = await fetch(`/api/conversations/${conversationId}/read`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
    },
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al marcar conversación como leída");
  }

  return Number(payload.data?.marked ?? 0);
}

export async function markConversationAsUnread(conversationId: number): Promise<number> {
  const response = await fetch(`/api/conversations/${conversationId}/unread`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
    },
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al marcar conversación como no leída");
  }

  return Number(payload.data?.marked ?? 0);
}

export async function getUserConversations(userId: number) {
  const params = new URLSearchParams();
  params.set("user_id", String(userId));

  return getAllConversations(params);
}

/** La conversación no existe o el usuario no tiene acceso: reintentar no sirve. */
export class ConversationUnavailableError extends Error {}

export async function getConversationWithMessages(conversationId: number): Promise<Conversation> {
  const res = await fetch(`/api/conversations/${conversationId}`, {
    headers: {
      Accept: "application/json",
    },
  });

  const payload = await res.json().catch(() => ({}));
  if (res.status === 403 || res.status === 404) {
    throw new ConversationUnavailableError(payload?.message || "Conversación no disponible");
  }
  if (!res.ok) throwApiError(res.status, payload, "Error al cargar conversación");

  return mapConversation(payload.data);
}

export async function getConversationMessages(conversationId: number, page: number = 1) {
  const res = await fetch(`/api/conversations/${conversationId}/messages?page=${page}`, {
    headers: {
      Accept: "application/json",
    },
  });

  const payload = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, payload, "Error al cargar historial de mensajes");

  return payload;
}

/** `value` es el monto de la oportunidad que se crea al mover el chat (p. ej. a Ganado). */
export async function updateConversationStage(
  conversationId: number,
  stage: number | string,
  value?: number,
  sale?: { currency?: "ARS" | "USD"; title?: string },
) {
  const body = {
    pipeline_stage_id: Number(stage),
    ...(value !== undefined ? { value } : {}),
    ...(sale?.currency ? { currency: sale.currency } : {}),
    ...(sale?.title ? { title: sale.title } : {}),
  };

  const res = await fetch(`/api/conversations/${conversationId}/stage`, {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify(body),
  });

  if (!res.ok) {
    const errorData = await res.json().catch(() => ({}));
    throwApiError(res.status, errorData, "Error al actualizar etapa");
  }

  return await res.json();
}

export async function archiveConversation(conversationId: number, archived: boolean) {
  const res = await fetch(`/api/conversations/${conversationId}/archive`, {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify({ archived }),
  });

  if (!res.ok) {
    const errorData = await res.json().catch(() => ({}));
    throwApiError(res.status, errorData, "Error al archivar conversación");
  }

  const payload = await res.json();
  return payload.data as { id: number; archived: boolean; archived_at: string | null };
}

export async function setAiAutoreply(conversationId: number, enabled: boolean) {
  const res = await fetch(`/api/conversations/${conversationId}/ai-autoreply`, {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify({ enabled }),
  });

  if (!res.ok) {
    const errorData = await res.json().catch(() => ({}));
    throwApiError(res.status, errorData, "Error al actualizar la respuesta IA");
  }

  const payload = await res.json();
  return payload.data as { id: number; ai_autoreply_enabled: boolean };
}

export async function translateDraft(
  conversationId: number,
  content: string,
  targetLanguage: TranslationLanguage,
): Promise<{ translated_content: string; target_language: TranslationLanguage }> {
  const res = await fetch(`/api/conversations/${conversationId}/translate-draft`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify({ content, target_language: targetLanguage }),
  });

  const payload = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, payload, "No se pudo traducir el borrador");
  return payload.data;
}

export async function setConversationTranslationLanguage(
  conversationId: number,
  contactLanguage: TranslationLanguage,
): Promise<{ id: number; contact_language: TranslationLanguage }> {
  const res = await fetch(`/api/conversations/${conversationId}/translation-language`, {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify({ contact_language: contactLanguage }),
  });

  const payload = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, payload, "No se pudo guardar el idioma del contacto");
  return payload.data;
}

/**
 * Sobre qué chats corre una acción en lote: los tildados, o todos los que
 * coinciden con la vista y sus filtros menos los destildados. El segundo lo
 * resuelve el backend al ejecutar, así incluye chats que la lista no cargó.
 */
export type BulkConversationTarget =
  | { ids: number[] }
  | { matching: { view: ConversationView; filters: ConversationListFilters }; excludedIds: number[] };

export type ConversationBulkActionName =
  | "tags" | "assign" | "archive" | "ai-autoreply" | "delete" | "read" | "stage" | "broadcast";

/** Una acción sobre muchos chats que corre en segundo plano; su avance llega por el canal del usuario. */
export interface ConversationBulkOperation {
  id: number;
  tenant_id: number;
  action: ConversationBulkActionName;
  params: Record<string, unknown>;
  status: "queued" | "processing" | "completed" | "failed";
  total: number;
  processed: number;
  result: BulkConversationResult | null;
  error: string | null;
}

/** Lo que devuelve cualquier acción: éxitos (`updated`, `deleted` o `queued`), omitidos y datos propios. */
export interface BulkConversationResult {
  updated?: number;
  deleted?: number;
  queued?: number;
  failed: number;
  /** Asignar: parte de `failed`, chats de canales que la persona elegida no ve. */
  outside_channel_access?: number;
  /** Etapa: por qué no se movieron algunos. */
  failures?: Array<{ id: number; reason: string }>;
}

/** Hasta cierto tamaño la acción se aplica en el pedido; más chats quedan en cola. */
export type BulkConversationOutcome =
  | { kind: "done"; result: BulkConversationResult }
  | { kind: "queued"; operation: ConversationBulkOperation };

/** Al eliminar "todos los que coinciden" ya no son los que el usuario confirmó. */
export class BulkSelectionChangedError extends Error {
  constructor(public readonly count: number, message: string) {
    super(message);
    this.name = "BulkSelectionChangedError";
  }
}

function bulkTargetBody(target: BulkConversationTarget): Record<string, unknown> {
  if ("ids" in target) return { ids: target.ids };

  const params = new URLSearchParams({ view: target.matching.view });
  setListFilters(params, target.matching.filters);
  return { matching: Object.fromEntries(params), excluded_ids: target.excludedIds };
}

export async function runConversationBulkAction(
  action: ConversationBulkActionName,
  target: BulkConversationTarget,
  params: Record<string, unknown>,
): Promise<BulkConversationOutcome> {
  const response = await fetch(`/api/conversations/bulk-${action}`, {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify({ ...bulkTargetBody(target), ...params }),
  });

  const payload = await response.json().catch(() => ({}));
  if (response.status === 409 && typeof payload.count === "number") {
    throw new BulkSelectionChangedError(payload.count, payload.message ?? "");
  }
  if (!response.ok) throwApiError(response.status, payload, "Error al aplicar la acción en lote");

  return response.status === 202
    ? { kind: "queued", operation: payload.operation as ConversationBulkOperation }
    : { kind: "done", result: payload as BulkConversationResult };
}

export async function getConversationBulkOperation(id: number): Promise<ConversationBulkOperation> {
  const response = await fetch(`/api/conversations/bulk-operations/${id}`, {
    headers: { Accept: "application/json" },
    cache: "no-store",
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "Error al consultar la acción en lote");
  return payload.data as ConversationBulkOperation;
}

/** La acción en lote en curso del usuario, para seguir mostrando su avance tras recargar. */
export async function getActiveConversationBulkOperation(): Promise<ConversationBulkOperation | null> {
  const response = await fetch("/api/conversations/bulk-operations/active", {
    headers: { Accept: "application/json" },
    cache: "no-store",
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "Error al consultar la acción en lote");
  return (payload.data ?? null) as ConversationBulkOperation | null;
}

export async function assignConversationUser(conversationId: number, userId: number) {
  const res = await fetch(`/api/conversations/${conversationId}/users/add`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify({ user_id: userId }),
  });

  if (!res.ok) {
    const errorData = await res.json().catch(() => ({}));
    throwApiError(res.status, errorData, "Error al asignar usuario");
  }

  return await res.json();
}
