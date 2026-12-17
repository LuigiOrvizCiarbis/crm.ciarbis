import { ChannelType } from "@/data/enums"
import type { Channel } from "@/data/types"
import type { ChatsChannelsSelection } from "@/lib/api/profile"

/** Tipos que el selector agrupa; el orden es el del menú. */
export type ScopeChannelType = ChatsChannelsSelection["types"][number]
export const SCOPE_CHANNEL_TYPES: readonly ScopeChannelType[] = ["whatsapp", "instagram", "facebook", "mail"]

/**
 * Qué canales mira la bandeja. `null` es "Todos los canales", incluidos los que se conecten después.
 * Un tipo elegido también suma a los canales futuros de ese tipo; los ids son canales sueltos.
 */
export type ChannelScope = ChatsChannelsSelection | null

const TYPE_BY_CHANNEL: Partial<Record<ChannelType, ScopeChannelType>> = {
  [ChannelType.WHATSAPP]: "whatsapp",
  [ChannelType.INSTAGRAM]: "instagram",
  [ChannelType.FACEBOOK]: "facebook",
  [ChannelType.MAIL]: "mail",
}

export function scopeTypeOf(channel: Channel): ScopeChannelType | null {
  return TYPE_BY_CHANNEL[channel.type] ?? null
}

export function isInScope(scope: ChannelScope, channel: Channel): boolean {
  if (scope === null) return true
  const type = scopeTypeOf(channel)
  return (type !== null && scope.types.includes(type)) || scope.channel_ids.includes(channel.id)
}

/** Ids a pedir al backend; `null` es sin filtro de canal. */
export function resolveScopeChannelIds(scope: ChannelScope, channels: Channel[]): number[] | null {
  if (scope === null) return null
  return channels.filter((channel) => isInScope(scope, channel)).map((channel) => channel.id)
}

/**
 * Deja la selección en su forma canónica contra los canales que el usuario puede ver:
 * descarta ids que ya no están, y vuelve a "Todos" si no queda ninguno o si quedan todos.
 */
export function normalizeScope(scope: ChannelScope, channels: Channel[]): ChannelScope {
  if (scope === null || channels.length === 0) return null
  const known = new Set(channels.map((channel) => channel.id))
  const next: ChatsChannelsSelection = {
    types: SCOPE_CHANNEL_TYPES.filter((type) => scope.types.includes(type)),
    channel_ids: scope.channel_ids.filter((id) => known.has(id)),
  }
  const included = channels.filter((channel) => isInScope(next, channel)).length
  if (included === 0 || included === channels.length) return null
  return next
}

export type CheckState = "on" | "off" | "mixed"

/** Con "Todos" nada aparece tildado: tildar un tipo o un canal es empezar a filtrar. */
export function typeCheckState(scope: ChannelScope, type: ScopeChannelType, channels: Channel[]): CheckState {
  if (scope === null) return "off"
  if (scope.types.includes(type)) return "on"
  const ofType = channels.filter((channel) => scopeTypeOf(channel) === type)
  const picked = ofType.filter((channel) => scope.channel_ids.includes(channel.id)).length
  if (picked === 0) return "off"
  return picked === ofType.length ? "on" : "mixed"
}

export function toggleScopeType(scope: ChannelScope, type: ScopeChannelType, channels: Channel[]): ChannelScope {
  const idsOfType = new Set(channels.filter((channel) => scopeTypeOf(channel) === type).map((channel) => channel.id))
  const base = scope ?? { types: [], channel_ids: [] }
  const withoutType: ChatsChannelsSelection = {
    types: base.types.filter((item) => item !== type),
    channel_ids: base.channel_ids.filter((id) => !idsOfType.has(id)),
  }
  const next = scope !== null && typeCheckState(scope, type, channels) === "on"
    ? withoutType
    : { ...withoutType, types: [...withoutType.types, type] }
  return normalizeScope(next, channels)
}

export function toggleScopeChannel(scope: ChannelScope, channel: Channel, channels: Channel[]): ChannelScope {
  if (scope === null) return normalizeScope({ types: [], channel_ids: [channel.id] }, channels)
  if (!isInScope(scope, channel)) {
    return normalizeScope({ ...scope, channel_ids: [...scope.channel_ids, channel.id] }, channels)
  }
  const type = scopeTypeOf(channel)
  // Sacar un canal de un tipo elegido entero: el tipo pasa a ser la lista de sus otros canales.
  if (type !== null && scope.types.includes(type)) {
    const siblings = channels
      .filter((item) => scopeTypeOf(item) === type && item.id !== channel.id)
      .map((item) => item.id)
    return normalizeScope({
      types: scope.types.filter((item) => item !== type),
      channel_ids: [...scope.channel_ids.filter((id) => !siblings.includes(id)), ...siblings],
    }, channels)
  }
  return normalizeScope({ ...scope, channel_ids: scope.channel_ids.filter((id) => id !== channel.id) }, channels)
}

export function sameScope(a: ChannelScope, b: ChannelScope): boolean {
  if (a === null || b === null) return a === b
  const sorted = (values: readonly (string | number)[]) => [...values].map(String).sort().join(",")
  return sorted(a.types) === sorted(b.types) && sorted(a.channel_ids) === sorted(b.channel_ids)
}
