import {
  appendCustomFilterParams,
  customFiltersFromParams,
  isCustomFilterActive,
  isCustomFilterParam,
  type CustomFieldFilters,
} from "@/components/filters/customFieldFilters"
import { SCOPE_CHANNEL_TYPES, type ChannelScope, type ScopeChannelType } from "@/lib/chats/channel-scope"
import { isContactType, type ContactType } from "@/lib/api/contacts"
import { appendListPeriod, HISTORIC_PERIOD, isListPeriodActive, listPeriodFromParams, type ListPeriod } from "@/lib/report-periods"

export type ContactsAudience = "all" | "clients"

/** Sobre qué fecha corre el filtro de Períodos: alta del contacto o su último mensaje. */
export type ContactDateBasis = "alta" | "mensaje"

/** La barra de filtros activos devuelve el foco al botón "Campos" al quitar el último chip. */
export const CONTACTS_CUSTOM_FILTER_TRIGGER_ID = "contacts-custom-filter-trigger"

export interface ContactFilters {
  search: string
  /**
   * Origen por canal, con el mismo selector que Chats y Embudo: null = sin
   * filtro de canal; tipos enteros (también los canales que se conecten
   * después) y canales sueltos.
   */
  originScope: ChannelScope
  /** Orígenes manuales (Manual, Referido, Calle, Evento…). Se suman a los canales. */
  origins: number[]
  tags: string[]
  /** Ids de etapa como string, más "none" para los contactos sin oportunidades. */
  stages: string[]
  /** Vacío = todos los tipos. */
  contactTypes: ContactType[]
  audience: ContactsAudience
  custom: CustomFieldFilters
  /** Selector estándar de Períodos (V5.28); Histórico = sin filtro. */
  period: ListPeriod
  dateBasis: ContactDateBasis
}

export const EMPTY_CONTACT_FILTERS: ContactFilters = {
  search: "",
  originScope: null,
  origins: [],
  tags: [],
  stages: [],
  contactTypes: [],
  audience: "all",
  custom: {},
  period: HISTORIC_PERIOD,
  dateBasis: "alta",
}

export function hasOriginFilter(filters: Pick<ContactFilters, "originScope" | "origins">): boolean {
  return filters.originScope !== null || filters.origins.length > 0
}

export function hasActiveContactFilters(filters: ContactFilters): boolean {
  return (
    filters.search !== "" ||
    hasOriginFilter(filters) ||
    filters.tags.length > 0 ||
    filters.stages.length > 0 ||
    filters.contactTypes.length > 0 ||
    filters.audience === "clients" ||
    Object.values(filters.custom).some(isCustomFilterActive) ||
    isListPeriodActive(filters.period)
  )
}

const FILTER_PARAM_NAMES: Record<string, true> = {
  search: true,
  source: true,
  origin_types: true,
  origin_channels: true,
  origins: true,
  tags: true,
  stages: true,
  contact_types: true,
  billing: true,
  periodo: true,
  desde: true,
  hasta: true,
  fecha: true,
}

/** True para los parámetros que maneja este módulo; el resto de la URL se respeta. */
export function isContactFilterParam(name: string): boolean {
  return FILTER_PARAM_NAMES[name] === true || isCustomFilterParam(name)
}

/**
 * Serializa con las mismas keys que GET /api/contacts, así la URL de la
 * página y el fetch del listado comparten un solo formato.
 */
export function contactFiltersToParams(filters: ContactFilters): URLSearchParams {
  const params = new URLSearchParams()
  if (filters.search) params.set("search", filters.search)
  if (filters.originScope !== null && filters.originScope.types.length > 0) params.set("origin_types", filters.originScope.types.join(","))
  if (filters.originScope !== null && filters.originScope.channel_ids.length > 0) params.set("origin_channels", filters.originScope.channel_ids.join(","))
  if (filters.origins.length > 0) params.set("origins", filters.origins.join(","))
  if (filters.tags.length > 0) params.set("tags", filters.tags.join(","))
  if (filters.stages.length > 0) params.set("stages", filters.stages.join(","))
  if (filters.contactTypes.length > 0) params.set("contact_types", filters.contactTypes.join(","))
  if (filters.audience === "clients") params.set("billing", "clients")
  appendCustomFilterParams(params, filters.custom)
  appendListPeriod(params, filters.period)
  // La base sólo importa con un período elegido; "alta" es la de siempre.
  if (isListPeriodActive(filters.period) && filters.dateBasis === "mensaje") params.set("fecha", "mensaje")
  return params
}

const ids = (value: string | null): number[] =>
  (value ?? "").split(",").map((item) => Number(item.trim())).filter((item) => Number.isInteger(item) && item > 0)

export function contactFiltersFromParams(params: Pick<URLSearchParams, "get" | "forEach">): ContactFilters {
  const types = (params.get("origin_types") ?? "").split(",").map((type) => type.trim())
    .filter((type): type is ScopeChannelType => (SCOPE_CHANNEL_TYPES as readonly string[]).includes(type))
  // Links viejos con ?source=whatsapp: pasan a "todos los WhatsApp".
  const legacySource = params.get("source")
  if (legacySource && (SCOPE_CHANNEL_TYPES as readonly string[]).includes(legacySource) && !types.includes(legacySource as ScopeChannelType)) {
    types.push(legacySource as ScopeChannelType)
  }
  const channelIds = ids(params.get("origin_channels"))

  return {
    search: params.get("search") ?? "",
    originScope: types.length > 0 || channelIds.length > 0 ? { types, channel_ids: channelIds } : null,
    origins: ids(params.get("origins")),
    tags: (params.get("tags") ?? "").split(",").map((slug) => slug.trim()).filter(Boolean),
    stages: (params.get("stages") ?? "").split(",").map((key) => key.trim()).filter(Boolean),
    contactTypes: (params.get("contact_types") ?? "").split(",").map((type) => type.trim()).filter(isContactType),
    audience: params.get("billing") === "clients" ? "clients" : "all",
    custom: customFiltersFromParams(params),
    period: listPeriodFromParams(params),
    dateBasis: params.get("fecha") === "mensaje" ? "mensaje" : "alta",
  }
}
