"use client"

import { useState } from "react"
import { RotateCw } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { useTranslation } from "@/hooks/useTranslation"
import { APP_SHELL_PREFIX, APP_VERSION } from "@/lib/app-version"

/**
 * "Actualizar": recarga forzada, lo más parecido a Ctrl+Shift+R que permite el navegador
 * (skill bims-app-shell; portado de BIMS Projects boton-actualizar.tsx y del app-shell.js del ERP).
 * Borra la Cache Storage y los service workers y recarga con ?v= para saltear cachés
 * intermedias. No toca localStorage/sessionStorage: no desloguea.
 */
export function RefreshButton() {
  const { t } = useTranslation()
  const [loading, setLoading] = useState(false)

  async function refresh() {
    setLoading(true)
    try {
      localStorage.setItem(`${APP_SHELL_PREFIX}.version.actualizada`, APP_VERSION)
    } catch {
      // Sin localStorage (modo privado estricto): igual se recarga.
    }
    try {
      if ("caches" in window) {
        const keys = await caches.keys()
        await Promise.all(keys.map((key) => caches.delete(key)))
      }
      if ("serviceWorker" in navigator) {
        const registrations = await navigator.serviceWorker.getRegistrations()
        await Promise.all(registrations.map((registration) => registration.unregister()))
      }
    } catch {
      // Si algo de esto falla, igual se recarga.
    }
    const url = new URL(window.location.href)
    url.searchParams.set("v", String(Date.now()))
    window.location.replace(url.toString())
  }

  // Solo ícono (ahorra lugar en el header); el nombre va en el tooltip y en aria-label.
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button
          type="button"
          variant="ghost"
          size="icon"
          className="size-8"
          onClick={() => void refresh()}
          disabled={loading}
          data-boton-actualizar
          data-guia="actualizar"
          aria-label={t("shell.refreshTitle")}
        >
          <RotateCw className={loading ? "animate-spin" : undefined} aria-hidden="true" />
        </Button>
      </TooltipTrigger>
      <TooltipContent side="bottom">{t("shell.refresh")}</TooltipContent>
    </Tooltip>
  )
}

/** Saca el ?v= que deja "Actualizar", para que la URL quede limpia. */
export function cleanRefreshParam() {
  try {
    const url = new URL(window.location.href)
    if (!url.searchParams.has("v")) return
    url.searchParams.delete("v")
    window.history.replaceState(window.history.state, "", url.toString())
  } catch {
    // URL inválida: nada que limpiar.
  }
}
