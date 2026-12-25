"use client"

import { useEffect, useState } from "react"
import { getChannels } from "@/lib/api/channels"
import { acquireChannel } from "@/lib/pusher"
import { emitTenantEvent } from "@/lib/tenantEvents"
import { useAuthStore } from "@/store/useAuthStore"

/**
 * Listener global (montado una vez en AppShell): se suscribe al canal de
 * websocket de cada canal del CRM que el usuario ve, más el del workspace, y
 * reparte sus eventos con emitTenantEvent. Se resuscribe cuando cambia lo que
 * ve (grilla de permisos, rol o un canal nuevo), sin volver a iniciar sesión.
 */
export function useChannelSubscriptions(): void {
  const tenantId = useAuthStore((state) => state.user?.tenant_id)
  const [accessVersion, setAccessVersion] = useState(0)

  useEffect(() => {
    const onAccessChanged = () => setAccessVersion((version) => version + 1)
    window.addEventListener("channel-access-changed", onAccessChanged)
    return () => window.removeEventListener("channel-access-changed", onAccessChanged)
  }, [])

  useEffect(() => {
    if (!tenantId) return
    let cancelled = false
    const releases: Array<() => void> = []
    const forward = (event: string, data: unknown) => {
      if (!event.startsWith("pusher:")) emitTenantEvent(event, data)
    }
    const subscribe = (name: string) => {
      const { channel, release } = acquireChannel(name)
      channel.bind_global(forward)
      releases.push(() => {
        channel.unbind_global(forward)
        release()
      })
    }

    subscribe(`private-tenant.${tenantId}`)
    // Sin permiso para listar canales no hay chats que escuchar.
    getChannels()
      .then((channels) => {
        if (cancelled) return
        channels.forEach((channel) => subscribe(`private-tenant.${tenantId}.channel.${channel.id}`))
      })
      .catch(() => {})

    return () => {
      cancelled = true
      releases.forEach((release) => release())
    }
  }, [tenantId, accessVersion])
}
