import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "Wing Media • Gold Arbitrage & Dynamic Metals Pricing",
  description: "Private staff platform for gold jewellery arbitrage alerts and dynamic precious metals pricing.",
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <body className="min-h-screen antialiased">{children}</body>
    </html>
  );
}
