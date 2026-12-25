"use client"

import { useEffect, useState } from "react"
import { Maximize, Minimize } from "lucide-react"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"

/**
 * Pantalla completa (Fullscreen API), portado de BIMS Projects boton-pantalla-completa.tsx.
 * El estado se lee de fullscreenchange: también se actualiza si se sale con Esc o F11.
 * Sin soporte (Safari de iPhone) no se muestra.
 */
export function FullscreenButton() {
  const { t } = useTranslation()
  const [supported, setSupported] = useState(false)
  const [active, setActive] = useState(false)

  useEffect(() => {
    // Se detecta en el cliente: en el render del server no hay document.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setSupported(document.fullscreenEnabled === true)
    const onChange = () => setActive(document.fullscreenElement !== null)
    onChange()
    document.addEventListener("fullscreenchange", onChange)
    return () => document.removeEventListener("fullscreenchange", onChange)
  }, [])

  if (!supported) return null

  function toggle() {
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {})
    else document.documentElement.requestFullscreen().catch(() => {})
  }

  const label = active ? t("shell.exitFullscreen") : t("shell.fullscreen")

  return (
    <Button type="button" variant="ghost" size="icon" className="size-8" onClick={toggle} title={label} aria-label={label} aria-pressed={active}>
      {active ? <Minimize aria-hidden="true" /> : <Maximize aria-hidden="true" />}
    </Button>
  )
}
