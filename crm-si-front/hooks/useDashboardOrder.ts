"use client"

import { useRef, useState } from "react"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { updateDashboardOrder } from "@/lib/api/profile"
import { DEFAULT_DASHBOARD_ORDER, moveModule, resolveDashboardOrder, type DashboardModuleId } from "@/lib/dashboard-layout"
import { useAuthStore } from "@/store/useAuthStore"

interface DashboardOrder {
  order: DashboardModuleId[]
  /** El usuario tiene un orden propio guardado (no el de fábrica). */
  customized: boolean
  move: (activeId: DashboardModuleId, overId: DashboardModuleId) => void
  reset: () => void
}

/**
 * Orden de las secciones del Panel, guardado en el perfil. Los cambios se ven al instante y se
 * deshacen con un aviso si el guardado falla.
 */
export function useDashboardOrder(): DashboardOrder {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const saved = useAuthStore((state) => state.user?.preferences?.dashboard_order)
  const updateUser = useAuthStore((state) => state.updateUser)
  const [order, setOrder] = useState(() => resolveDashboardOrder(saved))
  const [syncedSaved, setSyncedSaved] = useState(saved)
  // Sólo la última respuesta cuenta: si el usuario suelta otra vez antes de que vuelva la anterior.
  const seqRef = useRef(0)

  // Otro orden guardado (respuesta del servidor, cambio de cuenta): se toma ése.
  if (saved !== syncedSaved) {
    setSyncedSaved(saved)
    setOrder(resolveDashboardOrder(saved))
  }

  const persist = async (value: DashboardModuleId[] | null, previous: DashboardModuleId[]) => {
    const seq = ++seqRef.current
    const { data, error } = await updateDashboardOrder(value).catch(() => ({ data: undefined, error: "network" }))
    if (seq !== seqRef.current) return
    if (error) {
      setOrder(previous)
      addToast({ type: "error", title: t("common.error"), description: t("dashboard.layout.saveFailed") })
      return
    }
    if (data) updateUser({ preferences: data })
  }

  const move = (activeId: DashboardModuleId, overId: DashboardModuleId) => {
    const next = moveModule(order, activeId, overId)
    if (next === order) return
    setOrder(next)
    void persist(next, order)
  }

  const reset = () => {
    setOrder([...DEFAULT_DASHBOARD_ORDER])
    void persist(null, order)
  }

  return { order, customized: Array.isArray(saved) && saved.length > 0, move, reset }
}
