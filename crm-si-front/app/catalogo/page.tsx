"use client"

import { Suspense } from "react"
import { SidebarLayout } from "@/components/SidebarLayout"
import { ProductsList } from "@/components/products/ProductsList"
import CatalogoLoading from "./loading"

// Los filtros viven en la URL: useSearchParams necesita un Suspense propio para
// no forzar el render del lado del cliente de toda la ruta.
export default function CatalogoPage() {
  return (
    <SidebarLayout>
      <div className="flex-1 overflow-y-auto">
        <div className="px-4 md:px-6 lg:px-8 py-6">
          <Suspense fallback={<CatalogoLoading />}>
            <ProductsList />
          </Suspense>
        </div>
      </div>
    </SidebarLayout>
  )
}
