import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

/** Búsqueda de GIFs (GIPHY): la key queda en el back. */
export async function GET(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const query = req.nextUrl.searchParams.toString();
  const { data, status } = await proxyToLaravel(`/api/gifs${query ? `?${query}` : ""}`, authHeader, {
    method: "GET",
    observability: { feature: "chats", action: "gifs_search" },
  });

  return proxyResponse(data, status);
}
