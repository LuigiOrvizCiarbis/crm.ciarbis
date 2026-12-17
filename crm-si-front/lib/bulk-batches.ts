/** Tope de ids por pedido de los endpoints `contacts/bulk-*`. */
export const BULK_BATCH_SIZE = 500

export type BulkProgress = (done: number, total: number) => void

interface BulkBatchResult {
  updated: number
  failed: number
  failures?: Array<{ id: number; reason: string }>
}

/**
 * Aplica una acción en lote de a `BULK_BATCH_SIZE` ids, en serie, y suma los
 * resultados. Si un tramo falla, los anteriores ya quedaron aplicados: el
 * error lo dice para que nadie crea que no cambió nada.
 */
export async function applyInBatches(
  ids: number[],
  apply: (batch: number[]) => Promise<BulkBatchResult>,
  onProgress?: BulkProgress,
): Promise<Required<BulkBatchResult>> {
  const total: Required<BulkBatchResult> = { updated: 0, failed: 0, failures: [] }
  for (let start = 0; start < ids.length; start += BULK_BATCH_SIZE) {
    onProgress?.(start, ids.length)
    try {
      const result = await apply(ids.slice(start, start + BULK_BATCH_SIZE))
      total.updated += result.updated
      total.failed += result.failed
      total.failures.push(...(result.failures ?? []))
    } catch (error) {
      if (start === 0) throw error
      const reason = error instanceof Error ? error.message : ""
      throw new Error(`Se aplicó a ${start.toLocaleString("es-AR")} de ${ids.length.toLocaleString("es-AR")} contactos antes del error. ${reason}`.trim())
    }
  }
  onProgress?.(ids.length, ids.length)
  return total
}
