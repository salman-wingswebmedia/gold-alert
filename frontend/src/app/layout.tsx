import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "YourGold2Cash • The Gold Exchange | Gold Arbitrage & Pricing",
  description: "YourGold2Cash / The Gold Exchange — live precious metals pricing, scrap gold valuation, and Telegram arbitrage alerts.",
  icons: {
    icon: "/brand/favicon.jpg",
    apple: "/brand/favicon.jpg",
  },
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <head>
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
        <link
          rel="stylesheet"
          href="https://fonts.googleapis.com/css2?family=Cardo:wght@400;700&family=Urbanist:wght@400;500;600;700&display=swap"
        />
      </head>
      <body className="min-h-screen antialiased">{children}</body>
    </html>
  );
}
