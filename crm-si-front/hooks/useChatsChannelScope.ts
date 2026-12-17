"use client"

import { useCallback, useEffect, useRef, useState } from "react"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { updateChatsChannels } from "@/lib/api/profile"
import { sameScope, type ChannelScope } from "@/lib/chats/channel-scope"
import { useAuthStore } from "@/store/useAuthStore"

/** Espera entre tildes antes de guardar: elegir tres canales es un solo pedido. */
const SAVE_DELAY_MS = 600

/**
 * Canales que mira la bandeja de Chats, guardados en el perfil (la misma selección en
 * cada dispositivo). Se aplica al instante; si el guardado falla queda aplicada igual
 * y se avisa una sola vez.
 */
export function useChatsChannelScope(): [ChannelScope, (next: ChannelScope) => void] {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const saved = useAuthStore((state) => state.user?.preferences?.chats_channels ?? null)
  const updateUser = useAuthStore((state) => state.updateUser)
  const [scope, setScopeState] = useState<ChannelScope>(saved)
  const [syncedSaved, setSyncedSaved] = useState<ChannelScope>(saved)
  // Cada cambio local invalida las respuestas en vuelo: una vieja no debe pisar la selección nueva.
  const seqRef = useRef(0)
  const pendingRef = useRef<{ value: ChannelScope; timer: ReturnType<typeof setTimeout> } | null>(null)
  const warnedRef = useRef(false)

  // Otra selección guardada (otro dispositivo, cambio de cuenta): se toma ésa.
  if (!sameScope(saved, syncedSaved)) {
    setSyncedSaved(saved)
    if (pendingRef.current === null) setScopeState(saved)
  }

  const persist = useCallback(async (value: ChannelScope, seq: number) => {
    const { data, error } = await updateChatsChannels(value).catch(() => ({ data: undefined, error: "network" }))
    if (seq !== seqRef.current) return
    if (error) {
      if (!warnedRef.current) {
        warnedRef.current = true
        addToast({ type: "error", title: t("chats.channelScope.saveFailed") })
      }
      return
    }
    if (data) updateUser({ preferences: data })
  }, [addToast, t, updateUser])

  const setScope = useCallback((next: ChannelScope) => {
    setScopeState(next)
    const seq = ++seqRef.current
    if (pendingRef.current) clearTimeout(pendingRef.current.timer)
    const timer = setTimeout(() => {
      pendingRef.current = null
      void persist(next, seq)
    }, SAVE_DELAY_MS)
    pendingRef.current = { value: next, timer }
  }, [persist])

  // Salir de Chats con un cambio sin guardar: se guarda igual.
  useEffect(() => () => {
    const pending = pendingRef.current
    if (!pending) return
    clearTimeout(pending.timer)
    pendingRef.current = null
    void updateChatsChannels(pending.value).then(({ data }) => {
      if (data) useAuthStore.getState().updateUser({ preferences: data })
    }).catch(() => undefined)
  }, [])

  return [scope, setScope]
}
