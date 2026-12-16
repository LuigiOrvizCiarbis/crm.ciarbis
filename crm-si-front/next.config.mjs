import { withSentryConfig } from "@sentry/nextjs";
/** @type {import('next').NextConfig} */
const nextConfig = {
  output: "standalone",
  images: {
    unoptimized: true,
  },
  experimental: {
    // proxy.ts lee el body de /api/*: con el default (10 MB) Next trunca el
    // multipart y un documento del chat (hasta 25 MB) llega roto a Laravel.
    proxyClientMaxBodySize: "30mb",
  },
  async redirects() {
    return [
      // El módulo de cobranzas (SI-27) reemplaza a esta sección: era una
      // maqueta con datos falsos hardcodeados, sin entrada en el sidebar.
      // El flujo real vive en /contactos (filtro por rango + envío masivo).
      {
        source: "/administracion",
        destination: "/contactos",
        permanent: true,
      },
    ]
  },
}

export default withSentryConfig(nextConfig, {
  // For all available options, see:
  // https://www.npmjs.com/package/@sentry/webpack-plugin#options

  org: "atlantico-dev",

  project: "javascript-nextjs",

  // El plugin toma SENTRY_AUTH_TOKEN de process.env automáticamente. Si no está
  // (build local sin token), se saltea la subida de source maps sin romper el build.
  authToken: process.env.SENTRY_AUTH_TOKEN,

  // Only print logs for uploading source maps in CI
  silent: !process.env.CI,

  // For all available options, see:
  // https://docs.sentry.io/platforms/javascript/guides/nextjs/manual-setup/

  // Upload a larger set of source maps for prettier stack traces (increases build time)
  widenClientFileUpload: true,

  // Route browser requests to Sentry through a Next.js rewrite to circumvent ad-blockers.
  // This can increase your server load as well as your hosting bill.
  // Note: Check that the configured route will not match with your Next.js middleware, otherwise reporting of client-
  // side errors will fail.
  tunnelRoute: "/monitoring",

  webpack: {
    // Enables automatic instrumentation of Vercel Cron Monitors. (Does not yet work with App Router route handlers.)
    // See the following for more information:
    // https://docs.sentry.io/product/crons/
    // https://vercel.com/docs/cron-jobs
    automaticVercelMonitors: true,

    // Tree-shaking options for reducing bundle size
    treeshake: {
      // Automatically tree-shake Sentry logger statements to reduce bundle size
      removeDebugLogging: true,
    },
  },
});
