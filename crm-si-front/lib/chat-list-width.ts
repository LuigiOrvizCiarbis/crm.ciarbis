import type { User } from "@/store/useAuthStore"

/**
 * Ancho de la columna de la lista de chats (desktop/tablet, md+). Mismos límites que el back
 * (SidebarPreferenceController::CHAT_LIST_*). Sin ancho propio del usuario, la columna usa el
 * de fábrica (CHAT_LIST_WIDTH_DEFAULT), igual en todas las pantallas.
 */
export const CHAT_LIST_WIDTH_MIN = 300
export const CHAT_LIST_WIDTH_MAX = 720
/** Ancho de fábrica, elegido por Luigi el 22/12/26 (460: en la fila de filtros asoma Anuncios). */
export const CHAT_LIST_WIDTH_DEFAULT = 460
/** Variable CSS con el ancho elegido; durante el arrastre se escribe directo en el DOM. */
export const CHAT_LIST_WIDTH_VAR = "--chat-list-w"
/** Ancho de la columna en md+: el propio del usuario (variable) o el de fábrica. */
export const CHAT_LIST_WIDTH_CLASSES = "md:w-[var(--chat-list-w,460px)]"

export function clampChatListWidth(width: number): number {
  return Math.max(CHAT_LIST_WIDTH_MIN, Math.min(CHAT_LIST_WIDTH_MAX, Math.round(width)))
}

/** Ancho propio del usuario, o null si usa el de fábrica. */
export function resolveChatListWidth(user: User | null | undefined): number | null {
  const value = user?.preferences?.chat_list_width
  return typeof value === "number" && Number.isFinite(value) ? clampChatListWidth(value) : null
}
