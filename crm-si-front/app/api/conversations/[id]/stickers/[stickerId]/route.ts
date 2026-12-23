import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string; stickerId: string }> };

/** Manda un sticker de la biblioteca al chat (solo WhatsApp, webp). */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id, stickerId } = await params;
  const { data, status } = await proxyToLaravel(`/api/conversations/${id}/stickers/${stickerId}`, authHeader, {
    method: "POST",
    body: JSON.stringify(await req.json().catch(() => ({}))),
    observability: { feature: "chats", action: "sticker_send", requestMeta: { conversationId: id } },
  });

  return proxyResponse(data, status);
}
