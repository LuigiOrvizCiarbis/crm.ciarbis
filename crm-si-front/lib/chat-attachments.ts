import { ChannelType } from "@/data/enums"

/**
 * Qué se puede adjuntar en el chat y cómo viaja. Los documentos replican
 * App\Support\OutboundDocument del back: el formato sale de la extensión
 * (el navegador reporta un .csv como text/csv, application/vnd.ms-excel o
 * vacío según el sistema operativo).
 */

export type AttachmentKind = "image" | "audio" | "video" | "document"

export const MAX_MEDIA_MB = 10
/** Tope de Instagram y Messenger; el back valida el mismo número. */
export const MAX_DOCUMENT_MB = 25

const DOCUMENT_EXTENSIONS = ["csv", "xls", "xlsx", "pdf", "ppt", "pptx"]

const VIDEO_EXTENSIONS = ["mp4", "mov", "3gp", "webm"]

/** Prefijo con que VoiceRecorder nombra sus grabaciones (pueden venir como video/webm o video/mp4). */
const VOICE_NOTE_PREFIX = "nota-de-voz-"

/**
 * Formato y peso de video por canal. Replica App\Support\OutboundVideo del back:
 * WhatsApp MP4/3GP hasta 16 MB; Instagram MP4/MOV/WEBM y Messenger MP4/MOV hasta 25 MB.
 */
export function videoRulesFor(channelType: ChannelType | null | undefined): { mimes: string[]; maxMb: number; formats: string } | null {
  switch (channelType) {
    case ChannelType.WHATSAPP:
      return { mimes: ["video/mp4", "video/3gpp"], maxMb: 16, formats: "MP4 o 3GP" }
    case ChannelType.INSTAGRAM:
      return { mimes: ["video/mp4", "video/quicktime", "video/webm"], maxMb: 25, formats: "MP4, MOV o WEBM" }
    case ChannelType.FACEBOOK:
      return { mimes: ["video/mp4", "video/quicktime"], maxMb: 25, formats: "MP4 o MOV" }
    default:
      return null
  }
}

// El grabador guarda el blob como "video/webm" en algunos navegadores (mismo
// contenedor que un audio-only webm, pero el browser no distingue el track).
// Sin esto, un audio grabado se clasificaría como imagen y el backend lo rechazaría.
const AUDIO_LIKE_MIME_PREFIXES = ["audio/", "video/webm", "video/mp4"]

function extensionOf(name: string): string {
  return /\.([a-z0-9]+)$/i.exec(name)?.[1].toLowerCase() ?? ""
}

/** Video elegido por la persona (no una nota de voz grabada en un contenedor de video). */
function isVideoFile(file: File): boolean {
  return file.type.startsWith("video/")
    && !file.name.startsWith(VOICE_NOTE_PREFIX)
    && VIDEO_EXTENSIONS.includes(extensionOf(file.name))
}

export function attachmentKind(file: File): AttachmentKind {
  if (DOCUMENT_EXTENSIONS.includes(extensionOf(file.name))) return "document"
  if (isVideoFile(file)) return "video"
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
  return [
    "image/*",
    "audio/*",
    ...(videoRulesFor(channelType)?.mimes ?? []),
    ...documentExtensionsFor(channelType).map((extension) => `.${extension}`),
  ].join(",")
}

export type AttachmentProblem =
  | { kind: "unsupported" }
  | { kind: "documentChannel" }
  | { kind: "videoChannel" }
  | { kind: "videoFormat"; formats: string }
  | { kind: "tooLarge"; maxMb: number }

/** Motivo por el que el archivo no se puede mandar por el canal, o null si se puede. */
export function attachmentProblem(file: File, channelType: ChannelType | null | undefined): AttachmentProblem | null {
  const kind = attachmentKind(file)
  if (kind === "document") {
    if (!documentExtensionsFor(channelType).includes(extensionOf(file.name))) return { kind: "documentChannel" }
    return file.size > MAX_DOCUMENT_MB * 1024 * 1024 ? { kind: "tooLarge", maxMb: MAX_DOCUMENT_MB } : null
  }
  if (kind === "video") {
    const rules = videoRulesFor(channelType)
    if (!rules) return { kind: "videoChannel" }
    if (!rules.mimes.includes(file.type)) return { kind: "videoFormat", formats: rules.formats }
    return file.size > rules.maxMb * 1024 * 1024 ? { kind: "tooLarge", maxMb: rules.maxMb } : null
  }
  if (!file.type.startsWith("image/") && !file.type.startsWith("audio/")) return { kind: "unsupported" }
  return file.size > MAX_MEDIA_MB * 1024 * 1024 ? { kind: "tooLarge", maxMb: MAX_MEDIA_MB } : null
}
