"use client"

import { useEffect } from "react"
import { create } from "zustand"

import type { ConversationView } from "@/data/types"
import { getChatAppearanceRules } from "@/lib/api/chat-appearance"
import { getWorkspaceId } from "@/lib/api/auth-token"
import {
  applyDraft,
  bubbleStyles,
  EMPTY_APPEARANCE,
  resolveAppearance,
  type AppearanceContext,
  type AppearanceDraft,
  type BubbleStyles,
  type ChatAppearance,
  type ChatAppearanceRule,
} from "@/lib/chat-appearance"

interface ChatAppearanceState {
  rules: ChatAppearanceRule[]
  canManageTenant: boolean
  status: "idle" | "loading" | "ready" | "error"
  workspaceId: number | null
  /** Chat abierto y vista de la bandeja que se está mirando (la fija la pantalla de Chats). */
  context: AppearanceContext
  /** Edición en curso desde "Apariencia": se ve en vivo y se descarta si no se guarda. */
  draft: AppearanceDraft | null

  /** Derivados: chat abierto (con la edición encima) y panel vacío (vista + general). */
  chat: ChatAppearance
  panel: ChatAppearance
  bubbles: BubbleStyles

  load: (force?: boolean) => Promise<void>
  setRules: (rules: ChatAppearanceRule[]) => void
  setContext: (context: AppearanceContext) => void
  setDraft: (draft: AppearanceDraft | null) => void
}

const EMPTY_CONTEXT: AppearanceContext = { conversationId: null, channelId: null, view: null }

function same<T>(a: T, b: T): boolean {
  return JSON.stringify(a) === JSON.stringify(b)
}

/** Recalcula los derivados conservando las referencias que no cambiaron (menos re-renders de burbujas). */
function derive(
  state: Pick<ChatAppearanceState, "rules" | "context" | "draft" | "chat" | "panel" | "bubbles">,
): Pick<ChatAppearanceState, "chat" | "panel" | "bubbles"> {
  const chat = applyDraft(resolveAppearance(state.rules, state.context), state.draft)
  const panel = resolveAppearance(state.rules, { view: state.context.view })
  const bubbles = bubbleStyles(chat)
  return {
    chat: same(chat, state.chat) ? state.chat : chat,
    panel: same(panel, state.panel) ? state.panel : panel,
    bubbles: same(bubbles, state.bubbles) ? state.bubbles : bubbles,
  }
}

let inFlight: Promise<void> | null = null

export const useChatAppearanceStore = create<ChatAppearanceState>((set, get) => ({
  rules: [],
  canManageTenant: false,
  status: "idle",
  workspaceId: null,
  context: EMPTY_CONTEXT,
  draft: null,
  chat: EMPTY_APPEARANCE,
  panel: EMPTY_APPEARANCE,
  bubbles: {},

  load: (force = false) => {
    const workspaceId = getWorkspaceId()
    const state = get()
    // Otro workspace: las reglas del anterior no aplican.
    const stale = state.workspaceId !== workspaceId
    if (inFlight && !stale) return inFlight
    if (!force && !stale && state.status === "ready") return Promise.resolve()

    set({ status: state.status === "ready" && !stale ? "ready" : "loading", workspaceId })
    const request = getChatAppearanceRules()
      .then(({ rules, canManageTenant }) => {
        if (get().workspaceId !== workspaceId) return
        set((current) => ({ rules, canManageTenant, status: "ready", ...derive({ ...current, rules }) }))
      })
      .catch(() => {
        // Sin reglas queda el aspecto de siempre: no se avisa, no es un error para el usuario.
        set((current) => ({ status: current.status === "ready" ? "ready" : "error" }))
      })
      .finally(() => {
        if (inFlight === request) inFlight = null
      })
    inFlight = request
    return request
  },

  setRules: (rules) => set((current) => ({ rules, status: "ready", ...derive({ ...current, rules }) })),

  setContext: (context) => {
    if (same(context, get().context)) return
    set((current) => ({ context, ...derive({ ...current, context }) }))
  },

  setDraft: (draft) => set((current) => ({ draft, ...derive({ ...current, draft }) })),
}))

/**
 * La pantalla de Chats avisa qué chat está abierto y qué vista se mira: con eso se
 * resuelve la apariencia del hilo, de las burbujas y del panel vacío.
 */
export function useChatAppearanceContext(
  conversationId: number | null | undefined,
  channelId: number | null | undefined,
  view: ConversationView,
) {
  const setContext = useChatAppearanceStore((s) => s.setContext)
  const load = useChatAppearanceStore((s) => s.load)

  useEffect(() => {
    void load()
  }, [load])

  useEffect(() => {
    setContext({ conversationId: conversationId ?? null, channelId: channelId ?? null, view })
  }, [setContext, conversationId, channelId, view])
}
