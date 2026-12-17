"use client"

import { useSyncExternalStore, type ComponentProps, type ReactNode } from "react"
import { createPortal } from "react-dom"
import { Search } from "lucide-react"
import { create } from "zustand"
import type { LucideIcon } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { cn } from "@/lib/utils"

/**
 * Encabezado de cada sección DENTRO del header global (AppHeader).
 *
 * El header tiene un hueco (PageHeaderSlot) entre sus controles de la izquierda (menú, Actualizar) y
 * los de la derecha (Instalar app, campana, pantalla completa). Cada página dibuja ahí su título,
 * búsqueda y acción principal con <PageHeader …/>: se renderiza desde la página por un portal, así que
 * usa el mismo estado y los mismos handlers que antes (sólo cambia dónde se ve). Se ahorra la fila de
 * título que cada página tenía debajo del header.
 *
 * En el celular (<768px) el header global no se muestra (manda la barra inferior): ahí PageHeader
 * dibuja `mobile` en el lugar de la página, igual que antes.
 */

interface PageHeaderSlotState {
  slot: HTMLElement | null
  setSlot: (slot: HTMLElement | null) => void
}

const usePageHeaderSlotStore = create<PageHeaderSlotState>((set) => ({
  slot: null,
  setSlot: (slot) => set({ slot }),
}))

/** El hueco del header donde caen los encabezados de las páginas. Va una sola vez, en AppHeader. */
export function PageHeaderSlot() {
  const setSlot = usePageHeaderSlotStore((state) => state.setSlot)
  return <div ref={setSlot} className="flex h-full min-w-0 flex-1 items-center" />
}

const BREAKPOINTS = {
  md: "(min-width: 768px)",
  lg: "(min-width: 1024px)",
  xl: "(min-width: 1280px)",
  "2xl": "(min-width: 1536px)",
} as const

export type PageHeaderBreakpoint = keyof typeof BREAKPOINTS

function useMinWidth(breakpoint: PageHeaderBreakpoint): boolean {
  const query = BREAKPOINTS[breakpoint]
  return useSyncExternalStore(
    (onChange) => {
      const mql = window.matchMedia(query)
      mql.addEventListener("change", onChange)
      return () => mql.removeEventListener("change", onChange)
    },
    () => window.matchMedia(query).matches,
    () => true,
  )
}

interface PageHeaderProps {
  /** Nombre de la sección. Se corta con "…" si no entra. */
  title: ReactNode
  /**
   * Subtítulo: desde lg va debajo del título (2 líneas dentro del header, cortado con "…"); en tablet
   * se omite y queda como tooltip del título.
   */
  description?: string
  /** "p" cuando la página ya tiene su propio h1 en el contenido (p. ej. las páginas de Configuración). */
  titleAs?: "h1" | "p"
  /** Algo pegado al título (p. ej. el selector de embudo). */
  afterTitle?: ReactNode
  /** Buscador de la página (ver HeaderSearch). Se achica antes que el resto. */
  search?: ReactNode
  /**
   * Controles secundarios (filtros, selector de vista…), después del buscador. Van en el header
   * desde `controlsFrom` (por defecto, siempre); antes, en una fila propia arriba del contenido.
   */
  controls?: ReactNode
  controlsFrom?: PageHeaderBreakpoint
  /** Acción(es) principal(es), a la derecha, antes de "Instalar app". */
  actions?: ReactNode
  /** Lo que se ve en el celular, donde no hay header global (lo que la página tenía antes). */
  mobile?: ReactNode
}

export function PageHeader({ title, description, titleAs: Title = "h1", afterTitle, search, controls, controlsFrom = "md", actions, mobile }: PageHeaderProps) {
  const slot = usePageHeaderSlotStore((state) => state.slot)
  const isTabletUp = useMinWidth("md")
  const controlsInHeader = useMinWidth(controlsFrom)

  if (!isTabletUp) {
    if (mobile !== undefined) return <>{mobile}</>
    return (
      <div className="border-b border-border px-4 py-3">
        <h1 className="truncate text-lg font-semibold tracking-tight">{title}</h1>
        {description && <p className="text-sm text-muted-foreground">{description}</p>}
      </div>
    )
  }

  // Sin header montado (SSR o una ruta sin marco) no hay dónde dibujar.
  if (!slot) return null

  return (
    <>
      {createPortal(
        <div className="flex h-full min-w-0 flex-1 items-center gap-2">
          <div aria-hidden="true" className="mx-1 h-5 w-px shrink-0 bg-border" />
          <div
            className={cn("flex min-w-0 shrink flex-col justify-center", description ? "max-w-[28rem]" : "max-w-[16rem]")}
            title={description ?? (typeof title === "string" ? title : undefined)}
          >
            <Title
              className={cn(
                "truncate font-semibold tracking-tight text-foreground",
                description ? "text-sm leading-5" : "text-base",
              )}
            >
              {title}
            </Title>
            {description && <p className="truncate text-xs leading-4 text-muted-foreground max-lg:hidden">{description}</p>}
          </div>
          {afterTitle}
          {search && (
            <>
              <div aria-hidden="true" className="mx-1 h-5 w-px shrink-0 bg-border" />
              {search}
            </>
          )}
          {controls && controlsInHeader && <div className="flex min-w-0 items-center gap-2">{controls}</div>}
          <div className="ml-auto flex shrink-0 items-center gap-2 pl-2">{actions}</div>
          {actions && <div aria-hidden="true" className="mx-1 h-5 w-px shrink-0 bg-border" />}
        </div>,
        slot,
      )}
      {controls && !controlsInHeader && (
        <div className="flex shrink-0 items-center gap-2 overflow-x-auto border-b border-border bg-background px-4 py-2 md:px-6">
          {controls}
        </div>
      )}
    </>
  )
}

interface HeaderSearchProps {
  value: string
  onChange: (value: string) => void
  placeholder: string
  /** Si falta, se usa el placeholder. */
  ariaLabel?: string
  className?: string
}

/** Buscador compacto para el header: ocupa lo que sobra y se achica primero. */
export function HeaderSearch({ value, onChange, placeholder, ariaLabel, className }: HeaderSearchProps) {
  return (
    <div className={cn("relative min-w-24 max-w-md flex-1", className)}>
      <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
      <Input
        type="search"
        value={value}
        placeholder={placeholder}
        aria-label={ariaLabel ?? placeholder}
        onChange={(event) => onChange(event.target.value)}
        className="h-8 border-border bg-muted/40 pl-8 shadow-none focus-visible:ring-primary/30"
      />
    </div>
  )
}

const LABEL_HIDDEN_BELOW = {
  md: "max-md:hidden",
  lg: "max-lg:hidden",
  xl: "max-xl:hidden",
  "2xl": "max-2xl:hidden",
} as const

type HeaderButtonProps = Omit<ComponentProps<typeof Button>, "children"> & {
  icon: LucideIcon
  label: string
  /** Desde qué ancho se ve el texto; antes queda el ícono solo, con tooltip. */
  labelFrom?: keyof typeof LABEL_HIDDEN_BELOW
  /** Algo extra después del texto (p. ej. un contador). */
  badge?: ReactNode
}

/** Botón del header: ícono + texto corto; en pantallas angostas, ícono con tooltip. */
export function HeaderButton({ icon: Icon, label, labelFrom = "lg", badge, className, variant = "outline", ...props }: HeaderButtonProps) {
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button
          type="button"
          variant={variant}
          size="sm"
          aria-label={label}
          className={cn("h-8 shrink-0 gap-1.5 px-2.5", variant === "outline" && "bg-transparent", className)}
          {...props}
        >
          <Icon className="size-4" aria-hidden="true" />
          <span className={LABEL_HIDDEN_BELOW[labelFrom]}>{label}</span>
          {badge}
        </Button>
      </TooltipTrigger>
      <TooltipContent side="bottom">{label}</TooltipContent>
    </Tooltip>
  )
}
