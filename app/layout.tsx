// Every request is forwarded to hub.coilbox.org by next.config.ts, so this
// layout and the page below never render. Next needs one page to build.
export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <body>{children}</body>
    </html>
  );
}
