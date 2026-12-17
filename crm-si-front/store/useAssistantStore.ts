import { create } from "zustand"

/** Apertura del panel del asistente: lo abren el sidebar (desktop) y el botón flotante (mobile/tablet). */
interface AssistantState {
  open: boolean
  /** Botón que abrió el panel: recibe el foco al cerrarlo (el Sheet no tiene trigger propio). */
  trigger: HTMLElement | null
  openFrom: (trigger: HTMLElement) => void
  setOpen: (open: boolean) => void
}

export const useAssistantStore = create<AssistantState>((set) => ({
  open: false,
  trigger: null,
  openFrom: (trigger) => set({ open: true, trigger }),
  setOpen: (open) => set({ open }),
}))
