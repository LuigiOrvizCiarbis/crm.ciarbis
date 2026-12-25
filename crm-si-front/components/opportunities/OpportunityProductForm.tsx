"use client"

import { useEffect, useId, useRef, useState } from "react"
import { Loader2, Package } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { CurrencyInput } from "@/components/CurrencyInput"
import { CurrencyToggle } from "@/components/opportunities/CurrencyToggle"
import { resolveCurrency, type CurrencyCode } from "@/lib/currency"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { getProducts, type Product } from "@/lib/api/products"
import { updateOpportunityProduct } from "@/lib/api/opportunities"
import { cn } from "@/lib/utils"

export interface OpportunityProductValue {
  product_id: number | null
  product_name: string | null
  value: number | string | null
  /** Moneda del valor; sin ella, pesos. */
  currency?: CurrencyCode | null
}

interface OpportunityProductFormProps {
  opportunityId: number
  initial: OpportunityProductValue
  onSaved: (saved: OpportunityProductValue) => void
  onCancel: () => void
}

/**
 * Producto y precio de una oportunidad en un paso: texto libre o un producto
 * del catálogo (si el usuario puede verlo), y el precio en AR$ o US$. Elegir un
 * producto con precio lo precarga si el precio todavía está vacío.
 */
export function OpportunityProductForm({ opportunityId, initial, onSaved, onCancel }: OpportunityProductFormProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const fieldId = useId()
  const [name, setName] = useState(initial.product_name ?? "")
  const [productId, setProductId] = useState<number | null>(initial.product_id ?? null)
  const [price, setPrice] = useState<number | null>(initial.value === null || initial.value === "" ? null : Number(initial.value))
  const [currency, setCurrency] = useState<CurrencyCode>(resolveCurrency(initial.currency))
  const [suggestions, setSuggestions] = useState<Product[]>([])
  const [showSuggestions, setShowSuggestions] = useState(false)
  const [saving, setSaving] = useState(false)
  // Sin permiso para el catálogo, el campo queda como texto libre y no se vuelve a pedir.
  const catalogUnavailable = useRef(false)

  useEffect(() => {
    const term = name.trim()
    if (!showSuggestions || catalogUnavailable.current || term.length < 2) {
      setSuggestions([])
      return
    }
    let cancelled = false
    const timer = setTimeout(() => {
      getProducts(new URLSearchParams({ search: term, is_active: "1" }))
        .then(({ products }) => {
          if (!cancelled) setSuggestions(products.slice(0, 6))
        })
        .catch(() => {
          catalogUnavailable.current = true
          if (!cancelled) setSuggestions([])
        })
    }, 250)
    return () => {
      cancelled = true
      clearTimeout(timer)
    }
  }, [name, showSuggestions])

  const pickProduct = (product: Product) => {
    setName(product.name)
    setProductId(product.id)
    if (price === null && product.price !== null && Number(product.price) > 0) setPrice(Number(product.price))
    setShowSuggestions(false)
  }

  const save = async () => {
    setSaving(true)
    const trimmed = name.trim()
    try {
      const saved = await updateOpportunityProduct(opportunityId, {
        product_id: trimmed ? productId : null,
        product_name: trimmed || null,
        value: price,
        currency,
      })
      onSaved({ product_id: saved.product_id ?? null, product_name: saved.product_name ?? null, value: saved.value ?? null, currency: resolveCurrency(saved.currency ?? currency) })
      addToast({ type: "success", title: t("oppControl.product.saved") })
    } catch (error) {
      addToast({ type: "error", title: t("oppControl.product.saveError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setSaving(false)
    }
  }

  return (
    <form
      className="space-y-3"
      aria-label={t("oppControl.product.title")}
      onSubmit={(event) => {
        event.preventDefault()
        void save()
      }}
    >
      <p className="text-sm font-medium">{t("oppControl.product.title")}</p>
      <div className="relative space-y-1.5">
        <label htmlFor={`${fieldId}-product`} className="text-xs font-medium text-muted-foreground">
          {t("oppControl.product.productLabel")}
        </label>
        <Input
          id={`${fieldId}-product`}
          value={name}
          autoComplete="off"
          placeholder={t("oppControl.product.productPlaceholder")}
          onChange={(event) => {
            setName(event.target.value)
            // Escribir encima de un producto del catálogo lo vuelve texto libre.
            setProductId(null)
            setShowSuggestions(true)
          }}
          onFocus={() => setShowSuggestions(true)}
          onBlur={() => setTimeout(() => setShowSuggestions(false), 150)}
          className="h-9"
          maxLength={255}
        />
        {showSuggestions && suggestions.length > 0 && (
          <ul
            role="listbox"
            aria-label={t("oppControl.product.catalog")}
            className="absolute inset-x-0 top-full z-10 mt-1 max-h-48 overflow-y-auto rounded-md border border-border bg-popover p-1 shadow-md"
          >
            {suggestions.map((product) => (
              <li key={product.id} role="option" aria-selected={product.id === productId}>
                <button
                  type="button"
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => pickProduct(product)}
                  className="flex w-full items-center gap-2 rounded-sm px-2 py-1.5 text-left text-sm hover:bg-accent"
                >
                  <Package className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                  <span className="min-w-0 flex-1 truncate">{product.name}</span>
                  {product.price !== null && Number(product.price) > 0 && (
                    <span className="shrink-0 text-xs tabular-nums text-muted-foreground">
                      ${new Intl.NumberFormat("es-AR").format(Math.round(Number(product.price)))}
                    </span>
                  )}
                </button>
              </li>
            ))}
          </ul>
        )}
        {productId !== null && (
          <p className="text-[11px] text-muted-foreground">{t("oppControl.product.fromCatalog")}</p>
        )}
      </div>
      <div className="space-y-1.5">
        <label htmlFor={`${fieldId}-price`} className="text-xs font-medium text-muted-foreground">
          {t("oppControl.product.priceLabel")}
        </label>
        <div className="flex items-center gap-2">
          <CurrencyInput id={`${fieldId}-price`} value={price} currency={currency} onChange={setPrice} className="h-9 min-w-0 flex-1" />
          <CurrencyToggle value={currency} onChange={setCurrency} />
        </div>
      </div>
      <div className={cn("flex justify-end gap-2 pt-1")}>
        <Button type="button" variant="ghost" size="sm" onClick={onCancel} disabled={saving}>
          {t("oppControl.product.cancel")}
        </Button>
        <Button type="submit" size="sm" disabled={saving}>
          {saving && <Loader2 className="mr-1.5 size-3.5 animate-spin" aria-hidden="true" />}
          {t("oppControl.product.save")}
        </Button>
      </div>
    </form>
  )
}
