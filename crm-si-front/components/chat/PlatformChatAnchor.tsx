import type { ComponentProps } from "react"
import { useComposerStore } from "@/store/useComposerStore"
import { platformChatHref, type PlatformChatLink } from "@/lib/utils/channelHelpers"

interface PlatformChatAnchorProps extends Omit<ComponentProps<"a">, "href" | "target" | "rel"> {
  link: PlatformChatLink
}

/**
 * Enlace a la plataforma con el borrador del composer ya escrito. Se suscribe al borrador por su
 * cuenta para que cada tecla re-renderice sólo el enlace y no el encabezado del chat.
 */
export function PlatformChatAnchor({ link, ...props }: PlatformChatAnchorProps) {
  const href = useComposerStore((state) => platformChatHref(link, state.draft))
  // mailto lo resuelve el cliente de correo: una pestaña nueva quedaría en blanco.
  const opensNewTab = link.channel !== "mail"

  return (
    <a
      {...props}
      href={href}
      {...(opensNewTab ? { target: "_blank", rel: "noopener noreferrer" } : {})}
    />
  )
}
