import { throwApiError } from "./api-error";

/** Tope de chats por reenvío; el mismo que MessageForwarder::MAX_TARGETS en el back. */
export const FORWARD_MAX_TARGETS = 20;

export interface ForwardTargetResult {
  conversation_id: number;
  ok: boolean;
  /** Por qué no se puede (ventana de 24 h, formato, permisos…). */
  error?: string | null;
  message_id?: number;
}

const JSON_HEADERS: HeadersInit = { Accept: "application/json", "Content-Type": "application/json" };

/** Sin enviar nada: por cada chat, si se puede reenviar y si no, por qué. */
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

/** Reenvía a cada chat por su canal; los que fallan no frenan a los otros. */
export async function forwardMessage(messageId: number, conversationIds: number[]): Promise<ForwardTargetResult[]> {
  const response = await fetch(`/api/messages/${messageId}/forward`, {
    method: "POST",
    headers: JSON_HEADERS,
    body: JSON.stringify({ conversation_ids: conversationIds }),
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "No se pudo reenviar el mensaje");
  return payload.data?.results ?? [];
}
