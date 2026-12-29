import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

const root = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
  root,
  base: './',
  plugins: [react()],
  build: {
    outDir: path.resolve(root, '../splitpro/assets'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: path.resolve(root, 'index.html'),
    },
  },
});
