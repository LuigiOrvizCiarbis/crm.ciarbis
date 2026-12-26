import type { CSSProperties } from "react"

import type { ConversationView } from "@/data/types"

/**
 * Apariencia de los chats: colores de los globos y fondo del hilo.
 *
 * Las reglas vienen del back (chat_appearance_rules) en dos capas: la de la empresa
 * (la fija un Owner/Admin) y la propia del usuario. Acá se resuelve, por propiedad,
 * cuál gana: el alcance más específico (chat > canal > vista > general) y, en el
 * mismo alcance, la del usuario sobre la de la empresa.
 *
 * Cada regla es de un tema (claro u oscuro): lo elegido mirando en claro no se aplica
 * en oscuro. Lo que ninguna regla define sale de la "Plantilla WP" de ese tema.
 */

export type AppearanceScopeType = "chat" | "channel" | "view" | "general"
export type AppearanceLayer = "user" | "tenant"
export type AppearanceTheme = "light" | "dark"

/** Vistas que admiten apariencia propia ("Por revisar" son mails, no chats). */
export const APPEARANCE_VIEWS = ["inbox", "unread", "waiting", "priority", "delayed", "archived"] as const
export type AppearanceView = (typeof APPEARANCE_VIEWS)[number]

export function isAppearanceView(view: ConversationView | null | undefined): view is AppearanceView {
  return !!view && (APPEARANCE_VIEWS as readonly string[]).includes(view)
}

export const BACKGROUND_PRESETS = ["dots", "grid", "diagonal", "waves", "doodles", "hexagons", "zigzag", "confetti"] as const
export type BackgroundPreset = (typeof BACKGROUND_PRESETS)[number]

export interface ChatAppearanceRule {
  id: number
  layer: AppearanceLayer
  scope_type: AppearanceScopeType
  scope_value: string | null
  /** Tema de la regla; las viejas sin tema son de claro. */
  theme?: AppearanceTheme
  incoming_bubble: string | null
  outgoing_bubble: string | null
  background_color: string | null
  /** Uno de BACKGROUND_PRESETS o "none" (sin imagen, explícito). */
  background_preset: string | null
  background_image_path: string | null
  background_image_url: string | null
}

/** Imagen de fondo elegida: prediseñada, subida o ninguna (explícito, distinto de heredar). */
export type BackgroundChoice =
  | { kind: "preset"; preset: BackgroundPreset }
  | { kind: "image"; path: string; url: string }
  | { kind: "none" }

/** Apariencia efectiva; null en una propiedad = el aspecto de siempre de la app. */
export interface ChatAppearance {
  incoming_bubble: string | null
  outgoing_bubble: string | null
  background_color: string | null
  background: BackgroundChoice | null
}

/** Lo que se está editando: sólo las propiedades tocadas (null = volver a heredar). */
export type AppearanceDraft = Partial<ChatAppearance>

export interface AppearanceContext {
  conversationId: number | null
  channelId: number | null
  view: ConversationView | null
}

export const EMPTY_APPEARANCE: ChatAppearance = {
  incoming_bubble: null,
  outgoing_bubble: null,
  background_color: null,
  background: null,
}

function isPreset(value: string): value is BackgroundPreset {
  return (BACKGROUND_PRESETS as readonly string[]).includes(value)
}

function ruleBackground(rule: ChatAppearanceRule): BackgroundChoice | null {
  if (rule.background_image_path && rule.background_image_url) {
    return { kind: "image", path: rule.background_image_path, url: rule.background_image_url }
  }
  if (rule.background_preset === "none") return { kind: "none" }
  if (rule.background_preset && isPreset(rule.background_preset)) return { kind: "preset", preset: rule.background_preset }
  return null
}

/**
 * "Plantilla WP": la apariencia predeterminada de todas las cuentas, una por tema.
 * Es la base cuando nadie eligió nada y se puede volver a ella con un clic desde Apariencia.
 */
export const WP_TEMPLATE: Record<AppearanceTheme, ChatAppearance> = {
  light: {
    incoming_bubble: "#ffffff",
    outgoing_bubble: "#d9fdd3",
    background_color: "#eee7dd",
    background: { kind: "preset", preset: "doodles" },
  },
  dark: {
    incoming_bubble: "#102f5c",
    outgoing_bubble: "#076e47",
    background_color: "#111827",
    background: { kind: "preset", preset: "doodles" },
  },
}

/** "Plantilla TG": colores tipo Telegram, una por tema (pedido de Luigi 26/12). */
export const TG_TEMPLATE: Record<AppearanceTheme, ChatAppearance> = {
  light: {
    incoming_bubble: "#ffffff",
    outgoing_bubble: "#b3e0ff",
    background_color: "#f0f9ff",
    background: { kind: "preset", preset: "doodles" },
  },
  dark: {
    incoming_bubble: "#182633",
    outgoing_bubble: "#2b5279",
    background_color: "#0b141a",
    background: { kind: "preset", preset: "doodles" },
  },
}

/** Plantillas que se aplican con un clic desde Apariencia. La de WhatsApp es la predeterminada. */
export const APPEARANCE_TEMPLATES = [
  { id: "whatsapp", labelKey: "chats.appearance.templateWhatsapp", values: WP_TEMPLATE },
  { id: "telegram", labelKey: "chats.appearance.templateTelegram", values: TG_TEMPLATE },
] as const

/** Lo que ninguna regla definió, de la Plantilla WP del tema. */
export function withTemplate(appearance: ChatAppearance, theme: AppearanceTheme): ChatAppearance {
  const template = WP_TEMPLATE[theme]
  return {
    incoming_bubble: appearance.incoming_bubble ?? template.incoming_bubble,
    outgoing_bubble: appearance.outgoing_bubble ?? template.outgoing_bubble,
    background_color: appearance.background_color ?? template.background_color,
    background: appearance.background ?? template.background,
  }
}

/** Reglas que aplican al contexto, de la más específica a la más general. */
export function matchingRules(
  rules: ChatAppearanceRule[],
  context: Partial<AppearanceContext>,
  theme: AppearanceTheme = "light",
): ChatAppearanceRule[] {
  const levels: [AppearanceScopeType, string | null][] = []
  if (context.conversationId != null) levels.push(["chat", String(context.conversationId)])
  if (context.channelId != null) levels.push(["channel", String(context.channelId)])
  if (isAppearanceView(context.view)) levels.push(["view", context.view])
  levels.push(["general", null])

  const ordered: ChatAppearanceRule[] = []
  for (const [type, value] of levels) {
    for (const layer of ["user", "tenant"] as const) {
      const rule = rules.find(
        (candidate) =>
          candidate.layer === layer &&
          (candidate.theme ?? "light") === theme &&
          candidate.scope_type === type &&
          (candidate.scope_value ?? null) === value,
      )
      if (rule) ordered.push(rule)
    }
  }
  return ordered
}

/** Apariencia efectiva, propiedad por propiedad: la primera regla que la define gana. */
export function resolveAppearance(
  rules: ChatAppearanceRule[],
  context: Partial<AppearanceContext>,
  theme: AppearanceTheme = "light",
): ChatAppearance {
  const result: ChatAppearance = { ...EMPTY_APPEARANCE }
  for (const rule of matchingRules(rules, context, theme)) {
    result.incoming_bubble ??= rule.incoming_bubble
    result.outgoing_bubble ??= rule.outgoing_bubble
    result.background_color ??= rule.background_color
    result.background ??= ruleBackground(rule)
  }
  return result
}

/** La edición en curso, encima de lo resuelto (vista previa en vivo). */
export function applyDraft(base: ChatAppearance, draft: AppearanceDraft | null): ChatAppearance {
  return draft ? { ...base, ...draft } : base
}

export function hasCustomBackground(appearance: ChatAppearance): boolean {
  return appearance.background_color !== null || appearance.background !== null
}

/** Payload del back para las propiedades tocadas. */
export function draftToPayload(draft: AppearanceDraft): Record<string, string | null> {
  const payload: Record<string, string | null> = {}
  if ("incoming_bubble" in draft) payload.incoming_bubble = draft.incoming_bubble ?? null
  if ("outgoing_bubble" in draft) payload.outgoing_bubble = draft.outgoing_bubble ?? null
  if ("background_color" in draft) payload.background_color = draft.background_color ?? null
  if ("background" in draft) {
    const background = draft.background ?? null
    payload.background_preset =
      background?.kind === "preset" ? background.preset : background?.kind === "none" ? "none" : null
    payload.background_image_path = background?.kind === "image" ? background.path : null
  }
  return payload
}

// --- Color y contraste -------------------------------------------------------

export const HEX_COLOR = /^#[0-9a-f]{6}$/i

function channelToLinear(value: number): number {
  const c = value / 255
  return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
}

/** Luminancia relativa WCAG de un #rrggbb. */
export function relativeLuminance(hex: string): number {
  const value = hex.replace("#", "")
  const r = parseInt(value.slice(0, 2), 16)
  const g = parseInt(value.slice(2, 4), 16)
  const b = parseInt(value.slice(4, 6), 16)
  return 0.2126 * channelToLinear(r) + 0.7152 * channelToLinear(g) + 0.0722 * channelToLinear(b)
}

const LIGHT_TEXT = "#ffffff"
const DARK_TEXT = "#111827"

/** Texto claro u oscuro, el que más contraste tenga sobre ese color. */
export function readableTextColor(background: string): string {
  const luminance = relativeLuminance(background)
  const againstLight = 1.05 / (luminance + 0.05)
  const againstDark = (luminance + 0.05) / (relativeLuminance(DARK_TEXT) + 0.05)
  return againstLight >= againstDark ? LIGHT_TEXT : DARK_TEXT
}

export function isDarkColor(hex: string): boolean {
  return readableTextColor(hex) === LIGHT_TEXT
}

export interface BubbleStyles {
  outgoing?: CSSProperties
  incoming?: CSSProperties
}

/**
 * Palomitas (enviado, entregado, leído) sobre el globo enviado: siguen al texto, claras
 * sobre un globo oscuro y oscuras sobre uno claro. Leído conserva un tinte azul para
 * distinguirse de entregado.
 */
function statusTickColors(fg: string): { status: string; read: string } {
  return fg === LIGHT_TEXT
    ? { status: "rgb(255 255 255 / 0.75)", read: "#bfe3ff" }
    : { status: "rgb(17 24 39 / 0.6)", read: "#0b57d0" }
}

/**
 * Nombre de otro agente sobre el globo enviado: conserva su tono (--sender-hue) y, como
 * el texto, va claro sobre un globo oscuro y oscuro sobre uno claro.
 */
function senderInkOnBubble(fg: string): string {
  return fg === LIGHT_TEXT ? "oklch(0.9 0.09 var(--sender-hue))" : "oklch(0.42 0.14 var(--sender-hue))"
}

/**
 * Variables que la burbuja pisa en su propio elemento: el enviado usa bg-primary y
 * text-primary-foreground (y sus hijos "onAccent" también), el recibido bg-muted.
 */
export function bubbleStyles(appearance: ChatAppearance): BubbleStyles {
  const styles: BubbleStyles = {}
  if (appearance.outgoing_bubble) {
    const fg = readableTextColor(appearance.outgoing_bubble)
    styles.outgoing = {
      "--primary": appearance.outgoing_bubble,
      "--primary-foreground": fg,
      "--message-status-on-primary": statusTickColors(fg).status,
      "--message-read-on-primary": statusTickColors(fg).read,
      "--sender-ink-on-primary": senderInkOnBubble(fg),
    } as CSSProperties
  }
  if (appearance.incoming_bubble) {
    const fg = readableTextColor(appearance.incoming_bubble)
    styles.incoming = {
      "--muted": appearance.incoming_bubble,
      "--foreground": fg,
      "--muted-foreground": `color-mix(in oklab, ${fg} 70%, transparent)`,
      color: fg,
    } as CSSProperties
  }
  return styles
}

// --- Fondos prediseñados -----------------------------------------------------

interface PresetTile {
  svg: string
  width: number
  height: number
}

const STROKE = 'fill="none" stroke="#000" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"'

/**
 * Tramas sutiles en SVG (pocos cientos de bytes cada una), usadas como máscara: el
 * color lo pone el tema o el contraste con el color de fondo elegido, así andan
 * igual en claro y en oscuro.
 */
const PRESET_TILES: Record<BackgroundPreset, PresetTile> = {
  dots: { width: 20, height: 20, svg: '<circle cx="10" cy="10" r="1.6"/>' },
  grid: { width: 26, height: 26, svg: `<path ${STROKE} d="M26 .5H.5V26"/>` },
  diagonal: { width: 16, height: 16, svg: `<path ${STROKE} d="M-4 4l8-8M0 16L16 0M12 20l8-8"/>` },
  waves: { width: 40, height: 20, svg: `<path ${STROKE} d="M0 10q10-8 20 0t20 0"/>` },
  doodles: {
    width: 96,
    height: 96,
    svg: `<g ${STROKE}><circle cx="14" cy="16" r="5"/><path d="M62 26c-7-5-9-8-9-11a4.5 4.5 0 0 1 9-1a4.5 4.5 0 0 1 9 1c0 3-2 6-9 11z"/><path d="M22 54l2.6 5.6 6 .6-4.5 4.1 1.3 6-5.4-3.1-5.4 3.1 1.3-6-4.5-4.1 6-.6z"/><path d="M60 62h22a3 3 0 0 1 3 3v10a3 3 0 0 1-3 3H69l-6 5v-5h-3a3 3 0 0 1-3-3V65a3 3 0 0 1 3-3z"/><path d="M44 40v8M40 44h8M86 12l-4 4M8 86l6-4 4 6"/></g>`,
  },
  hexagons: {
    width: 28,
    height: 48.5,
    svg: `<path ${STROKE} d="M14 0v8.08l14 8.09v16.16l-14 8.09-14-8.09V16.17l14-8.09M14 40.42v8.08"/>`,
  },
  zigzag: { width: 24, height: 12, svg: `<path ${STROKE} d="M0 9l6-6 6 6 6-6 6 6"/>` },
  confetti: {
    width: 64,
    height: 64,
    svg: `<g ${STROKE}><path d="M8 10l5 3M40 8l-2 5M56 26l4-3M22 34l-5 2M48 50l3 4M10 54l4-2M30 58l-1-5"/><circle cx="34" cy="22" r="1.6"/><circle cx="58" cy="60" r="1.6"/><circle cx="6" cy="34" r="1.6"/></g>`,
  },
}

function presetDataUri(preset: BackgroundPreset): string {
  const tile = PRESET_TILES[preset]
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${tile.width}" height="${tile.height}" viewBox="0 0 ${tile.width} ${tile.height}">${tile.svg}</svg>`
  return `url("data:image/svg+xml,${encodeURIComponent(svg)}")`
}

/** Estilo de la capa de trama: un color recortado por la máscara del patrón. */
export function presetLayerStyle(preset: BackgroundPreset, backgroundColor: string | null): CSSProperties {
  const tile = PRESET_TILES[preset]
  const image = presetDataUri(preset)
  const size = `${tile.width}px ${tile.height}px`
  const ink = backgroundColor ? (isDarkColor(backgroundColor) ? "#ffffff" : "#000000") : "var(--foreground)"
  return {
    backgroundColor: ink,
    opacity: backgroundColor ? 0.09 : 0.07,
    maskImage: image,
    WebkitMaskImage: image,
    maskSize: size,
    WebkitMaskSize: size,
    maskRepeat: "repeat",
    WebkitMaskRepeat: "repeat",
  }
}

export const MAX_BACKGROUND_IMAGE_BYTES = 2 * 1024 * 1024
export const BACKGROUND_IMAGE_TYPES = ["image/jpeg", "image/png", "image/webp"]

/** Colores sugeridos (además del selector libre). */
export const BUBBLE_SWATCHES = [
  "#ffffff", "#dcf8c6", "#d9fdd3", "#e0f2fe", "#ede9fe", "#fde68a", "#fecdd3",
  "#102f5c", "#076e47", "#2563eb", "#0d9488", "#7c3aed", "#db2777", "#1f2937",
]
export const BACKGROUND_SWATCHES = [
  "#eee7dd", "#efeae2", "#f0f9ff", "#f1f5f9", "#e0f2fe", "#ecfdf5", "#fef3c7", "#fce7f3",
  "#0b141a", "#0e1621", "#111827", "#172554", "#022c22", "#3b0764", "#1c1917",
]
