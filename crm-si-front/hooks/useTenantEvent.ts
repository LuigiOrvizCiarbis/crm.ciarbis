import { useEffect, useRef } from "react"
import { acquireChannel } from "@/lib/pusher"
import { useAuthStore } from "@/store/useAuthStore"

/** Escucha un evento del canal privado del workspace; varios componentes comparten el canal. */
export function useTenantEvent<T>(event: string, handler: (data: T) => void): void {
  const handlerRef = useRef(handler)
  const tenantId = useAuthStore((state) => state.user?.tenant_id)

  useEffect(() => {
    handlerRef.current = handler
  })

  useEffect(() => {
    if (!tenantId) return
    const { channel, release } = acquireChannel(`private-tenant.${tenantId}`)
    const listener = (data: T) => handlerRef.current(data)
    channel.bind(event, listener)

    return () => {
      channel.unbind(event, listener)
      release()
    }
  }, [tenantId, event])
}
