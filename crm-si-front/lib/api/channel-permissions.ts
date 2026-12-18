import type { ChannelType } from "@/data/enums"
import { throwApiError } from "./api-error"
import { workspaceHeaders } from "./auth-token"

export interface ChannelAccessUser {
  id: number
  name: string
  email: string
  avatar_url: string | null
  /** Su rol (Owner, Admin) ya le muestra todos los canales: no se tilda. */
  sees_all: boolean
}

export interface ChannelAccessChannel {
  id: number
  name: string
  type: ChannelType
  /** null sólo si el responsable dejó de existir: hay que elegir otro. */
  responsible_user_id: number | null
  /** Miembros tildados. */
  user_ids: number[]
}

export interface ChannelPermissions {
  users: ChannelAccessUser[]
  channels: ChannelAccessChannel[]
}

export interface ChannelAccessUpdate {
  id: number
  user_ids: number[]
  responsible_user_id: number
}

/** Grilla de Ajustes > Equipo: miembros, canales conectados y quién ve cada uno. */
export async function getChannelPermissions(): Promise<ChannelPermissions> {
  const response = await fetch("/api/channel-permissions", {
    headers: { Accept: "application/json", ...workspaceHeaders() },
    cache: "no-store",
  })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, data, "No se pudieron cargar los permisos por canal")
  return data as ChannelPermissions
}

/** Guarda los canales enviados (todos o uno) y devuelve la grilla actualizada. */
export async function updateChannelPermissions(channels: ChannelAccessUpdate[]): Promise<ChannelPermissions> {
  const response = await fetch("/api/channel-permissions", {
    method: "PUT",
    headers: { "Content-Type": "application/json", Accept: "application/json", ...workspaceHeaders() },
    body: JSON.stringify({ channels }),
  })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, data, "No se pudieron guardar los permisos por canal")
  return data as ChannelPermissions
}

/** Quienes ven el canal: los tildados más los que ven todo por rol. */
export function channelViewerIds(channel: Pick<ChannelAccessChannel, "user_ids">, users: ChannelAccessUser[]): Set<number> {
  const ticked = new Set(channel.user_ids)
  return new Set(users.filter((user) => user.sees_all || ticked.has(user.id)).map((user) => user.id))
}
