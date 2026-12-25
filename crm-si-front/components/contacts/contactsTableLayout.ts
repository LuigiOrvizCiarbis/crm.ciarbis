/**
 * Columnas de la tabla de Contactos: el orden por defecto (pedido del 22/12) y
 * cómo completar una vista guardada sin perder lo que la persona movió.
 *
 * Regla de Luigi para vistas personalizadas: lo que se movió al principio queda
 * al principio, lo que se movió al final queda al final, y las columnas nuevas
 * entran en el medio, cada una detrás de su vecina del orden por defecto.
 */

export type BuiltinColumnId = "name" | "phone" | "email" | "origin" | "contactType" | "tags" | "stage" | "agent" | "lastContact" | "actions"
export type ColumnId = BuiltinColumnId | `custom:${string}`

/** Campos fijos del contacto (viven en custom_data con estas claves; ver ContactFieldRegistry::fixed). */
export const FIXED_FIELD_KEYS = ["apellido", "empresa", "rol", "cumpleanos", "direccion", "ciudad", "tipo_cliente"] as const

/** nombre | apellido | empresa | rol | tel | etapa | etiqueta | agente | email | cumpleaños | dirección | ciudad | origen | tipo de contacto | tipo cliente | últ. contacto | acciones */
export const DEFAULT_COLUMN_ORDER: ColumnId[] = [
  "name",
  "custom:apellido",
  "custom:empresa",
  "custom:rol",
  "phone",
  "stage",
  "tags",
  "agent",
  "email",
  "custom:cumpleanos",
  "custom:direccion",
  "custom:ciudad",
  "origin",
  "contactType",
  "custom:tipo_cliente",
  "lastContact",
  "actions",
]

/** Orden de fábrica anterior (hasta V5.14): sirve para saber qué movió cada uno. */
export const LEGACY_COLUMN_ORDER: ColumnId[] = ["name", "phone", "email", "origin", "tags", "stage", "lastContact", "actions"]

const LEGACY_IDS: Record<string, ColumnId> = { contact: "name", source: "origin" }

const BUILTIN_IDS = new Set<string>(["name", "phone", "email", "origin", "contactType", "tags", "stage", "agent", "lastContact", "actions"])

export function isKnownColumnId(id: string): id is ColumnId {
  return BUILTIN_IDS.has(id) || /^custom:[a-z0-9_]+$/.test(id)
}

/** Ids guardados (incluidos los viejos "contact"/"source") a ids válidos, sin repetidos. */
export function normalizeColumnIds(ids: readonly string[]): ColumnId[] {
  const seen = new Set<string>()
  const result: ColumnId[] = []
  for (const raw of ids) {
    const id = LEGACY_IDS[raw] ?? raw
    if (!isKnownColumnId(id) || seen.has(id)) continue
    seen.add(id)
    result.push(id)
  }
  return result
}

/** Posiciones de `a` que forman la subsecuencia común más larga con `b` (las columnas que no se movieron). */
function longestCommonSubsequence(a: ColumnId[], b: ColumnId[]): Set<ColumnId> {
  const table = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0))
  for (let i = a.length - 1; i >= 0; i--) {
    for (let j = b.length - 1; j >= 0; j--) {
      table[i][j] = a[i] === b[j] ? table[i + 1][j + 1] + 1 : Math.max(table[i + 1][j], table[i][j + 1])
    }
  }
  const core = new Set<ColumnId>()
  let i = 0
  let j = 0
  while (i < a.length && j < b.length) {
    if (a[i] === b[j]) {
      core.add(a[i])
      i++
      j++
    } else if (table[i + 1][j] >= table[i][j + 1]) {
      i++
    } else {
      j++
    }
  }
  return core
}

/**
 * Completa una vista guardada con las columnas por defecto que le falten.
 * `reference` es el orden de fábrica que tenía delante quien la guardó.
 * Devuelve null si la vista no difería de ese orden (o sea, no la personalizó):
 * en ese caso corresponde el orden por defecto nuevo, entero.
 */
export function mergeColumnOrder(
  savedIds: readonly string[],
  reference: readonly ColumnId[] = DEFAULT_COLUMN_ORDER,
  target: readonly ColumnId[] = DEFAULT_COLUMN_ORDER,
): ColumnId[] | null {
  const saved: ColumnId[] = normalizeColumnIds(savedIds).filter((id) => id !== "name" && id !== "actions")
  const referenceSet = new Set<ColumnId>(reference.filter((id) => id !== "name" && id !== "actions"))
  const tracked = saved.filter((id) => referenceSet.has(id))
  const referenceTracked = reference.filter((id) => tracked.includes(id))

  // Antes, las columnas propias (custom) se sumaban al final: una propia metida entre las de fábrica también es un cambio.
  const lastTracked = saved.reduce((last, id, index) => (referenceSet.has(id) ? index : last), -1)
  const customMovedIn = saved.some((id, index) => !referenceSet.has(id) && index < lastTracked)
  const sameOrder = tracked.length === referenceTracked.length && tracked.every((id, index) => id === referenceTracked[index])
  if (sameOrder && !customMovedIn && reference !== target) {
    return null
  }

  const core = longestCommonSubsequence(tracked, referenceTracked)
  const firstCore = saved.findIndex((id) => core.has(id))
  const lastCore = saved.length - 1 - [...saved].reverse().findIndex((id) => core.has(id))
  const head = new Set<ColumnId>()
  const tail = new Set<ColumnId>()
  saved.forEach((id, index) => {
    if (core.has(id)) return
    if (firstCore === -1 || index < firstCore) head.add(id)
    else if (index > lastCore) tail.add(id)
  })

  const result: ColumnId[] = ["name", ...saved]
  const anchors = new Set<ColumnId>(["name", ...core])
  for (let index = 0; index < target.length; index++) {
    const id = target[index]
    if (id === "actions" || result.includes(id)) continue
    // Detrás de la vecina más cercana del orden por defecto que no se haya movido.
    let anchor: ColumnId = "name"
    for (let back = index - 1; back >= 0; back--) {
      if (anchors.has(target[back]) && result.includes(target[back])) {
        anchor = target[back]
        break
      }
    }
    let at = result.indexOf(anchor) + 1
    // Lo que se movió al principio sigue primero.
    if (anchor === "name") while (at < result.length && head.has(result[at])) at++
    result.splice(at, 0, id)
    anchors.add(id)
  }

  return [...result, "actions"]
}

/**
 * Orden final: vista propia → vista del workspace → vista vieja de este
 * navegador (localStorage, antes de V5.15) → orden por defecto.
 */
export function resolveColumnOrder(options: {
  user?: readonly string[] | null
  workspace?: readonly string[] | null
  legacy?: readonly string[] | null
}): { order: ColumnId[]; source: "user" | "workspace" | "legacy" | "default" } {
  if (options.user?.length) return { order: mergeColumnOrder(options.user) ?? DEFAULT_COLUMN_ORDER, source: "user" }
  if (options.workspace?.length) return { order: mergeColumnOrder(options.workspace) ?? DEFAULT_COLUMN_ORDER, source: "workspace" }
  if (options.legacy?.length) {
    const merged = mergeColumnOrder(options.legacy, LEGACY_COLUMN_ORDER)
    if (merged) return { order: merged, source: "legacy" }
  }
  return { order: DEFAULT_COLUMN_ORDER, source: "default" }
}

export function normalizeWidths(widths: Record<string, string> | null | undefined): Record<string, string> {
  const result: Record<string, string> = {}
  for (const [raw, width] of Object.entries(widths ?? {})) {
    const id = LEGACY_IDS[raw] ?? raw
    if (isKnownColumnId(id) && /^\d{2,4}px$/.test(width)) result[id] = width
  }
  return result
}
