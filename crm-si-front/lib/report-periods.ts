import { addMonths, format, parse } from "date-fns"

/**
 * Selector estándar de "Períodos" del CRM (mismo orden que el filtro de fecha del Embudo, más
 * ayer, quincena e histórico). "mes" es la navegación ‹ Dic. 2026 ›. El back resuelve los rangos
 * en App\Support\ReportPeriod: sumar uno acá y allá alcanza.
 */
export const REPORT_PERIODS = [
  "hoy",
  "ayer",
  "esta-semana",
  "semana-pasada",
  "quincena",
  "este-mes",
  "mes-pasado",
  "ultimos-3-meses",
  "ultimos-6-meses",
  "este-ano",
  "ano-pasado",
  "historico",
  "personalizado",
] as const

export type ReportPeriodo = "mes" | (typeof REPORT_PERIODS)[number]

export interface ReportPeriodValue {
  periodo: ReportPeriodo
  /** AAAA-MM, con periodo "mes". */
  mes: string
  /** AAAA-MM-DD, con periodo "personalizado". */
  desde: string
  hasta: string
}

export const currentMonth = (): string => format(new Date(), "yyyy-MM")

export function defaultReportPeriod(): ReportPeriodValue {
  const today = format(new Date(), "yyyy-MM-dd")
  return { periodo: "mes", mes: currentMonth(), desde: today.slice(0, 8) + "01", hasta: today }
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
