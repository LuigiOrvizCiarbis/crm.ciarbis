import type { BulkConversationResult, ConversationBulkActionName, ConversationBulkOperation } from "@/lib/api/conversations"
import type { Translate } from "@/lib/i18n"

/** Una acción en lote quedó en segundo plano: el seguimiento global (AppShell) la toma. */
export const BULK_QUEUED_EVENT = "conversations:bulk-queued"
/** Terminó una acción en segundo plano: la pantalla que la muestre se pone al día. */
export const BULK_FINISHED_EVENT = "conversations:bulk-finished"

export function announceBulkOperation(type: typeof BULK_QUEUED_EVENT | typeof BULK_FINISHED_EVENT, operation: ConversationBulkOperation) {
  window.dispatchEvent(new CustomEvent<ConversationBulkOperation>(type, { detail: operation }))
}

/** Encima de esto, o con "todos los que coinciden", las acciones de un clic piden confirmación. */
export const BULK_CONFIRM_THRESHOLD = 100

/** Toast con el resultado de una acción en lote, en el pedido o al terminar en segundo plano. */
export function describeBulkResult(action: ConversationBulkActionName, result: BulkConversationResult, t: Translate) {
  const partial = result.failed > 0
  const type = partial ? "info" as const : "success" as const

  if (action === "delete") {
    const deleted = result.deleted ?? 0
    return {
      type,
      title: partial
        ? t("chats.bulk.result.partialDelete", { deleted, failed: result.failed })
        : t("chats.bulk.result.successDelete", { deleted }),
    }
  }

  if (action === "broadcast") {
    const queued = result.queued ?? 0
    return {
      type,
      title: partial
        ? t("chats.broadcast.result.partial", { queued, failed: result.failed })
        : t("chats.broadcast.result.success", { queued }),
    }
  }

  const updated = result.updated ?? 0
  return {
    type,
    title: partial
      ? t("chats.bulk.result.partial", { updated, failed: result.failed })
      : t("chats.bulk.result.success", { updated }),
    description: describeSkipped(result, t),
  }
}

/** Por qué quedaron afuera: asignar a quien no ve el canal, o los motivos de la etapa. */
function describeSkipped(result: BulkConversationResult, t: Translate): string | undefined {
  if (result.outside_channel_access) {
    return t("chats.bulk.result.outsideChannelAccess", { count: result.outside_channel_access })
  }
  if (result.failures?.length) {
    return result.failures.slice(0, 3).map((failure) => failure.reason).join(" ")
  }
  return undefined
}

/** Título del avance de una acción en segundo plano ("Archivando 3.200 chats…"). */
export function bulkProgressTitle(
  action: ConversationBulkActionName,
  params: Record<string, unknown>,
  count: string,
  t: Translate,
): string {
  const key = {
    tags: "tags",
    assign: "assign",
    archive: params.archived ? "archive" : "unarchive",
    read: params.read ? "read" : "unread",
    "ai-autoreply": params.enabled ? "enableAi" : "disableAi",
    delete: "delete",
    stage: "stage",
    broadcast: "broadcast",
  }[action]

  return t(`chats.bulk.progress.${key}`, { count })
}
