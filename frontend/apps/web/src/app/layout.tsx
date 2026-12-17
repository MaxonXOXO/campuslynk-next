import type { Metadata, Viewport } from "next";
import { ThemeProvider, TooltipProvider, Toaster } from "@academic-suite/ui";
import "@fontsource-variable/inter";
import "@fontsource-variable/geist-mono";
import "@fontsource/noto-sans-malayalam/400.css";
import "@fontsource/noto-sans-malayalam/500.css";
import "@fontsource/noto-sans-malayalam/600.css";
import "@fontsource/noto-sans-malayalam/700.css";
import "./globals.css";
import { SessionProvider } from "@/lib/auth/session-provider";

export const metadata: Metadata = {
  title: "Academic Suite",
  description: "Multi-tenant Academic Management System (CampusLynk / Carmel LINX)",
};

export const viewport: Viewport = {
  width: "device-width",
  initialScale: 1,
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html
      lang="en"
      suppressHydrationWarning
      className="antialiased font-sans"
    >
      <body suppressHydrationWarning className="min-h-screen bg-background text-foreground">
        <ThemeProvider attribute="class" defaultTheme="system" enableSystem disableTransitionOnChange>
          <TooltipProvider>
            <SessionProvider>{children}</SessionProvider>
            <Toaster richColors position="top-right" />
          </TooltipProvider>
        </ThemeProvider>
      </body>
    </html>
  );
}
