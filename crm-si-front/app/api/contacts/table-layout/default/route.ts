import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

export const dynamic = "force-dynamic";

/** El owner fija el orden y ancho por defecto de las columnas de Contactos. */
export async function PUT(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  try {
    const { data, status } = await proxyToLaravel("/api/contacts/table-layout/default", authHeader, {
      method: "PUT",
      body: JSON.stringify(await req.json()),
    });
    return proxyResponse(data, status);
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 });
  }
}
