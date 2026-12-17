"use client"

import { useCallback, useEffect, useMemo, useState, type FormEvent, type ReactNode } from "react"
import Link from "next/link"
import { isToday, isYesterday } from "date-fns"
import { CircleAlert, CircleCheck, ExternalLink, ImageOff, Loader2, RefreshCw } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import type { Translate } from "@/lib/i18n"
import { hasPermission, isOwner } from "@/lib/permissions"
import { useAuthStore } from "@/store/useAuthStore"
import { useProductFieldsStore } from "@/store/useProductFieldsStore"
import {
  confirmZonaPropPublisher,
  getZonaPropConfig,
  rejectZonaPropPublisher,
  syncZonaPropCatalog,
  updateZonaPropConfig,
  type ZonaPropConfig,
  type ZonaPropSyncResult,
} from "@/lib/api/zonaprop"

// La búsqueda tarda minutos: no hace falta consultar tan seguido como WooCommerce.
const SYNC_POLL_MS = 5000
const ZONAPROP_DIRECTORY_URL = "https://www.zonaprop.com.ar/inmobiliarias"

// edit = paso 1 (sin dirección o "Cambiar de inmobiliaria"); error = falló sin
// inmobiliaria confirmada (confirmada, el error se muestra sobre "configured").
type View = "edit" | "searching" | "importing" | "confirm" | "configured" | "error"
type PendingAction = "search" | "sync" | "confirm" | "reject"

const plural = (t: Translate, key: string, count: number) =>
  t(`${key}_${count === 1 ? "one" : "other"}`, { count })

export function ZonaPropSettings() {
  const { addToast } = useToast()
  const { t, language } = useTranslation()
  const role = useAuthStore((state) => state.role)
  const permissions = useAuthStore((state) => state.permissions)
  // Ver alcanza con zonaprop.view; buscar, confirmar y actualizar piden zonaprop.manage.
  const canManage = useMemo(() => isOwner(role) || hasPermission("zonaprop.manage", permissions), [role, permissions])
  const invalidateProductFields = useProductFieldsStore((state) => state.invalidate)

  const [loading, setLoading] = useState(true)
  const [config, setConfig] = useState<ZonaPropConfig | null>(null)
  const [forbidden, setForbidden] = useState(false)
  const [editing, setEditing] = useState(false)
  const [profileUrl, setProfileUrl] = useState("")
  const [profileUrlError, setProfileUrlError] = useState<string | null>(null)
  const [pending, setPending] = useState<PendingAction | null>(null)
  const [savingEnabled, setSavingEnabled] = useState(false)

  useEffect(() => {
    const loadConfig = async () => {
      const loaded = await getZonaPropConfig()
      setConfig(loaded.config)
      setForbidden(loaded.forbidden)
      setProfileUrl(loaded.config?.profile_url ?? "")
      setLoading(false)
    }
    void loadConfig()
  }, [])

  const sync = config?.sync ?? null
  // "stale" = en curso pero sin avance hace rato: se trata como error.
  const running = sync?.status === "running" && !sync.stale

  // Mientras corre se consulta su avance. Timeout encadenado para no
  // superponer requests lentos.
  useEffect(() => {
    if (!running) return

    let cancelled = false
    let timer = 0

    const poll = async () => {
      try {
        const { config: next } = await getZonaPropConfig()
        if (cancelled) return
        if (next) {
          setConfig(next)
          // La importación crea los campos del catálogo (Operación, Ambientes…).
          if (next.sync?.status === "completed") invalidateProductFields()
          if (next.sync?.status !== "running" || next.sync.stale) return
        }
      } catch {
        // Error de red puntual: se reintenta en el próximo ciclo.
        if (cancelled) return
      }
      timer = window.setTimeout(poll, SYNC_POLL_MS)
    }

    timer = window.setTimeout(poll, SYNC_POLL_MS)
    return () => {
      cancelled = true
      window.clearTimeout(timer)
    }
  }, [running, invalidateProductFields])

  const showError = useCallback(
    (description: string) => addToast({ type: "error", title: t("common.error"), description }),
    [addToast, t],
  )

  const runAction = async (
    action: Exclude<PendingAction, "search">,
    request: () => Promise<{ data?: ZonaPropConfig; error?: string }>,
  ) => {
    setPending(action)
    const result = await request()
    setPending(null)
    if (result.error) {
      showError(result.error)
      return null
    }
    if (result.data) setConfig(result.data)
    return result.data ?? null
  }

  const handleSearch = async (event: FormEvent) => {
    event.preventDefault()
    if (!config) return
    const url = profileUrl.trim()
    if (!url) return

    setPending("search")
    setProfileUrlError(null)
    const saved = await updateZonaPropConfig({
      profile_url: url,
      // La primera vez queda prendida la actualización diaria; al cambiar de
      // inmobiliaria se respeta lo que la persona ya eligió.
      enabled: config.confirmed ? config.enabled : true,
    })
    if (saved.error) {
      setPending(null)
      const fieldError = saved.fieldErrors?.profile_url
      if (fieldError) setProfileUrlError(fieldError)
      else showError(saved.error)
      return
    }

    const started = await syncZonaPropCatalog()
    setPending(null)
    setEditing(false)
    if (started.error) showError(started.error)
    const next = started.data ?? saved.data
    if (next) setConfig(next)
  }

  const handleSync = () => runAction("sync", syncZonaPropCatalog)

  const handleReject = async () => {
    const next = await runAction("reject", rejectZonaPropPublisher)
    if (next) setProfileUrl(next.profile_url ?? "")
  }

  const handleEnabledChange = async (enabled: boolean) => {
    if (!config?.profile_url) return
    const previous = config
    setConfig({ ...config, enabled })
    setSavingEnabled(true)
    // Misma dirección guardada: la confirmación se mantiene.
    const result = await updateZonaPropConfig({ profile_url: config.profile_url, enabled })
    setSavingEnabled(false)
    if (result.error) {
      setConfig(previous)
      showError(result.error)
      return
    }
    if (result.data) setConfig(result.data)
  }

  const startEditing = () => {
    setProfileUrl(config?.profile_url ?? "")
    setProfileUrlError(null)
    setEditing(true)
  }

  const cancelEditing = () => {
    setProfileUrl(config?.profile_url ?? "")
    setProfileUrlError(null)
    setEditing(false)
  }

  if (loading) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-6 w-2/3 rounded-md" />
        <Skeleton className="h-24 w-full rounded-lg" />
        <Skeleton className="h-10 w-48 rounded-md" />
      </div>
    )
  }

  if (forbidden) {
    return <p className="text-base text-muted-foreground">{t("settings.zonaprop.noPermission")}</p>
  }

  if (!config) {
    return (
      <p role="alert" className="text-base text-destructive">
        {t("settings.zonaprop.connectionError")}
      </p>
    )
  }

  const preview = sync?.status === "awaiting_confirmation" ? sync.preview : null

  let errorMessage: string | null = null
  if (sync?.status === "failed") {
    errorMessage = sync.error ?? t("settings.zonaprop.connectionError")
  } else if (sync?.status === "running" && sync.stale) {
    errorMessage = t("settings.zonaprop.connectionError")
  } else if (preview?.expired) {
    errorMessage = t("settings.zonaprop.expiredError")
  }

  let view: View
  if (!config.profile_url || editing) view = "edit"
  else if (running && sync.mode === "search") view = "searching"
  // Primera importación tras confirmar: todavía no hay nada en el Catálogo.
  else if (running && !config.last_synced_at) view = "importing"
  else if (preview && !preview.expired) view = "confirm"
  else if (config.confirmed) view = "configured"
  else if (errorMessage) view = "error"
  else view = "edit"

  const actionsDisabled = !canManage || !config.available || pending !== null
  const updating = pending === "sync" || (running && sync.mode === "import")
  const foundCount = preview ? plural(t, "settings.zonaprop.foundCount", preview.total) : ""
  const lastResult = sync?.status === "completed" && sync.result ? resultText(t, sync.result) : ""

  // Región viva única: los lectores de pantalla oyen cada cambio de paso sin
  // repetir los errores, que ya se anuncian con role="alert".
  let announcement = ""
  if (view === "searching") {
    announcement = `${t("settings.zonaprop.searching")} ${t("settings.zonaprop.searchingHint")}`
  } else if (view === "importing") {
    announcement = t("settings.zonaprop.importing")
  } else if (view === "confirm" && preview) {
    const found = t("settings.zonaprop.found", { name: preview.publisher_name, count: foundCount })
    announcement = `${found} ${t("settings.zonaprop.confirmQuestion")}`
  } else if (view === "configured" && !errorMessage) {
    announcement = updating ? t("settings.zonaprop.updating") : t("settings.zonaprop.ready")
  }

  return (
    <div className="max-w-2xl space-y-6">
      <p className="sr-only" role="status" aria-live="polite">
        {announcement}
      </p>

      {!config.available && (
        <p className="flex items-start gap-2 rounded-md border bg-muted/50 px-4 py-3 text-base text-foreground">
          <CircleAlert className="mt-0.5 size-5 shrink-0 text-muted-foreground" aria-hidden />
          {t("settings.zonaprop.unavailable")}
        </p>
      )}

      {errorMessage && (view === "error" || view === "configured") && (
        <div
          role="alert"
          className="flex items-start gap-3 rounded-lg border border-destructive/30 bg-destructive/5 p-4"
        >
          <CircleAlert className="mt-0.5 size-5 shrink-0 text-destructive" aria-hidden />
          <div className="min-w-0 space-y-3">
            <p className="text-base text-foreground">{errorMessage}</p>
            <div className="flex flex-wrap gap-3">
              <Button size="lg" onClick={handleSync} disabled={actionsDisabled}>
                {pending === "sync" ? (
                  <Loader2 className="animate-spin motion-reduce:animate-none" aria-hidden />
                ) : (
                  <RefreshCw aria-hidden />
                )}
                {t("settings.zonaprop.retry")}
              </Button>
              {view === "error" && (
                <Button size="lg" variant="outline" onClick={startEditing} disabled={!canManage || pending !== null}>
                  {t("settings.zonaprop.changePublisher")}
                </Button>
              )}
            </div>
          </div>
        </div>
      )}

      {view === "edit" && (
        <section aria-labelledby="zonaprop-step1-title" className="space-y-5">
          <h2 id="zonaprop-step1-title" className="text-lg font-semibold text-foreground">
            {t("settings.zonaprop.step1Title")}
          </h2>

          <Button asChild size="lg" variant="outline">
            <a href={ZONAPROP_DIRECTORY_URL} target="_blank" rel="noopener noreferrer">
              <ExternalLink aria-hidden />
              {t("settings.zonaprop.openDirectory")}
              <span className="sr-only"> {t("settings.zonaprop.opensInNewTab")}</span>
            </a>
          </Button>

          <ol className="space-y-3">
            {(["step1Instruction1", "step1Instruction2", "step1Instruction3"] as const).map((key, index) => (
              <li key={key} className="flex items-start gap-3 text-base text-foreground">
                <span
                  className="flex size-7 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-foreground"
                  aria-hidden
                >
                  {index + 1}
                </span>
                <span className="pt-0.5">{t(`settings.zonaprop.${key}`)}</span>
              </li>
            ))}
          </ol>

          <form onSubmit={handleSearch} noValidate className="space-y-4">
            <div className="space-y-2">
              <Label htmlFor="zonaprop-profile-url" className="text-base">
                {t("settings.zonaprop.profileUrl")}
              </Label>
              <Input
                id="zonaprop-profile-url"
                type="text"
                inputMode="url"
                autoComplete="off"
                spellCheck={false}
                className="h-11 text-base md:text-base"
                value={profileUrl}
                onChange={(e) => {
                  setProfileUrl(e.target.value)
                  setProfileUrlError(null)
                }}
                placeholder={t("settings.zonaprop.profileUrlPlaceholder")}
                aria-invalid={profileUrlError ? true : undefined}
                aria-describedby={profileUrlError ? "zonaprop-profile-url-error" : undefined}
              />
              {profileUrlError && (
                <p id="zonaprop-profile-url-error" className="text-sm text-destructive" role="alert">
                  {profileUrlError}
                </p>
              )}
            </div>

            <div className="flex flex-wrap gap-3">
              <Button type="submit" size="lg" disabled={actionsDisabled || !profileUrl.trim()}>
                {pending === "search" && (
                  <Loader2 className="animate-spin motion-reduce:animate-none" aria-hidden />
                )}
                {t("settings.zonaprop.search")}
              </Button>
              {editing && (
                <Button type="button" size="lg" variant="ghost" onClick={cancelEditing} disabled={pending !== null}>
                  {t("common.cancel")}
                </Button>
              )}
            </div>
          </form>
        </section>
      )}

      {(view === "searching" || view === "importing") && (
        <div className="flex items-start gap-3 rounded-lg border bg-muted/40 p-4">
          <Loader2 className="mt-0.5 size-5 shrink-0 animate-spin text-primary motion-reduce:animate-none" aria-hidden />
          <div className="space-y-1">
            <p className="text-base font-medium text-foreground">
              {t(view === "searching" ? "settings.zonaprop.searching" : "settings.zonaprop.importing")}
            </p>
            <p className="text-sm text-muted-foreground">{t("settings.zonaprop.searchingHint")}</p>
          </div>
        </div>
      )}

      {view === "confirm" && preview && (
        <section aria-labelledby="zonaprop-confirm-question" className="space-y-5">
          <p className="text-base text-foreground">
            {renderWithBold(t("settings.zonaprop.found"), { name: preview.publisher_name, count: foundCount })}
          </p>

          {preview.samples.length > 0 && (
            <ul aria-label={t("settings.zonaprop.samples")} className="grid gap-4 sm:grid-cols-3">
              {preview.samples.map((sample, index) => (
                <li key={`${index}-${sample.title}`} className="space-y-2">
                  {sample.image_url ? (
                    // eslint-disable-next-line @next/next/no-img-element -- fotos externas de ZonaProp: next/image exigiría declarar su CDN
                    <img
                      src={sample.image_url}
                      alt={sample.title}
                      loading="lazy"
                      referrerPolicy="no-referrer"
                      className="aspect-[4/3] w-full rounded-md bg-muted object-cover"
                    />
                  ) : (
                    <div className="flex aspect-[4/3] w-full items-center justify-center rounded-md bg-muted text-muted-foreground">
                      <ImageOff className="size-6" aria-hidden />
                    </div>
                  )}
                  <p className="line-clamp-2 text-sm text-foreground">{sample.title}</p>
                </li>
              ))}
            </ul>
          )}

          <h2 id="zonaprop-confirm-question" className="text-lg font-semibold text-foreground">
            {t("settings.zonaprop.confirmQuestion")}
          </h2>
          <div className="flex flex-wrap gap-3">
            <Button size="lg" onClick={() => runAction("confirm", confirmZonaPropPublisher)} disabled={actionsDisabled}>
              {pending === "confirm" && (
                <Loader2 className="animate-spin motion-reduce:animate-none" aria-hidden />
              )}
              {t("settings.zonaprop.confirm")}
            </Button>
            <Button size="lg" variant="outline" onClick={handleReject} disabled={actionsDisabled}>
              {pending === "reject" && (
                <Loader2 className="animate-spin motion-reduce:animate-none" aria-hidden />
              )}
              {t("settings.zonaprop.reject")}
            </Button>
          </div>
        </section>
      )}

      {view === "configured" && (
        <section className="space-y-5">
          <div className="space-y-2">
            {!errorMessage && (
              <p className="flex items-start gap-2 text-base font-medium text-foreground">
                <CircleCheck className="mt-0.5 size-5 shrink-0 text-primary" aria-hidden />
                {t("settings.zonaprop.ready")}
              </p>
            )}
            <Button asChild variant="link" className="h-auto px-0 text-base">
              <Link href="/catalogo">{t("settings.zonaprop.viewProperties")}</Link>
            </Button>
          </div>

          <div className="space-y-1 text-sm text-muted-foreground">
            {config.publisher_name && (
              <p>{t("settings.zonaprop.publisher", { name: config.publisher_name })}</p>
            )}
            {config.last_synced_at && <p>{lastUpdatedText(t, language, config.last_synced_at)}</p>}
            {lastResult && <p>{lastResult}</p>}
          </div>

          <div className="flex items-center justify-between gap-4 rounded-lg border p-4">
            <div className="space-y-1">
              <Label htmlFor="zonaprop-enabled" className="text-base">
                {t("settings.zonaprop.enabled")}
              </Label>
              <p id="zonaprop-enabled-hint" className="text-sm text-muted-foreground">
                {t("settings.zonaprop.enabledHint")}
              </p>
            </div>
            <Switch
              id="zonaprop-enabled"
              checked={config.enabled}
              onCheckedChange={handleEnabledChange}
              disabled={!canManage || !config.available || savingEnabled}
              aria-describedby="zonaprop-enabled-hint"
            />
          </div>

          <div className="flex flex-wrap gap-3">
            {!errorMessage && (
              <Button size="lg" onClick={handleSync} disabled={actionsDisabled || updating}>
                {updating ? (
                  <Loader2 className="animate-spin motion-reduce:animate-none" aria-hidden />
                ) : (
                  <RefreshCw aria-hidden />
                )}
                {updating ? t("settings.zonaprop.updating") : t("settings.zonaprop.updateNow")}
              </Button>
            )}
            <Button size="lg" variant="outline" onClick={startEditing} disabled={!canManage || pending !== null || updating}>
              {t("settings.zonaprop.changePublisher")}
            </Button>
          </div>
        </section>
      )}
    </div>
  )
}

/** Reemplaza los {{placeholders}} de una traducción por sus valores en negrita. */
function renderWithBold(template: string, values: Record<string, string>): ReactNode[] {
  return template.split(/(\{\{\w+\}\})/).map((part, index) => {
    const name = /^\{\{(\w+)\}\}$/.exec(part)?.[1]
    return name && name in values ? (
      <strong key={index} className="font-semibold">
        {values[name]}
      </strong>
    ) : (
      part
    )
  })
}

/** Fecha simple para cualquiera: "hoy a las 9:55", "ayer a las 9:55" o el día. */
function lastUpdatedText(t: Translate, language: string, iso: string): string {
  const date = new Date(iso)
  const locale = language === "en" ? "en-US" : "es-AR"
  const time = date.toLocaleTimeString(locale, { hour: "numeric", minute: "2-digit" })
  if (isToday(date)) return t("settings.zonaprop.lastUpdatedToday", { time })
  if (isYesterday(date)) return t("settings.zonaprop.lastUpdatedYesterday", { time })
  const sameYear = date.getFullYear() === new Date().getFullYear()
  return t("settings.zonaprop.lastUpdatedOn", {
    date: date.toLocaleDateString(locale, { day: "numeric", month: "long", year: sameYear ? undefined : "numeric" }),
  })
}

/** "3 propiedades nuevas · 5 propiedades con cambios · 2 dadas de baja": solo lo distinto de cero. */
function resultText(t: Translate, result: ZonaPropSyncResult): string {
  const parts: [string, number][] = [
    ["settings.zonaprop.resultCreated", result.created],
    ["settings.zonaprop.resultUpdated", result.updated],
    ["settings.zonaprop.resultDeactivated", result.deactivated],
  ]
  return parts
    .filter(([, count]) => count > 0)
    .map(([key, count]) => plural(t, key, count))
    .join(" · ")
}
