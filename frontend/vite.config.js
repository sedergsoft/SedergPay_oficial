var _a;
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
// SEDERG_PAY build: chunking estable por vendor.
export default defineConfig({
    base: process.env.GITHUB_ACTIONS ? '/SedergPay_oficial/' : '/',
    plugins: [react()],
    build: {
        rollupOptions: {
            output: {
                // Lightweight Charts cambia muy rara vez: en su propio chunk se mantiene
                // en la cache del navegador entre despliegues de la aplicacion.
                manualChunks: {
                    'lightweight-charts': ['lightweight-charts'],
                    // React y el generador de QR cambian con poca frecuencia y pesan lo
                    // suficiente para mantenerlos fuera del chunk principal.
                    'react-vendor': ['react', 'react-dom'],
                    qrcode: ['qrcode'],
                },
            },
        },
    },
    server: {
        port: 5173,
        proxy: {
            '/api': (_a = process.env.VITE_DEV_API_PROXY) !== null && _a !== void 0 ? _a : 'http://127.0.0.1:8081',
        },
    },
});
