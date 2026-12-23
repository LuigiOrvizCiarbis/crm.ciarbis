import { reportPeriodQuery, type ReportPeriodValue } from "@/lib/report-periods"

export interface MessageCostRow {
  kind: "individual" | "broadcast"
  channel: { id: number; name: string; type: number | null; billed: boolean }
  /** Sólo en individuales. Sin id: lo mandó la IA o una automatización (automatic) o salió del celular (phone). */
  agent: { id: number | null; name: string | null; source: "user" | "phone" | "automatic" } | null
  messages: number
  billable_messages: number
  estimated_messages: number
  cost_usd: number
  /** Parte del costo estimada con la tabla de tarifas (sin dato de Meta). */
  estimated_cost_usd: number
}

export interface MessageCostsReport {
  rows: MessageCostRow[]
  totals: {
    messages: number
    individual_messages: number
    broadcast_messages: number
    billable_messages: number
    cost_usd: number
    individual_cost_usd: number
    broadcast_cost_usd: number
    estimated_cost_usd: number
  }
  /** own: un vendedor ve sólo lo suyo. */
  scope: "team" | "own"
  range: { start: string | null; end: string; periodo: string }
}

export interface MessageRateRow {
  /** ISO 3166-1 alfa-2, o "*" para el resto de los países. */
  country: string
  marketing: number
  utility: number
  authentication: number
}

export interface MessageRates {
  rates: MessageRateRow[]
  /** false: todavía usa la tabla de referencia. */
  customized: boolean
}

async function request<T>(url: string, init?: RequestInit): Promise<T> {
  const res = await fetch(url, {
    ...init,
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    cache: "no-store",
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error(body?.message || body?.error || `Request failed (${res.status})`)
  }
  return body as T
}

export function getMessageCosts(period: ReportPeriodValue): Promise<MessageCostsReport> {
  return request<MessageCostsReport>(`/api/dashboard/message-costs?${reportPeriodQuery(period).toString()}`)
}

export async function getMessageRates(): Promise<MessageRates> {
  return (await request<{ data: MessageRates }>("/api/message-rates")).data
}

export async function updateMessageRates(rates: MessageRateRow[]): Promise<MessageRates> {
  return (await request<{ data: MessageRates }>("/api/message-rates", { method: "PUT", body: JSON.stringify({ rates }) })).data
}
