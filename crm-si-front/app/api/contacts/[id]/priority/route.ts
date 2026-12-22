import { NextRequest, NextResponse } from "next/server";
import { proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Prioridad del cliente: vale para todos sus chats. */
export async function PUT(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  const { id } = await params;
  if (!/^\d+$/.test(id)) return NextResponse.json({ message: "Not found" }, { status: 404 });

  try {
    const { data, status } = await proxyToLaravel(`/api/contacts/${id}/priority`, authHeader, {
      method: "PUT",
      body: JSON.stringify(await req.json()),
    });
    return NextResponse.json(data, { status });
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 });
  }
}
