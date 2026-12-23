import type { AppearanceLayer, AppearanceScopeType, AppearanceTheme, ChatAppearanceRule } from "@/lib/chat-appearance";
import { throwApiError } from "./api-error";
import { workspaceHeaders } from "./auth-token";

export interface AppearanceScope {
  type: AppearanceScopeType;
  value: string | number | null;
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const isForm = options.body instanceof FormData;
  const response = await fetch(path, {
    ...options,
    headers: {
      Accept: "application/json",
      ...(isForm ? {} : { "Content-Type": "application/json" }),
      ...workspaceHeaders(),
      ...options.headers,
    },
    cache: "no-store",
  });

  const payload = response.status === 204 ? {} : await response.json().catch(() => ({}));
  if (!response.ok) throwApiError(response.status, payload, "No se pudo guardar la apariencia");

  return payload as T;
}

export async function getChatAppearanceRules(): Promise<{ rules: ChatAppearanceRule[]; canManageTenant: boolean }> {
  const payload = await request<{ data: ChatAppearanceRule[]; meta?: { can_manage_tenant?: boolean } }>("/api/chat-appearance");
  return { rules: payload.data ?? [], canManageTenant: payload.meta?.can_manage_tenant === true };
}

/** Guarda sólo las propiedades enviadas (null = heredar) en todos los alcances. Devuelve las reglas visibles. */
export async function saveChatAppearance(
  layer: AppearanceLayer,
  scopes: AppearanceScope[],
  appearance: Record<string, string | null>,
  theme: AppearanceTheme,
): Promise<ChatAppearanceRule[]> {
  const payload = await request<{ data: ChatAppearanceRule[] }>("/api/chat-appearance", {
    method: "PUT",
    body: JSON.stringify({ layer, theme, scopes, appearance }),
  });
  return payload.data ?? [];
}

export async function resetChatAppearance(
  layer: AppearanceLayer,
  scopes: AppearanceScope[],
  theme: AppearanceTheme,
): Promise<ChatAppearanceRule[]> {
  const payload = await request<{ data: ChatAppearanceRule[] }>("/api/chat-appearance/reset", {
    method: "POST",
    body: JSON.stringify({ layer, theme, scopes }),
  });
  return payload.data ?? [];
}

export async function uploadChatBackground(file: File): Promise<{ path: string; url: string }> {
  const formData = new FormData();
  formData.append("image", file);
  const payload = await request<{ data: { path: string; url: string } }>("/api/chat-appearance/images", {
    method: "POST",
    body: formData,
  });
  return payload.data;
}
