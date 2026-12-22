import type { User } from "@/store/useAuthStore"

/**
 * Ancho de la columna de la lista de chats (desktop/tablet, md+). Mismos límites que el back
 * (SidebarPreferenceController::CHAT_LIST_*). Sin ancho propio del usuario, la columna usa el
 * de fábrica, que depende del tamaño de pantalla (CHAT_LIST_DEFAULT_CLASSES).
 */
export const CHAT_LIST_WIDTH_MIN = 300
export const CHAT_LIST_WIDTH_MAX = 720
/** Variable CSS con el ancho elegido; durante el arrastre se escribe directo en el DOM. */
export const CHAT_LIST_WIDTH_VAR = "--chat-list-w"
/**
 * Ancho de fábrica por breakpoint (340 / 380 / 420 / 460 px), salvo que el usuario haya
 * elegido uno: entonces manda la variable, en cualquier tamaño de pantalla.
 */
export const CHAT_LIST_WIDTH_CLASSES =
  "md:w-[var(--chat-list-w,340px)] lg:w-[var(--chat-list-w,380px)] xl:w-[var(--chat-list-w,420px)] 2xl:w-[var(--chat-list-w,460px)]"

export function clampChatListWidth(width: number): number {
  return Math.max(CHAT_LIST_WIDTH_MIN, Math.min(CHAT_LIST_WIDTH_MAX, Math.round(width)))
}

/** Ancho propio del usuario, o null si usa el de fábrica. */
export function resolveChatListWidth(user: User | null | undefined): number | null {
  const value = user?.preferences?.chat_list_width
  return typeof value === "number" && Number.isFinite(value) ? clampChatListWidth(value) : null
}
