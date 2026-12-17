import type { ReactNode } from "react"

import { cn } from "@/lib/utils"

interface ChatPanelBackgroundProps {
  className?: string
  children?: ReactNode
}

/**
 * Fondo del panel de chat: tinte suave con una trama de puntos hecha con los
 * tokens del tema (anda igual en claro y oscuro). Está aparte para que más
 * adelante el fondo se pueda personalizar sin tocar el contenido del panel.
 */
export function ChatPanelBackground({ className, children }: ChatPanelBackgroundProps) {
  return (
    <div className={cn("relative isolate overflow-hidden bg-muted/40", className)}>
      <div
        aria-hidden="true"
        className="pointer-events-none absolute inset-0 -z-10 opacity-70 [background-image:radial-gradient(var(--border)_1px,transparent_1px)] [background-size:18px_18px] [mask-image:radial-gradient(ellipse_at_center,black_35%,transparent_80%)]"
      />
      <div
        aria-hidden="true"
        className="pointer-events-none absolute left-1/2 top-1/2 -z-10 size-[28rem] -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary/5 blur-3xl"
      />
      {children}
    </div>
  )
}
