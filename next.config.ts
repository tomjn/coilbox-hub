import type { NextConfig } from "next";

// The hub runs from `hub-php/` at this address. This app only sends people
// there, from coilbox-hub.vercel.app.
const PHP_HUB = "https://hub.coilbox.org";

const nextConfig: NextConfig = {
  async redirects() {
    return [
      // Every page, with its query string. The API and the container links are
      // left to the rewrites below.
      {
        source: "/:path((?!api/v1/|i/).*)",
        destination: `${PHP_HUB}/:path`,
        permanent: true,
      },
    ];
  },
  async rewrites() {
    return {
      // Proxied, not redirected. Installed copies of Coilbox call this host,
      // and their HTTP client drops the Authorization header when a redirect
      // changes host, which would sign every upload out.
      beforeFiles: [
        { source: "/api/v1/:path*", destination: `${PHP_HUB}/api/v1/:path*` },
        { source: "/i/:path*", destination: `${PHP_HUB}/i/:path*` },
      ],
    };
  },
};

export default nextConfig;
