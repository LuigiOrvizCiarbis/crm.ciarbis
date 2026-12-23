"use client"

import { useCallback, useEffect, useState, type ReactNode } from "react"
import Link from "next/link"
import { formatDistanceToNow } from "date-fns"
import { enUS, es } from "date-fns/locale"
import {
  AlarmClock,
  ArrowUpRight,
  Cake,
  CalendarClock,
  Clock,
  GitBranch,
  Hourglass,
  MessageSquare,
  RefreshCw,
  SendHorizontal,
  Sun,
  type LucideIcon,
} from "lucide-react"
import { PageHeader } from "@/components/shell/PageHeader"
import { PeriodPicker, usePeriodLabel } from "@/components/reports/PeriodPicker"
import type { ListPeriod } from "@/lib/report-periods"
import { Button } from "@/components/ui/button"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Skeleton } from "@/components/ui/skeleton"
import { useTranslation } from "@/hooks/useTranslation"
import { getMyDay, type MyDay, type MyDayBirthday, type MyDayStalledOpportunity, type MyDayTask } from "@/lib/api/my-day"
import { formatCompactCurrency } from "@/lib/currency"
import { cn } from "@/lib/utils"

const chatHref = (conversationId: number) => `/chats?chat=${conversationId}`
const stageHref = (stageId: number | null, pipelineId: number | null) =>
  stageId ? `/oportunidades?etapa=${stageId}${pipelineId ? `&embudo=${pipelineId}` : ""}` : "/oportunidades"
const opportunityHref = (opportunity: MyDayStalledOpportunity) =>
  opportunity.conversation_id ? chatHref(opportunity.conversation_id) : stageHref(opportunity.stage_id, opportunity.pipeline_id)
const birthdayHref = (birthday: MyDayBirthday) =>
  birthday.conversation_id ? chatHref(birthday.conversation_id) : `/contactos?search=${encodeURIComponent(birthday.phone || birthday.name || "")}`

const ALL = "todos"

/** Mi día arranca en Hoy; el selector cambia el día o rango de tareas y cumpleaños (V5.28). */
const TODAY: ListPeriod = { periodo: "hoy", desde: "", hasta: "" }

/** "Mi día": lo pendiente de hoy en una pantalla. Se abre desde el atajo del header (no está en el menú). */
export function MyDayView() {
  const { t, language } = useTranslation()
  const dateLocale = language === "en" ? enUS : es
  const [owner, setOwner] = useState<number | null>(null)
  const [period, setPeriod] = useState<ListPeriod>(TODAY)
  const periodLabel = usePeriodLabel()
  const isToday = period.periodo === "hoy"
  // Con Histórico y Vencidas los cumpleaños siguen siendo los de esta semana (como Hoy).
  const birthdaysThisWeek = isToday || period.periodo === "historico" || period.periodo === "vencidas"
  const [data, setData] = useState<MyDay | null>(null)
  const [status, setStatus] = useState<"loading" | "ready" | "error">("loading")

  const load = useCallback((selected: number | null, looked: ListPeriod) => {
    setStatus("loading")
    getMyDay(selected, looked)
      .then((day) => {
        setData(day)
        setStatus("ready")
      })
      .catch(() => setStatus("error"))
  }, [])

  useEffect(() => {
    load(owner, period)
  }, [load, owner, period])

  const ago = (iso: string | null) => (iso ? formatDistanceToNow(new Date(iso), { addSuffix: true, locale: dateLocale }) : "")
  const waitingFor = (iso: string | null) => (iso ? formatDistanceToNow(new Date(iso), { locale: dateLocale }) : "")
  const time = (iso: string | null) =>
    iso ? new Date(iso).toLocaleTimeString(language === "en" ? "en-US" : "es-AR", { hour: "2-digit", minute: "2-digit" }) : ""
  // Fuera de Hoy la hora sola no alcanza: va el día.
  const when = (iso: string | null) =>
    !iso ? "" : isToday ? time(iso) : new Date(iso).toLocaleString(language === "en" ? "en-US" : "es-AR", { weekday: "short", day: "numeric", month: "numeric", hour: "2-digit", minute: "2-digit" })
  const lookedLabel = periodLabel(period)
  // Título y grupo de tareas: Vencidas no repite la palabra y Histórico son todas las pendientes.
  const tasksTitle = isToday
    ? t("myDay.tasks.title")
    : period.periodo === "vencidas"
      ? t("myDay.tasks.titleOverdue")
      : period.periodo === "historico"
        ? t("myDay.tasks.titleAll")
        : t("myDay.tasks.titlePeriod", { period: lookedLabel })
  const tasksGroup = isToday ? t("myDay.tasks.today") : period.periodo === "historico" ? t("myDay.tasks.upcoming") : lookedLabel

  const team = data?.scope.team ?? false
  const showOwner = team && owner === null
  const loading = status === "loading" && !data

  const sellerFilter = team && data ? (
    <Select value={owner ? String(owner) : ALL} onValueChange={(value) => setOwner(value === ALL ? null : Number(value))}>
      <SelectTrigger className="h-8 w-[12rem]" aria-label={t("myDay.seller")}>
        <SelectValue placeholder={t("myDay.seller")} />
      </SelectTrigger>
      <SelectContent>
        <SelectItem value={ALL}>{t("myDay.allSellers")}</SelectItem>
        {data.sellers.map((seller) => (
          <SelectItem key={seller.id} value={String(seller.id)}>{seller.name}</SelectItem>
        ))}
      </SelectContent>
    </Select>
  ) : null

  const periodFilter = (
    <PeriodPicker id="my-day-period" value={period} onChange={setPeriod} future requireBothDates={false} className="max-w-[12rem]" />
  )

  const refresh = (
    <Button variant="outline" size="sm" className="h-8 gap-1.5" onClick={() => load(owner, period)} disabled={status === "loading"}>
      <RefreshCw className={cn("size-3.5", status === "loading" && "animate-spin")} aria-hidden="true" />
      <span className="hidden sm:inline">{t("myDay.refresh")}</span>
    </Button>
  )

  const subtitle = team && owner === null ? t("myDay.subtitleTeam") : t("myDay.subtitle")

  const taskRow = (task: MyDayTask, overdue: boolean) => (
    <ItemLink
      key={task.id}
      href={`/tareas?tarea=${task.id}`}
      title={task.name}
      meta={[
        overdue ? t("myDay.tasks.dueSince", { when: ago(task.deadline) }) : t("myDay.tasks.dueAt", { time: when(task.deadline) }),
        task.contact_name,
        showOwner && task.assigned_name ? t("myDay.assignedTo", { name: task.assigned_name }) : null,
      ]}
      tone={overdue ? "danger" : undefined}
    />
  )

  return (
    <div className="mx-auto w-full max-w-[1200px] space-y-4 px-4 py-4 md:px-6 lg:px-8 lg:py-6">
      <PageHeader
        title={t("myDay.title")}
        description={subtitle}
        controls={<div className="flex items-center gap-2">{periodFilter}{sellerFilter}{refresh}</div>}
        mobile={
          <div className="space-y-3">
            <div className="flex items-center gap-2">
              <Sun className="size-5 text-warning" aria-hidden="true" />
              <h1 className="text-xl font-semibold">{t("myDay.title")}</h1>
            </div>
            <p className="text-sm text-muted-foreground">{subtitle}</p>
            <div className="flex flex-wrap items-center gap-2">{periodFilter}{sellerFilter}{refresh}</div>
          </div>
        }
      />

      {status === "error" && !data ? (
        <div className="flex flex-col items-center gap-3 rounded-xl border border-border bg-card p-8 text-center">
          <p className="text-sm text-muted-foreground">{t("myDay.loadError")}</p>
          <Button size="sm" onClick={() => load(owner, period)}>{t("myDay.retry")}</Button>
        </div>
      ) : (
        <>
          <FunnelSummary data={data} loading={loading} />

          <div className={cn("grid gap-4 lg:grid-cols-2", status === "loading" && data && "opacity-60 transition-opacity")}>
            <Section
              icon={CalendarClock}
              title={tasksTitle}
              count={data ? data.tasks.overdue_count + data.tasks.today_count : undefined}
              action={{ href: "/tareas", label: t("myDay.tasks.viewAll") }}
              loading={loading}
            >
              {data && data.tasks.overdue.length + data.tasks.today.length === 0 ? (
                <Empty>{isToday ? t("myDay.tasks.empty") : t("myDay.tasks.emptyPeriod", { period: lookedLabel })}</Empty>
              ) : data ? (
                <div className="space-y-3">
                  {data.tasks.overdue.length > 0 && (
                    <Group label={t("myDay.tasks.overdue")} count={data.tasks.overdue_count} shown={data.tasks.overdue.length} icon={AlarmClock} danger>
                      {data.tasks.overdue.map((task) => taskRow(task, true))}
                    </Group>
                  )}
                  {data.tasks.today.length > 0 && (
                    <Group label={tasksGroup} count={data.tasks.today_count} shown={data.tasks.today.length}>
                      {data.tasks.today.map((task) => taskRow(task, false))}
                    </Group>
                  )}
                </div>
              ) : null}
            </Section>

            <Section
              icon={MessageSquare}
              title={t("myDay.waiting.title")}
              count={data?.waiting_chats.total}
              action={{ href: "/chats", label: t("myDay.waiting.viewAll") }}
              loading={loading}
            >
              {data && data.waiting_chats.items.length === 0 ? (
                <Empty>{t("myDay.waiting.empty")}</Empty>
              ) : data ? (
                <List total={data.waiting_chats.total} shown={data.waiting_chats.items.length}>
                  {data.waiting_chats.items.map((chat) => (
                    <ItemLink
                      key={chat.conversation_id}
                      href={chatHref(chat.conversation_id)}
                      title={chat.contact_name ?? "—"}
                      subtitle={chat.last_message}
                      meta={[
                        t("myDay.waiting.since", { when: waitingFor(chat.waiting_since) }),
                        showOwner && chat.assigned_name ? t("myDay.assignedTo", { name: chat.assigned_name }) : null,
                      ]}
                    />
                  ))}
                </List>
              ) : null}
            </Section>

            <Section
              icon={Hourglass}
              title={t("myDay.queued.title")}
              description={t("myDay.queued.hint")}
              count={data?.queued_messages.total}
              loading={loading}
            >
              {data && data.queued_messages.items.length === 0 ? (
                <Empty>{t("myDay.queued.empty")}</Empty>
              ) : data ? (
                <List total={data.queued_messages.total} shown={data.queued_messages.items.length}>
                  {data.queued_messages.items.map((message) => (
                    <ItemLink
                      key={message.id}
                      href={chatHref(message.conversation_id)}
                      icon={SendHorizontal}
                      title={message.contact_name ?? "—"}
                      subtitle={message.content || t("myDay.queued.attachment")}
                      meta={[
                        t("myDay.queued.since", { when: ago(message.created_at) }),
                        showOwner && message.author_name ? t("myDay.assignedTo", { name: message.author_name }) : null,
                      ]}
                    />
                  ))}
                </List>
              ) : null}
            </Section>

            <Section
              icon={Clock}
              title={t("myDay.stalled.title")}
              description={t("myDay.stalled.hint", { days: data?.stalled_opportunities.stale_after_days ?? 14 })}
              count={data?.stalled_opportunities.total}
              action={{ href: "/oportunidades", label: t("myDay.stalled.viewAll") }}
              loading={loading}
            >
              {data && data.stalled_opportunities.items.length === 0 ? (
                <Empty>{t("myDay.stalled.empty")}</Empty>
              ) : data ? (
                <List total={data.stalled_opportunities.total} shown={data.stalled_opportunities.items.length}>
                  {data.stalled_opportunities.items.map((opportunity) => (
                    <ItemLink
                      key={opportunity.id}
                      href={opportunityHref(opportunity)}
                      title={opportunity.contact_name ?? opportunity.title ?? "—"}
                      subtitle={[opportunity.stage_name, opportunity.title !== opportunity.contact_name ? opportunity.title : null].filter(Boolean).join(" · ")}
                      meta={[
                        t("myDay.stalled.lastActivity", { when: ago(opportunity.last_activity_at) }),
                        showOwner && opportunity.assigned_name ? t("myDay.assignedTo", { name: opportunity.assigned_name }) : null,
                      ]}
                      trailing={opportunity.value ? formatCompactCurrency(opportunity.value, opportunity.currency ?? undefined) : null}
                      tone="warning"
                    />
                  ))}
                </List>
              ) : null}
            </Section>

            <Section icon={Cake} title={t("myDay.birthdays.title")} count={data ? data.birthdays.today.length + data.birthdays.week.length : undefined} loading={loading}>
              {data && data.birthdays.today.length + data.birthdays.week.length === 0 ? (
                <Empty>{birthdaysThisWeek ? t("myDay.birthdays.empty") : t("myDay.birthdays.emptyPeriod", { period: lookedLabel })}</Empty>
              ) : data ? (
                <div className="space-y-3">
                  {data.birthdays.today.length > 0 && (
                    <Group label={t("myDay.birthdays.today")} count={data.birthdays.today.length} shown={data.birthdays.today.length} icon={Cake}>
                      {data.birthdays.today.map((birthday) => (
                        <ItemLink
                          key={birthday.contact_id}
                          href={birthdayHref(birthday)}
                          title={birthday.name ?? "—"}
                          meta={[birthday.age ? t("myDay.birthdays.turns", { age: birthday.age }) : null]}
                          tone="celebrate"
                        />
                      ))}
                    </Group>
                  )}
                  {data.birthdays.week.length > 0 && (
                    <Group label={birthdaysThisWeek ? t("myDay.birthdays.week") : lookedLabel} count={data.birthdays.week.length} shown={data.birthdays.week.length}>
                      {data.birthdays.week.map((birthday) => (
                        <ItemLink
                          key={birthday.contact_id}
                          href={birthdayHref(birthday)}
                          title={birthday.name ?? "—"}
                          meta={[
                            new Date(`${birthday.date}T12:00:00`).toLocaleDateString(language === "en" ? "en-US" : "es-AR", { weekday: "long", day: "numeric", month: "numeric" }),
                            birthday.age ? t("myDay.birthdays.turns", { age: birthday.age }) : null,
                          ]}
                        />
                      ))}
                    </Group>
                  )}
                </div>
              ) : null}
            </Section>
          </div>
        </>
      )}
    </div>
  )
}

function FunnelSummary({ data, loading }: { data: MyDay | null; loading: boolean }) {
  const { t } = useTranslation()
  if (loading || !data) return <Skeleton className="h-28 w-full rounded-xl" />

  const { funnel } = data
  const stages = funnel.stages.filter((stage) => stage.open_count > 0)
  const max = Math.max(1, ...stages.map((stage) => stage.open_count))

  return (
    <section aria-labelledby="my-day-funnel" className="rounded-xl border border-border bg-card p-4 shadow-xs md:p-5">
      <header className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="my-day-funnel" className="flex items-center gap-2 text-sm font-semibold">
          <GitBranch className="size-4 text-muted-foreground" aria-hidden="true" />
          {t("myDay.funnel.title")}
          {funnel.pipeline && <span className="font-normal text-muted-foreground">· {funnel.pipeline.name}</span>}
        </h2>
        <Link href="/oportunidades" className="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
          {t("myDay.funnel.viewAll")}
          <ArrowUpRight className="size-3.5" aria-hidden="true" />
        </Link>
      </header>

      <dl className="mt-3 grid grid-cols-3 gap-3">
        <Stat label={t("myDay.funnel.open")} value={funnel.open_count.toLocaleString("es-AR")} />
        <Stat label={t("myDay.funnel.openValue")} value={formatCompactCurrency(funnel.open_value)} />
        <Stat label={t("myDay.funnel.wonMonth")} value={`${funnel.won_month_count.toLocaleString("es-AR")} · ${formatCompactCurrency(funnel.won_month_value)}`} />
      </dl>

      {stages.length === 0 ? (
        <p className="mt-3 text-xs text-muted-foreground">{t("myDay.funnel.empty")}</p>
      ) : (
        <ul className="mt-3 flex gap-2 overflow-x-auto pb-1">
          {stages.map((stage) => (
            <li key={stage.id} className="min-w-[8.5rem] flex-1">
              <Link
                href={stageHref(stage.id, funnel.pipeline?.id ?? null)}
                className="block rounded-lg border border-border px-3 py-2 transition-colors hover:bg-muted/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              >
                <span className="block truncate text-xs text-muted-foreground">{stage.name}</span>
                <span className="mt-0.5 block text-sm font-semibold tabular-nums">{stage.open_count.toLocaleString("es-AR")}</span>
                <span className="mt-1.5 block h-1.5 rounded-full bg-muted" aria-hidden="true">
                  <span className="flex h-full overflow-hidden rounded-full" style={{ width: `${(stage.open_count / max) * 100}%` }}>
                    <span className="h-full bg-chart-2" style={{ flexGrow: stage.open_count - stage.stale_count }} />
                    <span className="h-full bg-warning" style={{ flexGrow: stage.stale_count }} />
                  </span>
                </span>
                {stage.stale_count > 0 && (
                  <span className="mt-1 block text-[11px] text-warning">{t("myDay.funnel.stalled", { count: stage.stale_count })}</span>
                )}
              </Link>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div className="min-w-0">
      <dt className="truncate text-xs text-muted-foreground">{label}</dt>
      <dd className="truncate text-lg font-semibold tabular-nums">{value}</dd>
    </div>
  )
}

interface SectionProps {
  icon: LucideIcon
  title: string
  description?: string
  count?: number
  action?: { href: string; label: string }
  loading: boolean
  children: ReactNode
}

function Section({ icon: Icon, title, description, count, action, loading, children }: SectionProps) {
  return (
    <section className="flex min-w-0 flex-col rounded-xl border border-border bg-card p-4 shadow-xs md:p-5">
      <header className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 className="flex items-center gap-2 text-sm font-semibold">
            <Icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            <span className="truncate">{title}</span>
            {count !== undefined && count > 0 && (
              <span className="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-primary">{count.toLocaleString("es-AR")}</span>
            )}
          </h2>
          {description && <p className="mt-1 text-xs text-muted-foreground">{description}</p>}
        </div>
        {action && (
          <Link href={action.href} className="inline-flex shrink-0 items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
            {action.label}
            <ArrowUpRight className="size-3.5" aria-hidden="true" />
          </Link>
        )}
      </header>
      <div className="mt-3 min-h-0 flex-1">
        {loading ? (
          <div className="space-y-2">
            <Skeleton className="h-10 w-full" />
            <Skeleton className="h-10 w-full" />
            <Skeleton className="h-10 w-2/3" />
          </div>
        ) : (
          children
        )}
      </div>
    </section>
  )
}

function Group({ label, count, shown, icon: Icon, danger, children }: { label: string; count: number; shown: number; icon?: LucideIcon; danger?: boolean; children: ReactNode }) {
  return (
    <div>
      <p className={cn("mb-1 flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide", danger ? "text-destructive" : "text-muted-foreground")}>
        {Icon && <Icon className="size-3.5" aria-hidden="true" />}
        {label}
        <span className="tabular-nums">({count.toLocaleString("es-AR")})</span>
      </p>
      <List total={count} shown={shown}>{children}</List>
    </div>
  )
}

function List({ total, shown, children }: { total: number; shown: number; children: ReactNode }) {
  const { t } = useTranslation()
  return (
    <>
      <ul className="max-h-[22rem] divide-y divide-border overflow-y-auto overscroll-contain rounded-lg border border-border">{children}</ul>
      {total > shown && <p className="mt-1.5 text-[11px] text-muted-foreground">{t("myDay.showingFirst", { shown, total })}</p>}
    </>
  )
}

interface ItemLinkProps {
  href: string
  title: string
  subtitle?: string | null
  meta?: (string | null | undefined)[]
  trailing?: string | null
  icon?: LucideIcon
  tone?: "danger" | "warning" | "celebrate"
}

function ItemLink({ href, title, subtitle, meta = [], trailing, icon: Icon, tone }: ItemLinkProps) {
  const details = meta.filter(Boolean).join(" · ")
  return (
    <li>
      <Link
        href={href}
        className="flex items-start gap-3 px-3 py-2.5 transition-colors hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none"
      >
        <span
          className={cn(
            "mt-1.5 size-2 shrink-0 rounded-full",
            tone === "danger" ? "bg-destructive" : tone === "warning" ? "bg-warning" : tone === "celebrate" ? "bg-pink-500" : "bg-primary/40",
          )}
          aria-hidden="true"
        />
        <span className="min-w-0 flex-1">
          <span className="flex items-center gap-1.5">
            {Icon && <Icon className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />}
            <span className="truncate text-sm font-medium">{title}</span>
          </span>
          {subtitle ? <span className="mt-0.5 line-clamp-1 text-xs text-muted-foreground">{subtitle}</span> : null}
          {details ? <span className={cn("mt-0.5 block text-[11px]", tone === "danger" ? "text-destructive" : "text-muted-foreground")}>{details}</span> : null}
        </span>
        {trailing ? <span className="shrink-0 text-xs font-semibold tabular-nums">{trailing}</span> : null}
        <ArrowUpRight className="mt-0.5 size-3.5 shrink-0 text-muted-foreground/60" aria-hidden="true" />
      </Link>
    </li>
  )
}

function Empty({ children }: { children: ReactNode }) {
  return <p className="rounded-lg border border-dashed border-border px-3 py-6 text-center text-sm text-muted-foreground">{children}</p>
}
