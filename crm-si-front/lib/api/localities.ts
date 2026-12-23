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
  /** null en los barrios que sumó la empresa con "+". */
  id: number | null
  name: string
  /** true si lo sumó la empresa (no está en la lista oficial). */
  custom?: boolean
}

/** Barrio favorito; locked = viene del default del equipo y este usuario no lo puede quitar. */
export interface FavoriteNeighborhood {
  name: string
  locked: boolean
}

/** default = edita el de todo el equipo; personal = default + propios; own = lista propia sin default. */
export type FavoritesScope = "default" | "personal" | "own"

export interface FavoritesResponse {
  scope: FavoritesScope
  can_manage_default: boolean
  data: FavoriteNeighborhood[]
}

export interface FavoriteOwnerUser {
  id: number
  name: string
  email: string
  own_favorites: boolean
  manages_default: boolean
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

function jsonHeaders(): HeadersInit {
  return { ...headers(), "Content-Type": "application/json" }
}

/** Suma un barrio que no está en la lista (lo ve toda la empresa). Devuelve el existente si ya estaba. */
export async function addNeighborhood(localityId: number, name: string): Promise<Neighborhood> {
  const response = await fetch(`/api/localities/${localityId}/neighborhoods`, {
    method: "POST",
    headers: jsonHeaders(),
    body: JSON.stringify({ name }),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al agregar el barrio")
  neighborhoodsCache.delete(localityId)
  return payload.data as Neighborhood
}

const favoritesCache = new Map<number, Promise<FavoritesResponse>>()

/** Favoritos de este usuario para una ciudad (se cachea por sesión). */
export function getFavorites(localityId: number): Promise<FavoritesResponse> {
  let cached = favoritesCache.get(localityId)
  if (!cached) {
    cached = (async () => {
      const response = await fetch(`/api/localities/${localityId}/favorites`, { headers: headers(), cache: "no-store" })
      const payload = await response.json().catch(() => ({}))
      if (!response.ok) throwApiError(response.status, payload, "Error al cargar los favoritos")
      return payload as FavoritesResponse
    })().catch((error) => {
      favoritesCache.delete(localityId)
      throw error
    })
    favoritesCache.set(localityId, cached)
  }
  return cached
}

/** Guarda la lista completa de favoritos en el orden dado. */
export async function saveFavorites(localityId: number, names: string[]): Promise<FavoritesResponse> {
  const response = await fetch(`/api/localities/${localityId}/favorites`, {
    method: "PUT",
    headers: jsonHeaders(),
    body: JSON.stringify({ names }),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    favoritesCache.delete(localityId)
    throwApiError(response.status, payload, "Error al guardar los favoritos")
  }
  favoritesCache.set(localityId, Promise.resolve(payload as FavoritesResponse))
  return payload as FavoritesResponse
}

/** Usuarios de la empresa y si el owner los habilitó a tener favoritos propios. */
export async function getFavoriteOwners(): Promise<FavoriteOwnerUser[]> {
  const response = await fetch("/api/neighborhood-favorites/owners", { headers: headers(), cache: "no-store" })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al cargar el equipo")
  return (payload.data ?? []) as FavoriteOwnerUser[]
}

export async function setFavoriteOwner(userId: number, enabled: boolean): Promise<void> {
  const response = await fetch(`/api/neighborhood-favorites/owners/${userId}`, {
    method: "PUT",
    headers: jsonHeaders(),
    body: JSON.stringify({ enabled }),
  })
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))
    throwApiError(response.status, payload, "Error al guardar")
  }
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
