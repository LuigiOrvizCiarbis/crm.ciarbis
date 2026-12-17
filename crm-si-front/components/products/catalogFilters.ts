import {
  appendCustomFilterParams,
  customFiltersFromParams,
  isCustomFilterParam,
  type CustomFieldFilters,
  type FilterableField,
} from "@/components/filters/customFieldFilters"
import { DEFAULT_CURRENCY, isCurrencyCode } from "@/lib/currency"
import type { ProductField } from "@/lib/api/product-fields"

export type CatalogStatus = "all" | "active" | "inactive"

/** La barra de filtros activos devuelve el foco al botón "Campos" al quitar el último chip. */
export const CATALOG_CUSTOM_FILTER_TRIGGER_ID = "catalog-custom-filter-trigger"

export interface CatalogFilters {
  status: CatalogStatus
  /** "all" = sin filtro de origen. */
  source: string
  /** Incluye `price`: la columna se filtra con el mismo formato que los campos custom. */
  custom: CustomFieldFilters
}

export const EMPTY_CATALOG_FILTERS: CatalogFilters = { status: "all", source: "all", custom: {} }

/** Campo Moneda que crea el sync de ZonaProp: con él, el precio mezcla monedas. */
export const CATALOG_CURRENCY_FIELD_KEY = "currency"

export function catalogCurrencyField(productFields: ProductField[]): ProductField | undefined {
  return productFields.find((field) => field.key === CATALOG_CURRENCY_FIELD_KEY && field.type === "select")
}

/**
 * El precio es una columna de `products`, no un campo custom, pero se filtra
 * igual (rango y "sin dato"). Si el catálogo tiene el campo Moneda, el rango
 * pide elegir una de sus monedas.
 */
export function catalogPriceField(label: string, productFields: ProductField[]): FilterableField {
  const rangeCurrencies = catalogCurrencyField(productFields)?.options?.choices?.filter(isCurrencyCode)
  return {
    key: "price",
    label,
    type: "currency",
    options: { currency: DEFAULT_CURRENCY },
    rangeCurrencies: rangeCurrencies?.length ? rangeCurrencies : undefined,
  }
}

export function hasActiveCatalogFilters(filters: CatalogFilters): boolean {
  return filters.status !== "all" || filters.source !== "all" || Object.keys(filters.custom).length > 0
}

const FILTER_PARAM_NAMES: Record<string, true> = { search: true, is_active: true, source: true }

/** True para los parámetros que maneja el catálogo; el resto de la URL se respeta. */
export function isCatalogFilterParam(name: string): boolean {
  return FILTER_PARAM_NAMES[name] === true || isCustomFilterParam(name)
}

/** Mismas keys que GET /api/products: la URL de la página y el fetch comparten formato. */
export function catalogFiltersToParams(filters: CatalogFilters, search: string): URLSearchParams {
  const params = new URLSearchParams()
  if (search) params.set("search", search)
  if (filters.status !== "all") params.set("is_active", filters.status === "active" ? "1" : "0")
  if (filters.source !== "all") params.set("source", filters.source)
  appendCustomFilterParams(params, filters.custom)
  return params
}

export function catalogFiltersFromParams(params: Pick<URLSearchParams, "get" | "forEach">): CatalogFilters {
  const isActive = params.get("is_active")
  return {
    status: isActive === "1" ? "active" : isActive === "0" ? "inactive" : "all",
    source: params.get("source") || "all",
    custom: customFiltersFromParams(params),
  }
}
