import { defineConfig, mergeConfig } from 'vite'
import base from '../vite.config'

// Solo para las pruebas de punta a punta: sirve el build y reenvía /api al backend de prueba
export default mergeConfig(base, defineConfig({
  preview: { port: 4173, strictPort: true, proxy: { '/api': 'http://127.0.0.1:8020' } },
}))
