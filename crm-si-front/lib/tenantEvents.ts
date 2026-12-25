type Listener = (data: unknown) => void

const listeners = new Map<string, Set<Listener>>()

/**
 * Bus en memoria de los eventos en tiempo real del workspace. Un único
 * listener (useChannelSubscriptions) recibe los de cada canal del CRM que el
 * usuario ve y los reparte acá; las pantallas se enteran con useTenantEvent
 * sin saber a qué canales de websocket hay que suscribirse.
 */
export function emitTenantEvent(event: string, data: unknown): void {
  listeners.get(event)?.forEach((listener) => listener(data))
}

export function onTenantEvent(event: string, listener: Listener): () => void {
  const set = listeners.get(event) ?? new Set<Listener>()
  set.add(listener)
  listeners.set(event, set)
  return () => {
    set.delete(listener)
    if (set.size === 0) listeners.delete(event)
  }
}
