import { ChannelType } from "@/data/enums"

/**
 * Qué se puede adjuntar en el chat y cómo viaja. Los documentos replican
 * App\Support\OutboundDocument del back: el formato sale de la extensión
 * (el navegador reporta un .csv como text/csv, application/vnd.ms-excel o
 * vacío según el sistema operativo).
 */

export type AttachmentKind = "image" | "audio" | "document"

export const MAX_MEDIA_MB = 10
/** Tope de Instagram y Messenger; el back valida el mismo número. */
export const MAX_DOCUMENT_MB = 25

const DOCUMENT_EXTENSIONS = ["csv", "xls", "xlsx", "pdf", "ppt", "pptx"]

// El grabador guarda el blob como "video/webm" en algunos navegadores (mismo
// contenedor que un audio-only webm, pero el browser no distingue el track).
// Sin esto, un audio grabado se clasificaría como imagen y el backend lo rechazaría.
const AUDIO_LIKE_MIME_PREFIXES = ["audio/", "video/webm", "video/mp4"]

function extensionOf(name: string): string {
  return /\.([a-z0-9]+)$/i.exec(name)?.[1].toLowerCase() ?? ""
}

export function attachmentKind(file: File): AttachmentKind {
  if (DOCUMENT_EXTENSIONS.includes(extensionOf(file.name))) return "document"
  if (AUDIO_LIKE_MIME_PREFIXES.some((prefix) => file.type.startsWith(prefix))) return "audio"
  return "image"
}

/** Instagram sólo recibe PDF como archivo; un canal sin envío de documentos devuelve []. */
export function documentExtensionsFor(channelType: ChannelType | null | undefined): string[] {
  switch (channelType) {
    case ChannelType.WHATSAPP:
    case ChannelType.FACEBOOK:
      return DOCUMENT_EXTENSIONS
    case ChannelType.INSTAGRAM:
      return ["pdf"]
    default:
      return []
  }
}

/** Valor del `accept` del input de archivos para el canal. */
export function attachmentAccept(channelType: ChannelType | null | undefined): string {
  return ["image/*", "audio/*", ...documentExtensionsFor(channelType).map((extension) => `.${extension}`)].join(",")
}

export type AttachmentProblem =
  | { kind: "unsupported" }
  | { kind: "documentChannel" }
  | { kind: "tooLarge"; maxMb: number }

/** Motivo por el que el archivo no se puede mandar por el canal, o null si se puede. */
export function attachmentProblem(file: File, channelType: ChannelType | null | undefined): AttachmentProblem | null {
  if (attachmentKind(file) === "document") {
    if (!documentExtensionsFor(channelType).includes(extensionOf(file.name))) return { kind: "documentChannel" }
    return file.size > MAX_DOCUMENT_MB * 1024 * 1024 ? { kind: "tooLarge", maxMb: MAX_DOCUMENT_MB } : null
  }
  if (!file.type.startsWith("image/") && !file.type.startsWith("audio/")) return { kind: "unsupported" }
  return file.size > MAX_MEDIA_MB * 1024 * 1024 ? { kind: "tooLarge", maxMb: MAX_MEDIA_MB } : null
}
