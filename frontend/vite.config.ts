import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig(({ command }) => ({
  plugins: [react()],
  // The production build is served by Laravel from public/app.
  base: command === 'build' ? '/app/' : '/',
  build: { outDir: '../public/app', emptyOutDir: true, assetsDir: '_assets' },
  server: { port: 5173, proxy: { '/api': 'http://127.0.0.1:8000' } },
}));
