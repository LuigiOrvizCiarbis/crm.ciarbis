"use client"

import { useCallback, useEffect, useSyncExternalStore } from "react"

import type { ContactPriority } from "@/data/types"
import { getContactPriorities } from "@/lib/api/contact-priorities"

type State = {
  priorities: ContactPriority[]
  delayMinutes: number
  status: "idle" | "loading" | "ready" | "error"
}

/**
 * Prioridades del cliente del tenant, compartidas entre la barra del chat y
 * Configuración: una sola carga por sesión y `reload()` después de editar.
 */
let state: State = { priorities: [], delayMinutes: 8, status: "idle" }
let inFlight: Promise<void> | null = null
const listeners = new Set<() => void>()

function setState(next: Partial<State>) {
  state = { ...state, ...next }
  listeners.forEach((listener) => listener())
}

function load(force = false): Promise<void> {
  if (inFlight) return inFlight
  if (!force && state.status === "ready") return Promise.resolve()
  setState({ status: state.status === "ready" ? "ready" : "loading" })
  inFlight = getContactPriorities()
    .then(({ priorities, delayMinutes }) => setState({ priorities, delayMinutes, status: "ready" }))
    .catch(() => setState({ status: state.status === "ready" ? "ready" : "error" }))
    .finally(() => {
      inFlight = null
    })
  return inFlight
}

/** Reemplaza el estado local tras una edición, sin esperar otra carga. */
export function setContactPrioritiesCache(next: Partial<Pick<State, "priorities" | "delayMinutes">>) {
  setState({ ...next, status: "ready" })
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

const getSnapshot = () => state

export function useContactPriorities() {
  const snapshot = useSyncExternalStore(subscribe, getSnapshot, getSnapshot)

  useEffect(() => {
    void load()
  }, [])

  const reload = useCallback(() => load(true), [])

  return { ...snapshot, reload }
}

/** Un contacto sin prioridad cuenta como baja. */
export function effectivePriority(priorities: ContactPriority[], priorityId: number | null | undefined): ContactPriority | undefined {
  return priorities.find((priority) => priority.id === priorityId) ?? priorities.find((priority) => priority.system_key === "baja")
}
