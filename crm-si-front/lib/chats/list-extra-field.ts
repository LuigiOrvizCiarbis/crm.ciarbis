import type { Conversation } from "@/data/types"
import type { ContactFieldType } from "@/lib/api/contact-fields"
import { formatPhoneNumber } from "@/lib/utils/channelHelpers"

/**
 * Dato del contacto que se ve junto al nombre en la lista de chats (Ajustes ›
 * Lista de chats): "email", "phone", la clave de un campo fijo del contacto o la de
 * un campo personalizado.
 *
 * - Por defecto de la empresa: tenant.chat_list_extra_field. Lo pone sólo el Owner;
 *   sin valor, no hay ninguno por defecto.
 * - Propio de cada usuario: preferences.chat_list_extra_field. Pisa al de la empresa;
 *   CHAT_LIST_EXTRA_NONE es su "Ninguno" explícito; sin valor, usa el de la empresa.
 *
 * La misma resolución está en el back (App\Support\ChatListExtraField).
 */
export const CHAT_LIST_EXTRA_STANDARD_KEYS = ["email", "phone"] as const

/** "Ninguno" elegido por el usuario aunque la empresa tenga un dato por defecto. */
export const CHAT_LIST_EXTRA_NONE = "_none"

/**
 * Campos fijos del contacto que no se ofrecen: el nombre ya está en la fila, mail y
 * teléfono tienen su opción propia y el origen se ve en el canal del chat.
 */
export const CHAT_LIST_EXTRA_HIDDEN_STANDARD_KEYS: ReadonlySet<string> = new Set(["name", "phone", "email", "source"])

/** Dato efectivo: el del usuario si eligió uno (o "Ninguno"); si no, el de la empresa. */
export function resolveChatListExtraField(
  own: string | null | undefined,
  company: string | null | undefined,
): string | null {
  if (own) return own === CHAT_LIST_EXTRA_NONE ? null : own
  return company || null
}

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
  // Campo fijo del contacto: el back lo manda como columna propia (no en custom_data).
  const fixed = key === "custom_data" ? null : formatCustomValue((contact as Record<string, unknown>)[key])
  return fixed ?? formatCustomValue(contact.custom_data?.[key])
}
