"use client"

import type React from "react"
import { saveSidebarPreference } from "@/hooks/useAppSidebar"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { CHAT_LIST_WIDTH_DEFAULT, CHAT_LIST_WIDTH_MAX, CHAT_LIST_WIDTH_MIN, CHAT_LIST_WIDTH_VAR, clampChatListWidth } from "@/lib/chat-list-width"
import { showWidthLabel } from "@/lib/resize-width-label"

const KEYBOARD_STEP = 16

/**
 * Manija en el borde derecho de la columna de la lista de chats (md+). Mismo comportamiento
 * que la del menú lateral (SidebarResizeHandle): mientras se arrastra se escribe la variable
 * CSS directo en el DOM (sin re-render) y al soltar se guarda como preferencia del usuario.
 * Doble clic: vuelve al ancho de fábrica. Flechas izquierda/derecha: de a 16 px.
 */
export function ChatListResizeHandle({ targetId, width }: { targetId: string; width?: number | null }) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const onError = (message: string) => addToast({ type: "error", title: t("shell.chatListWidthError"), description: message })

  const currentWidth = () => document.getElementById(targetId)?.getBoundingClientRect().width ?? CHAT_LIST_WIDTH_MIN
  const widthNow = width ?? undefined

  function start(event: React.PointerEvent<HTMLDivElement>) {
    if (event.button !== 0) return
    event.preventDefault()
    const target = document.getElementById(targetId)
    if (!target) return

    const left = target.getBoundingClientRect().left
    const initial = Math.round(target.getBoundingClientRect().width)
    let next = initial
    let moved = false
    const label = showWidthLabel(target, initial)
    target.dataset.resizing = "true"
    document.body.style.cursor = "col-resize"
    document.body.style.userSelect = "none"

    const move = (moveEvent: PointerEvent) => {
      moved = true
      next = clampChatListWidth(moveEvent.clientX - left)
      target.style.setProperty(CHAT_LIST_WIDTH_VAR, `${next}px`)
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
      if (moved && next !== initial) saveSidebarPreference({ chat_list_width: next }, onError)
    }

    document.addEventListener("pointermove", move)
    document.addEventListener("pointerup", stop)
    document.addEventListener("pointercancel", stop)
  }

  function onKeyDown(event: React.KeyboardEvent<HTMLDivElement>) {
    const delta = event.key === "ArrowRight" ? KEYBOARD_STEP : event.key === "ArrowLeft" ? -KEYBOARD_STEP : 0
    if (delta === 0) return
    event.preventDefault()
    const next = clampChatListWidth(currentWidth() + delta)
    document.getElementById(targetId)?.style.setProperty(CHAT_LIST_WIDTH_VAR, `${next}px`)
    saveSidebarPreference({ chat_list_width: next }, onError)
  }

  function reset() {
    document.getElementById(targetId)?.style.removeProperty(CHAT_LIST_WIDTH_VAR)
    saveSidebarPreference({ chat_list_width: null }, onError)
  }

  return (
    <div
      role="separator"
      aria-orientation="vertical"
      aria-label={t("shell.chatListResize")}
      aria-valuemin={CHAT_LIST_WIDTH_MIN}
      aria-valuemax={CHAT_LIST_WIDTH_MAX}
      aria-valuenow={widthNow}
      tabIndex={0}
      title={t("shell.chatListResizeHint", { width: width ?? CHAT_LIST_WIDTH_DEFAULT })}
      onPointerEnter={(event) => {
        event.currentTarget.title = t("shell.chatListResizeHint", { width: Math.round(currentWidth()) })
      }}
      onPointerDown={start}
      onKeyDown={onKeyDown}
      onDoubleClick={reset}
      className="absolute inset-y-0 -right-1 z-20 hidden w-2 cursor-col-resize outline-none after:absolute after:inset-y-0 after:left-1/2 after:w-0.5 after:-translate-x-1/2 after:transition-colors hover:after:bg-primary/40 focus-visible:after:bg-primary md:block"
      data-testid="chat-list-resize-handle"
    />
  )
}
