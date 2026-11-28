import { useCallback, useState } from "react"

import { useTranslation } from "@/hooks/useTranslation"
import { BULK_BATCH_SIZE, type BulkProgress } from "@/lib/bulk-batches"

/** Avance de una acción en lote que viaja en varios tramos, para el botón del diálogo que la aplica. */
export function useBulkProgress() {
  const { t } = useTranslation()
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null)
  const onProgress = useCallback<BulkProgress>((done, total) => setProgress({ done, total }), [])
  const reset = useCallback(() => setProgress(null), [])

  // Con un solo tramo el spinner alcanza: el conteo sólo aparece cuando la espera es larga.
  const label = progress && progress.total > BULK_BATCH_SIZE
    ? t("contactsPage.bulk.progress", { done: progress.done.toLocaleString(), total: progress.total.toLocaleString() })
    : null

  return { label, onProgress, reset }
}
