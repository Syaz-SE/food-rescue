import { defineConfig, loadEnv } from "vite";
import laravel from "laravel-vite-plugin";
import react from "@vitejs/plugin-react";

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), "");
  const devHost = (env.VITE_DEV_SERVER_HOST || "").trim();
  const devPort = Number(env.VITE_DEV_SERVER_PORT || 5173);

  return {
    plugins: [
      laravel({
        input: ["resources/css/app.css", "resources/js/app.jsx"],
        refresh: true,
      }),
      react(),
    ],
    server: {
      host: "0.0.0.0",
      port: devPort,
      strictPort: true,
      cors: true,
      ...(devHost
        ? {
            origin: `http://${devHost}:${devPort}`,
            hmr: {
              host: devHost,
              port: devPort,
            },
          }
        : {}),
    },
    test: {
      environment: "jsdom",
      globals: true,
      setupFiles: ["./tests/frontend/setupTests.js"],
      include: ["tests/frontend/**/*.test.{js,jsx}"],
    },
  };
});
