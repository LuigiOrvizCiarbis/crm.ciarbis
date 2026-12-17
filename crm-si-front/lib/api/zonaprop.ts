export interface ZonaPropConfig {
  profile_url: string | null
  // Sync diario automático.
  enabled: boolean
  // false = el servidor no tiene token de Apify: no se puede sincronizar.
  available: boolean
  // La persona ya confirmó que la dirección actual es su inmobiliaria.
  confirmed: boolean
  // Nombre de la inmobiliaria confirmada.
  publisher_name: string | null
  last_synced_at: string | null
  sync: ZonaPropSyncState | null
}

export interface ZonaPropConfigInput {
  profile_url: string
  enabled: boolean
}

// skipped/truncated/skipped_fields llegan del back pero son técnicos: la UI no los muestra.
export interface ZonaPropSyncResult {
  created: number
  // Propiedades con cambios.
  updated: number
  deactivated: number
  skipped: number
  total: number
  truncated: boolean
  skipped_fields: string[]
}

export interface ZonaPropPreview {
  publisher_name: string
  total: number
  // Hasta 3 muestras para que la persona reconozca su inmobiliaria.
  samples: { title: string; image_url: string | null }[]
  expires_at: string
  expired: boolean
}

export interface ZonaPropSyncState {
  // search = búsqueda inicial que termina en confirmación; import = actualización.
  mode: "search" | "import"
  status: "running" | "awaiting_confirmation" | "completed" | "failed"
  // En curso pero sin avance hace rato: se trata como error.
  stale: boolean
  started_at: string | null
  finished_at: string | null
  result: ZonaPropSyncResult | null
  // Mensaje final listo para mostrar.
  error: string | null
  // Solo con status awaiting_confirmation.
  preview: ZonaPropPreview | null
}

/**
 * Config de ZonaProp. forbidden = el usuario no tiene zonaprop.view ni
 * zonaprop.manage (403): la UI lo dice en vez de mostrarlo como falla de conexión.
 */
export async function getZonaPropConfig(): Promise<{ config: ZonaPropConfig | null; forbidden: boolean }> {
  const res = await fetch("/api/zonaprop-config", {
    headers: { Accept: "application/json" },
    cache: "no-store",
  })

  if (!res.ok) return { config: null, forbidden: res.status === 403 }
  const json = await res.json()
  return { config: json.data ?? null, forbidden: false }
}

export async function updateZonaPropConfig(
  input: ZonaPropConfigInput,
): Promise<{ data?: ZonaPropConfig; error?: string; fieldErrors?: Record<string, string> }> {
  const res = await fetch("/api/zonaprop-config", {
    method: "PUT",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify(input),
  })

  const json = await res.json().catch(() => ({}))
  if (!res.ok) return { error: extractError(json), fieldErrors: extractFieldErrors(json) }
  return { data: json.data }
}

/**
 * Sin confirmar inicia la búsqueda; confirmada, actualiza. Si ya hay una en
 * curso (409) también devuelve la config, para que la UI siga mostrando su progreso.
 */
export async function syncZonaPropCatalog(): Promise<{
  data?: ZonaPropConfig
  error?: string
}> {
  const res = await fetch("/api/zonaprop-config/sync", {
    method: "POST",
    headers: { Accept: "application/json" },
  })

  const json = await res.json().catch(() => ({}))
  if (res.ok || (res.status === 409 && json?.data)) return { data: json.data }
  return { error: extractError(json) }
}

/** "Sí, traer mis propiedades": importa lo encontrado en la búsqueda. */
export function confirmZonaPropPublisher(): Promise<{ data?: ZonaPropConfig; error?: string }> {
  return postAction("/api/zonaprop-config/confirm")
}

/** "No, es otra": borra la dirección y la búsqueda (vuelve al paso 1). */
export function rejectZonaPropPublisher(): Promise<{ data?: ZonaPropConfig; error?: string }> {
  return postAction("/api/zonaprop-config/reject")
}

async function postAction(path: string): Promise<{ data?: ZonaPropConfig; error?: string }> {
  const res = await fetch(path, {
    method: "POST",
    headers: { Accept: "application/json" },
  })

  const json = await res.json().catch(() => ({}))
  if (res.ok) return { data: json.data }
  return { error: extractError(json) }
}

function extractError(json: unknown): string {
  const first = Object.values(extractFieldErrors(json) ?? {})[0]
  if (first) return first
  if (json && typeof json === "object" && "message" in json && json.message) {
    return String(json.message)
  }
  return "Error"
}

// Errores de validación de Laravel ({ errors: { campo: [mensajes] } }): primer mensaje por campo.
function extractFieldErrors(json: unknown): Record<string, string> | undefined {
  if (!json || typeof json !== "object" || !("errors" in json)) return undefined
  const { errors } = json
  if (!errors || typeof errors !== "object") return undefined
  const fieldErrors: Record<string, string> = {}
  for (const [field, messages] of Object.entries(errors)) {
    if (Array.isArray(messages) && messages.length > 0) fieldErrors[field] = String(messages[0])
  }
  return Object.keys(fieldErrors).length > 0 ? fieldErrors : undefined
}
