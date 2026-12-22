import type { Conversation } from "@/data/types"
import type { ContactFieldType } from "@/lib/api/contact-fields"
import { formatPhoneNumber } from "@/lib/utils/channelHelpers"

/**
 * Dato del contacto que se ve junto al nombre en la lista de chats (Ajustes ›
 * Lista de chats). Se guarda por usuario en users.preferences.chat_list_extra_field:
 * "email", "phone" o la clave de un campo personalizado del contacto.
 */
export const CHAT_LIST_EXTRA_STANDARD_KEYS = ["email", "phone"] as const

/** Tipos de campo personalizado que entran en una línea de texto corta. */
export const CHAT_LIST_EXTRA_FIELD_TYPES: ReadonlySet<ContactFieldType> = new Set<ContactFieldType>([
  "text",
  "number",
  "currency",
  "date",
  "select",
  "multi_select",
  "email",
  "url",
  "phone",
])

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})/

function formatCustomValue(value: unknown): string | null {
  if (value === null || value === undefined) return null
  if (typeof value === "number") return String(value)
  if (typeof value === "string") {
    const trimmed = value.trim()
    const date = ISO_DATE.exec(trimmed)
    return date ? `${date[3]}/${date[2]}/${date[1]}` : trimmed || null
  }
  if (Array.isArray(value)) {
    const parts = value.filter((item): item is string | number => typeof item === "string" || typeof item === "number")
    return parts.length ? parts.join(", ") : null
  }
  return null
}

/** Valor a mostrar para el chat, o null si no hay nada que mostrar. */
export function chatListExtraValue(conversation: Pick<Conversation, "kind" | "contact">, key: string | null | undefined): string | null {
  const contact = conversation.contact
  if (!key || !contact || conversation.kind === "group") return null
  if (key === "email") return contact.email?.trim() || null
  if (key === "phone") {
    // Sin nombre propio el teléfono ya ocupa el lugar del nombre.
    return contact.name?.trim() ? formatPhoneNumber(contact.phone) || null : null
  }
  return formatCustomValue(contact.custom_data?.[key])
}
