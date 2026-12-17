import type { ContactFieldOptions, ContactFieldType } from "@/lib/api/contact-fields"

/**
 * Lo que un filtro necesita saber de un campo. Los campos custom de contactos y
 * de productos tienen esta forma; una columna nativa (el precio del catálogo)
 * puede presentarse igual para compartir menú, editor, chips y URL.
 */
export interface FilterableField {
  key: string
  label: string
  type: ContactFieldType
  options: ContactFieldOptions | null
  /**
   * Montos en más de una moneda dentro de la misma columna: el rango exige
   * elegir una, porque comparar ARS y USD juntos no significa nada.
   */
  rangeCurrencies?: string[]
}

/** Un filtro por campo; el operador de valor lo decide el tipo (ver filterKindForField). */
export type CustomFieldFilter =
  | { kind: "any"; values: string[] }
  | { kind: "contains"; text: string }
  | { kind: "boolean"; value: boolean }
  | { kind: "range"; from?: string; to?: string; currency?: string }
  /** Sin dato: el campo está vacío. Vale para cualquier tipo. */
  | { kind: "empty" }

export type CustomFieldFilterKind = CustomFieldFilter["kind"]
export type ValueFilterKind = Exclude<CustomFieldFilterKind, "empty">

export type CustomFieldFilters = Record<string, CustomFieldFilter>

const KIND_BY_TYPE: Partial<Record<ContactFieldType, ValueFilterKind>> = {
  select: "any",
  multi_select: "any",
  boolean: "boolean",
  text: "contains",
  email: "contains",
  url: "contains",
  phone: "contains",
  date: "range",
  number: "range",
  currency: "range",
}

/** Archivo y Repeater no tienen un valor comparable, pero sí se puede pedir que falten. */
const EMPTY_ONLY_TYPES: Partial<Record<ContactFieldType, true>> = { file: true, repeater: true }

/** El operador de valor del campo, o null si solo admite "sin dato" (o nada). */
export function filterKindForField(field: FilterableField): ValueFilterKind | null {
  const kind = KIND_BY_TYPE[field.type] ?? null
  if (kind === "any" && !field.options?.choices?.length) return null
  return kind
}

export function isFilterableField(field: FilterableField): boolean {
  return filterKindForField(field) !== null || EMPTY_ONLY_TYPES[field.type] === true
}

export function isCustomFilterActive(filter: CustomFieldFilter): boolean {
  switch (filter.kind) {
    case "any":
      return filter.values.length > 0
    case "contains":
      return filter.text.trim() !== ""
    case "boolean":
    case "empty":
      return true
    case "range":
      return Boolean(filter.from || filter.to)
  }
}

export function withCustomFilter(
  filters: CustomFieldFilters,
  key: string,
  filter: CustomFieldFilter | undefined,
): CustomFieldFilters {
  const next = { ...filters }
  if (filter && isCustomFilterActive(filter)) next[key] = filter
  else delete next[key]
  return next
}

function fitsField(filter: CustomFieldFilter, field: FilterableField): boolean {
  if (filter.kind === "empty") return isFilterableField(field)
  if (filterKindForField(field) !== filter.kind) return false
  if (filter.kind !== "range") return true
  const currencies = field.rangeCurrencies ?? []
  return currencies.length > 0
    ? filter.currency !== undefined && currencies.includes(filter.currency)
    : filter.currency === undefined
}

/**
 * Descarta los filtros de campos que ya no existen, que cambiaron de tipo o
 * cuyo rango ya no encaja: una URL vieja o compartida no debe dejar un chip
 * que el backend ignora.
 */
export function pruneCustomFilters(filters: CustomFieldFilters, fields: FilterableField[]): CustomFieldFilters {
  const fieldsByKey = new Map(fields.map((field) => [field.key, field]))
  const entries = Object.entries(filters).filter(([key, filter]) => {
    const field = fieldsByKey.get(key)
    return field !== undefined && fitsField(filter, field)
  })
  return entries.length === Object.keys(filters).length ? filters : Object.fromEntries(entries)
}

const CUSTOM_PARAM = /^(custom|custom_any|custom_contains|custom_range|custom_empty)\[([^\]]+)\](?:\[(\w*)\])?$/

export function isCustomFilterParam(name: string): boolean {
  return CUSTOM_PARAM.test(name)
}

/** Serializa con las keys que entiende el backend (CustomFieldFilterQuery). */
export function appendCustomFilterParams(params: URLSearchParams, filters: CustomFieldFilters): void {
  for (const [key, filter] of Object.entries(filters)) {
    if (!isCustomFilterActive(filter)) continue
    switch (filter.kind) {
      case "any":
        for (const value of filter.values) params.append(`custom_any[${key}][]`, value)
        break
      case "contains":
        params.set(`custom_contains[${key}]`, filter.text.trim())
        break
      case "boolean":
        params.set(`custom[${key}]`, String(filter.value))
        break
      case "range":
        if (filter.from) params.set(`custom_range[${key}][from]`, filter.from)
        if (filter.to) params.set(`custom_range[${key}][to]`, filter.to)
        if (filter.currency) params.set(`custom_range[${key}][currency]`, filter.currency)
        break
      case "empty":
        params.set(`custom_empty[${key}]`, "1")
        break
    }
  }
}

export function customFiltersFromParams(params: Pick<URLSearchParams, "forEach">): CustomFieldFilters {
  const custom: CustomFieldFilters = {}

  params.forEach((value, name) => {
    const match = CUSTOM_PARAM.exec(name)
    if (!match || value === "") return
    const [, param, key, sub] = match
    const current = custom[key]

    if (param === "custom_any" && sub === "") {
      custom[key] = { kind: "any", values: [...(current?.kind === "any" ? current.values : []), value] }
    } else if (param === "custom_contains" && sub === undefined) {
      custom[key] = { kind: "contains", text: value }
    } else if (param === "custom" && sub === undefined && (value === "true" || value === "false")) {
      custom[key] = { kind: "boolean", value: value === "true" }
    } else if (param === "custom_range" && (sub === "from" || sub === "to" || sub === "currency")) {
      custom[key] = { ...(current?.kind === "range" ? current : { kind: "range" }), [sub]: value }
    } else if (param === "custom_empty" && sub === undefined && value === "1") {
      custom[key] = { kind: "empty" }
    }
  })

  return custom
}

/**
 * Refleja los filtros en la URL (sobreviven a recargar y se pueden compartir)
 * sin sumar entradas al historial ni pisar parámetros ajenos a los filtros.
 */
export function syncFilterParamsToUrl(filterParams: URLSearchParams, isFilterParam: (name: string) => boolean): void {
  const params = new URLSearchParams(window.location.search)
  for (const name of Array.from(params.keys())) {
    if (isFilterParam(name)) params.delete(name)
  }
  filterParams.forEach((value, name) => params.append(name, value))

  const query = params.toString()
  const nextUrl = `${window.location.pathname}${query ? `?${query}` : ""}${window.location.hash}`
  const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`
  if (nextUrl !== currentUrl) window.history.replaceState(null, "", nextUrl)
}
