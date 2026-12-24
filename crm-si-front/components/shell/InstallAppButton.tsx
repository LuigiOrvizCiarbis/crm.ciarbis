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

declare global {
  interface Window {
    /** Lo guarda el script del <head> de client-layout al recibir beforeinstallprompt. */
    __bimsInstallPrompt?: InstallPromptEvent | null
  }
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
    // El evento lo guarda el script del <head> (client-layout): suele llegar antes que este botón.
    const sync = () => setPromptEvent(window.__bimsInstallPrompt ?? null)
    window.addEventListener("bims:install-prompt", sync)
    // Se detecta en el cliente: en el render del server no hay navigator ni el evento guardado.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    sync()
    setIosHint(isIos() && !isStandalone())
    return () => window.removeEventListener("bims:install-prompt", sync)
  }, [])

  if (promptEvent) {
    const install = async () => {
      await promptEvent.prompt()
      await promptEvent.userChoice
      // Chrome no deja usar el mismo aviso dos veces.
      window.__bimsInstallPrompt = null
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
