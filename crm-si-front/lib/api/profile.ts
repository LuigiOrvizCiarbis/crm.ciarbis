import type { User, UserPreferences } from "@/store/useAuthStore"
import type { StoredTaskView } from "@/lib/types/task-filters"

export interface ProfileUpdateInput {
  name: string
  phone?: string | null
  job_title?: string | null
}

export interface ProfilePreferences {
  locale: string
  timezone: string
  date_format: string
}

export interface ProfileSession {
  id: number
  name: string
  ip_address: string | null
  user_agent: string | null
  created_at: string
  last_used_at: string | null
  is_current: boolean
}

function extractError(payload: any, fallback: string): string {
  const firstError = payload?.errors && typeof payload.errors === "object"
    ? Object.values(payload.errors).flat()[0]
    : null
  return String(firstError || payload?.message || fallback)
}

function authHeaders(json = true): HeadersInit {
  const headers: Record<string, string> = {
    Accept: "application/json",
  }
  if (json) headers["Content-Type"] = "application/json"
  return headers
}

export async function updateProfile(input: ProfileUpdateInput): Promise<{ data?: User; error?: string }> {
  const response = await fetch("/api/profile", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify(input),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudo actualizar el perfil.") }
  }

  return { data: payload?.data }
}

export async function updatePassword(input: {
  current_password: string
  password: string
  password_confirmation: string
}): Promise<{ error?: string }> {
  const response = await fetch("/api/profile/password", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify(input),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudo cambiar la contraseña.") }
  }

  return {}
}

export async function updatePreferences(
  input: ProfilePreferences,
): Promise<{ data?: ProfilePreferences; error?: string }> {
  const response = await fetch("/api/profile/preferences", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify(input),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudieron guardar las preferencias.") }
  }

  return { data: payload?.data?.preferences }
}

/** null vuelve al orden de fábrica. */
export async function updateDashboardOrder(order: string[] | null): Promise<{ data?: UserPreferences; error?: string }> {
  const response = await fetch("/api/profile/dashboard-order", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify({ order }),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudo guardar el orden de Métricas.") }
  }

  return { data: payload?.data?.preferences }
}

export type ChatsChannelsSelection = {
  types: ("whatsapp" | "instagram" | "facebook" | "mail")[]
  channel_ids: number[]
}

/** null vuelve a mostrar todos los canales. */
export async function updateChatsChannels(
  selection: ChatsChannelsSelection | null,
): Promise<{ data?: UserPreferences; error?: string }> {
  const response = await fetch("/api/profile/chats-channels", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify({ selection }),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudieron guardar los canales.") }
  }

  return { data: payload?.data?.preferences }
}

export async function uploadAvatar(file: File): Promise<{ avatar_url?: string; error?: string }> {
  const formData = new FormData()
  formData.append("avatar", file)

  const response = await fetch("/api/profile/avatar", {
    method: "POST",
    body: formData,
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudo subir la imagen.") }
  }

  return { avatar_url: payload?.data?.avatar_url }
}

export async function deleteAvatar(): Promise<{ error?: string }> {
  const response = await fetch("/api/profile/avatar", {
    method: "DELETE",
    headers: authHeaders(false),
  })

  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))
    return { error: extractError(payload, "No se pudo quitar la imagen.") }
  }

  return {}
}

export async function getSessions(): Promise<ProfileSession[]> {
  const response = await fetch("/api/profile/sessions", {
    headers: authHeaders(false),
    cache: "no-store",
  })
  if (!response.ok) return []

  const payload = await response.json().catch(() => ({}))
  return payload?.data ?? []
}

export async function revokeSession(id: number): Promise<{ error?: string }> {
  const response = await fetch(`/api/profile/sessions/${id}`, {
    method: "DELETE",
    headers: authHeaders(false),
  })

  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))
    return { error: extractError(payload, "No se pudo cerrar la sesión.") }
  }

  return {}
}

export async function revokeOtherSessions(): Promise<{ error?: string }> {
  const response = await fetch("/api/profile/sessions", {
    method: "DELETE",
    headers: authHeaders(false),
  })

  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))
    return { error: extractError(payload, "No se pudieron cerrar las demás sesiones.") }
  }

  return {}
}

/** Vista de Tareas y sus filtros en el workspace activo. */
export async function updateTaskViewPreferences(input: StoredTaskView): Promise<{ data?: UserPreferences; error?: string }> {
  const response = await fetch("/api/profile/task-view-preferences", {
    method: "PUT",
    headers: authHeaders(),
    body: JSON.stringify(input),
  })
  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    return { error: extractError(payload, "No se pudo guardar la vista de tareas.") }
  }

  return { data: payload?.data?.preferences }
}
