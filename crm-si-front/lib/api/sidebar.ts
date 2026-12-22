import type { UserPreferences } from "@/store/useAuthStore"

const JSON_HEADERS: HeadersInit = { Accept: "application/json", "Content-Type": "application/json" }

function extractError(payload: unknown, fallback: string): string {
  const body = payload as { message?: string; errors?: Record<string, string[]> } | null
  const firstError = body?.errors ? Object.values(body.errors).flat()[0] : null
  return String(firstError || body?.message || fallback)
}

/** Preferencias propias del menú lateral. width null = volver al predeterminado de la empresa. */
export async function updateSidebarPreference(
  input: { width?: number | null; collapsed?: boolean; chat_list_width?: number | null; chat_list_extra_field?: string | null },
): Promise<{ data?: UserPreferences; error?: string }> {
  const response = await fetch("/api/profile/sidebar", {
    method: "PUT",
    headers: JSON_HEADERS,
    body: JSON.stringify(input),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) return { error: extractError(payload, "No se pudo guardar el menú lateral.") }
  return { data: payload?.data?.preferences }
}

/** Ancho predeterminado del menú para toda la empresa (Owner/Admin). null = el de fábrica. */
export async function updateTenantSidebarWidth(
  width: number | null,
): Promise<{ data?: number | null; error?: string }> {
  const response = await fetch("/api/workspace/sidebar-width", {
    method: "PUT",
    headers: JSON_HEADERS,
    body: JSON.stringify({ width }),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) return { error: extractError(payload, "No se pudo guardar el ancho de la empresa.") }
  return { data: payload?.data?.sidebar_width ?? null }
}

/** Dato junto al nombre en la lista de chats, por defecto para toda la empresa (sólo Owner). null = ninguno. */
export async function updateTenantChatListExtraField(
  field: string | null,
): Promise<{ data?: string | null; error?: string }> {
  const response = await fetch("/api/workspace/chat-list-extra-field", {
    method: "PUT",
    headers: JSON_HEADERS,
    body: JSON.stringify({ chat_list_extra_field: field }),
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) return { error: extractError(payload, "No se pudo guardar el dato de la empresa.") }
  return { data: payload?.data?.chat_list_extra_field ?? null }
}
