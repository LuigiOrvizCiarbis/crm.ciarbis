"use client"

import Link from "next/link"
import { usePathname } from "next/navigation"
import { Sun } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

/** Atajo a "Mi día" (no está en el menú lateral). Va a la izquierda de la campana. */
export function MyDayButton({ className }: { className?: string }) {
  const { t } = useTranslation()
  const active = usePathname() === "/mi-dia"
  const label = t("myDay.shortcut")

  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button
          asChild
          variant="ghost"
          size="icon"
          className={cn("size-8", active && "bg-accent text-accent-foreground", className)}
        >
          <Link href="/mi-dia" aria-label={label} aria-current={active ? "page" : undefined} data-guia="mi-dia">
            <Sun aria-hidden="true" />
          </Link>
        </Button>
      </TooltipTrigger>
      <TooltipContent side="bottom">{label}</TooltipContent>
    </Tooltip>
  )
}
