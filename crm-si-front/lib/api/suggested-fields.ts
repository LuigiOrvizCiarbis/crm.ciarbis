import { workspaceHeaders } from "./auth-token"
import { throwApiError } from "./api-error"
import type { ContactField, ContactFieldOptions, ContactFieldType } from "./contact-fields"

/** Plantilla de campo sugerida para un rubro (Ajustes › Campos › Sugeridos). */
export interface SuggestedField {
  id: number
  key: string
  label: string
  type: ContactFieldType
  options: ContactFieldOptions | null
  description: string | null
  /** Id del campo del tenant si ya lo agregó; null si todavía no. */
  added_field_id: number | null
}

export interface SuggestedIndustry {
  key: string
  label: string
  fields: SuggestedField[]
}

function headers(): HeadersInit {
  return {
    Accept: "application/json",
    "Content-Type": "application/json",
    ...workspaceHeaders(),
  }
}

export async function getSuggestedFields(): Promise<SuggestedIndustry[]> {
  const response = await fetch("/api/contact-fields/suggested", { headers: headers(), cache: "no-store" })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "Error al cargar los campos sugeridos")
  return (payload.data ?? []) as SuggestedIndustry[]
}

export class SuggestedFieldAlreadyAddedError extends Error {
  constructor(public fieldId: number | null) {
    super("already_added")
  }
}

/** Suma el sugerido al CRM del tenant como un campo común. */
export async function applySuggestedField(id: number): Promise<ContactField> {
  const response = await fetch(`/api/contact-fields/suggested/${id}/apply`, { method: "POST", headers: headers() })
  const payload = await response.json().catch(() => ({}))
  if (response.status === 409) throw new SuggestedFieldAlreadyAddedError(payload?.data?.id ?? null)
  if (!response.ok) throwApiError(response.status, payload, "Error al agregar el campo")
  return payload.data as ContactField
}
