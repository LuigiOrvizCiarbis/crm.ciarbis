"use client"

import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import { AlertCircle, Bot, BotOff, Check, Clock3, Loader2, MessageSquare, Pencil, RefreshCw, Unplug, UserCog, UsersRound, Wifi, WifiOff, X } from "lucide-react"

import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"
import { SettingsBlock } from "@/components/config/SettingsBlock"
import { Skeleton } from "@/components/ui/skeleton"
import { ChannelAccessDialog } from "@/components/chat/ChannelAccessDialog"
import { ChannelHandoffDialog } from "@/components/chat/ChannelHandoffDialog"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { ChannelType, channelTypeToFilterType, getChannelDisplayName } from "@/data/enums"
import type { Channel } from "@/data/types"
import {
  disconnectChannel,
  getChannelsWithAiStatus,
  getContactSync,
  retryContactSync,
  retryHistorySync,
  syncMailChannel,
  updateChannelAiEnabled,
  updateChannelHandoffSettings,
  updateChannelName,
  type ChannelHandoffSettings,
  type ContactSync,
  type TenantAiStatus,
} from "@/lib/api/channels"
import { ChannelError } from "@/lib/channel-error"
import {
  canSendMessages,
  getChannelIdentifier,
  isChannelAiEnabled,
  isChannelConnected,
  supportsAiAutoreply,
} from "@/lib/utils/channelHelpers"
import { useIsAdmin, usePermission } from "@/hooks/usePermission"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"

type T = (key: string, params?: Record<string, string | number>) => string

interface Row {
  channel: Channel
  /** Sólo los canales de WhatsApp conectados tienen sync de contactos. */
  hasSync: boolean
  loading: boolean
  data?: ContactSync
  error?: boolean
  retrying?: boolean
  retryingHistory?: boolean
}

const hasContactSync = (channel: Channel) => channel.type === ChannelType.WHATSAPP && isChannelConnected(channel)

// Acción de fila: ghost apagado, 36px (40px con puntero grueso), siempre visible.
const ACTION_CLASS = "flex size-9 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:opacity-50 pointer-coarse:size-10"
const DESTRUCTIVE_ACTION_CLASS = `${ACTION_CLASS} hover:bg-destructive/10 hover:text-destructive`

export function ChannelsCard() {
  const isAdmin = useIsAdmin()
  const canUpdate = usePermission("channels.update")
  const canDisconnect = usePermission("channels.disconnect")
  const canManageAccess = usePermission("channels.manage_users")
  const visible = isAdmin || canUpdate || canDisconnect || canManageAccess
  const { t, language } = useTranslation()
  const { addToast } = useToast()
  const [rows, setRows] = useState<Row[]>([])
  const [tenantAiStatus, setTenantAiStatus] = useState<TenantAiStatus>("active")
  const [loading, setLoading] = useState(true)
  const [loadError, setLoadError] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [draftName, setDraftName] = useState("")
  const [syncingId, setSyncingId] = useState<number | null>(null)
  const [aiPendingIds, setAiPendingIds] = useState<ReadonlySet<number>>(() => new Set())
  const [disconnectTarget, setDisconnectTarget] = useState<Channel | null>(null)
  const [disconnecting, setDisconnecting] = useState(false)
  const [handoffTarget, setHandoffTarget] = useState<Channel | null>(null)
  const [accessTarget, setAccessTarget] = useState<Channel | null>(null)
  const listRef = useRef<HTMLDivElement>(null)
  // Al cerrar la edición el input se desmonta y el foco caería en <body>:
  // lo devolvemos a la fila del canal.
  const restoreFocusIdRef = useRef<number | null>(null)

  const patchRow = useCallback((channelId: number, patch: (row: Row) => Row) => {
    setRows((current) => current.map((row) => row.channel.id === channelId ? patch(row) : row))
  }, [])

  const patchChannel = useCallback((channelId: number, patch: Partial<Channel>) => {
    patchRow(channelId, (row) => ({ ...row, channel: { ...row.channel, ...patch } }))
  }, [patchRow])

  const load = useCallback(async () => {
    setLoading(true)
    setLoadError(false)
    try {
      const { channels, aiStatus } = await getChannelsWithAiStatus()
      setTenantAiStatus(aiStatus)
      setRows(channels.map((channel) => ({ channel, hasSync: isAdmin && hasContactSync(channel), loading: isAdmin && hasContactSync(channel) })))
      setLoading(false)
      if (!isAdmin) return
      await Promise.all(channels.filter(hasContactSync).map(async (channel) => {
        try {
          const data = await getContactSync(channel.id)
          patchRow(channel.id, (row) => ({ ...row, loading: false, data }))
        } catch {
          patchRow(channel.id, (row) => ({ ...row, loading: false, error: true }))
        }
      }))
    } catch {
      setRows([])
      setLoadError(true)
      setLoading(false)
    }
  }, [isAdmin, patchRow])

  useEffect(() => { if (visible) void load() }, [visible, load])

  useEffect(() => {
    if (editingId !== null || restoreFocusIdRef.current === null) return
    listRef.current?.querySelector<HTMLElement>(`[data-channel-row="${restoreFocusIdRef.current}"]`)?.focus()
    restoreFocusIdRef.current = null
  }, [editingId])

  const retry = async (channelId: number) => {
    patchRow(channelId, (row) => ({ ...row, retrying: true }))
    try {
      await retryContactSync(channelId)
      addToast({ type: "success", title: t("settings.contactSync.retryStarted") })
      const data = await getContactSync(channelId)
      patchRow(channelId, (row) => ({ ...row, data, retrying: false }))
    } catch (error) {
      const message = error instanceof Error ? error.message : t("settings.contactSync.retryError")
      try {
        // Un 409 puede significar que otra petición ya dejó el sync en curso.
        // La API es la fuente de verdad: no convertimos ese estado en `failed`.
        const data = await getContactSync(channelId)
        patchRow(channelId, (row) => ({ ...row, data, retrying: false }))
      } catch {
        patchRow(channelId, (row) => ({ ...row, retrying: false, data: row.data ? { ...row.data, error: message } : row.data }))
      }
    }
  }

  const retryHistory = async (channelId: number) => {
    patchRow(channelId, (row) => ({ ...row, retryingHistory: true }))
    try {
      await retryHistorySync(channelId)
      addToast({ type: "success", title: t("settings.contactSync.historyRetryStarted") })
      const data = await getContactSync(channelId)
      patchRow(channelId, (row) => ({ ...row, data, retryingHistory: false }))
    } catch (error) {
      const message = error instanceof Error ? error.message : t("settings.contactSync.historyRetryError")
      try {
        // Mismo criterio que retry(): un 409 puede significar que otra
        // petición ya dejó el sync en curso. La API es la fuente de verdad.
        const data = await getContactSync(channelId)
        patchRow(channelId, (row) => ({ ...row, data, retryingHistory: false }))
      } catch {
        patchRow(channelId, (row) => ({ ...row, retryingHistory: false, data: row.data ? { ...row.data, error: message } : row.data }))
      }
    }
  }

  const refreshRow = async (channelId: number) => {
    patchRow(channelId, (row) => ({ ...row, loading: true, error: false }))
    try {
      const data = await getContactSync(channelId)
      patchRow(channelId, (row) => ({ ...row, loading: false, data }))
    } catch {
      patchRow(channelId, (row) => ({ ...row, loading: false, error: true }))
    }
  }

  const startEditing = (channel: Channel) => {
    setEditingId(channel.id)
    setDraftName(channel.name ?? "")
  }

  const cancelEditing = () => {
    restoreFocusIdRef.current = editingId
    setEditingId(null)
    setDraftName("")
  }

  const submitEditing = async (channelId: number) => {
    const trimmed = draftName.trim()
    if (trimmed) {
      try {
        const updated = await updateChannelName(channelId, trimmed)
        patchChannel(channelId, { name: updated.name })
        addToast({ type: "success", title: t("chats.renameChannelSuccess") })
      } catch {
        addToast({ type: "error", title: t("chats.renameChannelError") })
      }
    }
    cancelEditing()
  }

  // El diálogo se cierra sólo si esto no tira: ante un error queda abierto
  // para que el usuario corrija o reintente.
  const saveHandoffSettings = async (channelId: number, settings: ChannelHandoffSettings) => {
    try {
      const updated = await updateChannelHandoffSettings(channelId, settings)
      patchRow(channelId, (row) => ({
        ...row,
        channel: {
          ...row.channel,
          handoff_whatsapp_alert_enabled: updated.handoff_whatsapp_alert_enabled ?? row.channel.handoff_whatsapp_alert_enabled,
        },
      }))
      addToast({ type: "success", title: t("chats.handoffSettings.saved") })
    } catch (err) {
      addToast({ type: "error", title: t("chats.handoffSettings.error"), description: err instanceof Error ? err.message : undefined })
      throw err
    }
  }

  // Optimista y con pendientes por canal: cambiar uno no bloquea los switches de los demás.
  const toggleAi = async (channel: Channel, enabled: boolean) => {
    if (aiPendingIds.has(channel.id)) return
    setAiPendingIds((prev) => new Set(prev).add(channel.id))
    patchChannel(channel.id, { ai_enabled: enabled })
    try {
      await updateChannelAiEnabled(channel.id, enabled)
      addToast({ type: "success", title: t(enabled ? "chats.channelAi.enabled" : "chats.channelAi.disabled", { name: channel.name ?? "" }) })
    } catch (err) {
      patchChannel(channel.id, { ai_enabled: !enabled })
      addToast({ type: "error", title: t("chats.channelAi.error"), description: err instanceof Error ? err.message : undefined })
    } finally {
      setAiPendingIds((prev) => {
        const next = new Set(prev)
        next.delete(channel.id)
        return next
      })
    }
  }

  // El backend sólo encola el job: confirmamos el pedido, los mensajes llegan por websocket.
  const syncMail = async (channelId: number) => {
    if (syncingId !== null) return
    setSyncingId(channelId)
    try {
      await syncMailChannel(channelId)
      addToast({ type: "success", title: t("chats.mailSyncQueued") })
    } catch (err) {
      const title = err instanceof ChannelError
        ? (err.detail.message || (err.detail.code ? t(`chats.${err.detail.code}`) : t("chats.mailSyncError")))
        : t("chats.mailSyncError")
      addToast({ type: "error", title })
    } finally {
      setSyncingId(null)
    }
  }

  // Desconexión "blanda": el canal pasa a "Desconectados" pero conserva su historial.
  const confirmDisconnect = async () => {
    if (!disconnectTarget) return
    const channelId = disconnectTarget.id
    setDisconnecting(true)
    try {
      const { warnings } = await disconnectChannel(channelId)
      patchRow(channelId, (row) => ({ ...row, hasSync: false, loading: false, channel: { ...row.channel, status: "disconnected" } }))
      if (warnings.length > 0) {
        addToast({ type: "info", title: t("chats.disconnectChannelWarning"), description: warnings.join(" ") })
      } else {
        addToast({ type: "success", title: t("chats.disconnectChannelSuccess") })
      }
      setDisconnectTarget(null)
    } catch (err) {
      addToast({ type: "error", title: err instanceof Error && err.message ? err.message : t("chats.disconnectChannelError") })
    } finally {
      setDisconnecting(false)
    }
  }

  const { connected, disconnected } = useMemo(() => ({
    connected: rows.filter((row) => isChannelConnected(row.channel)),
    disconnected: rows.filter((row) => !isChannelConnected(row.channel)),
  }), [rows])

  if (!visible) return null

  const reconnectToast = () => addToast({ type: "info", title: t("settings.contactSync.reconnect"), description: t("settings.contactSync.reconnectHint") })

  const renderRow = (row: Row) => {
    const channel = row.channel
    const connectedRow = isChannelConnected(channel)
    return <ChannelRow
      key={channel.id}
      row={row}
      editing={editingId === channel.id}
      draftName={draftName}
      onDraftChange={setDraftName}
      onStartEdit={canUpdate && connectedRow ? () => startEditing(channel) : undefined}
      onSubmitEdit={() => void submitEditing(channel.id)}
      onCancelEdit={cancelEditing}
      onOpenAccess={canManageAccess && connectedRow ? () => setAccessTarget(channel) : undefined}
      onOpenHandoff={canUpdate && connectedRow && channel.type === ChannelType.WHATSAPP ? () => setHandoffTarget(channel) : undefined}
      onSyncMail={canUpdate && connectedRow && channel.type === ChannelType.MAIL ? () => void syncMail(channel.id) : undefined}
      syncingMail={syncingId === channel.id}
      onDisconnect={canDisconnect && connectedRow ? () => setDisconnectTarget(channel) : undefined}
      onToggleAi={canUpdate ? (enabled) => void toggleAi(channel, enabled) : undefined}
      aiPending={aiPendingIds.has(channel.id)}
      tenantAiStatus={tenantAiStatus}
      onRetry={() => void retry(channel.id)}
      onRetryHistory={() => void retryHistory(channel.id)}
      onRefresh={() => void refreshRow(channel.id)}
      onReconnect={reconnectToast}
      language={language}
      t={t}
    />
  }

  return (
    <SettingsBlock
      title={t("settings.channels")}
      description={t("settings.channelsCard.subtitle")}
      icon={MessageSquare}
      action={
        <Button variant="ghost" size="sm" className="-mr-2" aria-label={t("settings.contactSync.refresh")} onClick={() => void load()} disabled={loading}>
          <RefreshCw className="mr-1 size-4" />{t("settings.contactSync.refresh")}
        </Button>
      }
    >
      {loading ? <div className="space-y-3"><Skeleton className="h-20 w-full rounded-md" /><Skeleton className="h-20 w-full rounded-md" /></div> : loadError ? (
        <div className="flex flex-col items-start gap-3 rounded-md border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
          <span className="flex items-center gap-2 text-destructive"><AlertCircle className="size-4 shrink-0" />{t("settings.contactSync.loadError")}</span>
          <Button size="sm" variant="outline" onClick={() => void load()}>{t("settings.contactSync.retryQuery")}</Button>
        </div>
      ) : rows.length === 0 ? (
        <p className="py-6 text-sm text-muted-foreground">{t("settings.channelsCard.empty")}</p>
      ) : (
        <div ref={listRef} className="space-y-6">
          {connected.length > 0 && (
            <section aria-labelledby="channels-connected-heading">
              <h3 id="channels-connected-heading" className="mb-2 flex items-center gap-2 text-xs font-medium text-success">
                <Wifi className="size-3" aria-hidden="true" />{t("chats.connected")} ({connected.length})
              </h3>
              <div className="divide-y divide-border border-y border-border">{connected.map(renderRow)}</div>
            </section>
          )}
          {disconnected.length > 0 && (
            <section aria-labelledby="channels-disconnected-heading">
              <h3 id="channels-disconnected-heading" className="mb-2 flex items-center gap-2 text-xs font-medium text-destructive">
                <WifiOff className="size-3" aria-hidden="true" />{t("chats.disconnected")} ({disconnected.length})
              </h3>
              <div className="divide-y divide-border border-y border-border">{disconnected.map(renderRow)}</div>
            </section>
          )}
        </div>
      )}

      <AlertDialog open={disconnectTarget !== null} onOpenChange={(open) => { if (!open && !disconnecting) setDisconnectTarget(null) }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("chats.disconnectChannelTitle")}</AlertDialogTitle>
            <AlertDialogDescription>{t("chats.disconnectChannelDesc", { name: disconnectTarget?.name ?? "" })}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={disconnecting}>{t("chats.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(e) => { e.preventDefault(); void confirmDisconnect() }}
              disabled={disconnecting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {disconnecting && <Loader2 className="mr-2 size-4 animate-spin" />}
              {t("chats.disconnectChannel")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {canUpdate && (
        <ChannelHandoffDialog
          channel={handoffTarget}
          onOpenChange={(open) => { if (!open) setHandoffTarget(null) }}
          onSave={saveHandoffSettings}
        />
      )}

      {canManageAccess && (
        <ChannelAccessDialog
          edit
          channel={accessTarget && { id: accessTarget.id, name: accessTarget.name, type: accessTarget.type, created: false }}
          // Recarga para que la fila muestre el responsable nuevo.
          onClose={() => { setAccessTarget(null); void load() }}
        />
      )}
    </SettingsBlock>
  )
}

interface ChannelRowProps {
  row: Row
  editing: boolean
  draftName: string
  onDraftChange: (name: string) => void
  onStartEdit?: () => void
  onSubmitEdit: () => void
  onCancelEdit: () => void
  /** Quién ve el canal y su responsable (Owner y Admin, permiso channels.manage_users). */
  onOpenAccess?: () => void
  onOpenHandoff?: () => void
  onSyncMail?: () => void
  syncingMail: boolean
  onDisconnect?: () => void
  /** Sin permiso para editar canales, sólo se muestra el estado de la IA. */
  onToggleAi?: (enabled: boolean) => void
  aiPending: boolean
  tenantAiStatus: TenantAiStatus
  onRetry: () => void
  onRetryHistory: () => void
  onRefresh: () => void
  onReconnect: () => void
  language: string
  t: T
}

function ChannelRow({ row, editing, draftName, onDraftChange, onStartEdit, onSubmitEdit, onCancelEdit, onOpenAccess, onOpenHandoff, onSyncMail, syncingMail, onDisconnect, onToggleAi, aiPending, tenantAiStatus, onRetry, onRetryHistory, onRefresh, onReconnect, language, t }: ChannelRowProps) {
  const { channel } = row
  const sync = row.data
  const connected = isChannelConnected(channel)
  const name = channel.name || getChannelDisplayName(channel.type)
  const identifier = getChannelIdentifier(channel) || channel.phone
  // Sin IA configurada en el tenant no hay switch; pausada en Configuración, queda deshabilitado.
  const showAi = connected && tenantAiStatus !== "unconfigured" && supportsAiAutoreply(channel.type)
  const tenantAiPaused = tenantAiStatus === "paused"
  // Se muestra si el bot contesta de verdad; el valor del canal queda guardado mientras la IA está pausada.
  const aiOn = !tenantAiPaused && isChannelAiEnabled(channel)
  const aiHint = t(tenantAiPaused ? "chats.channelAi.tenantPaused" : aiOn ? "chats.channelAi.hintOn" : "chats.channelAi.hintOff")
  const showSyncLine = row.hasSync && (row.loading || row.error || sync)

  return <div
    data-channel-row={channel.id}
    tabIndex={-1}
    className="py-4 outline-none first:pt-3 focus-visible:ring-[3px] focus-visible:ring-inset focus-visible:ring-ring/50"
    aria-live="polite"
  >
    <div className="flex items-center gap-3">
      <div className="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
        <PlatformIcon type={channelTypeToFilterType(channel.type)} className={`size-4 ${connected ? "" : "opacity-50"}`} />
      </div>
      <div className="min-w-0 flex-1">
        {editing ? (
          <Input
            autoFocus
            aria-label={t("chats.renameChannel")}
            value={draftName}
            onChange={(e) => onDraftChange(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                e.preventDefault()
                onSubmitEdit()
              } else if (e.key === "Escape") {
                e.preventDefault()
                onCancelEdit()
              }
            }}
            className="h-9 w-full text-base sm:text-sm"
          />
        ) : (
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <p className={`truncate font-medium ${connected ? "" : "text-muted-foreground"}`}>{name}</p>
            {connected && !canSendMessages(channel.type) && <Badge variant="secondary" className="text-xs">{t("chats.readOnly")}</Badge>}
          </div>
        )}
        <p className="mt-0.5 flex min-w-0 items-center gap-2 text-xs text-muted-foreground">
          <span>{getChannelDisplayName(channel.type)}</span>
          {identifier && <><span aria-hidden="true">•</span><span className="truncate font-mono tabular-nums">{identifier}</span></>}
          {connected && channel.responsible && <><span aria-hidden="true">•</span><span className="truncate">{t("settings.channelsCard.responsible", { name: channel.responsible.name })}</span></>}
          {!connected && <><span aria-hidden="true">•</span><span>{t("chats.disconnectedLabel")}</span></>}
        </p>
      </div>
      <div className="flex shrink-0 items-center gap-0.5">
        {editing ? (
          <>
            <button type="button" aria-label={t("chats.save")} title={t("chats.save")} className={ACTION_CLASS} onClick={onSubmitEdit}><Check className="size-4" /></button>
            <button type="button" aria-label={t("chats.cancel")} title={t("chats.cancel")} className={ACTION_CLASS} onClick={onCancelEdit}><X className="size-4" /></button>
          </>
        ) : (
          <>
            {onSyncMail && (
              <button type="button" aria-label={t("chats.mailSyncNow")} title={t("chats.mailSyncNow")} disabled={syncingMail} className={ACTION_CLASS} onClick={onSyncMail}>
                <RefreshCw className={`size-4 ${syncingMail ? "animate-spin" : ""}`} />
              </button>
            )}
            {onStartEdit && (
              <button type="button" aria-label={t("chats.renameChannel")} title={t("chats.renameChannel")} className={ACTION_CLASS} onClick={onStartEdit}><Pencil className="size-4" /></button>
            )}
            {onOpenAccess && (
              <button type="button" aria-label={t("settings.channelsCard.whoSees", { name })} title={t("settings.channelsCard.whoSees", { name })} className={ACTION_CLASS} onClick={onOpenAccess}><UsersRound className="size-4" /></button>
            )}
            {onOpenHandoff && (
              <button type="button" aria-label={t("chats.handoffSettings.open")} title={t("chats.handoffSettings.open")} className={ACTION_CLASS} onClick={onOpenHandoff}><UserCog className="size-4" /></button>
            )}
            {onDisconnect && (
              <button type="button" aria-label={t("chats.disconnectChannel")} title={t("chats.disconnectChannel")} className={DESTRUCTIVE_ACTION_CLASS} onClick={onDisconnect}><Unplug className="size-4" /></button>
            )}
            {!connected && channel.type === ChannelType.WHATSAPP && (
              <Button size="sm" variant="outline" onClick={onReconnect}>{t("settings.contactSync.reconnect")}</Button>
            )}
            {/* Al final y siempre visible: es estado del canal, no una acción de hover. */}
            {showAi && (onToggleAi ? (
              <label className="flex h-9 cursor-pointer items-center gap-1.5 rounded-md pl-1.5 pr-1 pointer-coarse:h-10 has-[:disabled]:cursor-not-allowed" title={aiHint}>
                <Bot className={`size-4 transition-colors ${aiOn ? "text-ai" : "text-muted-foreground"}`} aria-hidden="true" />
                <Switch
                  checked={aiOn}
                  disabled={tenantAiPaused || aiPending}
                  onCheckedChange={onToggleAi}
                  aria-label={t("chats.channelAi.toggle", { name })}
                  className="data-[state=checked]:bg-ai"
                />
              </label>
            ) : !aiOn && (
              <span className="flex size-9 items-center justify-center pointer-coarse:size-10">
                <BotOff className="size-4 text-muted-foreground" role="img" aria-label={aiHint}><title>{aiHint}</title></BotOff>
              </span>
            ))}
          </>
        )}
      </div>
    </div>
    {showSyncLine && <div className="mt-3 flex flex-wrap items-center justify-between gap-2 pl-12 text-sm text-muted-foreground">
      {row.loading ? <Skeleton className="h-5 w-48" /> : row.error ? <span className="flex items-center gap-1 text-destructive"><AlertCircle className="size-4" />{t("settings.contactSync.loadError")}</span> : <SyncStatus sync={sync} language={language} t={t} />}
      {!row.loading && row.error && <Button size="sm" variant="outline" onClick={onRefresh}><RefreshCw className="mr-1 size-4" />{t("settings.contactSync.retryQuery")}</Button>}
      {!row.loading && sync && sync.status !== "completed" && sync.status !== "not_applicable" && sync.can_retry && <Button size="sm" variant="outline" onClick={onRetry} disabled={row.retrying}>
        {row.retrying ? <Loader2 className="mr-1 size-4 animate-spin" /> : <RefreshCw className="mr-1 size-4" />}{t("settings.contactSync.retry")}
      </Button>}
      {!row.loading && sync?.status === "failed" && !sync.can_retry && <Button size="sm" variant="outline" onClick={onReconnect}>{t("settings.contactSync.reconnect")}</Button>}
      {/* Independiente del botón de contactos: el historial puede quedar
          `failed` (p. ej. rate limit) mientras los contactos ya están
          `completed`, y sin esto no había forma de reintentarlo. */}
      {!row.loading && sync?.history_status === "failed" && sync.history_can_retry && <Button size="sm" variant="outline" onClick={onRetryHistory} disabled={row.retryingHistory}>
        {row.retryingHistory ? <Loader2 className="mr-1 size-4 animate-spin" /> : <RefreshCw className="mr-1 size-4" />}{t("settings.contactSync.historyRetry")}
      </Button>}
    </div>}
  </div>
}

function SyncStatus({ sync, language, t }: { sync?: ContactSync; language: string; t: T }) {
  if (!sync) return null
  return <div className="flex flex-col gap-0.5">
    <ContactSyncLine sync={sync} language={language} t={t} />
    <HistorySyncLine sync={sync} t={t} />
  </div>
}

function ContactSyncLine({ sync, language, t }: { sync: ContactSync; language: string; t: T }) {
  if (sync.status === "completed") return <span className="font-mono text-xs text-muted-foreground">{t("settings.contactSync.completed", { count: sync.contacts_imported })}</span>
  if (sync.status === "syncing") return <span className="flex items-center gap-1"><Clock3 className="h-4 w-4" />{t("settings.contactSync.syncing")}{sync.window_expires_at ? ` · ${t("settings.contactSync.until", { date: new Date(sync.window_expires_at).toLocaleString(language === "es" ? "es-AR" : "en-US") })}` : ""}</span>
  if (sync.status === "pending") return <span>{t("settings.contactSync.pending")}</span>
  if (sync.status === "failed") {
    if (!sync.can_retry) return <span className="text-destructive">{t("settings.contactSync.expired")}</span>
    // error_code traduce el mensaje en vez de mostrar el texto crudo de Meta
    // (p. ej. "(#4) Application request limit reached" no le dice al usuario
    // qué hacer). Sin código conocido, el texto de Meta sigue siendo lo mejor
    // que tenemos: mejor mostrarlo que ocultarlo.
    const message = sync.error_code === "rate_limit" ? t("settings.contactSync.rateLimit") : (sync.error || t("settings.contactSync.failed"))
    return <span className="text-destructive">{message}</span>
  }
  return null
}

// El sync de historial es un evento separado del de contactos (ver
// ContactSync en lib/api/channels.ts): un canal puede traer conversaciones de
// números que nunca estuvieron en la agenda del teléfono. Sin esta línea, un
// onboarding que sólo trajo 1 contacto nuevo pero 97 mensajes de historial se
// ve como si casi no hubiera traído nada.
function HistorySyncLine({ sync, t }: { sync: ContactSync; t: T }) {
  if (!sync.history_status || sync.history_status === "pending") return null
  if (sync.history_status === "syncing") return <span className="flex items-center gap-1 text-xs"><Clock3 className="h-3 w-3" />{t("settings.contactSync.historySyncing")}</span>
  if (sync.history_status === "completed") return <span className="font-mono text-xs text-muted-foreground">{t("settings.contactSync.historyCompleted", { count: sync.history_messages_imported })}</span>
  if (sync.history_status === "failed") return <span className="text-xs text-destructive">{t("settings.contactSync.historyFailed")}</span>
  return null
}
