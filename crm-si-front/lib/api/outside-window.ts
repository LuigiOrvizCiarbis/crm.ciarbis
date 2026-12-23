import type { Message, ScheduledMessage } from "@/data/types";
import { throwApiError } from "./api-error";
import { audioExtensionForMime } from "@/lib/audio";
import { attachmentKind } from "@/lib/chat-attachments";

/** Plantilla lista para mandar sola: el CRM completa nombre, vendedor y empresa. */
export interface OutsideWindowTemplate {
  id: number;
  name: string;
  /** Nombre legible ("Saludo de la mañana", "Promo navidad 2026"). */
  label: string;
  /** Texto como le llega al cliente. */
  preview: string;
  category: string | null;
}

export type GreetingState = "ready" | "pending_review" | "rejected" | "missing";

/** OutsideWindowService::status: lo que necesita el aviso del composer. */
export interface OutsideWindowStatus {
  /** Chat individual de WhatsApp con la ventana de 24 h cerrada. */
  applies: boolean;
  channel_id: number | null;
  greeting: OutsideWindowTemplate | null;
  greeting_state: GreetingState | null;
  can_request_greeting: boolean;
  /** Ya salió el saludo y hay mensajes esperando: el próximo sólo se suma a la cola. */
  opener_sent: boolean;
  suggestions: OutsideWindowTemplate[];
}

export interface OutsideWindowSendInput {
  content: string;
  media?: File;
  voice?: boolean;
  /** Plantilla sugerida en lugar del saludo automático. */
  templateId?: number | null;
}

export interface OutsideWindowSendResult {
  scheduled: ScheduledMessage;
  opener: Message | null;
}

const JSON_HEADERS = { Accept: "application/json", "Content-Type": "application/json" };

export async function getOutsideWindowStatus(conversationId: number): Promise<OutsideWindowStatus> {
  const res = await fetch(`/api/conversations/${conversationId}/outside-window`, { headers: { Accept: "application/json" } });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, data, "No se pudo cargar el estado del chat");
  return data.data;
}

/** Mismo criterio que sendMessage: el back usa el nombre del audio al subirlo a Meta. */
function withAudioFilename(file: File): File {
  if (/\.[a-z0-9]+$/i.test(file.name)) return file;
  return new File([file], `nota-de-voz-${Date.now()}.${audioExtensionForMime(file.type)}`, { type: file.type });
}

export async function sendOutsideWindowMessage(
  conversationId: number,
  input: OutsideWindowSendInput,
): Promise<OutsideWindowSendResult> {
  let body: BodyInit;
  let headers: Record<string, string>;
  if (!input.media) {
    body = JSON.stringify({ type: "text", content: input.content, template_id: input.templateId ?? null });
    headers = JSON_HEADERS;
  } else {
    const type = attachmentKind(input.media);
    const formData = new FormData();
    formData.append("type", type);
    formData.append(type, type === "audio" ? withAudioFilename(input.media) : input.media);
    if (input.voice) formData.append("voice", "1");
    if (input.content && type !== "audio") formData.append("content", input.content);
    if (input.templateId) formData.append("template_id", String(input.templateId));
    body = formData;
    headers = { Accept: "application/json" };
  }

  const res = await fetch(`/api/conversations/${conversationId}/outside-window/messages`, { method: "POST", headers, body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, data, "No se pudo enviar el mensaje");
  return { scheduled: data.data, opener: data.opener ?? null };
}

export interface GreetingRequestResult {
  name: string;
  status: string;
  error?: string;
}

export async function requestGreetingTemplates(channelId: number): Promise<GreetingRequestResult[]> {
  const res = await fetch(`/api/channels/${channelId}/greeting-templates`, { method: "POST", headers: JSON_HEADERS, body: "{}" });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throwApiError(res.status, data, "No se pudo enviar el saludo a aprobar");
  return data.data ?? [];
}
