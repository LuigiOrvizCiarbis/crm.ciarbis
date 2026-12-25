import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

/** Qué ofrece el composer (GIFs con key, canales con stickers). */
export async function GET(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { data, status } = await proxyToLaravel("/api/composer-features", authHeader, {
    method: "GET",
    observability: { feature: "chats", action: "composer_features" },
  });

  return proxyResponse(data, status);
}
