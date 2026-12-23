"use client"

import { useCallback, useRef, useState, type ReactNode } from "react"
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"
import { Button } from "@/components/ui/button"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import type { PipelineStage } from "@/lib/api/pipeline"
import { SaleAmountFields, editableOpportunityTitle } from "@/components/opportunities/SaleAmountFields"
import { resolveCurrency, type CurrencyCode } from "@/lib/currency"

/**
 * null = el usuario canceló el movimiento; value ausente = sigue sin valor.
 * Con monto vienen siempre la moneda y, si se escribió, qué compra (`title`).
 */
export type SaleValueDecision = { value?: number; currency?: CurrencyCode; title?: string } | null

/** Lo que ya tiene la oportunidad, para arrancar el diálogo con eso. */
export interface SaleValueContext {
  currency?: CurrencyCode | string | null
  title?: string | null
}

/**
 * Ganar sin valor manda a Meta una venta de $0 que después no se corrige
 * (cada venta se informa una sola vez): conviene pedir el monto antes.
 */
export function needsSaleValue(outcome: PipelineStage["outcome"] | undefined, value: number | string | null | undefined): boolean {
  return outcome === "won" && !(Number(value) > 0)
}

/**
 * Diálogo que pide la venta antes de mover a una etapa Ganado: qué compra,
 * el monto y si es en AR$ o US$. `confirmSaleValue` resuelve con la decisión;
 * `dialog` se renderiza en el componente que lo usa.
 */
export function useSaleValueGuard(): {
  confirmSaleValue: (name: string, current?: SaleValueContext) => Promise<SaleValueDecision>
  dialog: ReactNode
} {
  const { t } = useTranslation()
  const canEditValue = usePermission("opportunities.update")
  const [subject, setSubject] = useState<string | null>(null)
  const [amount, setAmount] = useState<number | null>(null)
  const [currency, setCurrency] = useState<CurrencyCode>("ARS")
  const [title, setTitle] = useState("")
  const resolveRef = useRef<((decision: SaleValueDecision) => void) | null>(null)
  const amountRef = useRef<HTMLDivElement>(null)

  const settle = (decision: SaleValueDecision) => {
    resolveRef.current?.(decision)
    resolveRef.current = null
    setSubject(null)
  }

  // Executor y no Promise.withResolvers: este último no existe en Safari < 17.4,
  // que siguen usando vendedores en iPhone.
  const confirmSaleValue = useCallback(
    (name: string, current?: SaleValueContext) =>
      new Promise<SaleValueDecision>((resolve) => {
        resolveRef.current = resolve
        setAmount(null)
        setCurrency(resolveCurrency(current?.currency))
        setTitle(editableOpportunityTitle(current?.title))
        setSubject(name)
      }),
    []
  )

  const canSave = canEditValue && amount !== null && amount > 0
  const save = () => {
    if (!canSave) return
    const trimmed = title.trim()
    settle({ value: amount, currency, ...(trimmed ? { title: trimmed } : {}) })
  }

  const dialog = (
    <AlertDialog open={subject !== null} onOpenChange={(open) => !open && settle(null)}>
      <AlertDialogContent
        // Radix enfoca "Cancelar" al abrir; el foco va al monto, que es lo que se pide.
        onOpenAutoFocus={(event) => {
          const input = amountRef.current?.querySelector("input")
          if (!input) return
          event.preventDefault()
          input.focus()
        }}
      >
        <AlertDialogHeader>
          <AlertDialogTitle>{t("pipeline.saleValue.title")}</AlertDialogTitle>
          <AlertDialogDescription>{t("pipeline.saleValue.description", { name: subject ?? "" })}</AlertDialogDescription>
        </AlertDialogHeader>

        {canEditValue ? (
          <form
            onSubmit={(event) => {
              event.preventDefault()
              save()
            }}
          >
            <SaleAmountFields
              title={title}
              onTitleChange={setTitle}
              amount={amount}
              onAmountChange={setAmount}
              currency={currency}
              onCurrencyChange={setCurrency}
              amountRef={amountRef}
            />
            {/* Enter en cualquier campo guarda. */}
            <button type="submit" hidden aria-hidden="true" tabIndex={-1} />
          </form>
        ) : (
          <p className="text-sm text-muted-foreground">{t("pipeline.saleValue.noPermission")}</p>
        )}

        <AlertDialogFooter>
          <AlertDialogCancel>{t("common.cancel")}</AlertDialogCancel>
          <Button variant="outline" onClick={() => settle({})}>
            {t("pipeline.saleValue.skip")}
          </Button>
          {canEditValue && (
            <AlertDialogAction
              disabled={!canSave}
              onClick={(event) => {
                // El cierre lo maneja settle: sin esto Radix cerraría antes de resolver.
                event.preventDefault()
                save()
              }}
            >
              {t("pipeline.saleValue.save")}
            </AlertDialogAction>
          )}
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )

  return { confirmSaleValue, dialog }
}
