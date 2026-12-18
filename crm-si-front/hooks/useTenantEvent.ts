import { useEffect, useRef } from "react"
import { onTenantEvent } from "@/lib/tenantEvents"

/**
 * Escucha un evento en tiempo real del workspace (mensajes, calificador,
 * grupos). Sólo llegan los de canales que el usuario ve: la suscripción la
 * maneja useChannelSubscriptions.
 */
export function useTenantEvent<T>(event: string, handler: (data: T) => void): void {
  const handlerRef = useRef(handler)

  useEffect(() => {
    handlerRef.current = handler
  })

  useEffect(() => onTenantEvent(event, (data) => handlerRef.current(data as T)), [event])
}
