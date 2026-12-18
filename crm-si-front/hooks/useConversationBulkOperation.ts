"use client"

import { useEffect, useRef, useState } from "react"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { getWorkspaceId } from "@/lib/api/auth-token"
import {
  getActiveConversationBulkOperation,
  getConversationBulkOperation,
  type ConversationBulkOperation,
} from "@/lib/api/conversations"
import {
  announceBulkOperation,
  BULK_FINISHED_EVENT,
  BULK_QUEUED_EVENT,
  bulkProgressTitle,
  describeBulkResult,
} from "@/lib/conversation-bulk"
import { formatCount } from "@/lib/format-count"
import { getPusher } from "@/lib/pusher"
import { useAuthStore } from "@/store/useAuthStore"

/**
 * El avance también se consulta cada tanto: si el socket del navegador o el
 * aviso del servidor fallan, el websocket no lo dice y la operación igual termina.
 */
const POLL_INTERVAL_MS = 5000

const isActive = (operation: ConversationBulkOperation) =>
  operation.status === "queued" || operation.status === "processing"

const progressToastId = (operationId: number) => `conversation-bulk-operation-${operationId}`

/**
 * Listener global (montado una vez en AppShell) de la acción en lote que corre
 * en segundo plano: un toast con el avance mientras dura y otro con el
 * resultado al terminar, en cualquier pantalla. Chats la anuncia al encolarla
 * y escucha el final para recargar. El avance llega por el canal privado del
 * usuario y además se consulta cada tanto; al recargar se retoma la que siga
 * en curso.
 */
export function useConversationBulkOperation() {
  const userId = useAuthStore((state) => state.user?.id)
  const activeWorkspaceId = useAuthStore((state) => state.activeWorkspaceId)
  const { t, language } = useTranslation()
  const { addToast, removeToast } = useToast()
  const [activeId, setActiveId] = useState<number | null>(null)
  const activeIdRef = useRef<number | null>(null)
  // Ya mostradas: el "completed" por websocket puede llegar antes que el 202
  // que la anuncia, y seguirla de nuevo repetiría el resultado.
  const finishedIdsRef = useRef<Set<number>>(new Set())

  // Ref: el canal no se vuelve a suscribir porque cambie el idioma.
  const applyRef = useRef<(operation: ConversationBulkOperation) => void>(() => {})
  useEffect(() => {
    applyRef.current = (operation) => {
      if (finishedIdsRef.current.has(operation.id)) return
      if (isActive(operation)) {
        activeIdRef.current = operation.id
        setActiveId(operation.id)
        addToast({
          id: progressToastId(operation.id),
          type: "loading",
          title: bulkProgressTitle(operation.action, operation.params, formatCount(operation.total, language), t),
          description: t("chats.bulk.progress.counter", {
            processed: formatCount(operation.processed, language),
            total: formatCount(operation.total, language),
          }),
        })
        return
      }

      finishedIdsRef.current.add(operation.id)
      activeIdRef.current = null
      setActiveId(null)
      removeToast(progressToastId(operation.id))
      if (operation.status === "completed" && operation.result) {
        addToast(describeBulkResult(operation.action, operation.result, t))
      } else {
        addToast({ type: "error", title: t("chats.bulk.progress.failed"), description: operation.error ?? "" })
      }
      announceBulkOperation(BULK_FINISHED_EVENT, operation)
      // Marcar como leído mueve el contador de no leídos, que escucha este evento.
      if (operation.action === "read") window.dispatchEvent(new Event("conversations:unread-changed"))
    }
  })

  useEffect(() => {
    if (!userId) return
    let cancelled = false
    const follow = (operation: ConversationBulkOperation) => {
      if (!cancelled) applyRef.current(operation)
    }

    getActiveConversationBulkOperation()
      .then((operation) => {
        if (operation && activeIdRef.current === null) follow(operation)
      })
      .catch(() => {})

    // Recién encolada (o ya terminada, con la cola síncrona): pasa a ser la que se sigue.
    const onQueued = (event: Event) => {
      const operation = (event as CustomEvent<ConversationBulkOperation>).detail
      if (finishedIdsRef.current.has(operation.id)) return
      activeIdRef.current = operation.id
      follow(operation)
    }
    window.addEventListener(BULK_QUEUED_EVENT, onQueued)

    const pusher = getPusher()
    const channel = pusher.subscribe(`private-App.Models.User.${userId}`)
    const onUpdated = ({ operation }: { operation: ConversationBulkOperation }) => {
      const workspaceId = getWorkspaceId() ?? useAuthStore.getState().activeWorkspaceId
      if (workspaceId != null && workspaceId !== operation.tenant_id) return
      // La de otra pestaña se sigue si no hay una propia en curso.
      const tracked = activeIdRef.current
      if (tracked === operation.id || (tracked === null && isActive(operation))) follow(operation)
    }
    channel.bind("conversation-bulk-operation.updated", onUpdated)

    return () => {
      cancelled = true
      window.removeEventListener(BULK_QUEUED_EVENT, onQueued)
      // Sin unsubscribe: el canal del usuario lo comparten las notificaciones.
      channel.unbind("conversation-bulk-operation.updated", onUpdated)
      // Otra sesión o workspace: lo que se seguía ya no le corresponde.
      if (activeIdRef.current !== null) removeToast(progressToastId(activeIdRef.current))
      activeIdRef.current = null
      finishedIdsRef.current = new Set()
      setActiveId(null)
    }
  }, [userId, activeWorkspaceId, removeToast])

  useEffect(() => {
    if (activeId === null) return
    let cancelled = false
    const timer = setInterval(() => {
      getConversationBulkOperation(activeId)
        .then((operation) => {
          // Una respuesta que llega después de dejar de seguirla no cuenta.
          if (!cancelled && activeIdRef.current === operation.id) applyRef.current(operation)
        })
        .catch(() => {})
    }, POLL_INTERVAL_MS)
    return () => {
      cancelled = true
      clearInterval(timer)
    }
  }, [activeId])
}
