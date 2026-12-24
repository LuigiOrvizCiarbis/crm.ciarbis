"use client"

import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { formatDistanceToNow } from "date-fns"
import { enUS, es } from "date-fns/locale"
import { Bell, Check, CheckCheck, Loader2 } from "lucide-react"
import { ATTENTION_TYPES, goToNotificationUrl, notificationIcon } from "@/components/notifications/NotificationsPanel"
import { ReportPeriodPicker } from "@/components/reports/ReportPeriodPicker"
import { PageHeader } from "@/components/shell/PageHeader"
import { Button } from "@/components/ui/button"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useTranslation } from "@/hooks/useTranslation"
import {
  NOTIFICATION_GROUPS,
  getNotifications,
  type AppNotification,
  type NotificationGroup,
} from "@/lib/api/notifications"
import { describeNotification } from "@/lib/notificationPresentation"
import { defaultReportPeriod, reportPeriodQuery, type ReportPeriodValue } from "@/lib/report-periods"
import { cn } from "@/lib/utils"
import { useNotificationsStore } from "@/store/useNotificationsStore"

const ALL = "todos"

/** Todas las notificaciones (el "Ver todas" de la campana), con filtro por estado, tipo y período. */
export function NotificationsPageView() {
  const { t, language } = useTranslation()
  const router = useRouter()
  const dateLocale = language === "en" ? enUS : es
  const unreadCount = useNotificationsStore((state) => state.unreadCount)
  const markReadInStore = useNotificationsStore((state) => state.markRead)
  const markAllReadInStore = useNotificationsStore((state) => state.markAllRead)

  const [onlyUnread, setOnlyUnread] = useState(false)
  const [group, setGroup] = useState<NotificationGroup | typeof ALL>(ALL)
  // Por defecto todo el histórico: es la bandeja completa, no un reporte.
  const [period, setPeriod] = useState<ReportPeriodValue>(() => ({ ...defaultReportPeriod(), periodo: "historico" }))
  const [items, setItems] = useState<AppNotification[]>([])
  const [cursor, setCursor] = useState<string | null>(null)
  const [status, setStatus] = useState<"loading" | "ready" | "error">("loading")
  const [loadingMore, setLoadingMore] = useState(false)
  const request = useRef(0)

  const filters = useMemo(
    () => ({
      unread: onlyUnread,
      types: group === ALL ? undefined : NOTIFICATION_GROUPS[group],
      period: reportPeriodQuery(period),
      perPage: 30,
    }),
    [onlyUnread, group, period],
  )

  const load = useCallback(() => {
    const id = ++request.current
    setStatus("loading")
    getNotifications(null, filters)
      .then((page) => {
        if (id !== request.current) return
        setItems(page.data)
        setCursor(page.next_cursor)
        setStatus("ready")
      })
      .catch(() => id === request.current && setStatus("error"))
  }, [filters])

  useEffect(() => {
    load()
  }, [load])

  const loadMore = () => {
    if (!cursor || loadingMore) return
    const id = request.current
    setLoadingMore(true)
    getNotifications(cursor, filters)
      .then((page) => {
        if (id !== request.current) return
        setItems((current) => {
          const known = new Set(current.map((item) => item.id))
          return [...current, ...page.data.filter((item) => !known.has(item.id))]
        })
        setCursor(page.next_cursor)
      })
      .catch(() => {})
      .finally(() => setLoadingMore(false))
  }

  const markLocal = (ids: number[] | null) => {
    const now = new Date().toISOString()
    setItems((current) =>
      current
        .map((item) => (!item.read_at && (ids === null || ids.includes(item.id)) ? { ...item, read_at: now } : item))
        // Con "Sin leer" la marcada sale de la lista.
        .filter((item) => !onlyUnread || !item.read_at),
    )
  }

  const markRead = (notification: AppNotification) => {
    if (notification.read_at) return
    markLocal([notification.id])
    markReadInStore(notification.id).catch(() => load())
  }

  const markAll = () => {
    markLocal(null)
    markAllReadInStore().catch(() => load())
  }

  const open = (notification: AppNotification) => {
    markRead(notification)
    goToNotificationUrl(notification.data?.url, router)
  }

  const controls = (
    <div className="flex flex-wrap items-center gap-2">
      <ToggleGroup
        type="single"
        variant="outline"
        size="sm"
        value={onlyUnread ? "unread" : "all"}
        onValueChange={(value) => value && setOnlyUnread(value === "unread")}
        aria-label={t("notifications.page.filterAll")}
      >
        <ToggleGroupItem value="all" className="h-8 px-3 text-xs">{t("notifications.page.filterAll")}</ToggleGroupItem>
        <ToggleGroupItem value="unread" className="h-8 px-3 text-xs">{t("notifications.page.filterUnread")}</ToggleGroupItem>
      </ToggleGroup>
      <Select value={group} onValueChange={(value) => setGroup(value as NotificationGroup | typeof ALL)}>
        <SelectTrigger className="h-8 w-[13rem]" aria-label={t("notifications.page.typeLabel")}>
          <SelectValue placeholder={t("notifications.page.typeLabel")} />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value={ALL}>{t("notifications.page.allTypes")}</SelectItem>
          {(Object.keys(NOTIFICATION_GROUPS) as NotificationGroup[]).map((key) => (
            <SelectItem key={key} value={key}>{t(`notifications.page.groups.${key}`)}</SelectItem>
          ))}
        </SelectContent>
      </Select>
      <ReportPeriodPicker value={period} onChange={setPeriod} />
    </div>
  )

  const markAllButton = (
    <Button variant="outline" size="sm" className="h-8 gap-1.5" disabled={unreadCount === 0} onClick={markAll}>
      <CheckCheck className="size-3.5" aria-hidden="true" />
      {t("notifications.markAllRead")}
    </Button>
  )

  return (
    <div className="mx-auto w-full max-w-[900px] space-y-4 px-4 py-4 md:px-6 lg:py-6">
      <PageHeader
        title={t("notifications.page.title")}
        description={t("notifications.page.description")}
        actions={markAllButton}
        mobile={
          <div className="flex items-start justify-between gap-3">
            <div>
              <h1 className="text-xl font-semibold">{t("notifications.page.title")}</h1>
              <p className="text-sm text-muted-foreground">{t("notifications.page.description")}</p>
            </div>
            {markAllButton}
          </div>
        }
      />

      <div className="flex flex-wrap items-center justify-between gap-2">
        {controls}
        {unreadCount > 0 ? (
          <span className="text-xs tabular-nums text-muted-foreground">{t("notifications.unread", { count: unreadCount })}</span>
        ) : null}
      </div>

      <div className="overflow-hidden rounded-xl border border-border bg-card shadow-xs">
        {status === "loading" ? (
          <div className="flex items-center justify-center py-16 text-muted-foreground">
            <Loader2 className="size-5 animate-spin" aria-hidden="true" />
          </div>
        ) : status === "error" ? (
          <div className="flex flex-col items-center gap-3 py-12 text-center">
            <p className="text-sm text-muted-foreground">{t("notifications.page.loadError")}</p>
            <Button size="sm" onClick={load}>{t("myDay.retry")}</Button>
          </div>
        ) : items.length === 0 ? (
          <div className="flex flex-col items-center gap-2 px-6 py-14 text-center">
            <Bell className="size-6 text-muted-foreground/60" aria-hidden="true" />
            <p className="text-sm text-muted-foreground">{t("notifications.page.empty")}</p>
          </div>
        ) : (
          <ul className="divide-y divide-border">
            {items.map((notification) => {
              const Icon = notificationIcon(notification.type)
              const text = describeNotification(notification, t)
              const unread = !notification.read_at
              return (
                <li key={notification.id} className={cn("flex items-start gap-1 pr-2", unread && "bg-primary/[0.04]")}>
                  <button
                    type="button"
                    onClick={() => open(notification)}
                    className="flex min-w-0 flex-1 items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none"
                  >
                    <span
                      className={cn(
                        "mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full",
                        ATTENTION_TYPES.has(notification.type) ? "bg-warning/10 text-warning" : "bg-primary/10 text-primary",
                      )}
                    >
                      <Icon className="size-4" aria-hidden="true" />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className={cn("block text-sm", unread ? "font-semibold" : "font-medium text-foreground/80")}>{text.title}</span>
                      {text.body ? <span className="mt-0.5 block text-xs text-muted-foreground">{text.body}</span> : null}
                      <span className="mt-1 block text-[11px] text-muted-foreground/80">
                        {formatDistanceToNow(new Date(notification.updated_at), { addSuffix: true, locale: dateLocale })}
                        {" · "}
                        {new Date(notification.updated_at).toLocaleString(language === "en" ? "en-US" : "es-AR", { dateStyle: "short", timeStyle: "short" })}
                      </span>
                    </span>
                  </button>
                  {unread ? (
                    <Button
                      variant="ghost"
                      size="icon"
                      className="mt-2.5 size-8 shrink-0"
                      onClick={() => markRead(notification)}
                      aria-label={t("notifications.page.markRead")}
                      title={t("notifications.page.markRead")}
                    >
                      <Check className="size-4" aria-hidden="true" />
                    </Button>
                  ) : (
                    <span className="mt-2.5 size-8 shrink-0" aria-hidden="true" />
                  )}
                </li>
              )
            })}
          </ul>
        )}
        {status === "ready" && cursor ? (
          <div className="border-t p-2">
            <Button variant="ghost" size="sm" className="w-full text-xs" disabled={loadingMore} onClick={loadMore}>
              {loadingMore ? <Loader2 className="mr-1.5 size-3.5 animate-spin" aria-hidden="true" /> : null}
              {t("notifications.loadMore")}
            </Button>
          </div>
        ) : null}
      </div>
    </div>
  )
}
