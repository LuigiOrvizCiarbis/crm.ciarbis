export interface SlashCommandMatch {
  query: string
  start: number
  end: number
}

export interface HotkeyExpansionContext {
  contactName?: string | null
  userName?: string | null
  tenantName?: string | null
}

const SLASH_BODY = /[a-zA-Z0-9_-]/

/**
 * Detect a `/command` token under the cursor.
 *
 * The slash must be at the start of the value or preceded by whitespace.
 * Returns the lowercase query, plus the start/end indexes (inclusive of `/`,
 * exclusive of `end`) so callers can replace `value.slice(start, end)`.
 */
export function parseSlashCommand(value: string, cursorPos: number): SlashCommandMatch | null {
  if (cursorPos < 1) return null

  let start = cursorPos - 1
  while (start >= 0 && value[start] !== "/" && SLASH_BODY.test(value[start]!)) {
    start--
  }

  if (start < 0 || value[start] !== "/") return null

  const prev = start === 0 ? "" : value[start - 1]
  if (prev !== "" && !/\s/.test(prev)) return null

  let end = cursorPos
  while (end < value.length && SLASH_BODY.test(value[end]!)) {
    end++
  }

  const query = value.slice(start + 1, end).toLowerCase()
  return { query, start, end }
}

/**
 * Replace template variables `{{name}}` with values from the context.
 * Unknown variables collapse to an empty string.
 */
export function expandHotkey(content: string, ctx: HotkeyExpansionContext): string {
  const map = variableMap(ctx)

  return content.replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (_, key: string) => {
    return Object.prototype.hasOwnProperty.call(map, key) ? map[key] : ""
  })
}

/**
 * Variables de los botones "+ Nombre / + Vendedor / + Empresa" (y las viejas de
 * los atajos). A diferencia de expandHotkey, una variable desconocida o sin
 * valor queda tal cual: el back la resuelve al enviar (App\Support\MessageVariables).
 */
export function expandMessageVariables(content: string, ctx: HotkeyExpansionContext): string {
  const map = variableMap(ctx)

  return content.replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (token, key: string) => {
    const value = Object.prototype.hasOwnProperty.call(map, key) ? map[key] : ""
    return value !== "" ? value : token
  })
}

function variableMap(ctx: HotkeyExpansionContext): Record<string, string> {
  const contactName = ctx.contactName ?? ""
  const userName = ctx.userName ?? ""
  const tenantName = ctx.tenantName ?? ""

  return {
    contact_name: contactName,
    user_name: userName,
    tenant_name: tenantName,
    nombre: contactName,
    vendedor: userName,
    empresa: tenantName,
  }
}
