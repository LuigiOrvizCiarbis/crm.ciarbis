import type { AdReferral } from "@/data/types";
import { applyInBatches, type BulkProgress } from "@/lib/bulk-batches";
import { workspaceHeaders } from "./auth-token";
import { throwApiError } from "./api-error";
import type { BulkStageRequest, BulkStageResponse } from "./pipeline";
import type { Tag } from "./tags";

export interface ContactsSummary {
  total_contacts: number
  new_this_month: number
  active_leads: number
  qualified: number
  customers: number
  new_customers_this_month: number
  /** customers / (lead + customer); los "other" no cuentan. */
  conversion_rate: number
  // Cobranzas: el backend emite estas tres claves SOLO si el tenant tiene el
  // módulo habilitado (billing_configs.enabled). Su ausencia es la señal de
  // "módulo apagado" — por eso son opcionales y no números en 0, que se
  // confundirían con "todo al día".
  billing_al_dia?: number
  billing_por_vencer?: number
  billing_vencido?: number
}

export interface ContactUpdate {
  name?: string
  phone?: string | null
  email?: string | null
  source?: string
  /** Origen: un canal o un origen manual; elegir uno borra el otro. */
  origin_channel_id?: number | null
  contact_origin_id?: number | null
  custom_data?: Record<string, unknown>
  contact_type?: ContactType
  /** YYYY-MM-DD; sólo tiene sentido con `contact_type` customer. */
  customer_since?: string | null
}

export const CONTACT_TYPES = ["lead", "customer", "other"] as const;
export type ContactType = (typeof CONTACT_TYPES)[number];
export type ContactTypeSetBy = "system" | "manual" | "plan";

export function isContactType(value: unknown): value is ContactType {
  return typeof value === "string" && (CONTACT_TYPES as readonly string[]).includes(value);
}

export interface ContactPipelineStage {
  id: number
  name: string
}

export interface ContactAssignedUser {
  id: number
  name: string
  email: string | null
}

export interface ContactOpportunityStage {
  id: number
  name: string
  color: string
  outcome: "won" | "lost" | null
}

/** Oportunidad no archivada del contacto, tal como la resume GET /api/contacts. */
export interface ContactOpportunity {
  id: number
  title: string
  pipeline_id: number
  pipeline_name: string
  conversation_id: number | null
  status: "open" | "won" | "lost"
  value: number | string | null
  currency?: "ARS" | "USD" | null
  product_id?: number | null
  product_name?: string | null
  /** Cuándo entró a la etapa actual; null si nunca se movió. */
  stage_set_at?: string | null
  created_at: string
  updated_at: string
  pipeline_stage: ContactOpportunityStage | null
}

/** `manual` la subió un agente; el resto la trajo el canal y se refresca sola. */
export type ContactAvatarSource = "manual" | "facebook" | "instagram"

export interface ContactAvatar {
  avatar_url: string | null
  avatar_source: ContactAvatarSource | null
}

export interface Contact {
  id: number
  name: string
  email: string | null
  phone: string | null
  source: string
  contact_type: ContactType
  contact_type_set_by: ContactTypeSetBy | null
  /** YYYY-MM-DD; null si no es cliente o no se sabe desde cuándo. */
  customer_since: string | null
  /** Absoluta; null cuando no hay foto (WhatsApp sólo admite foto manual). */
  avatar_url: string | null
  avatar_source: ContactAvatarSource | null
  custom_data: Record<string, unknown>
  created_at: string
  updated_at: string
  tags?: Tag[]
  pipeline_stage?: ContactPipelineStage | null
  /** Ordenadas de la movida más recientemente a la más vieja. */
  opportunities?: ContactOpportunity[]
  assigned_user?: ContactAssignedUser | null
  ad_referrals?: AdReferral[]
  /** ISO; null/ausente si no está bloqueado. */
  blocked_at?: string | null
  /** Prioridad del cliente (null o ausente: la más baja). */
  priority_id?: number | null
  /** Puntaje del lead del chat más reciente (0-100). */
  lead_score?: number | null
  conversations?: { id: number; last_message_at: string | null; last_message_content: string | null }[]
}

export interface GetContactsParams {
  search?: string
  source?: string
  tags?: string
  contact_types?: ContactType[]
  custom?: Record<string, string>
  per_page?: number
}

export async function getContacts(params: GetContactsParams = {}): Promise<Contact[]> {
  const query = new URLSearchParams();
  query.set("per_page", String(params.per_page ?? 100));
  if (params.search) query.set("search", params.search);
  if (params.source) query.set("source", params.source);
  if (params.tags) query.set("tags", params.tags);
  if (params.contact_types?.length) query.set("contact_types", params.contact_types.join(","));
  if (params.custom) {
    for (const [key, value] of Object.entries(params.custom)) {
      if (value !== undefined && value !== "") query.set(`custom[${key}]`, value);
    }
  }

  const response = await fetch(`/api/contacts?${query.toString()}`, {
    headers: {
      Accept: "application/json",
      ...workspaceHeaders(),
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar contactos");
  }

  return (payload.data ?? payload) as Contact[];
}

/**
 * Contactos por etapa con los demás filtros aplicados (sin el de etapas), para
 * que cada número diga cuántos quedarían al tildarla. La clave `none` cuenta
 * los que no tienen oportunidades.
 */
export async function getContactStageCounts(filterParams: URLSearchParams, signal?: AbortSignal): Promise<Map<string, number>> {
  const query = new URLSearchParams(filterParams)
  query.delete("stages")
  const response = await fetch(`/api/contacts/stage-counts?${query.toString()}`, {
    headers: { Accept: "application/json", ...workspaceHeaders() },
    cache: "no-store",
    signal,
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al contar contactos por etapa")
  }

  return new Map(Object.entries((payload.data ?? {}) as Record<string, number>))
}

export async function getContact(contactId: number): Promise<Contact> {
  const response = await fetch(`/api/contacts/${contactId}`, {
    headers: {
      Accept: "application/json",
      ...workspaceHeaders(),
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar contacto");
  }

  return (payload.data ?? payload) as Contact;
}

export async function getContactsSummary(): Promise<ContactsSummary> {
  const response = await fetch("/api/contacts/summary", {
    headers: {
      Accept: "application/json",
      ...workspaceHeaders(),
    },
    cache: "no-store",
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cargar resumen de contactos");
  }

  return payload as ContactsSummary;
}

export async function updateContact(contactId: number, updates: ContactUpdate): Promise<Contact> {
  const response = await fetch(`/api/contacts/${contactId}`, {
    method: "PUT",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
    },
    body: JSON.stringify(updates),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al actualizar contacto");
  }

  return (payload.data ?? payload) as Contact;
}

/** Borra el contacto (con sus chats). Sólo desde el perfil, con doble confirmación. */
export async function deleteContact(contactId: number): Promise<void> {
  const response = await fetch(`/api/contacts/${contactId}`, {
    method: "DELETE",
    headers: { Accept: "application/json", ...workspaceHeaders() },
  });
  if (!response.ok) {
    throwApiError(response.status, await response.json().catch(() => ({})), "Error al eliminar contacto");
  }
}

export async function uploadContactAvatar(contactId: number, file: File): Promise<ContactAvatar> {
  const formData = new FormData();
  formData.append("avatar", file);

  const response = await fetch(`/api/contacts/${contactId}/avatar`, {
    method: "POST",
    // Sin Content-Type: el browser pone el boundary del multipart.
    headers: { Accept: "application/json", ...workspaceHeaders() },
    body: formData,
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "No se pudo subir la foto");
  }

  return payload.data as ContactAvatar;
}

/** Quita la foto manual; si el canal tiene una, vuelve a mostrarse esa. */
export async function deleteContactAvatar(contactId: number): Promise<ContactAvatar> {
  const response = await fetch(`/api/contacts/${contactId}/avatar`, {
    method: "DELETE",
    headers: { Accept: "application/json", ...workspaceHeaders() },
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "No se pudo quitar la foto");
  }

  return payload.data as ContactAvatar;
}

export type BulkTagAction = "add" | "remove" | "replace";

export interface BulkTagsRequest {
  ids: number[];
  action: BulkTagAction;
  tag_ids: number[];
}

export interface BulkTagsResponse {
  updated: number;
  failed: number;
  action: BulkTagAction;
}

export interface BulkFieldsRequest {
  ids: number[];
  updates: ContactUpdate;
}

export interface BulkFieldsResponse {
  updated: number;
  failed: number;
  failures: Array<{ id: number; reason: string }>;
}

export async function bulkUpdateContactFields(req: BulkFieldsRequest): Promise<BulkFieldsResponse> {
  const response = await fetch("/api/contacts/bulk-fields", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
    },
    body: JSON.stringify(req),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al actualizar contactos en lote");
  }

  return payload as BulkFieldsResponse;
}

export interface BulkTypeRequest {
  ids: number[];
  contact_type: ContactType;
  customer_since?: string | null;
}

export interface BulkTypeResponse {
  updated: number;
  failed: number;
  failures: Array<{ id: number; reason: string }>;
}

async function postBulkType(req: BulkTypeRequest): Promise<BulkTypeResponse> {
  const response = await fetch("/api/contacts/bulk-type", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
    },
    body: JSON.stringify(req),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cambiar el tipo de contacto en lote");
  }

  return payload as BulkTypeResponse;
}

/** Parte `ids` en tramos de 500 (tope del endpoint) y suma los resultados. */
export function bulkUpdateContactType(req: BulkTypeRequest, onProgress?: BulkProgress): Promise<BulkTypeResponse> {
  return applyInBatches(req.ids, (batch) => postBulkType({ ...req, ids: batch }), onProgress);
}

export async function bulkUpdateContactStage(req: BulkStageRequest): Promise<BulkStageResponse> {
  const response = await fetch("/api/contacts/bulk-stage", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
    },
    body: JSON.stringify(req),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al cambiar la etapa en lote");
  }

  return payload as BulkStageResponse;
}

export async function bulkUpdateContactTags(req: BulkTagsRequest): Promise<BulkTagsResponse> {
  const response = await fetch("/api/contacts/bulk-tags", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
    },
    body: JSON.stringify(req),
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al actualizar etiquetas en lote");
  }

  return payload as BulkTagsResponse;
}

export interface ContactBlockResult {
  contact: Contact
  /** Avisos listos para mostrar (p. ej. WhatsApp no pudo bloquear). */
  warnings: string[]
}

async function setContactBlocked(contactId: number, blocked: boolean): Promise<ContactBlockResult> {
  const response = await fetch(`/api/contacts/${contactId}/block`, {
    method: blocked ? "POST" : "DELETE",
    headers: { Accept: "application/json", ...workspaceHeaders() },
  });

  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throwApiError(response.status, payload, blocked ? "No se pudo bloquear el contacto" : "No se pudo desbloquear el contacto");
  }

  return {
    contact: payload.data as Contact,
    warnings: Array.isArray(payload.warnings) ? (payload.warnings as string[]) : [],
  };
}

export function blockContact(contactId: number): Promise<ContactBlockResult> {
  return setContactBlocked(contactId, true);
}

export function unblockContact(contactId: number): Promise<ContactBlockResult> {
  return setContactBlocked(contactId, false);
}

export interface ContactLocateResult {
  page: number
  position: number
  /** false: no hay ninguno con esa letra o fecha; `page` es donde estaría. */
  exact: boolean
  total: number
}

/**
 * "Saltar a" de Contactos: con los mismos filtros, orden y tamaño de página del
 * listado (`criteria`), en qué página cae el primer contacto con esa letra o fecha.
 */
export async function locateContact(criteria: string, target: { letter: string } | { date: string }): Promise<ContactLocateResult> {
  const params = new URLSearchParams(criteria)
  if ("letter" in target) params.set("letter", target.letter)
  else params.set("date", target.date)
  const response = await fetch(`/api/contacts/locate?${params.toString()}`, {
    headers: { Accept: "application/json", ...workspaceHeaders() },
    cache: "no-store",
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "No se pudo calcular la página")
  return payload.data as ContactLocateResult
}
