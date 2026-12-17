import {
  appendCustomFilterParams,
  customFiltersFromParams,
  isCustomFilterActive,
  isCustomFilterParam,
  type CustomFieldFilters,
} from "@/components/filters/customFieldFilters"

export type ContactsAudience = "all" | "clients"

/** La barra de filtros activos devuelve el foco al botón "Campos" al quitar el último chip. */
export const CONTACTS_CUSTOM_FILTER_TRIGGER_ID = "contacts-custom-filter-trigger"

export interface ContactFilters {
  search: string
  /** "all" = sin filtro de origen. */
  source: string
  tags: string[]
  /** Ids de etapa como string, más "none" para los contactos sin oportunidades. */
  stages: string[]
  audience: ContactsAudience
  custom: CustomFieldFilters
}

export const EMPTY_CONTACT_FILTERS: ContactFilters = {
  search: "",
  source: "all",
  tags: [],
  stages: [],
  audience: "all",
  custom: {},
}

export function hasActiveContactFilters(filters: ContactFilters): boolean {
  return (
    filters.search !== "" ||
    filters.source !== "all" ||
    filters.tags.length > 0 ||
    filters.stages.length > 0 ||
    filters.audience === "clients" ||
    Object.values(filters.custom).some(isCustomFilterActive)
  )
}

const FILTER_PARAM_NAMES: Record<string, true> = { search: true, source: true, tags: true, stages: true, billing: true }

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
  if (filters.source !== "all") params.set("source", filters.source)
  if (filters.tags.length > 0) params.set("tags", filters.tags.join(","))
  if (filters.stages.length > 0) params.set("stages", filters.stages.join(","))
  if (filters.audience === "clients") params.set("billing", "clients")
  appendCustomFilterParams(params, filters.custom)
  return params
}

export function contactFiltersFromParams(params: Pick<URLSearchParams, "get" | "forEach">): ContactFilters {
  return {
    search: params.get("search") ?? "",
    source: params.get("source") || "all",
    tags: (params.get("tags") ?? "").split(",").map((slug) => slug.trim()).filter(Boolean),
    stages: (params.get("stages") ?? "").split(",").map((key) => key.trim()).filter(Boolean),
    audience: params.get("billing") === "clients" ? "clients" : "all",
    custom: customFiltersFromParams(params),
  }
}
