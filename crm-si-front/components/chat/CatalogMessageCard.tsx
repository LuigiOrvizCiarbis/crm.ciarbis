"use client"

import { useState, type ReactNode } from "react"
import { Package, ShoppingBag } from "lucide-react"
import { DEFAULT_CURRENCY, formatCurrency } from "@/lib/currency"
import type { MessageCatalogItem, MessageInteractive } from "@/data/types"
import { useTranslation } from "@/hooks/useTranslation"

type CatalogInteractive = Extract<MessageInteractive, { kind: "catalog" | "products" }>

/** Fichas visibles antes de "ver más": un product_list puede llevar hasta 30. */
const COLLAPSED_ITEMS = 4

export function isCatalogInteractive(interactive: MessageInteractive | null | undefined): interactive is CatalogInteractive {
  return interactive?.kind === "catalog" || interactive?.kind === "products"
}

interface CatalogMessageCardProps {
  interactive: CatalogInteractive
  onAccent: boolean
  /** Texto del mensaje (cuerpo del interactivo). */
  children: ReactNode
}

/** Catálogo o fichas de productos de WhatsApp: el chat muestra qué le llegó al cliente, no sólo el texto. */
export function CatalogMessageCard({ interactive, onAccent, children }: CatalogMessageCardProps) {
  const { t } = useTranslation()
  const [expanded, setExpanded] = useState(false)
  const items = interactive.kind === "products" ? interactive.items ?? [] : []
  const visible = expanded ? items : items.slice(0, COLLAPSED_ITEMS)
  const hidden = items.length - visible.length
  const count = interactive.kind === "products" ? interactive.retailer_ids.length : 0

  return (
    <div className="min-w-56 space-y-2">
      <span className="flex items-center gap-1 text-xs font-medium opacity-75">
        <ShoppingBag className="size-3 shrink-0" aria-hidden="true" />
        {interactive.kind === "catalog" ? t("chats.catalog.sent") : t("chats.catalog.productsSent", { count })}
      </span>
      <p className="text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">{children}</p>
      {interactive.kind === "catalog" ? (
        <span
          aria-disabled="true"
          className={`block rounded-full border px-3 py-1 text-center text-sm font-medium opacity-80 ${onAccent ? "border-current/30" : "border-border"}`}
        >
          {t("chats.catalog.view")}
        </span>
      ) : null}
      {visible.length > 0 ? (
        <ul className="divide-y divide-current/10 rounded-md border border-current/15">
          {visible.map((item) => (
            <CatalogItemRow key={item.retailer_id} item={item} />
          ))}
        </ul>
      ) : null}
      {items.length > COLLAPSED_ITEMS ? (
        <button
          type="button"
          className="rounded-sm text-xs font-medium underline decoration-current/40 underline-offset-2 hover:decoration-current focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          onClick={() => setExpanded((value) => !value)}
          aria-expanded={expanded}
        >
          {expanded ? t("chats.catalog.showLess") : t("chats.catalog.showMore", { count: hidden })}
        </button>
      ) : null}
    </div>
  )
}

function CatalogItemRow({ item }: { item: MessageCatalogItem }) {
  const details = [item.variant, item.price !== null ? formatCurrency(item.price, DEFAULT_CURRENCY) : null].filter(Boolean).join(" · ")

  return (
    <li className="flex items-center gap-2 p-1.5">
      {item.image_url ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={item.image_url} alt="" loading="lazy" className="size-10 shrink-0 rounded object-cover" />
      ) : (
        <span className="flex size-10 shrink-0 items-center justify-center rounded bg-current/10" aria-hidden="true">
          <Package className="size-4 opacity-60" />
        </span>
      )}
      <span className="min-w-0">
        <span className="block truncate text-sm font-medium">{item.name}</span>
        {details && <span className="block truncate text-xs opacity-70">{details}</span>}
      </span>
    </li>
  )
}
