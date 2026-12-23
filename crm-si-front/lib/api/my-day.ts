import { throwApiError } from "./api-error"
import { workspaceHeaders } from "./auth-token"
import { appendListPeriod, type ListPeriod } from "@/lib/report-periods"

export interface MyDayTask {
  id: number
  name: string
  deadline: string | null
  status: string | null
  priority: string | null
  contact_name: string | null
  conversation_id: number | null
  assigned_name: string | null
}

export interface MyDayWaitingChat {
  conversation_id: number
  contact_name: string | null
  channel_type: string | null
  waiting_since: string | null
  last_message: string
  assigned_name: string | null
}

export interface MyDayQueuedMessage {
  id: number
  conversation_id: number
  contact_name: string | null
  message_type: string
  content: string
  created_at: string | null
  author_name: string | null
}

export interface MyDayStalledOpportunity {
  id: number
  title: string | null
  contact_name: string | null
  stage_id: number | null
  stage_name: string | null
  pipeline_id: number | null
  value: number | null
  currency: string | null
  last_activity_at: string | null
  conversation_id: number | null
  assigned_name: string | null
}

export interface MyDayBirthday {
  contact_id: number
  name: string | null
  phone: string | null
  /** AAAA-MM-DD del próximo cumpleaños (hoy incluido). */
  date: string
  age: number | null
  conversation_id: number | null
}

export interface MyDayFunnelStage {
  id: number
  name: string
  open_count: number
  open_value: number
  stale_count: number
}

export interface MyDay {
  scope: { team: boolean; owner_id: number | null }
  sellers: { id: number; name: string }[]
  generated_at: string
  /** Día o rango mirado (V5.28); Histórico sin límites. */
  period: { periodo: string; from: string | null; to: string | null }
  tasks: { overdue_count: number; today_count: number; overdue: MyDayTask[]; today: MyDayTask[] }
  waiting_chats: { total: number; items: MyDayWaitingChat[] }
  queued_messages: { total: number; items: MyDayQueuedMessage[] }
  stalled_opportunities: { total: number; stale_after_days: number; items: MyDayStalledOpportunity[] }
  birthdays: { today: MyDayBirthday[]; week: MyDayBirthday[] }
  funnel: {
    pipeline: { id: number; name: string } | null
    stages: MyDayFunnelStage[]
    open_count: number
    open_value: number
    won_month_count: number
    won_month_value: number
  }
}

/**
 * owner: id del vendedor (sólo Owner/Admin); null = todo el equipo.
 * period: día o rango que se mira (tareas y cumpleaños); el back arranca en Hoy.
 */
export async function getMyDay(owner: number | null, period?: ListPeriod | null): Promise<MyDay> {
  const params = new URLSearchParams()
  if (owner) params.set("owner", String(owner))
  appendListPeriod(params, period, true)
  const query = params.toString()
  const response = await fetch(`/api/my-day${query ? `?${query}` : ""}`, {
    headers: { Accept: "application/json", ...workspaceHeaders() },
    cache: "no-store",
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throwApiError(response.status, payload, "No pudimos cargar Mi día")
  return payload as MyDay
}
