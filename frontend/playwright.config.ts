import { existsSync } from 'node:fs'
import { defineConfig } from '@playwright/test'

// Pruebas de punta a punta de PanPOS: la app compilada en el navegador contra el backend real
// (base SQLite de prueba en e2e/.tmp, recreada en cada corrida). Ver docs/arquitectura/11-pruebas.md.
const chromiumDelSistema = ['/snap/bin/chromium', '/usr/bin/chromium', '/usr/bin/google-chrome'].find(existsSync)

export default defineConfig({
  testDir: './e2e',
  workers: 1, // una sola caja y una sola base: las pruebas no corren en paralelo
  fullyParallel: false,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list']],
  use: {
    baseURL: 'http://127.0.0.1:4173',
    viewport: { width: 1366, height: 768 }, // pantalla de la caja
    locale: 'es-CR',
    timezoneId: 'America/Costa_Rica',
    trace: 'retain-on-failure',
    launchOptions: chromiumDelSistema ? { executablePath: chromiumDelSistema, args: ['--no-sandbox'] } : {},
  },
  webServer: [
    { command: 'bash e2e/servidor-api.sh', url: 'http://127.0.0.1:8020/api/sistema/publico', reuseExistingServer: false, timeout: 120_000 },
    { command: 'npm run build && npx vite preview --config e2e/vite.e2e.config.ts', url: 'http://127.0.0.1:4173', reuseExistingServer: false, timeout: 120_000 },
  ],
})
