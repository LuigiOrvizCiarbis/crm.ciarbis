import type { User } from "@/store/useAuthStore"

/**
 * Ancho del menú lateral expandido (px). Mismos límites que el back
 * (SidebarPreferenceController). Orden de resolución:
 * el del usuario → el predeterminado de la empresa → el de fábrica.
 */
export const SIDEBAR_WIDTH_DEFAULT = 240
export const SIDEBAR_WIDTH_MIN = 200
export const SIDEBAR_WIDTH_MAX = 400
/** Menú contraído: riel con ícono y el nombre chico abajo (estilo BIMS Projects). */
export const SIDEBAR_WIDTH_COLLAPSED = 84
/** Variable CSS que lee el contenedor del menú; durante el arrastre se escribe directo en el DOM. */
export const SIDEBAR_WIDTH_VAR = "--crm-sidebar-width"

export function clampSidebarWidth(width: number): number {
  return Math.max(SIDEBAR_WIDTH_MIN, Math.min(SIDEBAR_WIDTH_MAX, Math.round(width)))
}

function validWidth(value: unknown): number | null {
  return typeof value === "number" && Number.isFinite(value) ? clampSidebarWidth(value) : null
}

export interface ResolvedSidebarWidth {
  /** Ancho que se usa. */
  width: number
  /** Predeterminado de la empresa (o el de fábrica si la empresa no fijó uno). */
  tenantWidth: number
  /** El usuario tiene un ancho propio que pisa al de la empresa. */
  hasOwnWidth: boolean
}

export function resolveSidebarWidth(user: User | null | undefined): ResolvedSidebarWidth {
  const tenantWidth = validWidth(user?.tenant?.sidebar_width) ?? SIDEBAR_WIDTH_DEFAULT
  const own = validWidth(user?.preferences?.sidebar_width)
  return { width: own ?? tenantWidth, tenantWidth, hasOwnWidth: own !== null }
}
