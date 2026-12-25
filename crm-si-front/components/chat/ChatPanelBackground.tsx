import type { ReactNode } from "react"

import { hasCustomBackground, presetLayerStyle, type ChatAppearance } from "@/lib/chat-appearance"
import { cn } from "@/lib/utils"

interface ChatBackgroundLayersProps {
  appearance: ChatAppearance
  className?: string
}

/**
 * Capas del fondo personalizado (Apariencia): color, trama prediseñada o imagen subida.
 * Van detrás del contenido (absolute, sin eventos). Sin color propio, la trama toma el
 * color del texto del tema, así se ve igual de sutil en claro y en oscuro.
 */
export function ChatBackgroundLayers({ appearance, className }: ChatBackgroundLayersProps) {
  const { background, background_color: color } = appearance

  return (
    <div
      aria-hidden="true"
      className={cn("pointer-events-none absolute inset-0 z-0 overflow-hidden", className)}
      style={color ? { backgroundColor: color } : undefined}
    >
      {background?.kind === "preset" && (
        <div className="absolute inset-0" style={presetLayerStyle(background.preset, color)} />
      )}
      {background?.kind === "image" && (
        <div
          className="absolute inset-0 bg-cover bg-center dark:brightness-[.8]"
          style={{ backgroundImage: `url(${JSON.stringify(background.url)})` }}
        />
      )}
    </div>
  )
}

interface ChatPanelBackgroundProps {
  className?: string
  children?: ReactNode
  /** Apariencia resuelta; sin fondo propio queda el de siempre. */
  appearance?: ChatAppearance
}

/**
 * Fondo del panel de chat: tinte suave con una trama de puntos hecha con los
 * tokens del tema (anda igual en claro y oscuro). Si hay una apariencia con
 * fondo propio (color, trama o imagen), se dibuja esa en su lugar.
 */
export function ChatPanelBackground({ className, children, appearance }: ChatPanelBackgroundProps) {
  if (appearance && hasCustomBackground(appearance)) {
    return (
      <div className={cn("relative isolate overflow-hidden", className)}>
        <ChatBackgroundLayers appearance={appearance} className="-z-10" />
        {children}
      </div>
    )
  }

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
