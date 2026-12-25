"use client"

import { useEffect, useState } from "react"
import { Tag } from "lucide-react"
import { ChannelScopeMenu } from "@/components/chat/ChannelScopeMenu"
import { CheckBox } from "@/components/chat/StageFilterMenu"
import type { Channel } from "@/data/types"
import { useContactOrigins } from "@/hooks/useContactOrigins"
import { useTranslation } from "@/hooks/useTranslation"
import { getChannels } from "@/lib/api/channels"
import { getContactOriginCounts, type ContactOriginCounts } from "@/lib/api/contact-origins"
import { formatCount } from "@/lib/format-count"
import { normalizeScope, type ChannelScope } from "@/lib/chats/channel-scope"
import { cn } from "@/lib/utils"

interface ContactOriginFilterProps {
  scope: ChannelScope
  origins: number[]
  onChange: (next: { originScope: ChannelScope; origins: number[] }) => void
  /** Teléfono: contactos que deja la selección, para "Ver N". */
  resultCount?: number
  /**
   * Query string de Contactos sin el filtro de Origen: con él, el menú muestra
   * cuántos contactos hay por canal, tipo y origen (se piden al abrirlo).
   */
  countsQuery?: string
  className?: string
}

/** Conteos del filtro: se piden con el menú abierto y se rehacen si cambian los demás filtros. */
function useOriginCounts(query: string | undefined, open: boolean): ContactOriginCounts | undefined {
  const [result, setResult] = useState<{ key: string; counts: ContactOriginCounts | null } | null>(null)
  const fresh = query !== undefined && result?.key === query

  useEffect(() => {
    if (query === undefined || !open || fresh) return
    const controller = new AbortController()
    const timeout = setTimeout(() => {
      getContactOriginCounts(query, controller.signal)
        .then((counts) => setResult({ key: query, counts }))
        .catch(() => {
          // Sin números el filtro sigue andando.
          if (!controller.signal.aborted) setResult({ key: query, counts: null })
        })
    }, 300)
    return () => {
      clearTimeout(timeout)
      controller.abort()
    }
  }, [query, open, fresh])

  return fresh ? result?.counts ?? undefined : undefined
}

// Los canales cambian poco: una carga por pestaña alcanza para el filtro.
let channelsCache: Promise<Channel[]> | null = null

/**
 * Filtro "Origen" de Contactos: el mismo selector de canales de Chats y Embudo
 * (todos, todos los WhatsApp, todos los Instagram… y cada canal), más los
 * orígenes manuales del workspace (Manual, Referido, Calle, Evento…).
 */
export function ContactOriginFilter({ scope, origins, onChange, resultCount, countsQuery, className }: ContactOriginFilterProps) {
  const { t, language } = useTranslation()
  const [menuOpen, setMenuOpen] = useState(false)
  const counts = useOriginCounts(countsQuery, menuOpen)
  const { origins: manualOrigins } = useContactOrigins()
  const [channels, setChannels] = useState<Channel[]>([])
  const [status, setStatus] = useState<"loading" | "ready" | "error">("loading")
  const [reloadKey, setReloadKey] = useState(0)

  useEffect(() => {
    let cancelled = false
    if (reloadKey > 0) channelsCache = null
    channelsCache ??= getChannels()
    channelsCache
      .then((list) => {
        if (cancelled) return
        setChannels(list)
        setStatus("ready")
      })
      .catch(() => {
        channelsCache = null
        if (!cancelled) setStatus("error")
      })
    return () => {
      cancelled = true
    }
  }, [reloadKey])

  const toggleOrigin = (id: number) => {
    const next = origins.includes(id) ? origins.filter((item) => item !== id) : [...origins, id]
    onChange({ originScope: scope, origins: next })
  }

  const selectedNames = manualOrigins.filter((origin) => origins.includes(origin.id)).map((origin) => origin.name)
  const rowClass = "flex min-h-9 w-full min-w-0 items-center gap-2.5 rounded-md px-2 py-1.5 text-left text-sm outline-none transition-colors hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 max-md:min-h-11"

  const section = manualOrigins.length > 0 ? (
    <section aria-labelledby="contact-origin-manual" className="border-t border-border p-1.5">
      <h3 id="contact-origin-manual" className="px-2 pb-1 pt-1.5 text-xs font-medium text-muted-foreground">
        {t("contactsPage.origin.otherOrigins")}
      </h3>
      <ul>
        {manualOrigins.map((origin) => {
          const checked = origins.includes(origin.id)
          return (
            <li key={origin.id}>
              <button
                type="button"
                role="checkbox"
                aria-checked={checked}
                data-scope-item
                onClick={() => toggleOrigin(origin.id)}
                className={rowClass}
              >
                <CheckBox state={checked ? "on" : "off"} />
                <Tag className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                <span className="min-w-0 flex-1 truncate">{origin.name}</span>
                {counts && <span className="ml-auto shrink-0 text-xs tabular-nums text-muted-foreground">{formatCount(counts.origins.get(origin.id) ?? 0, language)}</span>}
              </button>
            </li>
          )
        })}
      </ul>
    </section>
  ) : null

  return (
    <div className={cn("min-w-0", className)}>
      <ChannelScopeMenu
        channels={channels}
        scope={scope}
        onChange={(next) => onChange({ originScope: normalizeScope(next, channels), origins })}
        loading={status === "loading"}
        loadFailed={status === "error"}
        onRetry={() => {
          setStatus("loading")
          setReloadKey((key) => key + 1)
        }}
        variant="bar"
        canManage={false}
        resultCount={resultCount}
        countByChannel={counts?.channels}
        countByType={counts?.types}
        onOpenChange={setMenuOpen}
        extra={section ? {
          section,
          selectedCount: origins.length,
          summary: selectedNames.length === 1 ? selectedNames[0] : t("contactsPage.origin.count", { count: selectedNames.length }),
          onClear: () => onChange({ originScope: null, origins: [] }),
        } : undefined}
      />
    </div>
  )
}
