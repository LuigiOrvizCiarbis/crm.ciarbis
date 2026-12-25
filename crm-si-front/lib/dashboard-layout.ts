import { arrayMove } from "@dnd-kit/sortable"

export type DashboardModuleId = "kpis" | "funnel" | "stalled" | "trend" | "channels" | "revenue" | "efficiency" | "sellers" | "ai" | "branches" | "tags" | "ads" | "custom-fields" | "message-costs"
export type DashboardModuleWidth = "full" | "half"

/**
 * Secciones del Panel en su orden de fábrica. Es la única fuente de ids: el backend guarda el
 * orden sin conocerlos, así que sumar una sección acá alcanza para que entre en el orden de todos.
 */
export const DASHBOARD_MODULES: readonly { id: DashboardModuleId; width: DashboardModuleWidth; titleKey: string }[] = [
  { id: "kpis", width: "full", titleKey: "dashboard.kpis.title" },
  { id: "funnel", width: "full", titleKey: "dashboard.funnel.title" },
  { id: "stalled", width: "full", titleKey: "dashboard.stalled.title" },
  { id: "trend", width: "half", titleKey: "dashboard.trend.title" },
  { id: "channels", width: "half", titleKey: "dashboard.channels.title" },
  { id: "tags", width: "half", titleKey: "dashboard.tags.title" },
  { id: "ads", width: "half", titleKey: "dashboard.ads.title" },
  { id: "custom-fields", width: "full", titleKey: "dashboard.customFields.title" },
  { id: "revenue", width: "full", titleKey: "dashboard.revenue.title" },
  { id: "efficiency", width: "full", titleKey: "dashboard.efficiency.title" },
  { id: "sellers", width: "full", titleKey: "dashboard.sellers.title" },
  { id: "ai", width: "full", titleKey: "dashboard.ai.title" },
  { id: "branches", width: "full", titleKey: "sucursales.dashboard.title" },
  { id: "message-costs", width: "full", titleKey: "dashboard.messageCosts.title" },
]

export const DEFAULT_DASHBOARD_ORDER: DashboardModuleId[] = DASHBOARD_MODULES.map((module) => module.id)

export type DashboardSectionId = "summary" | "conversations" | "sales" | "team" | "costs" | "fields"

/**
 * Subsecciones del Panel, en orden fijo. Agrupan por pregunta de negocio; dentro de cada una manda el
 * orden guardado del usuario (dashboard_order no cambia de formato: sólo se lee por grupo). Un módulo
 * se arrastra dentro de su subsección, nunca a otra.
 */
export const DASHBOARD_SECTIONS: readonly { id: DashboardSectionId; titleKey: string; modules: readonly DashboardModuleId[] }[] = [
  { id: "summary", titleKey: "dashboard.sections.summary", modules: ["kpis", "trend"] },
  { id: "conversations", titleKey: "dashboard.sections.conversations", modules: ["channels", "ads", "ai"] },
  { id: "sales", titleKey: "dashboard.sections.sales", modules: ["funnel", "stalled", "revenue"] },
  { id: "team", titleKey: "dashboard.sections.team", modules: ["efficiency", "sellers", "branches"] },
  { id: "costs", titleKey: "dashboard.sections.costs", modules: ["message-costs"] },
  { id: "fields", titleKey: "dashboard.sections.fields", modules: ["tags", "custom-fields"] },
]

const SECTION_OF = new Map<DashboardModuleId, DashboardSectionId>(
  DASHBOARD_SECTIONS.flatMap((section) => section.modules.map((id) => [id, section.id] as const))
)

export function sectionOf(id: DashboardModuleId): DashboardSectionId {
  return SECTION_OF.get(id) ?? "summary"
}

export function isDashboardSectionId(value: unknown): value is DashboardSectionId {
  return DASHBOARD_SECTIONS.some((section) => section.id === value)
}

const WIDTHS = new Map(DASHBOARD_MODULES.map((module) => [module.id, module.width]))

function isModuleId(id: string): id is DashboardModuleId {
  return WIDTHS.has(id as DashboardModuleId)
}

/**
 * Orden guardado → orden aplicable: descarta ids desconocidos o repetidos y suma las secciones que
 * falten (las nuevas) detrás de su vecina anterior de fábrica, para que aparezcan en su lugar natural.
 */
export function resolveDashboardOrder(saved: readonly string[] | undefined | null): DashboardModuleId[] {
  const result: DashboardModuleId[] = []
  for (const id of saved ?? []) {
    if (isModuleId(id) && !result.includes(id)) result.push(id)
  }
  if (result.length === 0) return [...DEFAULT_DASHBOARD_ORDER]

  DEFAULT_DASHBOARD_ORDER.forEach((id, index) => {
    if (result.includes(id)) return
    let insertAt = 0
    for (let previous = index - 1; previous >= 0; previous--) {
      const position = result.indexOf(DEFAULT_DASHBOARD_ORDER[previous])
      if (position !== -1) {
        insertAt = position + 1
        break
      }
    }
    result.splice(insertAt, 0, id)
  })
  return result
}

/**
 * Ancho real de cada sección visible. Las de media fila van de a pares consecutivos (emparejamiento
 * codicioso); una sin pareja ocupa la fila entera para no dejar media fila vacía.
 */
export function spanFor(visibleOrder: readonly DashboardModuleId[]): Partial<Record<DashboardModuleId, DashboardModuleWidth>> {
  const spans: Partial<Record<DashboardModuleId, DashboardModuleWidth>> = {}
  for (let index = 0; index < visibleOrder.length; index++) {
    const id = visibleOrder[index]
    const next = visibleOrder[index + 1]
    if (WIDTHS.get(id) === "half" && next !== undefined && WIDTHS.get(next) === "half") {
      spans[id] = "half"
      spans[next] = "half"
      index++
    } else {
      spans[id] = "full"
    }
  }
  return spans
}

/**
 * Mueve sobre el orden completo, ocultas incluidas, para que una sección que hoy no se ve (sin
 * permiso, sin datos) conserve su posición relativa cuando vuelva a aparecer.
 */
export function moveModule(order: DashboardModuleId[], activeId: DashboardModuleId, overId: DashboardModuleId): DashboardModuleId[] {
  const from = order.indexOf(activeId)
  const to = order.indexOf(overId)
  if (from === -1 || to === -1 || from === to || sectionOf(activeId) !== sectionOf(overId)) return order
  return arrayMove(order, from, to)
}
