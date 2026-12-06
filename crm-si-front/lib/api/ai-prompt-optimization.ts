import { extractError } from "@/lib/api/ai-config"

export type PromptSuggestionKind = "prompt" | "missing_info" | "global_rule"

export interface PromptSuggestion {
  id: string
  kind: PromptSuggestionKind
  title: string
  problem: string
  /** Fragmento del prompt que se reemplaza; vacío = se agrega al final. */
  find: string
  replace: string
  evidence: { message_id: number; conversation_id: number }[]
  decision: "accepted" | "dismissed" | null
}

export interface PromptOptimizationRun {
  id: number
  status: "pending" | "completed" | "failed"
  error: string | null
  replies_with_signals: number
  suggestions: PromptSuggestion[]
  created_at: string | null
  completed_at: string | null
  reviewed_at: string | null
}

export type PromptOptimizationBlockedReason =
  | "no_api_key"
  | "running"
  | "daily_limit"
  | "signals_unavailable"
  | "not_enough_signals"

export interface PromptOptimizationStatus {
  min_replies_with_signals: number
  window_days: number
  /** null si no se pudo leer Langfuse. */
  replies_with_signals: number | null
  blocked_reason: PromptOptimizationBlockedReason | null
  next_available_at: string | null
  latest_run: PromptOptimizationRun | null
}

export async function getPromptOptimization(): Promise<PromptOptimizationStatus | null> {
  const res = await fetch("/api/ai-config/prompt-optimization", {
    headers: { Accept: "application/json" },
    cache: "no-store",
  })
  if (!res.ok) return null
  const json = await res.json().catch(() => ({}))
  return json.data ?? null
}

/** Pide sugerencias nuevas; se generan en segundo plano. */
export async function startPromptOptimization(): Promise<{ data?: PromptOptimizationRun; error?: string }> {
  const res = await fetch("/api/ai-config/prompt-optimization", {
    method: "POST",
    headers: { Accept: "application/json" },
  })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) return { error: extractError(json) }
  return { data: json.data }
}

/** Aplica las sugerencias aceptadas (ninguna = descartar todas) y devuelve el prompt resultante. */
export async function applyPromptSuggestions(
  runId: number,
  accepted: string[],
): Promise<{ data?: { system_prompt: string; run: PromptOptimizationRun }; error?: string }> {
  const res = await fetch(`/api/ai-config/prompt-optimization/${runId}/apply`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ accepted }),
  })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) return { error: extractError(json) }
  return { data: json.data }
}
