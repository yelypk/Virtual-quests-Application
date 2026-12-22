import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { documentHeaders, previewHeaders } from './security/headers.js';

// Both the development and production SPA use same-origin /api URLs.
const proxy = { '/api': { target: process.env.API_PROXY_TARGET || 'http://127.0.0.1:8000', changeOrigin: true } };
export default defineConfig({
  plugins: [react()],
  // Development injects React Refresh scripts and styles. Never deploy this server.
  server: { proxy, headers: documentHeaders },
  // Test the real production bundle under an enforced policy, not report-only.
  preview: { proxy, headers: previewHeaders },
});
