/** @type {import('next').NextConfig} */
const nextConfig = {
  reactStrictMode: true,
  allowedDevOrigins: ["localhost", "127.0.0.1", "*.e2b.app", "*.e2b.dev"],
  devIndicators: false,
  // Keep Prisma out of the server bundle so the generated client and its
  // query engine binaries are resolved from node_modules at runtime. Bundling
  // it breaks the ".prisma/client/default" lookup on Netlify.
  serverExternalPackages: ["@prisma/client", "prisma"],
};

export default nextConfig;
