import { Channel, Conversation, FilterType } from "@/data/types";
import { ChannelType } from "@/data/enums";
import { parsePhoneNumberFromString } from "libphonenumber-js";

/**
 * Extrae el identificador del canal según su tipo.
 * Cada tipo de canal tiene su propio campo identificador.
 */
export function formatPhoneNumber(raw?: string | null): string | undefined {
  if (!raw) return undefined;
  const normalized = raw.trim().startsWith("+") ? raw.trim() : `+${raw.replace(/\D/g, "")}`;
  const parsed = parsePhoneNumberFromString(normalized);
  if (parsed?.isValid()) {
    return parsed.formatInternational();
  }
  return raw;
}

export function getChannelIdentifier(channel: Channel): string | undefined {
  switch (channel.type) {
    case ChannelType.WHATSAPP:
      return formatPhoneNumber(channel.whatsapp_config?.display_phone_number) || channel.whatsapp_config?.phone_number_id;

    case ChannelType.INSTAGRAM:
      return channel.instagram_config?.username
        ? `@${channel.instagram_config.username}`
        : channel.instagram_config?.ig_user_id;

    case ChannelType.FACEBOOK:
      return channel.facebook_config?.page_id;

    case ChannelType.MAIL:
      return channel.mail_config?.email_address;

    // linkedin/telegram/web: sin config en el backend todavía
    case ChannelType.LINKEDIN:
    case ChannelType.TELEGRAM:
    case ChannelType.WEB:
    case ChannelType.MANUAL:
      return undefined;

    default:
      return undefined;
  }
}

/**
 * Número de WhatsApp sin el código de país, para que su inicio distinga la línea:
 * "+54 9 11 2345-6789" → "11 2345-6789". En Argentina el 9 de celular solo va en el
 * formato internacional y taparía la característica, así que también se saca.
 */
function localPhoneLabel(raw: string): { short: string; full: string } {
  const normalized = raw.trim().startsWith("+") ? raw.trim() : `+${raw.replace(/\D/g, "")}`;
  const parsed = parsePhoneNumberFromString(normalized);
  if (!parsed?.isValid()) return { short: raw, full: raw };
  const full = parsed.formatInternational();
  const local = full.slice(`+${parsed.countryCallingCode} `.length);
  return { short: parsed.country === "AR" ? local.replace(/^9 /, "") : local, full };
}

/**
 * Etiqueta del canal para las vistas que mezclan canales: nombre de Ajustes › Canales más su
 * número o cuenta. `short` va en el chip (se corta con CSS); `full`, en el tooltip.
 * Los ids internos (phone_number_id, page_id) no le dicen nada al usuario y quedan afuera.
 */
export function getChannelLabel(channel: Channel): { short: string; full: string } {
  let identifier: { short: string; full: string } | undefined;
  switch (channel.type) {
    case ChannelType.WHATSAPP: {
      const phone = channel.whatsapp_config?.display_phone_number;
      if (phone) identifier = localPhoneLabel(phone);
      break;
    }
    case ChannelType.INSTAGRAM:
    case ChannelType.MAIL: {
      const account = channel.type === ChannelType.INSTAGRAM
        ? (channel.instagram_config?.username ? `@${channel.instagram_config.username}` : undefined)
        : channel.mail_config?.email_address;
      if (account) identifier = { short: account, full: account };
      break;
    }
  }
  // Nombres como "Ventas 11 2345-6789" ya traen el número (con otro formato, quizás): no se repite.
  const identifierDigits = identifier?.short.replace(/\D/g, "") ?? "";
  const named = identifier
    && (channel.name.includes(identifier.short)
      || (identifierDigits.length >= 6 && channel.name.replace(/\D/g, "").includes(identifierDigits)));
  if (!identifier || named) return { short: channel.name, full: channel.name };
  return { short: `${channel.name} - ${identifier.short}`, full: `${channel.name} - ${identifier.full}` };
}

/**
 * Verifica si un canal está conectado
 */
export function isChannelConnected(channel: Channel): boolean {
  return channel.status === "active";
}

/**
 * Helper para determinar si un canal soporta envío automático de mensajes
 */
export function canSendMessages(type: ChannelType): boolean {
  switch (type) {
    case ChannelType.WHATSAPP:
    case ChannelType.INSTAGRAM:
    case ChannelType.FACEBOOK:
    case ChannelType.TELEGRAM:
    case ChannelType.MAIL:
      return true;
    case ChannelType.LINKEDIN:
    case ChannelType.WEB:
    case ChannelType.MANUAL:
      return false;
    default:
      return false;
  }
}

/**
 * Canales donde responde el agente de IA (los que despachan la respuesta
 * automática en el backend).
 */
export function supportsAiAutoreply(type: ChannelType): boolean {
  return type === ChannelType.WHATSAPP
    || type === ChannelType.INSTAGRAM
    || type === ChannelType.FACEBOOK
    || type === ChannelType.MAIL;
}

/** El backend arranca los canales con la IA prendida; un canal viejo sin el campo cuenta como prendido. */
export function isChannelAiEnabled(channel: Channel | undefined | null): boolean {
  return channel?.ai_enabled !== false;
}

/**
 * Obtiene el texto del botón de conexión según el filtro activo
 */
export function getConnectButtonLabel(filter: FilterType): string {
  const labels: Record<FilterType, string> = {
    whatsapp: "Conectar WhatsApp",
    instagram: "Conectar Instagram",
    facebook: "Conectar Facebook",
    linkedin: "Conectar LinkedIn",
    telegram: "Conectar Telegram",
    web: "Configurar chat web",
    mail: "Configurar email",
    manual: "Crear canal manual",
    todos: "Conectar canal",
  };
  return labels[filter];
}

type ChannelKey = "whatsapp" | "instagram" | "facebook" | "linkedin" | "telegram" | "web" | "mail" | "manual";

const CHANNEL_KEY_BY_TYPE: Record<number, ChannelKey> = {
  [ChannelType.WHATSAPP]: "whatsapp",
  [ChannelType.INSTAGRAM]: "instagram",
  [ChannelType.FACEBOOK]: "facebook",
  [ChannelType.LINKEDIN]: "linkedin",
  [ChannelType.TELEGRAM]: "telegram",
  [ChannelType.WEB]: "web",
  [ChannelType.MAIL]: "mail",
  [ChannelType.MANUAL]: "manual",
};

/** Normaliza un tipo de canal numérico o string ("1", "whatsapp") a su clave en minúsculas. */
export function channelKey(type: number | string | null | undefined): string {
  if (type === null || type === undefined) return "manual";
  const asNumber = Number(type);
  if (Number.isInteger(asNumber) && CHANNEL_KEY_BY_TYPE[asNumber]) return CHANNEL_KEY_BY_TYPE[asNumber];
  return String(type).toLowerCase();
}

// Clases literales para que Tailwind las detecte. "web" va en neutro: el violeta es de la IA y el
// turquesa, de las acciones.
const CHANNEL_CHIP_CLASS: Record<string, string> = {
  whatsapp: "border-green-500/30 bg-green-500/10 text-green-700 dark:bg-green-500/20 dark:text-green-400",
  instagram: "border-pink-500/30 bg-pink-500/10 text-pink-700 dark:bg-pink-500/20 dark:text-pink-400",
  facebook: "border-blue-500/30 bg-blue-500/10 text-blue-700 dark:bg-blue-500/20 dark:text-blue-400",
  linkedin: "border-sky-500/30 bg-sky-500/10 text-sky-700 dark:bg-sky-500/20 dark:text-sky-400",
  telegram: "border-sky-500/30 bg-sky-500/10 text-sky-700 dark:bg-sky-500/20 dark:text-sky-400",
  web: "border-border bg-muted text-foreground",
  mail: "border-orange-500/30 bg-orange-500/10 text-orange-700 dark:bg-orange-500/20 dark:text-orange-400",
};

const CHANNEL_ICON_CLASS: Record<string, string> = {
  whatsapp: "text-green-600 dark:text-green-400",
  instagram: "text-pink-600 dark:text-pink-400",
  facebook: "text-blue-600 dark:text-blue-400",
  linkedin: "text-sky-600 dark:text-sky-400",
  telegram: "text-sky-600 dark:text-sky-400",
  web: "text-foreground",
  mail: "text-orange-600 dark:text-orange-400",
};

// Saliente escrito en la app nativa del canal (echo): borde y etiqueta en el color del canal.
// La etiqueta usa el tono 700 y no el 600 del ícono: a 11px necesita ≥ 4.5:1 sobre el fondo.
interface NativeAppStyle {
  labelKey: string;
  outline: string;
  text: string;
}

const NATIVE_APP_STYLE: Record<string, NativeAppStyle> = {
  whatsapp: { labelKey: "chats.nativeAppWhatsapp", outline: "border-green-600/70 dark:border-green-400/60", text: "text-green-700 dark:text-green-400" },
  instagram: { labelKey: "chats.nativeAppInstagram", outline: "border-pink-600/70 dark:border-pink-400/60", text: "text-pink-700 dark:text-pink-400" },
  facebook: { labelKey: "chats.nativeAppMessenger", outline: "border-blue-600/70 dark:border-blue-400/60", text: "text-blue-700 dark:text-blue-400" },
};

const NATIVE_APP_FALLBACK: NativeAppStyle = { labelKey: "chats.nativeAppOther", outline: "border-border", text: "text-muted-foreground" };

export function nativeAppStyle(type: number | string | null | undefined): NativeAppStyle {
  return NATIVE_APP_STYLE[channelKey(type)] ?? NATIVE_APP_FALLBACK;
}

const NEUTRAL_CHIP_CLASS = "border-border bg-muted text-muted-foreground";

/** Chip de categoría por canal (manual/desconocido → neutro). */
export function channelChipClass(type: number | string | null | undefined): string {
  return CHANNEL_CHIP_CLASS[channelKey(type)] ?? NEUTRAL_CHIP_CLASS;
}

/** Color de ícono por canal (manual/desconocido → neutro). */
export function channelIconClass(type: number | string | null | undefined): string {
  return CHANNEL_ICON_CLASS[channelKey(type)] ?? "text-muted-foreground";
}

export interface PlatformChatLink {
  channel: "whatsapp" | "instagram" | "facebook" | "mail";
  href: string;
}

const META_INBOX_URL = "https://business.facebook.com/latest/inbox/all";

/** Bandeja de Business Suite de la página del canal; sin página, la de la cuenta con sesión iniciada. */
function metaInboxUrl(pageId?: string | null): string {
  return pageId ? `${META_INBOX_URL}?asset_id=${encodeURIComponent(pageId)}` : META_INBOX_URL;
}

/**
 * Enlace para seguir el chat desde la plataforma, fuera del CRM.
 * wa.me abre el chat con el contacto en la app instalada (WhatsApp Business incluida). Meta no expone
 * enlaces a un hilo puntual de Instagram o Messenger, así que esos abren la bandeja de la página.
 */
export function platformChatLink(conversation: Conversation): PlatformChatLink | null {
  const channel = conversation.channel;
  switch (channelKey(channel?.type)) {
    case "whatsapp": {
      // Los grupos viven en la API de grupos: no hay un chat individual que abrir con wa.me.
      if (conversation.kind === "group") return null;
      const digits = conversation.contact?.phone?.replace(/\D/g, "");
      return digits ? { channel: "whatsapp", href: `https://wa.me/${digits}` } : null;
    }
    case "instagram":
      return { channel: "instagram", href: metaInboxUrl(channel?.instagram_config?.page_id) };
    case "facebook":
      return { channel: "facebook", href: metaInboxUrl(channel?.facebook_config?.page_id) };
    case "mail": {
      const email = conversation.contact?.email;
      return email ? { channel: "mail", href: `mailto:${email}` } : null;
    }
    default:
      return null;
  }
}

/** Más largo que esto, algunos navegadores y apps cortan la URL: el link abre el chat vacío. */
const MAX_PREFILLED_URL_LENGTH = 2000;

/** Parámetro de la URL que deja el texto escrito en la plataforma, sin enviarlo. */
const PREFILL_PARAM: Partial<Record<PlatformChatLink["channel"], string>> = {
  whatsapp: "text",
  mail: "body",
};

/**
 * Agrega el borrador al enlace en los canales que lo aceptan (wa.me `text`, mailto `body`).
 * Instagram y Messenger no tienen parámetro para eso: el enlace queda igual.
 */
export function platformChatHref(link: PlatformChatLink, text: string): string {
  const param = PREFILL_PARAM[link.channel];
  const trimmed = text.trim();
  if (!param || !trimmed) return link.href;
  const href = `${link.href}?${param}=${encodeURIComponent(trimmed)}`;
  return href.length <= MAX_PREFILLED_URL_LENGTH ? href : link.href;
}
