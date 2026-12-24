"use client"

import Link from "next/link"
import { Contact, PlugZap, Users, type LucideIcon } from "lucide-react"

import { ChatPanelBackground } from "@/components/chat/ChatPanelBackground"
import { useTranslation } from "@/hooks/useTranslation"
import { hasCustomBackground } from "@/lib/chat-appearance"
import { cn } from "@/lib/utils"
import { useChatAppearanceStore } from "@/store/useChatAppearanceStore"

interface ChatEmptyPanelProps {
  className?: string
  /** Acciones que ya existen en la pantalla; las que no se pasan no se muestran. */
  onConnectChannel?: () => void
  onNewGroup?: () => void
}

const ACTION_CLASS =
  "flex w-20 flex-col items-center gap-2 rounded-lg p-1 text-xs font-medium text-muted-foreground outline-none transition-colors hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
const ACTION_ICON_CLASS =
  "grid size-12 place-items-center rounded-full border border-border bg-card text-primary shadow-xs transition-colors group-hover:bg-accent"

function ActionIcon({ icon: Icon }: { icon: LucideIcon }) {
  return (
    <span className={ACTION_ICON_CLASS}>
      <Icon className="size-5" aria-hidden="true" />
    </span>
  )
}

/** Panel derecho de Chats en escritorio cuando no hay un chat abierto (como WhatsApp Web o Telegram). */
export function ChatEmptyPanel({ className, onConnectChannel, onNewGroup }: ChatEmptyPanelProps) {
  const { t } = useTranslation()
  // Apariencia de la vista que se está mirando (o la general). Con fondo propio, el
  // contenido va sobre una tarjeta para que se lea sobre cualquier color o imagen.
  const appearance = useChatAppearanceStore((s) => s.panel)
  const onCustomBackground = hasCustomBackground(appearance)

  return (
    <ChatPanelBackground appearance={appearance} className={cn("flex-1 flex-col items-center justify-center p-8", className)}>
      <div
        className={cn(
          "flex max-w-sm flex-col items-center text-center",
          onCustomBackground && "rounded-2xl border border-border/60 bg-card/90 p-6 shadow-sm backdrop-blur-sm",
        )}
      >
        {/* eslint-disable-next-line @next/next/no-img-element -- SVG estático de marca, igual que BimsLogo */}
        <img src="/brand/bims-mark.svg" alt="" aria-hidden="true" width={72} height={72} className="size-18 opacity-90" />
        <h2 className="mt-6 text-lg font-semibold tracking-tight text-foreground">{t("chats.emptyPanel.title")}</h2>
        <p className="mt-1.5 text-pretty text-sm text-muted-foreground">{t("chats.emptyPanel.description")}</p>

        <div className="mt-8 flex flex-wrap items-start justify-center gap-4">
          {onConnectChannel && (
            <button type="button" onClick={onConnectChannel} className={cn("group", ACTION_CLASS)}>
              <ActionIcon icon={PlugZap} />
              {t("chats.emptyPanel.connectChannel")}
            </button>
          )}
          {onNewGroup && (
            <button type="button" onClick={onNewGroup} className={cn("group", ACTION_CLASS)}>
              <ActionIcon icon={Users} />
              {t("chats.emptyPanel.newGroup")}
            </button>
          )}
          <Link href="/contactos" className={cn("group", ACTION_CLASS)}>
            <ActionIcon icon={Contact} />
            {t("chats.emptyPanel.contacts")}
          </Link>
        </div>
      </div>
      <p className="absolute inset-x-0 bottom-5 px-6 text-center text-xs text-muted-foreground/80">
        <span className={cn(onCustomBackground && "rounded-full bg-card/90 px-3 py-1 backdrop-blur-sm")}>{t("chats.emptyPanel.footer")}</span>
      </p>
    </ChatPanelBackground>
  )
}
