import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

export const dynamic = "force-dynamic";

/** Sube una imagen de fondo (jpg/png/webp, hasta 2 MB; lo valida el back). */
export async function POST(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  const formData = await req.formData();

  try {
    const { data, status } = await proxyToLaravel("/api/chat-appearance/images", authHeader, {
      method: "POST",
      body: formData,
      rawBody: true,
    });
    return proxyResponse(data, status);
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 });
  }
}
