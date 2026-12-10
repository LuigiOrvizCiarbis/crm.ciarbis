'use client'

import { Badge } from '@/components/ui/badge'
import { PlatformIcon } from '@/components/chat/PlatformIcon'
import { EmptyState } from '@/components/EmptyState'
import { MessageSquare, Wifi, WifiOff, Pencil, Check, X, RefreshCw, Unplug, Loader2, UserCog, Bot, BotOff } from 'lucide-react'
import { ChannelHandoffDialog } from '@/components/chat/ChannelHandoffDialog'
import type { ChannelHandoffSettings, TenantAiStatus } from '@/lib/api/channels'
import { Input } from '@/components/ui/input'
import { Switch } from '@/components/ui/switch'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Channel, FilterType } from '@/data/types'
import { ChannelType, channelTypeToFilterType, getChannelDisplayName, filterTypeToChannelType } from '@/data/enums'
import {
  getChannelIdentifier,
  isChannelConnected,
  getChannelConversationsCount,
  canSendMessages,
  isChannelAiEnabled,
  supportsAiAutoreply,
} from '@/lib/utils/channelHelpers'
import { useEffect, useMemo, useRef, useState } from 'react'
import { useTranslation } from '@/hooks/useTranslation'

interface ChannelsListProps {
  channels: Channel[]
  selectedChannel: number | null
  activeFilter: FilterType
  isLoading: boolean
  error: Error | null
  onChannelSelect: (channelId: number) => void
  onRetry?: () => void
  onRenameChannel?: (channelId: number, name: string) => void | Promise<void>
  onSyncMailChannel?: (channelId: number) => void | Promise<void>
  onDisconnectChannel?: (channelId: number) => void | Promise<void>
  onSaveHandoffSettings?: (channelId: number, settings: ChannelHandoffSettings) => Promise<void>
  /** Prende o apaga el agente de IA del canal; sin permiso para editar canales, sólo se muestra el estado. */
  onToggleChannelAi?: (channelId: number, enabled: boolean) => Promise<void>
  /** Sin IA configurada en el tenant no hay switch; pausada en Configuración, queda deshabilitado. */
  tenantAiStatus: TenantAiStatus
}

export function ChannelsList({
  channels,
  selectedChannel,
  activeFilter,
  isLoading,
  error,
  onChannelSelect,
  onRetry,
  onRenameChannel,
  onSyncMailChannel,
  onDisconnectChannel,
  onSaveHandoffSettings,
  onToggleChannelAi,
  tenantAiStatus,
}: ChannelsListProps) {
  const { t } = useTranslation()
  const [editingId, setEditingId] = useState<number | null>(null)
  const [draftName, setDraftName] = useState("")
  const [syncingId, setSyncingId] = useState<number | null>(null)
  const [disconnectTarget, setDisconnectTarget] = useState<Channel | null>(null)
  const [disconnecting, setDisconnecting] = useState(false)
  const [handoffTarget, setHandoffTarget] = useState<Channel | null>(null)
  const [aiPendingIds, setAiPendingIds] = useState<ReadonlySet<number>>(() => new Set())
  const listRef = useRef<HTMLDivElement>(null)
  // Al cerrar la edición el input se desmonta y el foco caería en <body>:
  // lo devolvemos al botón del canal para no perder la posición del teclado.
  const restoreFocusIdRef = useRef<number | null>(null)

  useEffect(() => {
    if (editingId !== null || restoreFocusIdRef.current === null) return
    listRef.current
      ?.querySelector<HTMLElement>(`[data-channel-id="${restoreFocusIdRef.current}"]`)
      ?.focus()
    restoreFocusIdRef.current = null
  }, [editingId])

  const handleSync = async (channelId: number) => {
    if (!onSyncMailChannel || syncingId !== null) return
    setSyncingId(channelId)
    try {
      await onSyncMailChannel(channelId)
    } finally {
      setSyncingId(null)
    }
  }

  // Pendientes por canal: cambiar un canal no bloquea los switches de los demás.
  const handleToggleAi = async (channelId: number, enabled: boolean) => {
    if (!onToggleChannelAi || aiPendingIds.has(channelId)) return
    setAiPendingIds((prev) => new Set(prev).add(channelId))
    try {
      await onToggleChannelAi(channelId, enabled)
    } finally {
      setAiPendingIds((prev) => {
        const next = new Set(prev)
        next.delete(channelId)
        return next
      })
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
    if (trimmed && onRenameChannel) {
      await onRenameChannel(channelId, trimmed)
    }
    cancelEditing()
  }

  const confirmDisconnect = async () => {
    if (!disconnectTarget || !onDisconnectChannel) return
    setDisconnecting(true)
    try {
      await onDisconnectChannel(disconnectTarget.id)
      setDisconnectTarget(null)
    } finally {
      setDisconnecting(false)
    }
  }

  const { connected, disconnected } = useMemo(() => ({
    connected: channels.filter(isChannelConnected),
    disconnected: channels.filter(channel => !isChannelConnected(channel)),
  }), [channels])

  if (isLoading) {
    return (
      <div className="p-4 text-center">
        <p className="text-muted-foreground text-sm">{t("chats.loadingChannels")}</p>
      </div>
    )
  }

  if (error) {
    return (
      <div className="p-4">
        <EmptyState
          icon={MessageSquare}
          title={t("chats.errorChannels")}
          description={error.message}
          action={onRetry ? {
            label: t("chats.retry"),
            onClick: onRetry,
          } : undefined}
        />
      </div>
    )
  }

  // Filas con divisor, como la bandeja: una tarjeta por canal apilaba bordes y sombras sin aportar.
  return (
    <div ref={listRef} className="py-3">
      <h3 className="mb-2 px-4 text-sm font-medium text-muted-foreground">
        {t("chats.channels")} ({channels.length})
      </h3>

      {/* Canales conectados */}
      {connected.length > 0 && (
        <div className="mb-4">
          <div className="flex items-center gap-2 px-4 pb-1.5">
            <Wifi className="w-3 h-3 text-success" aria-hidden="true" />
            <p className="text-xs font-medium text-success">
              {t("chats.connected")} ({connected.length})
            </p>
          </div>

          <div className="divide-y divide-border border-y border-border">
          {connected.map((channel) => {
            const count = getChannelConversationsCount(channel)
            const isEditing = editingId === channel.id
            const isSelected = selectedChannel === channel.id
            const identifier = getChannelIdentifier(channel)
            const showAi = tenantAiStatus !== "unconfigured" && supportsAiAutoreply(channel.type)
            const tenantAiPaused = tenantAiStatus === "paused"
            // Se muestra si el bot contesta de verdad; el valor del canal queda guardado mientras la IA está pausada.
            const aiOn = !tenantAiPaused && isChannelAiEnabled(channel)
            const aiHint = t(tenantAiPaused ? "chats.channelAi.tenantPaused" : aiOn ? "chats.channelAi.hintOn" : "chats.channelAi.hintOff")
            const subtitle = (
              <span className="flex items-center gap-2 text-xs text-muted-foreground">
                <span>{getChannelDisplayName(channel.type)}</span>
                {identifier && (
                  <>
                    <span aria-hidden="true">•</span>
                    <span className="truncate tabular-nums tracking-tight">{identifier}</span>
                  </>
                )}
              </span>
            )
            return (
            <div
              key={channel.id}
              className={`group relative px-4 py-2.5 transition-colors ${isEditing ? '' : 'hover:bg-accent'} ${isSelected ? 'bg-accent' : ''}`}
            >
              <div className="flex items-center gap-2 sm:gap-3">
                <PlatformIcon
                  type={channelTypeToFilterType(channel.type)}
                  className="w-4 h-4 shrink-0"
                />

                {isEditing ? (
                  <div className="flex-1 min-w-0">
                    <Input
                      autoFocus
                      aria-label={t("chats.renameChannel")}
                      value={draftName}
                      onChange={(e) => setDraftName(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") {
                          e.preventDefault()
                          void submitEditing(channel.id)
                        } else if (e.key === "Escape") {
                          e.preventDefault()
                          cancelEditing()
                        }
                      }}
                      className="h-9 w-full text-base sm:h-8 sm:text-sm"
                    />
                    {subtitle}
                  </div>
                ) : (
                  /* El ::after estira el botón sobre toda la fila: se puede
                     tocar en cualquier parte y el anillo de foco la rodea
                     entera. Las acciones quedan por encima (z-10). */
                  <button
                    type="button"
                    data-channel-id={channel.id}
                    aria-current={isSelected ? "true" : undefined}
                    onClick={() => onChannelSelect(channel.id)}
                    className="flex-1 min-w-0 cursor-pointer text-left outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-inset focus-visible:after:ring-ring/50"
                  >
                    <span className={`block text-sm truncate ${isSelected ? 'font-semibold' : 'font-medium'}`}>
                      {channel.name}
                      {count > 0 && (
                        <span className="ml-1 text-muted-foreground font-normal">({count})</span>
                      )}
                    </span>
                    {subtitle}
                  </button>
                )}

                <div className="relative z-10 flex shrink-0 items-center gap-0.5">
                  {isEditing ? (
                    <>
                      <button
                        type="button"
                        aria-label={t("chats.save")}
                        className="flex h-9 w-9 items-center justify-center rounded-md text-success hover:bg-accent sm:h-8 sm:w-8"
                        onClick={() => void submitEditing(channel.id)}
                      >
                        <Check className="h-4 w-4" />
                      </button>
                      <button
                        type="button"
                        aria-label={t("chats.cancel")}
                        className="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground hover:bg-accent sm:h-8 sm:w-8"
                        onClick={cancelEditing}
                      >
                        <X className="h-4 w-4" />
                      </button>
                    </>
                  ) : (
                    <>
                      {!canSendMessages(channel.type) && (
                        <Badge variant="secondary" className="text-xs">
                          {t("chats.readOnly")}
                        </Badge>
                      )}
                      {/* Los canales de email entran por polling: el botón
                          permite forzar la sincronización sin esperar el tick. */}
                      {channel.type === ChannelType.MAIL && onSyncMailChannel && (
                        <button
                          type="button"
                          aria-label={t("chats.mailSyncNow")}
                          title={t("chats.mailSyncNow")}
                          disabled={syncingId === channel.id}
                          className="flex h-9 w-9 items-center justify-center rounded-md bg-primary/10 text-primary transition-colors hover:bg-primary/15 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/50 disabled:opacity-50 sm:h-8 sm:w-8"
                          onClick={() => void handleSync(channel.id)}
                        >
                          <RefreshCw className={`h-4 w-4 ${syncingId === channel.id ? 'animate-spin' : ''}`} />
                        </button>
                      )}
                      {onRenameChannel && (
                        <button
                          type="button"
                          aria-label={t("chats.renameChannel")}
                          className="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground transition-opacity hover:bg-accent hover:text-foreground sm:h-8 sm:w-8 md:opacity-0 md:group-hover:opacity-100 md:group-focus-within:opacity-100 md:focus-visible:opacity-100"
                          onClick={() => startEditing(channel)}
                        >
                          <Pencil className="h-4 w-4" />
                        </button>
                      )}
                      {onSaveHandoffSettings && (
                        <button
                          type="button"
                          aria-label={t("chats.handoffSettings.open")}
                          title={t("chats.handoffSettings.open")}
                          className="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground transition-opacity hover:bg-accent hover:text-foreground sm:h-8 sm:w-8 md:opacity-0 md:group-hover:opacity-100 md:group-focus-within:opacity-100 md:focus-visible:opacity-100"
                          onClick={() => setHandoffTarget(channel)}
                        >
                          <UserCog className="h-4 w-4" />
                        </button>
                      )}
                      {onDisconnectChannel && (
                        <button
                          type="button"
                          aria-label={t("chats.disconnectChannel")}
                          className="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground transition-opacity hover:bg-destructive/10 hover:text-destructive sm:h-8 sm:w-8 md:opacity-0 md:group-hover:opacity-100 md:group-focus-within:opacity-100 md:focus-visible:opacity-100"
                          onClick={() => setDisconnectTarget(channel)}
                        >
                          <Unplug className="h-4 w-4" />
                        </button>
                      )}
                      {/* Al final de la fila y siempre visible: es estado del canal, no una acción
                          de hover. Queda alineado en columna para leer de un vistazo qué canales tienen IA. */}
                      {showAi && (onToggleChannelAi ? (
                        <label
                          className="flex h-9 cursor-pointer items-center gap-1.5 rounded-md pl-1.5 pr-1 sm:h-8 has-[:disabled]:cursor-not-allowed"
                          title={aiHint}
                        >
                          <Bot
                            className={`h-4 w-4 transition-colors ${aiOn ? "text-ai" : "text-muted-foreground"}`}
                            aria-hidden="true"
                          />
                          <Switch
                            checked={aiOn}
                            disabled={tenantAiPaused || aiPendingIds.has(channel.id)}
                            onCheckedChange={(checked) => void handleToggleAi(channel.id, checked)}
                            aria-label={t("chats.channelAi.toggle", { name: channel.name })}
                            className="data-[state=checked]:bg-ai"
                          />
                        </label>
                      ) : !aiOn && (
                        <span className="flex h-9 w-9 items-center justify-center sm:h-8 sm:w-8">
                          <BotOff className="h-4 w-4 text-muted-foreground" role="img" aria-label={aiHint}>
                            <title>{aiHint}</title>
                          </BotOff>
                        </span>
                      ))}
                    </>
                  )}
                </div>
              </div>
            </div>
          )})}
          </div>
        </div>
      )}

      {/* Canales desconectados */}
      {disconnected.length > 0 && (
        <div className="mb-4">
          <div className="flex items-center gap-2 px-4 pb-1.5">
            <WifiOff className="w-3 h-3 text-destructive" aria-hidden="true" />
            <p className="text-xs font-medium text-destructive">
              {t("chats.disconnected")} ({disconnected.length})
            </p>
          </div>

          <div className="divide-y divide-border border-y border-border">
            {disconnected.map((channel) => (
              // Sin opacidad en el texto: lo dejaría bajo el contraste mínimo. El subtítulo ya dice "Desconectado".
              <div key={channel.id} className="flex items-center gap-3 px-4 py-2.5">
                <PlatformIcon
                  type={channelTypeToFilterType(channel.type)}
                  className="w-4 h-4 shrink-0 opacity-50"
                />
                <div className="flex-1 min-w-0">
                  <p className="font-medium text-sm truncate text-muted-foreground">{channel.name}</p>
                  <p className="text-xs text-muted-foreground">
                    {getChannelDisplayName(channel.type)} • {t("chats.disconnectedLabel")}
                  </p>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Estado vacío */}
      {channels.length === 0 && (
        <div className="mb-4 px-4">
          <EmptyState
            icon={MessageSquare}
            title={t("chats.noChannels")}
            description={`${t("chats.noChannelsDesc")}${activeFilter !== "todos" ? ` de ${getChannelDisplayName(filterTypeToChannelType(activeFilter) || ChannelType.MANUAL)}` : ""}`}
          />
        </div>
      )}

      <AlertDialog open={disconnectTarget !== null} onOpenChange={(open) => { if (!open && !disconnecting) setDisconnectTarget(null) }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("chats.disconnectChannelTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {t("chats.disconnectChannelDesc", { name: disconnectTarget?.name ?? "" })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={disconnecting}>{t("chats.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(e) => { e.preventDefault(); void confirmDisconnect() }}
              disabled={disconnecting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {disconnecting && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t("chats.disconnectChannel")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {onSaveHandoffSettings && (
        <ChannelHandoffDialog
          channel={handoffTarget}
          onOpenChange={(open) => { if (!open) setHandoffTarget(null) }}
          onSave={onSaveHandoffSettings}
        />
      )}
    </div>
  )
}
