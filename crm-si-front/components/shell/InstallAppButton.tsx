"use client"

import { useEffect, useState } from "react"
import { MonitorDown } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { useTranslation } from "@/hooks/useTranslation"

// Evento de Chrome/Edge (no está en los tipos de TypeScript).
type InstallPromptEvent = Event & {
  prompt: () => Promise<void>
  userChoice: Promise<{ outcome: "accepted" | "dismissed" }>
}

function isIos() {
  return /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1)
}

function isStandalone() {
  return window.matchMedia("(display-mode: standalone)").matches || (navigator as { standalone?: boolean }).standalone === true
}

/**
 * "Instalar app" (PWA, skill bims-app-shell; portado de BIMS Projects boton-instalar-app.tsx
 * más el caso iPhone/iPad del ERP). Chrome/Edge: aparece con beforeinstallprompt y se oculta
 * al instalar. Safari de iPad/iPhone no tiene el evento: se muestra igual (si no está
 * instalada) y abre las instrucciones "Compartir → Agregar a inicio".
 */
export function InstallAppButton() {
  const { t } = useTranslation()
  const [promptEvent, setPromptEvent] = useState<InstallPromptEvent | null>(null)
  const [iosHint, setIosHint] = useState(false)

  useEffect(() => {
    const onPrompt = (event: Event) => {
      event.preventDefault()
      setPromptEvent(event as InstallPromptEvent)
    }
    const onInstalled = () => {
      setPromptEvent(null)
      setIosHint(false)
    }
    window.addEventListener("beforeinstallprompt", onPrompt)
    window.addEventListener("appinstalled", onInstalled)
    // Se detecta en el cliente: en el render del server no hay navigator.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setIosHint(isIos() && !isStandalone())
    return () => {
      window.removeEventListener("beforeinstallprompt", onPrompt)
      window.removeEventListener("appinstalled", onInstalled)
    }
  }, [])

  if (promptEvent) {
    const install = async () => {
      await promptEvent.prompt()
      await promptEvent.userChoice
      setPromptEvent(null)
    }
    return (
      <Button type="button" variant="ghost" size="sm" onClick={() => void install()} title={t("shell.installTitle")} data-guia="instalar-app">
        <MonitorDown aria-hidden="true" />
        <span className="max-lg:hidden">{t("shell.install")}</span>
      </Button>
    )
  }

  if (!iosHint) return null

  return (
    <Popover>
      <PopoverTrigger asChild>
        <Button type="button" variant="ghost" size="sm" title={t("shell.installTitle")} data-guia="instalar-app">
          <MonitorDown aria-hidden="true" />
          <span className="max-lg:hidden">{t("shell.install")}</span>
        </Button>
      </PopoverTrigger>
      <PopoverContent align="end" className="w-72 text-sm">
        <p className="font-medium">{t("shell.installIosTitle")}</p>
        <p className="mt-1 text-muted-foreground">{t("shell.installIosText")}</p>
      </PopoverContent>
    </Popover>
  )
}
