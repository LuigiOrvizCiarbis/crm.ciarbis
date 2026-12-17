import { useCallback, useState } from "react"
import type { Conversation, Message } from "@/data/types"

/** Igual que AiQualitySignals::REACTION_WINDOW_MINUTES en el backend. */
const REACTION_WINDOW_MS = 30 * 60 * 1000

/** La última respuesta de la IA, si salió hace poco: después ya es un seguimiento, no una reacción. */
function recentAiReplyId(messages: Message[] | undefined): number | null {
  if (!messages) return null
  for (let i = messages.length - 1; i >= 0; i--) {
    const message = messages[i]
    if (message.ai_traced) {
      return Date.now() - Date.parse(message.created_at) <= REACTION_WINDOW_MS ? message.id : null
    }
  }
  return null
}

/**
 * Respuesta de la IA sobre la que preguntarle al operador por qué tomó la
 * conversación. Se pregunta cuando el bot pasa de prendido a apagado en la
 * conversación abierta sin una derivación de por medio: lo apagó el operador
 * o lo apagó el backend porque el operador escribió. Si la IA derivó, tomarla
 * es lo esperado y no se pregunta.
 */
export function useAiInterventionPrompt(conversation: Conversation | null) {
  const id = conversation?.id ?? null
  const botOn = Boolean(conversation?.aiAutoreplyEnabled)
  const [tracked, setTracked] = useState({ id, botOn })
  const [replyId, setReplyId] = useState<number | null>(null)
  const dismiss = useCallback(() => setReplyId(null), [])

  // Se ajusta durante el render, no en un efecto: el cambio sale del estado de la misma página.
  if (tracked.id !== id || tracked.botOn !== botOn) {
    setTracked({ id, botOn })
    const operatorTookOver = tracked.id === id && tracked.botOn && !botOn && !conversation?.humanHandoff
    setReplyId(operatorTookOver ? recentAiReplyId(conversation?.messages) : null)
  }

  return { replyId, dismiss }
}
