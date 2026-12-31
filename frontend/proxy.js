import { NextResponse } from "next/server";

export function proxy(request) {
  if (request.nextUrl.pathname === "/") {
    const hasSession =
      request.cookies.has("laravel-session") ||
      request.cookies.has("laravel_session") ||
      request.cookies.has("XSRF-TOKEN");

    if (!hasSession) {
      return NextResponse.redirect(new URL("/login", request.url), 307);
    }
  }

  return NextResponse.next();
}

export const config = {
  matcher: ["/"],
};
