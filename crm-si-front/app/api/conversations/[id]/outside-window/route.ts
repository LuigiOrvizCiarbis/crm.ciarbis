import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Estado del aviso "fuera de las 24 h" del composer (saludo, sugerencias). */
export async function GET(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/conversations/${id}/outside-window`, authHeader, {
    method: "GET",
    observability: { feature: "chats", action: "outside_window_status" },
  });

  return proxyResponse(data, status);
}
