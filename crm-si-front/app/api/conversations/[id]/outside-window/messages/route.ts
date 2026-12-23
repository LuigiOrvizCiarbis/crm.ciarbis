import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Fuera de las 24 h: manda el saludo y deja el mensaje en cola hasta que el cliente responda. */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const isMultipart = (req.headers.get("content-type") || "").includes("multipart/form-data");

  const { data, status } = await proxyToLaravel(`/api/conversations/${id}/outside-window/messages`, authHeader, {
    method: "POST",
    body: isMultipart ? await req.formData() : JSON.stringify(await req.json()),
    rawBody: isMultipart,
    observability: { feature: "chats", action: "outside_window_send", requestMeta: { conversationId: id } },
  });

  return proxyResponse(data, status);
}
