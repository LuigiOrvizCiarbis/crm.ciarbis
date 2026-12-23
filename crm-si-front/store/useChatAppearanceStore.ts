"use client"

import { useEffect } from "react"
import { useTheme } from "next-themes"
import { create } from "zustand"

import type { ConversationView } from "@/data/types"
import { getChatAppearanceRules } from "@/lib/api/chat-appearance"
import { getWorkspaceId } from "@/lib/api/auth-token"
import {
  applyDraft,
  bubbleStyles,
  EMPTY_APPEARANCE,
  resolveAppearance,
  withTemplate,
  type AppearanceContext,
  type AppearanceDraft,
  type AppearanceTheme,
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
  /** Tema de la app en pantalla: las reglas y la Plantilla WP son de un tema. */
  theme: AppearanceTheme

  /**
   * Derivados: chat abierto (con la edición encima) y panel vacío (vista + general), con la
   * Plantilla WP debajo. `chatOwn` es sólo lo elegido (null = por defecto), para el editor.
   */
  chatOwn: ChatAppearance
  chat: ChatAppearance
  panel: ChatAppearance
  bubbles: BubbleStyles

  load: (force?: boolean) => Promise<void>
  setRules: (rules: ChatAppearanceRule[]) => void
  setContext: (context: AppearanceContext) => void
  setDraft: (draft: AppearanceDraft | null) => void
  setTheme: (theme: AppearanceTheme) => void
}

const EMPTY_CONTEXT: AppearanceContext = { conversationId: null, channelId: null, view: null }

function same<T>(a: T, b: T): boolean {
  return JSON.stringify(a) === JSON.stringify(b)
}

/** Recalcula los derivados conservando las referencias que no cambiaron (menos re-renders de burbujas). */
function derive(
  state: Pick<ChatAppearanceState, "rules" | "context" | "draft" | "theme" | "chatOwn" | "chat" | "panel" | "bubbles">,
): Pick<ChatAppearanceState, "chatOwn" | "chat" | "panel" | "bubbles"> {
  const chatOwn = applyDraft(resolveAppearance(state.rules, state.context, state.theme), state.draft)
  const chat = withTemplate(chatOwn, state.theme)
  const panel = withTemplate(resolveAppearance(state.rules, { view: state.context.view }, state.theme), state.theme)
  const bubbles = bubbleStyles(chat)
  return {
    chatOwn: same(chatOwn, state.chatOwn) ? state.chatOwn : chatOwn,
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
  theme: "light",
  chatOwn: EMPTY_APPEARANCE,
  ...derive({
    rules: [],
    context: EMPTY_CONTEXT,
    draft: null,
    theme: "light",
    chatOwn: EMPTY_APPEARANCE,
    chat: EMPTY_APPEARANCE,
    panel: EMPTY_APPEARANCE,
    bubbles: {},
  }),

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

  setTheme: (theme) => {
    if (theme === get().theme) return
    // Lo que se estaba editando era para el otro tema: se descarta.
    set((current) => ({ theme, draft: null, ...derive({ ...current, theme, draft: null }) }))
  },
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
  const setTheme = useChatAppearanceStore((s) => s.setTheme)
  const load = useChatAppearanceStore((s) => s.load)
  const { resolvedTheme } = useTheme()

  useEffect(() => {
    setTheme(resolvedTheme === "dark" ? "dark" : "light")
  }, [setTheme, resolvedTheme])

  useEffect(() => {
    void load()
  }, [load])

  useEffect(() => {
    setContext({ conversationId: conversationId ?? null, channelId: channelId ?? null, view })
  }, [setContext, conversationId, channelId, view])
}
