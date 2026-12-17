"use client"

import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"
import { Bot, ChevronDown, ChevronRight, LineChart, LogOut, Mail, Settings, Shuffle, Sparkles, User, Workflow, Zap, type LucideIcon } from "lucide-react"
import Image from "next/image"
import Link from "next/link"
import { usePathname, useRouter } from "next/navigation"
import { ThemeToggle } from "@/components/theme-toggle"
import { useState, useEffect } from "react"
import { useAuthStore } from "@/store/useAuthStore"
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from "@/components/ui/tooltip"
import { useTranslation } from "@/hooks/useTranslation"
import { LanguageSwitcher } from "@/components/LanguageSwitcher"
import { resolveNavigationLabel } from "@/data/navigation"
import { WorkspaceSwitcher } from "@/components/WorkspaceSwitcher"
import { BimsLogo } from "@/components/brand/BimsLogo"
import { accessibleNavigationItems, canAccessSection } from "@/lib/section-access"
import { accountInitials, signOut } from "@/lib/account-session"
import { AccountSwitcherItems } from "@/components/AccountSwitcherItems"
import { SidebarWidthMenuItems } from "@/components/shell/SidebarWidthMenuItems"
import { APP_VERSION } from "@/lib/app-version"

interface SidebarProps {
  className?: string
  isCollapsed?: boolean
}

/**
 * Ítem del menú. Contraído (estilo BIMS Projects): ícono arriba y el nombre chico abajo,
 * más un tooltip flotante a la derecha con el nombre completo (el texto chico puede cortarse).
 */
function SidebarNavLink({
  href,
  icon: Icon,
  label,
  isActive,
  isCollapsed,
}: {
  href: string
  icon: LucideIcon
  label: string
  isActive: boolean
  isCollapsed: boolean
}) {
  const link = (
    <Link
      href={href}
      aria-current={isActive ? "page" : undefined}
      className={cn(
        "flex items-center rounded-md text-sm font-medium outline-none transition-colors focus-visible:ring-2 focus-visible:ring-sidebar-ring",
        isCollapsed ? "w-full flex-col gap-1 px-1 py-2" : "h-9 w-full gap-3 px-3",
        isActive
          ? "bg-sidebar-accent text-sidebar-accent-foreground"
          : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
      )}
    >
      <Icon className={cn("shrink-0", isCollapsed ? "size-5" : "size-4")} aria-hidden="true" />
      {isCollapsed ? (
        <span className="w-full truncate text-center text-[10px] font-medium leading-tight">{label}</span>
      ) : (
        <span className="truncate">{label}</span>
      )}
    </Link>
  )

  if (!isCollapsed) return link

  return (
    <Tooltip>
      <TooltipTrigger asChild>{link}</TooltipTrigger>
      <TooltipContent side="right" align="center" sideOffset={8}>
        {label}
      </TooltipContent>
    </Tooltip>
  )
}

export function CrmSidebar({ className, isCollapsed = false }: SidebarProps) {
  const showAutomationSection = false
  const pathname = usePathname()
  const router = useRouter()
  const [openSections, setOpenSections] = useState<string[]>([])
  const user = useAuthStore((state) => state.user)
  const permissions = useAuthStore((state) => state.permissions)
  const role = useAuthStore((state) => state.role)
  const { t } = useTranslation()

  const userInitials = accountInitials(user ?? {})

  const toggleSection = (section: string) => {
    if (isCollapsed) return
    setOpenSections((prev) => (prev.includes(section) ? prev.filter((s) => s !== section) : [...prev, section]))
  }

  const accessibleItems = accessibleNavigationItems(permissions, role)
  const navItems = accessibleItems.filter((item) => item.key !== "settings")

  const automationItems = [
    {
      href: "/asistente-ia",
      icon: Sparkles,
      label: "Atlas IA",
    },
    {
      href: "/chatbot",
      icon: Bot,
      label: "Chatbot IA",
    },
    {
      href: "/remarketing",
      icon: Mail,
      label: "Remarketing",
    },
    {
      href: "/workflows",
      icon: Workflow,
      label: "Workflows",
    },
    {
      href: "/asignacion-ia",
      icon: Shuffle,
      label: "Asignación IA",
    },
    {
      href: "/analytics-ia",
      icon: LineChart,
      label: "Analytics IA",
    },
  ]

  const bottomItems = accessibleItems.filter((item) => item.key === "settings")

  const isAutomationActive = automationItems.some((item) => pathname === item.href)

  useEffect(() => {
    if (isAutomationActive && !isCollapsed) {
      setOpenSections((prev) => (prev.includes("automatizacion") ? prev : [...prev, "automatizacion"]))
    } else if (isCollapsed) {
      setOpenSections([])
    }
  }, [isAutomationActive, isCollapsed])

  const userMenuItems = (
    <>
      <DropdownMenuItem onClick={() => router.push("/perfil")}>
        <User className="mr-2 h-4 w-4" />
        {t("nav.profile")}
      </DropdownMenuItem>
      {canAccessSection("settings", permissions, role) ? <DropdownMenuItem onClick={() => router.push("/configuracion")}>
        <Settings className="mr-2 h-4 w-4" />
        {t("nav.settings")}
      </DropdownMenuItem> : null}
      <SidebarWidthMenuItems />
      <DropdownMenuSeparator />
      <AccountSwitcherItems />
      <DropdownMenuSeparator />
      <DropdownMenuItem onClick={() => void signOut()} className="text-destructive focus:text-destructive">
        <LogOut className="mr-2 h-4 w-4" />
        {t("nav.logout")}
      </DropdownMenuItem>
    </>
  )

  return (
    <div
      className={cn(
        "flex h-dvh max-h-dvh min-h-0 w-full flex-col overflow-hidden bg-sidebar border-r border-sidebar-border",
        className,
      )}
    >
      {/* Marca: alto igual al header de la app (h-14). Contraído: isotipo con el nombre chico abajo. */}
      <Link
        href="/dashboard"
        aria-label="BIMS"
        className={cn(
          "flex h-14 shrink-0 items-center border-b border-sidebar-border",
          isCollapsed ? "flex-col justify-center gap-0.5 px-1" : "px-4",
        )}
      >
        {isCollapsed ? (
          <>
            <Image src="/brand/bims-mark.svg" alt="" width={28} height={28} className="size-7" priority />
            <span className="text-[10px] leading-none text-muted-foreground">CRM</span>
          </>
        ) : (
          <>
            <Image
              src="/logo_bims.jpg"
              alt="BIMS"
              width={160}
              height={48}
              className="h-8 w-auto object-contain brand:hidden"
              priority
            />
            {/* Piloto de identidad: logo vectorial que funciona en claro y en oscuro. */}
            <BimsLogo className="hidden brand:inline-flex" />
          </>
        )}
      </Link>

      {user?.tenant?.name && <div className="border-b border-sidebar-border px-3 py-3"><WorkspaceSwitcher collapsed={isCollapsed} /></div>}

      {/* Navigation */}
      <nav
        className={cn(
          "min-h-0 flex-1 space-y-1 overflow-y-auto",
          isCollapsed ? "p-2" : "p-4",
        )}
      >
        {/* Main navigation items */}
        {navItems.map((item) => (
          <SidebarNavLink
            key={item.href}
            href={item.href}
            icon={item.icon}
            label={resolveNavigationLabel(item, user?.tenant?.navigation_labels, t)}
            isActive={pathname === item.href || pathname.startsWith(`${item.href}/`)}
            isCollapsed={isCollapsed}
          />
        ))}

        {showAutomationSection && (
          <div>
            <Button
              variant="ghost"
              onClick={() => toggleSection("automatizacion")}
              className={cn(
                isCollapsed
                  ? "w-full h-auto py-2.5 px-1 flex-col gap-1 justify-center"
                  : "w-full justify-start gap-3",
                isAutomationActive
                  ? "bg-sidebar-accent text-sidebar-accent-foreground"
                  : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
              )}
              title={isCollapsed ? t("nav.automation") : undefined}
            >
              <Zap className={isCollapsed ? "size-5" : "size-4"} aria-hidden="true" />
              {isCollapsed ? (
                <span className="text-[10px] font-medium leading-tight text-center">
                  {t("nav.automationShort")}
                </span>
              ) : (
                <>
                  {t("nav.automation")}
                  {openSections.includes("automatizacion") ? (
                    <ChevronDown className="w-4 h-4 ml-auto" />
                  ) : (
                    <ChevronRight className="w-4 h-4 ml-auto" />
                  )}
                </>
              )}
            </Button>

            {!isCollapsed && openSections.includes("automatizacion") && (
              <div className="ml-4 mt-1 space-y-1">
                {automationItems.map((item) => {
                  const isActive = pathname === item.href

                  return (
                    <Link key={item.href} href={item.href}>
                      <Button
                        variant="ghost"
                        size="sm"
                        className={cn(
                          "w-full justify-start gap-3",
                          isActive
                            ? "bg-sidebar-accent text-sidebar-accent-foreground"
                            : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
                        )}
                      >
                        <item.icon className="size-4" aria-hidden="true" />
                        {item.label}
                      </Button>
                    </Link>
                  )
                })}
              </div>
            )}
          </div>
        )}

        {/* Bottom items */}
        {bottomItems.map((item) => (
          <SidebarNavLink
            key={item.href}
            href={item.href}
            icon={item.icon}
            label={resolveNavigationLabel(item, user?.tenant?.navigation_labels, t)}
            isActive={pathname === item.href || pathname.startsWith(`${item.href}/`)}
            isCollapsed={isCollapsed}
          />
        ))}
      </nav>

      {/* Footer */}
      {!isCollapsed && (
        <div className="mt-auto shrink-0 space-y-3 border-t border-sidebar-border p-4">
          {/* User info + menu */}
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button className="flex w-full items-center gap-3 rounded-md p-1 text-left transition-colors hover:bg-sidebar-accent">
                <Avatar className="h-8 w-8">
                  <AvatarImage src={user?.avatar_url ?? undefined} alt={user?.name ?? ""} />
                  <AvatarFallback className="bg-primary/10 text-primary text-xs font-medium">
                    {userInitials}
                  </AvatarFallback>
                </Avatar>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-sidebar-foreground truncate">
                    {user?.name || "Usuario"}
                  </p>
                  <p className="text-xs text-muted-foreground truncate">
                    {user?.email || ""}
                  </p>
                </div>
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="top" className="w-64">
              {userMenuItems}
            </DropdownMenuContent>
          </DropdownMenu>

          <div className="flex items-center justify-between">
            <LanguageSwitcher />
            <div className="flex items-center gap-2">
              <p className="text-xs text-muted-foreground">V{APP_VERSION}</p>
              <ThemeToggle />
            </div>
          </div>
        </div>
      )}

      {isCollapsed && (
        <div className="mt-auto shrink-0 space-y-2 border-t border-sidebar-border p-2">
          <DropdownMenu>
            <TooltipProvider>
              <Tooltip>
                <TooltipTrigger asChild>
                  <DropdownMenuTrigger asChild>
                    <button className="flex w-full items-center justify-center rounded-md p-1.5 transition-colors hover:bg-sidebar-accent" aria-label={t("nav.userMenu")}>
                      <Avatar className="h-7 w-7">
                        <AvatarImage src={user?.avatar_url ?? undefined} alt={user?.name ?? ""} />
                        <AvatarFallback className="bg-primary/10 text-primary text-xs font-medium">
                          {userInitials}
                        </AvatarFallback>
                      </Avatar>
                    </button>
                  </DropdownMenuTrigger>
                </TooltipTrigger>
                <TooltipContent side="right">
                  <p>{user?.name || "Usuario"}</p>
                </TooltipContent>
              </Tooltip>
            </TooltipProvider>
            <DropdownMenuContent align="start" side="right" className="w-64">
              {userMenuItems}
            </DropdownMenuContent>
          </DropdownMenu>
          <div className="flex justify-center">
            <ThemeToggle />
          </div>
          <p className="text-center text-[10px] leading-none text-muted-foreground">V{APP_VERSION}</p>
        </div>
      )}
    </div>
  )
}
