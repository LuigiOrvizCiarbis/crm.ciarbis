import { throwApiError } from "./api-error";

/** Tope de chats por reenvío; el mismo que MessageForwarder::MAX_TARGETS en el back. */
export const FORWARD_MAX_TARGETS = 20;

export interface ForwardTargetResult {
  conversation_id: number;
  ok: boolean;
  /** Por qué no se puede (formato, permisos, Instagram/Messenger fuera de ventana…). */
  error?: string | null;
  /** WhatsApp fuera de las 24 h: se le manda una plantilla aprobada de su canal. */
  needs_template?: boolean;
  /** Fuera de la ventana de mensajería del canal (con o sin plantilla posible). */
  outside_window?: boolean;
  /** WhatsApp fuera de las 24 h con saludo aprobado: sale el saludo y el mensaje queda en cola. */
  queued?: boolean;
  channel_id?: number | null;
  /** Cómo salió: copia del mensaje, plantilla o en cola hasta que responda. */
  via?: "forward" | "template" | "queued";
  scheduled_message_id?: number;
  message_id?: number;
}

/** Plantilla elegida para los chats de un canal de WhatsApp fuera de las 24 h. */
export interface ForwardTemplateChoice {
  channel_id: number;
  template_id: number;
  components: unknown[];
}

const JSON_HEADERS: HeadersInit = { Accept: "application/json", "Content-Type": "application/json" };

/** Sin enviar nada: por cada chat, si se puede reenviar, si necesita plantilla y si no, por qué. */
export async function checkForwardTargets(
  messageId: number,
  conversationIds: number[],
  signal?: AbortSignal,
): Promise<{ sourceError: string | null; results: ForwardTargetResult[] }> {
  const response = await fetch(`/api/messages/${messageId}/forward/check`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ conversation_ids: conversationIds }),
    signal,
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "No se pudo revisar a qué chats se puede reenviar");
  return { sourceError: payload.data?.source_error ?? null, results: payload.data?.results ?? [] };
}

/**
 * Reenvía a cada chat por su canal; a los de fuera de las 24 h les manda la plantilla
 * elegida para su canal. Los que fallan no frenan a los otros.
 */
export async function forwardMessage(
  messageId: number,
  conversationIds: number[],
  templates: ForwardTemplateChoice[] = [],
): Promise<ForwardTargetResult[]> {
  const response = await fetch(`/api/messages/${messageId}/forward`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ conversation_ids: conversationIds, ...(templates.length > 0 ? { templates } : {}) }),
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "No se pudo reenviar el mensaje");
  return payload.data?.results ?? [];
}
