import type { ContactPriority } from "@/data/types";
import { throwApiError } from "./api-error";
import { workspaceHeaders } from "./auth-token";

export type { ContactPriority };

export interface ContactPriorityInput {
  name?: string;
  color?: string;
  sort_order?: number;
  goes_to_priority?: boolean;
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(path, {
    ...options,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...workspaceHeaders(),
      ...options.headers,
    },
    cache: "no-store",
  });

  const payload = response.status === 204 ? {} : await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "Error al procesar prioridades");

  return payload as T;
}

/** Prioridades del tenant en orden, y los minutos de espera de "Demorados". */
export async function getContactPriorities(): Promise<{ priorities: ContactPriority[]; delayMinutes: number }> {
  const payload = await request<{ data: ContactPriority[]; meta?: { delay_minutes?: number } }>("/api/contact-priorities");
  return { priorities: payload.data ?? [], delayMinutes: payload.meta?.delay_minutes ?? 8 };
}

export async function createContactPriority(input: ContactPriorityInput & { name: string }): Promise<ContactPriority> {
  const payload = await request<{ data: ContactPriority }>("/api/contact-priorities", {
    method: "POST",
    body: JSON.stringify(input),
  });
  return payload.data;
}

export async function updateContactPriority(id: number, input: ContactPriorityInput): Promise<ContactPriority> {
  const payload = await request<{ data: ContactPriority }>(`/api/contact-priorities/${id}`, {
    method: "PUT",
    body: JSON.stringify(input),
  });
  return payload.data;
}

export async function deleteContactPriority(id: number): Promise<void> {
  await request(`/api/contact-priorities/${id}`, { method: "DELETE" });
}

export async function updateChatDelayMinutes(minutes: number): Promise<number> {
  const payload = await request<{ data: { delay_minutes: number } }>("/api/chat-settings/delay", {
    method: "PUT",
    body: JSON.stringify({ delay_minutes: minutes }),
  });
  return payload.data.delay_minutes;
}

/** Cambia la prioridad del cliente (null = sin prioridad, cuenta como baja). */
export async function setContactPriority(contactId: number, priorityId: number | null): Promise<ContactPriority | null> {
  const payload = await request<{ data: { priority: ContactPriority | null } }>(`/api/contacts/${contactId}/priority`, {
    method: "PUT",
    body: JSON.stringify({ priority_id: priorityId }),
  });
  return payload.data.priority ?? null;
}
