import { throwApiError } from "./api-error";
import { workspaceHeaders } from "./auth-token";

/** Origen de contacto que no es un canal. "manual" sólo se renombra; "custom" se edita y se borra. */
export interface ContactOriginItem {
  id: number
  name: string
  kind: "manual" | "custom"
  position: number
}

/** Canal visible, tal como lo lista GET /api/contact-origins (sólo lectura en Ajustes). */
export interface ContactOriginChannel {
  id: number
  name: string
  channel_type: number
}

/** Origen ya resuelto de un contacto (GET /api/contacts). */
export interface ContactOriginValue {
  kind: "channel" | "manual" | "custom"
  id: number
  name: string
  channel_type: number | null
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(path, {
    ...options,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
      ...options.headers,
    },
    cache: "no-store",
  })

  const payload = response.status === 204 ? {} : await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al procesar orígenes")

  return payload as T
}

export async function getContactOrigins(): Promise<{ origins: ContactOriginItem[]; channels: ContactOriginChannel[]; canManage: boolean }> {
  const payload = await request<{ data: ContactOriginItem[]; channels: ContactOriginChannel[]; can_manage: boolean }>("/api/contact-origins")
  return { origins: payload.data ?? [], channels: payload.channels ?? [], canManage: Boolean(payload.can_manage) }
}

export async function createContactOrigin(name: string): Promise<ContactOriginItem> {
  const payload = await request<{ data: ContactOriginItem }>("/api/contact-origins", { method: "POST", body: JSON.stringify({ name }) })
  return payload.data
}

export async function renameContactOrigin(id: number, name: string): Promise<ContactOriginItem> {
  const payload = await request<{ data: ContactOriginItem }>(`/api/contact-origins/${id}`, { method: "PUT", body: JSON.stringify({ name }) })
  return payload.data
}

export async function deleteContactOrigin(id: number): Promise<void> {
  await request(`/api/contact-origins/${id}`, { method: "DELETE" })
}

/** Vista de la tabla de Contactos: orden de columnas y anchos ("180px"). */
export interface ContactsTableLayout {
  order: string[]
  widths: Record<string, string>
}

export interface ContactsListState {
  per_page: number
  page: number
  sort_by: string
  sort_dir: "asc" | "desc"
  /** Query string de filtros, el mismo formato que GET /api/contacts. */
  filters: string | null
}

export interface ContactsTableSettings {
  tenant_default: ContactsTableLayout | null
  user: ContactsTableLayout | null
  list_state: ContactsListState | null
  can_customize: boolean
  can_set_default: boolean
}

export async function getContactsTableSettings(): Promise<ContactsTableSettings> {
  const payload = await request<{ data: ContactsTableSettings }>("/api/contacts/table-layout")
  return payload.data
}

export async function saveMyContactsTableLayout(layout: ContactsTableLayout): Promise<void> {
  await request("/api/contacts/table-layout", { method: "PUT", body: JSON.stringify(layout) })
}

export async function resetMyContactsTableLayout(): Promise<void> {
  await request("/api/contacts/table-layout", { method: "DELETE" })
}

export async function saveWorkspaceContactsTableLayout(layout: ContactsTableLayout): Promise<void> {
  await request("/api/contacts/table-layout/default", { method: "PUT", body: JSON.stringify(layout) })
}

export async function saveContactsListState(state: ContactsListState): Promise<void> {
  await request("/api/contacts/list-state", { method: "PUT", body: JSON.stringify(state) })
}
