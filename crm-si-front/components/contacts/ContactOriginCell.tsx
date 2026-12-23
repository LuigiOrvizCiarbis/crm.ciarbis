"use client"

import { Check, ChevronDown, Tag } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { useContactOrigins } from "@/hooks/useContactOrigins"
import type { ContactOriginChannel, ContactOriginValue } from "@/lib/api/contact-origins"
import { channelChipClass, channelKey } from "@/lib/utils/channelHelpers"
import { cn } from "@/lib/utils"

const SOURCE_LABELS: Record<string, string> = {
  whatsapp: "WhatsApp",
  instagram: "Instagram",
  facebook: "Facebook",
  mail: "Email",
  manual: "Manual",
}

export interface OriginChoice {
  origin_channel_id: number | null
  contact_origin_id: number | null
}

/** Texto del origen: el nombre real del canal o del origen manual; sin dato, el tipo viejo (source). */
export function originLabel(origin: ContactOriginValue | null | undefined, source: string | null | undefined): string {
  if (origin) return origin.name
  return SOURCE_LABELS[source ?? ""] ?? source ?? "—"
}

export function OriginBadge({ origin, source, className }: { origin: ContactOriginValue | null | undefined; source: string | null | undefined; className?: string }) {
  const isChannel = origin?.kind === "channel"
  // La agenda de WhatsApp sin número identificado se ve como WhatsApp.
  const isAgenda = origin?.kind === "whatsapp_agenda"
  const key = isChannel ? channelKey(origin.channel_type) : isAgenda ? "whatsapp" : origin ? "manual" : channelKey(source)
  return (
    <Badge variant="outline" className={cn("max-w-full gap-1 truncate", channelChipClass(key), className)} title={`Origen: ${originLabel(origin, source)}`}>
      {isChannel || isAgenda || !origin ? <PlatformIcon type={key} className="size-3 shrink-0" aria-hidden="true" /> : <Tag className="size-3 shrink-0" aria-hidden="true" />}
      <span className="truncate">{originLabel(origin, source)}</span>
    </Badge>
  )
}

/**
 * "· también en: IG 2, WP Ventas": otros canales en los que el contacto tiene
 * chat además del de origen. El filtro de canal lo encuentra por cualquiera.
 */
export function AlsoInChannels({ channels, className }: { channels: ContactOriginChannel[] | null | undefined; className?: string }) {
  if (!channels || channels.length === 0) return null
  const names = channels.map((channel) => channel.name).join(", ")
  return (
    <span className={cn("flex min-w-0 items-center gap-1 text-xs text-muted-foreground", className)} title={`También en: ${names}`}>
      <span className="shrink-0">· también en:</span>
      {channels.slice(0, 2).map((channel) => (
        <PlatformIcon key={channel.id} type={channelKey(channel.channel_type)} className="size-3 shrink-0" aria-hidden="true" />
      ))}
      <span className="truncate">{names}</span>
    </span>
  )
}

/**
 * Celda "Origen": muestra el canal real o el origen manual (y los otros
 * canales en los que tiene chat) y, con permiso de edición, deja cambiarlo
 * por otro canal u origen.
 */
export function ContactOriginCell({
  origin,
  otherChannels,
  source,
  canEdit,
  onChange,
}: {
  origin: ContactOriginValue | null | undefined
  otherChannels?: ContactOriginChannel[]
  source: string | null | undefined
  canEdit: boolean
  onChange: (choice: OriginChoice) => void
}) {
  const main = canEdit
    ? <OriginMenu origin={origin} source={source} onChange={onChange} />
    : <OriginBadge origin={origin} source={source} />
  if (!otherChannels || otherChannels.length === 0) return main

  return (
    <div className="flex min-w-0 items-center gap-1">
      <div className="min-w-0 max-w-[60%] shrink-0">{main}</div>
      <AlsoInChannels channels={otherChannels} />
    </div>
  )
}

function OriginMenu({
  origin,
  source,
  onChange,
}: {
  origin: ContactOriginValue | null | undefined
  source: string | null | undefined
  onChange: (choice: OriginChoice) => void
}) {
  const { origins, channels, status } = useContactOrigins()

  const isCurrent = (kind: "channel" | "origin", id: number) =>
    kind === "channel" ? origin?.kind === "channel" && origin.id === id : origin?.kind !== "channel" && origin?.id === id

  return (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <button
          type="button"
          className="group flex w-full min-w-0 items-center gap-1 rounded px-1 py-0.5 text-left outline-none transition-colors hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring/50"
          aria-label={`Origen: ${originLabel(origin, source)}. Cambiar`}
        >
          <OriginBadge origin={origin} source={source} />
          <ChevronDown className="size-3 shrink-0 text-muted-foreground opacity-0 group-hover:opacity-100" aria-hidden="true" />
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="max-h-80 w-60 overflow-y-auto">
        {status === "loading" && origins.length === 0 ? (
          <DropdownMenuLabel className="text-xs font-normal text-muted-foreground">Cargando…</DropdownMenuLabel>
        ) : null}
        {channels.length > 0 && <DropdownMenuLabel className="text-xs text-muted-foreground">Canales</DropdownMenuLabel>}
        {channels.map((channel) => (
          <DropdownMenuItem key={`c${channel.id}`} onSelect={() => onChange({ origin_channel_id: channel.id, contact_origin_id: null })} className="gap-2">
            <PlatformIcon type={channelKey(channel.channel_type)} className="size-4 shrink-0" aria-hidden="true" />
            <span className="min-w-0 flex-1 truncate">{channel.name}</span>
            {isCurrent("channel", channel.id) && <Check className="size-4 shrink-0" aria-hidden="true" />}
          </DropdownMenuItem>
        ))}
        {channels.length > 0 && origins.length > 0 && <DropdownMenuSeparator />}
        {origins.length > 0 && <DropdownMenuLabel className="text-xs text-muted-foreground">Otros orígenes</DropdownMenuLabel>}
        {origins.map((item) => (
          <DropdownMenuItem key={`o${item.id}`} onSelect={() => onChange({ origin_channel_id: null, contact_origin_id: item.id })} className="gap-2">
            <Tag className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            <span className="min-w-0 flex-1 truncate">{item.name}</span>
            {isCurrent("origin", item.id) && <Check className="size-4 shrink-0" aria-hidden="true" />}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
