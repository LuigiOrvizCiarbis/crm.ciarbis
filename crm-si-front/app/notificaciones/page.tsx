"use client"

import { SidebarLayout } from "@/components/SidebarLayout"
import { NotificationsPageView } from "@/components/notifications/NotificationsPageView"

/** Todas las notificaciones: el "Ver todas" de la campana. */
export default function NotificationsPage() {
  return (
    <SidebarLayout>
      <NotificationsPageView />
    </SidebarLayout>
  )
}
