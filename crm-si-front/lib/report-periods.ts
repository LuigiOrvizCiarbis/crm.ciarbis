import { addDays, addMonths, endOfMonth, format, parse, startOfMonth, startOfWeek, startOfYear, subMonths } from "date-fns"

/**
 * Selector estándar de "Períodos" del CRM (V5.27). Lo usan Métricas, Embudo, Tareas,
 * Notificaciones y Mensajes y costos. El back resuelve los rangos en App\Support\ReportPeriod:
 * sumar un período acá y allá alcanza. La semana arranca el lunes y "hoy" es el de la zona
 * horaria del tenant (`user.tenant.timezone`).
 */

/** Grilla de fechas pasadas, en el orden en que se muestra. */
export const PAST_PERIOD_GROUPS = [
  { key: "dias", periods: ["hoy", "ayer"] },
  { key: "ultimos", periods: ["ultimos-7-dias", "ultimos-15-dias", "ultimos-30-dias"] },
  { key: "semana", periods: ["esta-semana", "semana-pasada"] },
  { key: "quincena", periods: ["esta-quincena", "quincena-anterior"] },
  { key: "mes", periods: ["este-mes", "mes-pasado", "ultimos-3-meses", "ultimos-6-meses"] },
  { key: "ano", periods: ["este-ano", "ano-pasado"] },
  { key: "otros", periods: ["historico", "personalizado"] },
] as const

/** Sólo donde hay fechas futuras (tareas, cumpleaños, recordatorios). */
export const FUTURE_PERIOD_GROUP = { key: "futuro", periods: ["manana", "proxima-semana", "proximo-mes", "vencidas"] } as const

export type PastPeriod = (typeof PAST_PERIOD_GROUPS)[number]["periods"][number]
export type FuturePeriod = (typeof FUTURE_PERIOD_GROUP)["periods"][number]
export type Period = PastPeriod | FuturePeriod

export const REPORT_PERIODS: readonly PastPeriod[] = PAST_PERIOD_GROUPS.flatMap((group) => group.periods)
export const FUTURE_PERIODS: readonly FuturePeriod[] = FUTURE_PERIOD_GROUP.periods

/** "mes" es la navegación ‹ Dic. 2026 › de Mensajes y costos y Notificaciones. */
export type ReportPeriodo = "mes" | PastPeriod

/**
 * Valores viejos (filtros guardados, selectores anteriores) → el período nuevo más parecido.
 * Selector V5.21 ("quincena"), Panel ("este-trimestre"), Embudo V5.11 (claves en inglés) y
 * el filtro de vencimiento de Tareas.
 */
export const LEGACY_PERIODS: Record<string, Period> = {
  quincena: "esta-quincena",
  "este-trimestre": "ultimos-3-meses",
  all: "historico",
  today: "hoy",
  week: "esta-semana",
  last_week: "semana-pasada",
  month: "este-mes",
  last_month: "mes-pasado",
  last_3_months: "ultimos-3-meses",
  last_6_months: "ultimos-6-meses",
  year: "este-ano",
  last_year: "ano-pasado",
  custom: "personalizado",
  overdue: "vencidas",
  "this-week": "esta-semana",
  "next-7-days": "proxima-semana",
}

const ALL_PERIODS = new Set<string>([...REPORT_PERIODS, ...FUTURE_PERIODS])

export function isPeriod(value: unknown): value is Period {
  return typeof value === "string" && ALL_PERIODS.has(value)
}

/** El período vigente para un valor guardado (nuevo o viejo); null si no se reconoce. */
export function normalizePeriod(value: unknown): Period | null {
  if (isPeriod(value)) return value
  if (typeof value === "string" && Object.prototype.hasOwnProperty.call(LEGACY_PERIODS, value)) return LEGACY_PERIODS[value]
  return null
}

export interface ReportPeriodValue {
  periodo: ReportPeriodo
  /** AAAA-MM, con periodo "mes". */
  mes: string
  /** AAAA-MM-DD, con periodo "personalizado". */
  desde: string
  hasta: string
}

/** Zona de la app cuando todavía no se conoce la del tenant: la misma que usa el back por defecto. */
export const DEFAULT_TIMEZONE = "America/Argentina/Buenos_Aires"

function validTimezone(timezone: string | null | undefined): string {
  if (!timezone) return DEFAULT_TIMEZONE
  try {
    new Intl.DateTimeFormat("en-CA", { timeZone: timezone })
    return timezone
  } catch {
    return DEFAULT_TIMEZONE
  }
}

/** AAAA-MM-DD de un instante en la zona dada. */
export function dateInZone(date: Date | string, timezone?: string | null): string {
  const instant = typeof date === "string" ? new Date(date) : date
  return new Intl.DateTimeFormat("en-CA", {
    timeZone: validTimezone(timezone),
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(instant)
}

export const todayInZone = (timezone?: string | null, now: Date = new Date()): string => dateInZone(now, timezone)

export const currentMonth = (timezone?: string | null): string => todayInZone(timezone).slice(0, 7)

export function defaultReportPeriod(timezone?: string | null): ReportPeriodValue {
  const today = todayInZone(timezone)
  return { periodo: "mes", mes: today.slice(0, 7), desde: today.slice(0, 8) + "01", hasta: today }
}

export function shiftMonth(mes: string, delta: number): string {
  return format(addMonths(parse(mes, "yyyy-MM", new Date()), delta), "yyyy-MM")
}

/** "Dic. 2026" (es) / "Dec. 2026" (en). */
export function monthLabel(mes: string, language: string): string {
  const date = parse(mes, "yyyy-MM", new Date())
  const month = new Intl.DateTimeFormat(language === "en" ? "en-US" : "es-AR", { month: "short" }).format(date).replace(/\.$/, "")
  return `${month.charAt(0).toUpperCase()}${month.slice(1)}. ${date.getFullYear()}`
}

/** "23/12" (mismo año que hoy) o "23/12/25": corto, para el botón. */
export function shortDate(value: string, today: string): string {
  const [year, month, day] = value.split("-")
  if (!year || !month || !day) return value
  return year === today.slice(0, 4) ? `${day}/${month}` : `${day}/${month}/${year.slice(2)}`
}

const toDay = (value: string): Date => parse(value, "yyyy-MM-dd", new Date())
const fromDay = (date: Date): string => format(date, "yyyy-MM-dd")

/**
 * Días (AAAA-MM-DD, ambos incluidos) de un período, como los calcula el back; null = sin límite.
 * Sirve para filtrar en el navegador (Tareas). "vencidas" acá termina ayer; quien compara con la
 * hora exacta (una tarea que vence hoy a las 9) lo resuelve aparte.
 */
export function periodDays(
  periodo: Period,
  custom: { desde: string; hasta: string },
  timezone?: string | null,
  now: Date = new Date(),
): { from: string | null; to: string | null } {
  const today = toDay(todayInZone(timezone, now))
  const week = startOfWeek(today, { weekStartsOn: 1 })
  const month = startOfMonth(today)
  const lastMonth = subMonths(month, 1)
  const nextMonth = addMonths(month, 1)
  const fortnightEnd = addDays(month, 14)
  const range = (from: Date | null, to: Date | null) => ({ from: from && fromDay(from), to: to && fromDay(to) })

  switch (periodo) {
    case "hoy": return range(today, today)
    case "ayer": return range(addDays(today, -1), addDays(today, -1))
    case "ultimos-7-dias": return range(addDays(today, -6), today)
    case "ultimos-15-dias": return range(addDays(today, -14), today)
    case "ultimos-30-dias": return range(addDays(today, -29), today)
    case "esta-semana": return range(week, addDays(week, 6))
    case "semana-pasada": return range(addDays(week, -7), addDays(week, -1))
    case "esta-quincena": return today.getDate() <= 15 ? range(month, fortnightEnd) : range(addDays(month, 15), endOfMonth(month))
    case "quincena-anterior":
      return today.getDate() <= 15 ? range(addDays(lastMonth, 15), endOfMonth(lastMonth)) : range(month, fortnightEnd)
    case "este-mes": return range(month, endOfMonth(month))
    case "mes-pasado": return range(lastMonth, endOfMonth(lastMonth))
    case "ultimos-3-meses": return range(subMonths(today, 3), today)
    case "ultimos-6-meses": return range(subMonths(today, 6), today)
    case "este-ano": return range(startOfYear(today), new Date(today.getFullYear(), 11, 31))
    case "ano-pasado": return range(new Date(today.getFullYear() - 1, 0, 1), new Date(today.getFullYear() - 1, 11, 31))
    case "historico": return { from: null, to: null }
    case "manana": return range(addDays(today, 1), addDays(today, 1))
    case "proxima-semana": return range(addDays(week, 7), addDays(week, 13))
    case "proximo-mes": return range(nextMonth, endOfMonth(nextMonth))
    case "vencidas": return range(null, addDays(today, -1))
    case "personalizado": return { from: custom.desde || null, to: custom.hasta || null }
  }
}

/** Query string para el back; "personalizado" sin fechas completas cae al mes. */
export function reportPeriodQuery(value: ReportPeriodValue): URLSearchParams {
  const params = new URLSearchParams()
  if (value.periodo === "personalizado" && (!value.desde || !value.hasta)) {
    params.set("periodo", "mes")
    params.set("mes", value.mes)
    return params
  }
  params.set("periodo", value.periodo)
  if (value.periodo === "mes") params.set("mes", value.mes)
  if (value.periodo === "personalizado") {
    params.set("desde", value.desde)
    params.set("hasta", value.hasta)
  }
  return params
}

/**
 * Filtro de fecha de un listado (Contactos, Chats, Difusiones, Mi día, V5.28):
 * lo filtra el back, así funciona con la paginación. Mismo formato que el
 * valor del PeriodPicker.
 */
export interface ListPeriod {
  periodo: Period
  /** AAAA-MM-DD; sólo con "personalizado" (alcanza con uno de los dos). */
  desde: string
  hasta: string
}

/** Sin filtro: el valor por defecto de los listados (Mi día arranca en Hoy). */
export const HISTORIC_PERIOD: ListPeriod = { periodo: "historico", desde: "", hasta: "" }

/** ¿Filtra algo? Histórico o Personalizado sin fechas, no. */
export function isListPeriodActive(value: ListPeriod | null | undefined): value is ListPeriod {
  if (!value || value.periodo === "historico") return false
  return value.periodo !== "personalizado" || Boolean(value.desde || value.hasta)
}

/**
 * Suma `periodo` (y `desde`/`hasta` en Personalizado) a la query. Sin filtro
 * no agrega nada, salvo `always` (Mi día manda siempre el que se mira).
 */
export function appendListPeriod(params: URLSearchParams, value: ListPeriod | null | undefined, always = false): void {
  if (!value || (!always && !isListPeriodActive(value))) return
  params.set("periodo", value.periodo)
  if (value.periodo === "personalizado") {
    if (value.desde) params.set("desde", value.desde)
    if (value.hasta) params.set("hasta", value.hasta)
  }
}

/** Lee el filtro de una URL o de un filtro guardado; valores viejos van al más parecido. */
export function listPeriodFromParams(params: Pick<URLSearchParams, "get">, fallback: ListPeriod = HISTORIC_PERIOD): ListPeriod {
  const periodo = normalizePeriod(params.get("periodo"))
  if (!periodo) return fallback
  const day = (value: string | null) => (value && /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : "")
  return periodo === "personalizado"
    ? { periodo, desde: day(params.get("desde")), hasta: day(params.get("hasta")) }
    : { periodo, desde: "", hasta: "" }
}

/**
 * ¿El instante cae en el período? Por día en la zona del tenant, como el back.
 * Lo usan las listas que reciben chats nuevos en vivo para no mostrar uno que
 * ya no corresponde.
 */
export function isInListPeriod(date: Date | string | null | undefined, value: ListPeriod | null | undefined, timezone?: string | null): boolean {
  if (!isListPeriodActive(value)) return true
  if (!date) return false
  const { from, to } = periodDays(value.periodo, { desde: value.desde, hasta: value.hasta }, timezone)
  const day = dateInZone(date, timezone)
  return (!from || day >= from) && (!to || day <= to)
}
