import { throwApiError } from "./api-error"
import { workspaceHeaders } from "./auth-token"
import type { ProfilePreferences } from "./profile"

export type NotificationType =
  | "message.received"
  | "conversation.assigned"
  | "conversation.unassigned"
  | "conversation.created"
  | "channel.responsible_assigned"
  | "channel.chats_handed_over"
  | "handoff.requested"
  | "task.assigned"
  | "import.completed"
  | "import.failed"
  | "channel.token_invalid"
  | "trial.expiring"
  | "scheduled_message.failed"
  | "lead.stage_suggested"
  | "lead.stage_changed"
  | "zonaprop.found"
  | "zonaprop.failed"
  | "task.due_soon"
  | "task.overdue"
  | "contact.birthday"
  | "scheduled_message.released"

export const NOTIFICATION_TYPES: NotificationType[] = [
  "message.received",
  "conversation.assigned",
  "conversation.unassigned",
  "conversation.created",
  "channel.responsible_assigned",
  "channel.chats_handed_over",
  "handoff.requested",
  "task.assigned",
  "import.completed",
  "import.failed",
  "channel.token_invalid",
  "trial.expiring",
  "scheduled_message.failed",
  "lead.stage_suggested",
  "lead.stage_changed",
  "zonaprop.found",
  "zonaprop.failed",
  "task.due_soon",
  "task.overdue",
  "contact.birthday",
  "scheduled_message.released",
]

/** Grupos del filtro de la página de notificaciones. */
export const NOTIFICATION_GROUPS: Record<"chats" | "tasks" | "birthdays" | "pipeline" | "system", NotificationType[]> = {
  chats: [
    "message.received",
    "conversation.assigned",
    "conversation.unassigned",
    "conversation.created",
    "channel.chats_handed_over",
    "handoff.requested",
    "scheduled_message.failed",
    "scheduled_message.released",
  ],
  tasks: ["task.assigned", "task.due_soon", "task.overdue"],
  birthdays: ["contact.birthday"],
  pipeline: ["lead.stage_suggested", "lead.stage_changed"],
  system: [
    "channel.responsible_assigned",
    "channel.token_invalid",
    "import.completed",
    "import.failed",
    "trial.expiring",
    "zonaprop.found",
    "zonaprop.failed",
  ],
}

export type NotificationGroup = keyof typeof NOTIFICATION_GROUPS

/** Campos que arma DomainNotifier / NotifyInboundMessageJob; cada tipo usa un subconjunto. */
export interface AppNotificationData {
  url?: string
  conversation_id?: number
  contact_name?: string | null
  preview?: string
  actor_name?: string | null
  summary?: string | null
  task_name?: string
  /** Vencimiento de la tarea (task.assigned, task.due_soon, task.overdue). */
  deadline?: string | null
  filename?: string | null
  channel_name?: string
  /** Chats que pasaron al responsable (channel.chats_handed_over). */
  count?: number
  days_left?: number
  error_message?: string | null
  /** Calificador de IA: de qué etapa a cuál y por qué. */
  from_stage?: string | null
  to_stage?: string | null
  reason?: string | null
  /** ZonaProp: inmobiliaria encontrada (found) o mensaje final listo para mostrar (failed). */
  publisher_name?: string
  total?: number
  error?: string
  [key: string]: unknown
}

export interface AppNotification {
  id: number
  tenant_id: number
  type: NotificationType
  group_key: string | null
  data: AppNotificationData
  count: number
  read_at: string | null
  created_at: string
  updated_at: string
}

export interface NotificationPreferences {
  types: Record<NotificationType, boolean>
  sound: boolean
  browser: boolean
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(path, {
    ...options,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
      ...options.headers,
    },
    cache: "no-store",
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al procesar notificaciones")
  }

  return payload as T
}

export interface NotificationListFilters {
  unread?: boolean
  types?: NotificationType[]
  /** Query del selector estándar de Períodos (reportPeriodQuery). */
  period?: URLSearchParams
  perPage?: number
}

export function getNotifications(cursor?: string | null, filters: NotificationListFilters = {}) {
  const query = new URLSearchParams(filters.period)
  if (cursor) query.set("cursor", cursor)
  if (filters.unread) query.set("unread", "1")
  if (filters.perPage) query.set("per_page", String(filters.perPage))
  for (const type of filters.types ?? []) query.append("types[]", type)
  return request<{ data: AppNotification[]; next_cursor: string | null; unread_count: number }>(
    `/api/notifications${query.toString() ? `?${query}` : ""}`,
  )
}

export function markNotificationRead(id: number) {
  return request<{ unread_count: number }>(`/api/notifications/${id}/read`, { method: "POST" })
}

export function markAllNotificationsRead() {
  return request<{ unread_count: number }>("/api/notifications/read-all", { method: "POST" })
}

export function markNotificationGroupRead(groupKey: string) {
  return request<{ unread_count: number }>("/api/notifications/read-group", {
    method: "POST",
    body: JSON.stringify({ group_key: groupKey }),
  })
}

export async function updateNotificationPreferences(input: Partial<NotificationPreferences>) {
  const payload = await request<{ data: { preferences: ProfilePreferences & { notifications: NotificationPreferences } } }>(
    "/api/profile/notification-preferences",
    { method: "PUT", body: JSON.stringify(input) },
  )
  return payload.data.preferences
}
