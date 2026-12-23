import type { Message } from "@/data/types";
import { ChannelType } from "@/data/enums";
import { throwApiError } from "./api-error";

/** Nombre del canal como lo manda GifController::features. */
export function channelFeatureKey(type: ChannelType): string | null {
  if (type === ChannelType.WHATSAPP) return "whatsapp";
  if (type === ChannelType.INSTAGRAM) return "instagram";
  if (type === ChannelType.FACEBOOK) return "facebook";
  return null;
}

/** GifController::features: qué ofrece el composer según la config del back. */
export interface ComposerFeatures {
  gifs: boolean;
  gif_channels: string[];
  sticker_channels: string[];
}

export interface LibrarySticker {
  id: number;
  name: string | null;
  url: string;
  mime_type: string;
  source: "received" | "sent" | "uploaded";
  uses: number;
  last_used_at: string | null;
  created_at: string | null;
}

export interface GifResult {
  id: string;
  title: string;
  preview: string;
  width: number;
  height: number;
}

export interface ConversationSummary {
  summary: string;
  generated_at: string;
  cached: boolean;
  message_count: number;
}

const JSON_HEADERS = { Accept: "application/json", "Content-Type": "application/json" };

async function readJson(res: Response, fallback: string) {
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, data, fallback);
  return data;
}

let featuresPromise: Promise<ComposerFeatures> | null = null;

/** Una sola vez por sesión de la página: la key de GIPHY no cambia en caliente. */
export function getComposerFeatures(): Promise<ComposerFeatures> {
  featuresPromise ??= fetch("/api/composer-features", { headers: { Accept: "application/json" } })
    .then((res) => readJson(res, "No se pudo cargar el composer"))
    .then((data) => data.data as ComposerFeatures)
    .catch((error) => {
      featuresPromise = null;
      throw error;
    });
  return featuresPromise;
}

export async function getStickers(query = ""): Promise<LibrarySticker[]> {
  const params = query.trim() ? `?q=${encodeURIComponent(query.trim())}` : "";
  const res = await fetch(`/api/stickers${params}`, { headers: { Accept: "application/json" }, cache: "no-store" });
  return (await readJson(res, "No se pudieron cargar los stickers")).data ?? [];
}

export async function renameSticker(id: number, name: string): Promise<LibrarySticker> {
  const res = await fetch(`/api/stickers/${id}`, { method: "PATCH", headers: JSON_HEADERS, body: JSON.stringify({ name }) });
  return (await readJson(res, "No se pudo renombrar el sticker")).data;
}

export async function deleteSticker(id: number): Promise<void> {
  const res = await fetch(`/api/stickers/${id}`, { method: "DELETE", headers: { Accept: "application/json" } });
  await readJson(res, "No se pudo borrar el sticker");
}

export async function uploadSticker(file: File, name?: string): Promise<LibrarySticker> {
  const form = new FormData();
  form.append("file", file);
  if (name) form.append("name", name);
  const res = await fetch("/api/stickers", { method: "POST", headers: { Accept: "application/json" }, body: form });
  return (await readJson(res, "No se pudo subir el sticker")).data;
}

export async function sendSticker(conversationId: number, stickerId: number, replyToMessageId?: number | null): Promise<Message> {
  const res = await fetch(`/api/conversations/${conversationId}/stickers/${stickerId}`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ reply_to_message_id: replyToMessageId ?? null }),
  });
  return (await readJson(res, "No se pudo enviar el sticker")).data;
}

export async function searchGifs(query: string, offset = 0): Promise<GifResult[]> {
  const params = new URLSearchParams({ q: query.trim(), offset: String(offset) });
  const res = await fetch(`/api/gifs?${params.toString()}`, { headers: { Accept: "application/json" } });
  return (await readJson(res, "No se pudo buscar GIFs")).data ?? [];
}

export async function sendGif(conversationId: number, gifId: string, replyToMessageId?: number | null): Promise<Message> {
  const res = await fetch(`/api/conversations/${conversationId}/gifs`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ gif_id: gifId, reply_to_message_id: replyToMessageId ?? null }),
  });
  return (await readJson(res, "No se pudo enviar el GIF")).data;
}

export async function getConversationSummary(conversationId: number, refresh = false): Promise<ConversationSummary> {
  const res = await fetch(`/api/conversations/${conversationId}/summary`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ refresh }),
  });
  return (await readJson(res, "No se pudo generar el resumen")).data;
}
