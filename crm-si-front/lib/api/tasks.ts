import { throwApiError } from "./api-error"
import type { AiBookingStatus, Task } from "@/lib/types/task"

export interface TaskPayload {
  name?: string
  status?: Task["status"]
  priority?: Task["priority"]
  type?: Task["type"]
  deadline?: string | null
  start_date?: string | null
  description?: string | null
  assigned_to?: number | null
  contact_id?: number | null
  conversation_id?: number | null
  opportunity_id?: number | null
  reminders?: Task["reminders"]
  recurrence?: string | null
  depends_on?: string[]
  checklist?: Task["checklist"]
  attachments?: Task["attachments"]
  synced_calendars?: string[]
  completed_at?: string | null
  starts_at?: string | null
  ends_at?: string | null
  meeting_timezone?: string | null
  meeting_guest_email?: string | null
}

function relationFromApi(apiTask: any): Task["relatedTo"] {
  if (apiTask.opportunity_id || apiTask.opportunity) {
    return {
      kind: "pipeline",
      id: String(apiTask.opportunity_id ?? apiTask.opportunity?.id),
      label: apiTask.opportunity?.title ?? "Oportunidad",
    }
  }

  if (apiTask.conversation_id || apiTask.conversation) {
    return {
      kind: "chat",
      id: String(apiTask.conversation_id ?? apiTask.conversation?.id),
      label: apiTask.conversation?.contact?.name ?? apiTask.conversation?.last_message_content ?? "Chat",
    }
  }

  if (apiTask.contact_id || apiTask.contact) {
    return {
      kind: "contact",
      id: String(apiTask.contact_id ?? apiTask.contact?.id),
      label: apiTask.contact?.name ?? "Contacto",
    }
  }

  return undefined
}

export function normalizeTask(apiTask: any): Task {
  return {
    id: String(apiTask.id),
    name: apiTask.name,
    status: apiTask.status,
    priority: apiTask.priority,
    type: apiTask.type,
    deadline: apiTask.deadline ?? undefined,
    startDate: apiTask.start_date ?? undefined,
    assignee: apiTask.assigned_user?.name ?? "Sin asignar",
    assignedToId: apiTask.assigned_to ?? null,
    relatedTo: relationFromApi(apiTask),
    reminders: apiTask.reminders ?? [],
    recurrence: apiTask.recurrence ?? undefined,
    dependsOn: apiTask.depends_on ?? [],
    checklist: apiTask.checklist ?? [],
    attachments: apiTask.attachments ?? [],
    description: apiTask.description ?? undefined,
    createdAt: apiTask.created_at,
    updatedAt: apiTask.updated_at,
    completedAt: apiTask.completed_at ?? undefined,
    syncedCalendars: apiTask.synced_calendars ?? [],
    startsAt: apiTask.starts_at ?? undefined,
    endsAt: apiTask.ends_at ?? undefined,
    meetingTimezone: apiTask.meeting_timezone ?? undefined,
    meetingGuestEmail: apiTask.meeting_guest_email ?? undefined,
    aiBookingStatus: apiTask.ai_booking_status ?? null,
    aiRescheduleStartsAt: apiTask.ai_reschedule_starts_at ?? null,
    aiRescheduleEndsAt: apiTask.ai_reschedule_ends_at ?? null,
    calendarSync: apiTask.calendar_sync
      ? {
          status: apiTask.calendar_sync.status,
          htmlLink: apiTask.calendar_sync.html_link ?? null,
          meetLink: apiTask.calendar_sync.meet_link ?? null,
          lastError: apiTask.calendar_sync.last_error ?? null,
          syncedAt: apiTask.calendar_sync.synced_at ?? null,
        }
      : null,
  }
}

export interface TaskFilters {
  conversationId?: number
  aiBookingStatus?: AiBookingStatus
  aiReschedulePending?: boolean
}

/** Tope de páginas de 100 que trae la lista de Tareas (2000 tareas). */
const MAX_TASK_PAGES = 20

/**
 * Todas las tareas visibles, página por página. Antes traía sólo las primeras 100 (ordenadas por
 * vencimiento): con más, los filtros de fechas futuras de Tareas (Próxima semana, Próximo mes)
 * quedaban vacíos.
 */
export async function getTasks(filters?: TaskFilters): Promise<Task[]> {
  const params = new URLSearchParams({ per_page: "100" })
  if (filters?.conversationId !== undefined) params.set("conversation_id", String(filters.conversationId))
  if (filters?.aiBookingStatus) params.set("ai_booking_status", filters.aiBookingStatus)
  if (filters?.aiReschedulePending) params.set("ai_reschedule_pending", "1")

  const tasks: Task[] = []
  for (let page = 1; page <= MAX_TASK_PAGES; page++) {
    params.set("page", String(page))
    const response = await fetch(`/api/tasks?${params.toString()}`, {
      headers: {
        Accept: "application/json",
      },
      cache: "no-store",
    })

    const payload = await response.json().catch(() => ({}))
    if (!response.ok) {
      throwApiError(response.status, payload, "Error al cargar tareas")
    }

    tasks.push(...(payload.data ?? []).map(normalizeTask))
    const lastPage = Number(payload.meta?.last_page ?? 1)
    if (!Number.isFinite(lastPage) || page >= lastPage) break
  }

  return tasks
}

export async function createTask(body: TaskPayload): Promise<Task> {
  const response = await fetch("/api/tasks", {
    method: "POST",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al crear tarea")
  }

  return normalizeTask(payload.data)
}

export async function updateTask(taskId: string, body: TaskPayload): Promise<Task> {
  const response = await fetch(`/api/tasks/${taskId}`, {
    method: "PUT",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al actualizar tarea")
  }

  return normalizeTask(payload.data)
}

export async function deleteTask(taskId: string): Promise<void> {
  const response = await fetch(`/api/tasks/${taskId}`, {
    method: "DELETE",
    headers: {
      Accept: "application/json",
    },
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, "Error al eliminar tarea")
  }
}

export interface AiBookingDecisionResult {
  task: Task
  contactNotified: boolean
}

async function decideAiBooking(
  taskId: string,
  action: "approve" | "reject" | "reschedule/approve" | "reschedule/reject",
  fallbackMessage: string,
): Promise<AiBookingDecisionResult> {
  const response = await fetch(`/api/tasks/${taskId}/ai-booking/${action}`, {
    method: "POST",
    headers: {
      Accept: "application/json",
    },
  })

  const payload = await response.json().catch(() => ({}))
  if (!response.ok) {
    throwApiError(response.status, payload, fallbackMessage)
  }

  return {
    task: normalizeTask(payload.data),
    contactNotified: Boolean(payload.contact_notified),
  }
}

export function approveAiBooking(taskId: string): Promise<AiBookingDecisionResult> {
  return decideAiBooking(taskId, "approve", "Error al aceptar el turno")
}

export function rejectAiBooking(taskId: string): Promise<AiBookingDecisionResult> {
  return decideAiBooking(taskId, "reject", "Error al rechazar el turno")
}

export function approveAiReschedule(taskId: string): Promise<AiBookingDecisionResult> {
  return decideAiBooking(taskId, "reschedule/approve", "Error al aceptar el cambio de turno")
}

export function rejectAiReschedule(taskId: string): Promise<AiBookingDecisionResult> {
  return decideAiBooking(taskId, "reschedule/reject", "Error al rechazar el cambio de turno")
}
