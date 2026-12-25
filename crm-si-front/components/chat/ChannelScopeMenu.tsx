"use client"

import Link from "next/link"
import { useMemo, useState, type KeyboardEvent, type ReactNode } from "react"
import { ChevronDown, Inbox, Search, Settings2, WifiOff } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Drawer, DrawerContent, DrawerFooter, DrawerTitle } from "@/components/ui/drawer"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { CheckBox } from "@/components/chat/StageFilterMenu"
import type { Channel } from "@/data/types"
import { useIsMobile } from "@/hooks/use-mobile"
import { useTranslation } from "@/hooks/useTranslation"
import {
  SCOPE_CHANNEL_TYPES,
  isInScope,
  scopeTypeOf,
  toggleScopeChannel,
  toggleScopeType,
  typeCheckState,
  type ChannelScope,
  type ScopeChannelType,
} from "@/lib/chats/channel-scope"
import { getChannelIdentifier, isChannelConnected } from "@/lib/utils/channelHelpers"
import { cn } from "@/lib/utils"
import { formatCount } from "@/lib/format-count"

/** Con más canales que esto el panel trae un buscador. */
const SEARCH_THRESHOLD = 8

const TYPE_LABEL: Record<ScopeChannelType, string> = {
  whatsapp: "WhatsApp",
  instagram: "Instagram",
  facebook: "Facebook",
  mail: "Email",
}

interface ChannelScopeMenuProps {
  /** Canales que el usuario puede ver; el backend ya los recorta por permiso. */
  channels: Channel[]
  scope: ChannelScope
  onChange: (scope: ChannelScope) => void
  loading: boolean
  loadFailed: boolean
  onRetry: () => void
  /** Chats sin leer por canal, sin contar la propia selección. */
  unreadByChannel?: Map<number, number>
  /** "bar": botón compacto sobre la lista ancha; "rail": fila entera de la columna con un chat abierto. */
  variant: "bar" | "rail"
  /** Lleva a Configuración › Canales. */
  canManage: boolean
  onReconnect?: (channel: Channel) => void
  /** Teléfono: chats que deja la selección, para el botón "Ver N chats". */
  resultCount?: number
  /** Teléfono: acción extra al pie del panel (conectar un canal). */
  footerAction?: ReactNode
  /**
   * Opciones que no son canales y se suman a la selección (Contactos: orígenes
   * manuales). Con alguna elegida, "Todos" deja de estar tildado.
   */
  extra?: ScopeMenuExtra
  /** Contactos: cuántos hay por canal y por tipo ("whatsapp"…), con los demás filtros. */
  countByChannel?: Map<number, number>
  countByType?: Map<string, number>
  /** Avisa al abrir o cerrar (para pedir los conteos sólo con el menú abierto). */
  onOpenChange?: (open: boolean) => void
}

export interface ScopeMenuExtra {
  section: ReactNode
  selectedCount: number
  /** Resumen del botón cuando sólo hay extras elegidos (p. ej. "Referido"). */
  summary: string
  /** "Todos" también limpia los extras. */
  onClear: () => void
}

/**
 * Qué canales mira la bandeja: todos, uno o más tipos enteros, o canales sueltos.
 * En escritorio es un popover; en el teléfono, un drawer inferior para el pulgar.
 */
export function ChannelScopeMenu({
  channels,
  scope,
  onChange,
  loading,
  loadFailed,
  onRetry,
  unreadByChannel,
  variant,
  canManage,
  onReconnect,
  resultCount,
  footerAction,
  extra,
  countByChannel,
  countByType,
  onOpenChange,
}: ChannelScopeMenuProps) {
  const { t } = useTranslation()
  const isMobile = useIsMobile()
  const [open, setOpenState] = useState(false)
  const setOpen = (next: boolean) => {
    setOpenState(next)
    onOpenChange?.(next)
  }

  const included = useMemo(() => channels.filter((channel) => isInScope(scope, channel)), [channels, scope])
  const unreadElsewhere = useMemo(() => {
    if (scope === null || !unreadByChannel) return 0
    return channels.reduce((sum, channel) => sum + (isInScope(scope, channel) ? 0 : unreadByChannel.get(channel.id) ?? 0), 0)
  }, [channels, scope, unreadByChannel])

  if (loading && channels.length === 0) {
    return (
      <span
        role="status"
        aria-label={t("chats.channelScope.loading")}
        className={cn("block animate-pulse rounded-md bg-muted", variant === "rail" ? "h-9 w-full" : "h-9 w-48")}
      />
    )
  }

  const extraCount = extra?.selectedCount ?? 0
  const channelSummary = scopeSummary(scope, included, t)
  const summary = extraCount === 0 ? channelSummary
    : scope === null ? extra?.summary ?? channelSummary
    : `${channelSummary} +${extraCount}`
  const iconTypes = scope === null
    ? []
    : [...new Set(included.map(scopeTypeOf).filter((type): type is ScopeChannelType => type !== null))].slice(0, 3)

  const trigger = (
    <Button
      variant={variant === "rail" ? "ghost" : "outline"}
      size="sm"
      onClick={isMobile ? () => setOpen(true) : undefined}
      aria-label={loadFailed ? t("chats.channelScope.label") : scope === null && extraCount === 0 ? t("chats.channelScope.all") : t("chats.channelScope.triggerLabel", { value: summary })}
      className={cn(
        "min-w-0 gap-2 font-medium",
        variant === "rail" ? "h-9 w-full justify-start px-2" : "w-full justify-start bg-transparent md:w-auto md:max-w-[180px]",
        (scope !== null || extraCount > 0) && variant === "bar" && "border-primary/40",
        // Teléfono: 44 px para el pulgar.
        "max-md:h-11",
      )}
    >
      {iconTypes.length === 0 ? (
        <Inbox className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      ) : (
        <span className="flex shrink-0 -space-x-1" aria-hidden="true">
          {iconTypes.map((type) => (
            <span key={type} className="flex size-5 items-center justify-center rounded-full bg-background ring-1 ring-border">
              <PlatformIcon type={type} className="size-3" />
            </span>
          ))}
        </span>
      )}
      <span className="min-w-0 flex-1 truncate text-left">{loadFailed ? t("chats.channelScope.label") : summary}</span>
      {unreadElsewhere > 0 && (
        <span className="size-2 shrink-0 rounded-full bg-primary" title={t("chats.channelScope.unreadElsewhere")}>
          <span className="sr-only">{t("chats.channelScope.unreadElsewhere")}</span>
        </span>
      )}
      <ChevronDown className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
    </Button>
  )

  const panel = (
    <ScopePanel
      channels={channels}
      scope={scope}
      onChange={onChange}
      loadFailed={loadFailed}
      onRetry={onRetry}
      unreadByChannel={unreadByChannel}
      canManage={canManage}
      onReconnect={onReconnect ? (channel) => { setOpen(false); onReconnect(channel) } : undefined}
      onNavigate={() => setOpen(false)}
      touch={isMobile}
      extra={extra}
      countByChannel={countByChannel}
      countByType={countByType}
    />
  )

  if (isMobile) {
    return (
      <>
        {trigger}
        <Drawer open={open} onOpenChange={setOpen}>
          <DrawerContent className="max-h-[85vh]">
            <DrawerTitle className="sr-only">{t("chats.channelScope.label")}</DrawerTitle>
            <div className="min-h-0 flex-1 overflow-y-auto">{panel}</div>
            <DrawerFooter className="gap-2 border-t border-border pt-3">
              {footerAction}
              <Button onClick={() => setOpen(false)}>
                {resultCount === undefined
                  ? t("chats.channelScope.done")
                  : t("chats.channelScope.showResults", { count: resultCount })}
              </Button>
            </DrawerFooter>
          </DrawerContent>
        </Drawer>
      </>
    )
  }

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>{trigger}</PopoverTrigger>
      <PopoverContent align="start" className="w-[340px] p-0">
        <div className="max-h-[min(70vh,560px)] overflow-y-auto">{panel}</div>
      </PopoverContent>
    </Popover>
  )
}

function scopeSummary(scope: ChannelScope, included: Channel[], t: (key: string, params?: Record<string, string | number>) => string): string {
  // Sin recorte el botón dice sólo "Canales": así entra en una línea con Etiquetas, Etapas y Anuncios.
  if (scope === null) return t("chats.channelScope.label")
  if (scope.channel_ids.length === 0 && scope.types.length === 1) {
    return t("chats.channelScope.allOfType", { type: TYPE_LABEL[scope.types[0]] })
  }
  if (included.length === 1) return included[0].name
  if (included.length === 2) return `${included[0].name}, ${included[1].name}`
  return t("chats.channelScope.count", { count: included.length })
}

function ScopePanel({
  channels,
  scope,
  onChange,
  loadFailed,
  onRetry,
  unreadByChannel,
  canManage,
  onReconnect,
  onNavigate,
  touch,
  extra,
  countByChannel,
  countByType,
}: {
  channels: Channel[]
  scope: ChannelScope
  onChange: (scope: ChannelScope) => void
  loadFailed: boolean
  onRetry: () => void
  unreadByChannel?: Map<number, number>
  canManage: boolean
  onReconnect?: (channel: Channel) => void
  onNavigate: () => void
  touch: boolean
  extra?: ScopeMenuExtra
  countByChannel?: Map<number, number>
  countByType?: Map<string, number>
}) {
  const { t, language } = useTranslation()
  // Conteo neutro (Contactos): sólo si llegaron los números; un canal sin contactos dice 0.
  const totalBadge = <K,>(counts: Map<K, number> | undefined, key: K) => counts && (
    <span className="ml-auto shrink-0 text-xs tabular-nums text-muted-foreground">{formatCount(counts.get(key) ?? 0, language)}</span>
  )
  const [query, setQuery] = useState("")

  const sorted = useMemo(() => {
    const order = (channel: Channel) => {
      const type = scopeTypeOf(channel)
      return type === null ? SCOPE_CHANNEL_TYPES.length : SCOPE_CHANNEL_TYPES.indexOf(type)
    }
    return [...channels].sort((a, b) => order(a) - order(b) || a.name.localeCompare(b.name))
  }, [channels])

  const term = query.trim().toLocaleLowerCase()
  const matches = (channel: Channel) => !term
    || channel.name.toLocaleLowerCase().includes(term)
    || (getChannelIdentifier(channel) ?? "").toLocaleLowerCase().includes(term)
  const connected = sorted.filter((channel) => isChannelConnected(channel) && matches(channel))
  const disconnected = sorted.filter((channel) => !isChannelConnected(channel) && matches(channel))
  const presentTypes = SCOPE_CHANNEL_TYPES.filter((type) => channels.some((channel) => scopeTypeOf(channel) === type))

  const rowClass = cn(
    "flex w-full min-w-0 items-center gap-2.5 rounded-md px-2 text-left text-sm outline-none transition-colors hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/50",
    touch ? "min-h-11 py-2" : "min-h-9 py-1.5",
  )

  // Flechas para recorrer las opciones; Tab sale del panel como en cualquier menú.
  const handleKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (!["ArrowDown", "ArrowUp", "Home", "End"].includes(event.key)) return
    const items = Array.from(event.currentTarget.querySelectorAll<HTMLElement>("[data-scope-item]"))
    if (items.length === 0) return
    event.preventDefault()
    const index = items.indexOf(document.activeElement as HTMLElement)
    const next = event.key === "Home" ? 0
      : event.key === "End" ? items.length - 1
      : event.key === "ArrowDown" ? Math.min(items.length - 1, index + 1)
      : Math.max(0, index - 1)
    items[next]?.focus()
  }

  if (loadFailed) {
    return (
      <div className="flex flex-col items-center gap-3 px-4 py-8 text-center text-sm text-muted-foreground">
        <p>{t("chats.channelScope.loadError")}</p>
        <Button variant="outline" size="sm" onClick={onRetry}>{t("chats.retry")}</Button>
      </div>
    )
  }

  if (channels.length === 0 && !extra) {
    return (
      <div className="flex flex-col gap-1 px-4 py-6 text-sm">
        <p className="font-medium">{t("chats.channelScope.noChannels.title")}</p>
        <p className="text-muted-foreground">
          {t(canManage ? "chats.channelScope.noChannels.adminDesc" : "chats.channelScope.noChannels.employeeDesc")}
        </p>
      </div>
    )
  }

  const unreadBadge = (count: number) => count > 0 && (
    <span className="ml-auto flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-semibold tabular-nums text-primary-foreground">
      <span aria-hidden="true">{formatCount(count, language)}</span>
      <span className="sr-only">{t("chats.channelScope.unreadCount", { count })}</span>
    </span>
  )

  const channelRow = (channel: Channel, isConnected: boolean) => {
    const checked = isInScope(scope, channel) && scope !== null
    const identifier = getChannelIdentifier(channel)
    const type = scopeTypeOf(channel) ?? "manual"
    const typeLabel = TYPE_LABEL[type as ScopeChannelType] ?? ""
    const subtitle = isConnected
      ? (identifier && identifier !== channel.name ? identifier : typeLabel)
      : `${typeLabel} · ${t("chats.disconnectedLabel")}`
    const unread = unreadByChannel?.get(channel.id) ?? 0
    return (
      <li key={channel.id} className="flex items-center gap-1">
        <button
          type="button"
          role="checkbox"
          aria-checked={checked}
          // Nombre y número en dos renglones se leerían pegados ("Ventas+54 11…"): se nombran separados.
          aria-label={[channel.name, subtitle, unread > 0 ? t("chats.channelScope.unreadCount", { count: unread }) : null].filter(Boolean).join(", ")}
          data-scope-item
          onClick={() => onChange(toggleScopeChannel(scope, channel, channels))}
          className={rowClass}
        >
          <CheckBox state={checked ? "on" : "off"} />
          {isConnected ? (
            <PlatformIcon type={type} className="size-4 shrink-0" aria-hidden="true" />
          ) : (
            <WifiOff className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
          )}
          <span className="flex min-w-0 flex-1 flex-col">
            <span className={cn("truncate", isConnected ? "font-medium" : "text-muted-foreground")}>{channel.name}</span>
            <span className="truncate text-xs tabular-nums text-muted-foreground">{subtitle}</span>
          </span>
          {unread > 0 ? unreadBadge(unread) : totalBadge(countByChannel, channel.id)}
        </button>
        {!isConnected && onReconnect && (
          <Button variant="ghost" size="sm" className="shrink-0 text-primary" onClick={() => onReconnect(channel)}>
            {t("chats.channelScope.reconnect")}
          </Button>
        )}
      </li>
    )
  }

  return (
    <div className="flex flex-col" onKeyDown={handleKeyDown}>
      {channels.length > SEARCH_THRESHOLD && (
        <div className="relative border-b border-border p-2">
          <Search className="pointer-events-none absolute left-4 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
          <Input
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder={t("chats.channelScope.search")}
            aria-label={t("chats.channelScope.search")}
            className="h-9 pl-8"
          />
        </div>
      )}

      {!term && (
        <div className="p-1.5">
          <button
            type="button"
            role="checkbox"
            aria-checked={scope === null && !extra?.selectedCount}
            data-scope-item
            onClick={() => {
              onChange(null)
              extra?.onClear()
            }}
            className={rowClass}
          >
            <CheckBox state={scope === null && !extra?.selectedCount ? "on" : "off"} />
            <Inbox className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            <span className="flex-1 font-medium">{t("chats.channelScope.all")}</span>
          </button>
        </div>
      )}

      {!term && presentTypes.length > 1 && (
        <section aria-labelledby="channel-scope-types" className="border-t border-border p-1.5">
          <h3 id="channel-scope-types" className="px-2 pb-1 pt-1.5 text-xs font-medium text-muted-foreground">
            {t("chats.channelScope.byType")}
          </h3>
          <ul>
            {presentTypes.map((type) => {
              const state = typeCheckState(scope, type, channels)
              const unread = channels.reduce((sum, channel) => sum + (scopeTypeOf(channel) === type ? unreadByChannel?.get(channel.id) ?? 0 : 0), 0)
              return (
                <li key={type}>
                  <button
                    type="button"
                    role="checkbox"
                    aria-checked={state === "on" ? true : state === "mixed" ? "mixed" : false}
                    data-scope-item
                    onClick={() => onChange(toggleScopeType(scope, type, channels))}
                    className={rowClass}
                  >
                    <CheckBox state={state} />
                    <PlatformIcon type={type} className="size-4 shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1 truncate">{t("chats.channelScope.allOfType", { type: TYPE_LABEL[type] })}</span>
                    {unread > 0 ? unreadBadge(unread) : totalBadge(countByType, type)}
                  </button>
                </li>
              )
            })}
          </ul>
        </section>
      )}

      {connected.length > 0 && (
        <section aria-labelledby="channel-scope-channels" className="border-t border-border p-1.5">
          <h3 id="channel-scope-channels" className="px-2 pb-1 pt-1.5 text-xs font-medium text-muted-foreground">
            {t("chats.channelScope.channels")}
          </h3>
          <ul>{connected.map((channel) => channelRow(channel, true))}</ul>
        </section>
      )}

      {disconnected.length > 0 && (
        <section aria-labelledby="channel-scope-disconnected" className="border-t border-border p-1.5">
          <h3 id="channel-scope-disconnected" className="px-2 pb-1 pt-1.5 text-xs font-medium text-muted-foreground">
            {t("chats.channelScope.disconnected", { count: disconnected.length })}
          </h3>
          <ul>{disconnected.map((channel) => channelRow(channel, false))}</ul>
        </section>
      )}

      {extra && !term && extra.section}

      {term && connected.length === 0 && disconnected.length === 0 && (
        <p className="px-4 py-6 text-center text-sm text-muted-foreground">{t("chats.channelScope.noMatches")}</p>
      )}

      {canManage && (
        <div className="border-t border-border p-1.5">
          <Link href="/configuracion/canales" data-scope-item onClick={onNavigate} className={cn(rowClass, "text-muted-foreground hover:text-foreground")}>
            <Settings2 className="size-4 shrink-0" aria-hidden="true" />
            {t("chats.channelScope.manage")}
          </Link>
        </div>
      )}
    </div>
  )
}
