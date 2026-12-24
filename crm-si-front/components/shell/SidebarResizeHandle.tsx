"use client"

import type React from "react"
import { saveSidebarPreference } from "@/hooks/useAppSidebar"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { SIDEBAR_WIDTH_MAX, SIDEBAR_WIDTH_MIN, SIDEBAR_WIDTH_VAR, clampSidebarWidth } from "@/lib/sidebar-width"
import { showWidthLabel } from "@/lib/resize-width-label"

const KEYBOARD_STEP = 16

/**
 * Manija en el borde derecho del menú expandido (desktop). Mismo criterio que
 * sidebar-resize-handle.tsx de BIMS Projects: mientras se arrastra se escribe la variable
 * CSS directo en el DOM (sin re-render) y al soltar se guarda, con debounce, como ancho
 * propio del usuario. Doble clic: vuelve al predeterminado de la empresa.
 */
export function SidebarResizeHandle({ width, targetId }: { width: number; targetId: string }) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const onError = (message: string) => addToast({ type: "error", title: t("shell.sidebarWidthError"), description: message })

  function start(event: React.PointerEvent<HTMLDivElement>) {
    if (event.button !== 0) return
    event.preventDefault()
    const target = document.getElementById(targetId)
    if (!target) return

    const left = target.getBoundingClientRect().left
    let next = width
    let moved = false
    const label = showWidthLabel(target, width)
    target.dataset.resizing = "true"
    document.body.style.cursor = "col-resize"
    document.body.style.userSelect = "none"

    const move = (moveEvent: PointerEvent) => {
      moved = true
      next = clampSidebarWidth(moveEvent.clientX - left)
      target.style.setProperty(SIDEBAR_WIDTH_VAR, `${next}px`)
      label.update(next)
    }
    const stop = () => {
      document.removeEventListener("pointermove", move)
      document.removeEventListener("pointerup", stop)
      document.removeEventListener("pointercancel", stop)
      label.remove()
      delete target.dataset.resizing
      document.body.style.cursor = ""
      document.body.style.userSelect = ""
      if (moved && next !== width) saveSidebarPreference({ width: next }, onError)
    }

    document.addEventListener("pointermove", move)
    document.addEventListener("pointerup", stop)
    document.addEventListener("pointercancel", stop)
  }

  function onKeyDown(event: React.KeyboardEvent<HTMLDivElement>) {
    const delta = event.key === "ArrowRight" ? KEYBOARD_STEP : event.key === "ArrowLeft" ? -KEYBOARD_STEP : 0
    if (delta === 0) return
    event.preventDefault()
    saveSidebarPreference({ width: clampSidebarWidth(width + delta) }, onError)
  }

  return (
    <div
      role="separator"
      aria-orientation="vertical"
      aria-label={t("shell.sidebarResize")}
      aria-valuemin={SIDEBAR_WIDTH_MIN}
      aria-valuemax={SIDEBAR_WIDTH_MAX}
      aria-valuenow={width}
      tabIndex={0}
      title={t("shell.sidebarResizeHint", { width })}
      onPointerDown={start}
      onKeyDown={onKeyDown}
      onDoubleClick={() => saveSidebarPreference({ width: null }, onError)}
      className="absolute inset-y-0 -right-1 z-20 w-2 cursor-col-resize outline-none after:absolute after:inset-y-0 after:left-1/2 after:w-0.5 after:-translate-x-1/2 after:transition-colors hover:after:bg-primary/40 focus-visible:after:bg-primary"
    />
  )
}
