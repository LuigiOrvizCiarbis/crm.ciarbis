"use client"

import { useCallback, useEffect, useSyncExternalStore } from "react"
import { getContactOrigins, type ContactOriginChannel, type ContactOriginItem } from "@/lib/api/contact-origins"

interface OriginsState {
  status: "idle" | "loading" | "ready" | "error"
  origins: ContactOriginItem[]
  channels: ContactOriginChannel[]
  canManage: boolean
}

// Una sola carga por pestaña: la usan el filtro, la columna y el formulario de Contactos.
let state: OriginsState = { status: "idle", origins: [], channels: [], canManage: false }
const listeners = new Set<() => void>()
let inflight: Promise<void> | null = null

function emit(next: OriginsState) {
  state = next
  listeners.forEach((listener) => listener())
}

function load(force = false): Promise<void> {
  if (inflight) return inflight
  if (!force && state.status === "ready") return Promise.resolve()
  emit({ ...state, status: "loading" })
  inflight = getContactOrigins()
    .then(({ origins, channels, canManage }) => emit({ status: "ready", origins, channels, canManage }))
    .catch(() => emit({ ...state, status: "error" }))
    .finally(() => {
      inflight = null
    })
  return inflight
}

const subscribe = (listener: () => void) => {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

const IDLE: OriginsState = { status: "idle", origins: [], channels: [], canManage: false }

/** Orígenes manuales del workspace y canales visibles; `reload` tras editarlos en Ajustes. */
export function useContactOrigins() {
  const snapshot = useSyncExternalStore(subscribe, () => state, () => IDLE)

  useEffect(() => {
    void load()
  }, [])

  const reload = useCallback(() => load(true), [])

  return { ...snapshot, reload }
}
