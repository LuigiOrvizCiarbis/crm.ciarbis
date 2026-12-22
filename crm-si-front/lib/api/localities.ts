import { workspaceHeaders } from "./auth-token"
import { throwApiError } from "./api-error"

/**
 * Ciudades y barrios de referencia (tablas globales del back).
 * Los usan el selector de zona de los campos sugeridos y el campo "ciudad".
 */
export interface Locality {
  id: number
  name: string
  province: string | null
  neighborhoods_count: number
}

export interface Neighborhood {
  id: number
  name: string
}

function headers(): HeadersInit {
  return { Accept: "application/json", ...workspaceHeaders() }
}

let localitiesCache: Promise<Locality[]> | null = null
const neighborhoodsCache = new Map<number, Promise<Neighborhood[]>>()

/** Lista completa de ciudades (son pocas: se cachea por sesión). */
export function getLocalities(): Promise<Locality[]> {
  if (!localitiesCache) {
    localitiesCache = (async () => {
      const response = await fetch("/api/localities", { headers: headers() })
      const payload = await response.json().catch(() => ({}))
      if (!response.ok) throwApiError(response.status, payload, "Error al cargar las ciudades")
      return (payload.data ?? []) as Locality[]
    })().catch((error) => {
      localitiesCache = null
      throw error
    })
  }
  return localitiesCache
}

/** Barrios de una ciudad, en el orden cargado (se cachea por sesión). */
export function getNeighborhoods(localityId: number): Promise<Neighborhood[]> {
  let cached = neighborhoodsCache.get(localityId)
  if (!cached) {
    cached = (async () => {
      const response = await fetch(`/api/localities/${localityId}/neighborhoods`, { headers: headers() })
      const payload = await response.json().catch(() => ({}))
      if (!response.ok) throwApiError(response.status, payload, "Error al cargar los barrios")
      return (payload.data ?? []) as Neighborhood[]
    })().catch((error) => {
      neighborhoodsCache.delete(localityId)
      throw error
    })
    neighborhoodsCache.set(localityId, cached)
  }
  return cached
}

/** Formato del valor guardado en un campo de zona: "Barrio, Ciudad" (o solo "Ciudad"). */
export function formatZone(city: string, neighborhood?: string | null): string {
  const c = city.trim()
  // El barrio no se recorta: mientras se tipea a mano tiene que poder llevar
  // espacios; el input lo recorta al salir del campo.
  const n = (neighborhood ?? "").replace(/^\s+/, "")
  return n.trim() ? `${n}, ${c}` : c
}

export function parseZone(value: unknown, knownCities: string[] = []): { city: string; neighborhood: string } {
  if (typeof value !== "string" || !value.trim()) return { city: "", neighborhood: "" }
  const raw = value.trim()
  // Se busca una ciudad conocida al final: hay barrios con coma en el nombre.
  const match = knownCities.find((c) => raw === c || raw.endsWith(`, ${c}`))
  if (match) {
    return { city: match, neighborhood: raw === match ? "" : raw.slice(0, raw.length - match.length - 2) }
  }
  const idx = raw.lastIndexOf(", ")
  return idx === -1 ? { city: raw, neighborhood: "" } : { city: raw.slice(idx + 2), neighborhood: raw.slice(0, idx) }
}
