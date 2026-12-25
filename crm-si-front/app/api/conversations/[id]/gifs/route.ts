import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Manda un GIF: el back lo baja de GIPHY en el formato del canal. */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/conversations/${id}/gifs`, authHeader, {
    method: "POST",
    body: JSON.stringify(await req.json()),
    observability: { feature: "chats", action: "gif_send", requestMeta: { conversationId: id } },
  });

  return proxyResponse(data, status);
}
