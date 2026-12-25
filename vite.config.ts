import { fileURLToPath } from "node:url";
import { tanstackStart } from "@tanstack/react-start/plugin/vite";
import react from "@vitejs/plugin-react";
import { defineConfig } from "vite";

export default defineConfig({
  // Potongan kode dimuat relatif supaya Zero bisa dipasang di subfolder
  base: "",
  plugins: [
    tanstackStart({
      spa: { enabled: true, prerender: { outputPath: "/_shell.html" } },
    }),
    react(),
  ],
  resolve: {
    alias: { "@": fileURLToPath(new URL("./src", import.meta.url)) },
  },
  server: {
    proxy: { "/api": "http://127.0.0.1:8080" },
  },
});
