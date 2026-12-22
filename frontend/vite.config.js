import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Both the development and production SPA use same-origin /api URLs.
const proxy = { '/api': { target: process.env.API_PROXY_TARGET || 'http://127.0.0.1:8000', changeOrigin: true } };
export default defineConfig({ plugins: [react()], server: { proxy }, preview: { proxy } });
