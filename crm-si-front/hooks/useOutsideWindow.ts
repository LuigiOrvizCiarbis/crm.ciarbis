import { useCallback, useEffect, useState } from "react";
import { getOutsideWindowStatus, type OutsideWindowStatus } from "@/lib/api/outside-window";

interface State {
  conversationId: number | null;
  status: OutsideWindowStatus | null;
}

/**
 * Estado "fuera de las 24 h" del chat abierto (saludo aprobado, sugerencias).
 * Sólo se pide cuando aplica: WhatsApp individual con la ventana cerrada.
 * `refresh` lo vuelve a pedir después de enviar o de mandar el saludo a aprobar.
 */
export function useOutsideWindow(conversationId: number | null, enabled: boolean) {
  const [state, setState] = useState<State>({ conversationId: null, status: null });
  const [version, setVersion] = useState(0);

  useEffect(() => {
    if (!conversationId || !enabled) return;
    let cancelled = false;
    getOutsideWindowStatus(conversationId)
      .then((status) => {
        if (!cancelled) setState({ conversationId, status });
      })
      .catch(() => {
        // Sin estado el composer muestra el aviso clásico con el selector de plantillas.
      });
    return () => {
      cancelled = true;
    };
  }, [conversationId, enabled, version]);

  const refresh = useCallback(() => setVersion((v) => v + 1), []);

  const status = enabled && state.conversationId === conversationId ? state.status : null;

  return { status: status?.applies ? status : null, refresh };
}
