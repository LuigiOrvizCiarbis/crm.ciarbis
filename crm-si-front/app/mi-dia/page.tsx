"use client"

import { SidebarLayout } from "@/components/SidebarLayout"
import { MyDayView } from "@/components/my-day/MyDayView"

/** Mi día: no está en el menú; se abre desde el atajo del header (a la izquierda de la campana). */
export default function MyDayPage() {
  return (
    <SidebarLayout>
      <MyDayView />
    </SidebarLayout>
  )
}
