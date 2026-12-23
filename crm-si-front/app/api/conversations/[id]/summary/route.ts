import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Resumen de la conversación con la IA del tenant. */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/conversations/${id}/summary`, authHeader, {
    method: "POST",
    body: JSON.stringify(await req.json().catch(() => ({}))),
    observability: { feature: "chats", action: "conversation_summary", requestMeta: { conversationId: id } },
  });

  return proxyResponse(data, status);
}
