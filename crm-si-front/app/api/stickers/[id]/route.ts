import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Renombrar un sticker (para encontrarlo buscando). */
export async function PATCH(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/stickers/${id}`, authHeader, {
    method: "PATCH",
    body: JSON.stringify(await req.json()),
    observability: { feature: "chats", action: "stickers_rename" },
  });

  return proxyResponse(data, status);
}

export async function DELETE(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/stickers/${id}`, authHeader, {
    method: "DELETE",
    observability: { feature: "chats", action: "stickers_delete" },
  });

  return proxyResponse(data, status);
}
