import { execFileSync } from 'node:child_process'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, type Page } from '@playwright/test'

const E2E = dirname(fileURLToPath(import.meta.url))
export const TMP = join(E2E, '.tmp')

/** Base de prueba nueva (usuarios admin/admin123 y cajera/cajera123, productos y un cliente). */
export const reiniciarBase = () => execFileSync('bash', [join(E2E, 'reiniciar-base.sh')], { stdio: 'inherit' })

/** Ejecuta código PHP con los modelos de Laravel sobre la base de prueba (para preparar o revisar datos). */
export const php = (codigo: string): string =>
  execFileSync('php', ['artisan', 'tinker', '--execute', codigo], {
    cwd: join(E2E, '..', '..', 'backend'),
    env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: join(TMP, 'database.sqlite'), CACHE_STORE: 'array' },
  }).toString().trim()

/**
 * Los diálogos nativos (confirm/prompt/alert) y la impresión no se pueden contestar con el teclado
 * de la prueba: se responden solos y quedan registrados en window.__dialogos y window.__impresos.
 */
export async function prepararPagina(page: Page, respuestas: { confirm?: boolean; prompt?: string } = {}) {
  await page.addInitScript((r) => {
    const w = window as unknown as Record<string, unknown>
    w.__dialogos = []
    w.__impresos = []
    const anotar = (tipo: string, m: unknown) => (w.__dialogos as unknown[]).push(`${tipo}: ${m}`)
    window.confirm = (m) => { anotar('confirm', m); return r.confirm ?? true }
    window.alert = (m) => { anotar('alert', m) }
    window.prompt = (m) => { anotar('prompt', m); return r.prompt ?? 'Prueba' }
    new MutationObserver((ms) => ms.forEach((mu) => mu.addedNodes.forEach((n) => {
      if (!(n instanceof HTMLIFrameElement)) return
      const tomar = () => { try { n.contentWindow!.print = () => (w.__impresos as string[]).push(n.contentDocument!.body.innerText) } catch { /* aún sin documento */ } }
      tomar(); n.addEventListener('load', tomar, true)
    }))).observe(document, { childList: true, subtree: true })
  }, respuestas)
}

export const dialogos = (page: Page) => page.evaluate(() => (window as unknown as { __dialogos: string[] }).__dialogos)
export const impresos = (page: Page) => page.evaluate(() => (window as unknown as { __impresos: string[] }).__impresos)

/** Ingresa escribiendo con el teclado, como en la caja. */
export async function ingresar(page: Page, usuario = 'admin', clave = 'admin123') {
  await page.goto('/')
  await page.getByPlaceholder('Usuario').fill('')
  await page.getByPlaceholder('Usuario').pressSequentially(usuario)
  await page.getByPlaceholder('••••••••').pressSequentially(clave)
  await page.keyboard.press('Enter')
}

/** Ingresa y abre turno con el fondo indicado (Enter en el campo del fondo). */
export async function ingresarConTurno(page: Page, fondo = '10000', usuario = 'admin', clave = 'admin123') {
  await ingresar(page, usuario, clave)
  const campoFondo = page.locator('form').filter({ hasText: 'Apertura de Nuevo Turno' }).locator('input[type=number]')
  await expect(campoFondo).toBeVisible()
  await campoFondo.fill(fondo)
  await campoFondo.press('Enter')
  await expect(page.getByPlaceholder('Nombre/Código de Producto')).toBeVisible()
  await expect(page.locator('.modal.d-block')).toHaveCount(0)
}

/**
 * Deja la caja lista para vender, como lo haría el cajero: ingresa si hace falta (tras recargar,
 * la sesión se recupera sola), continúa el turno abierto o abre uno con el fondo indicado.
 */
export async function entrarACaja(page: Page, usuario = 'admin', clave = 'admin123', fondo = '10000') {
  if (!page.url().startsWith('http')) await page.goto('/')
  const campoUsuario = page.getByPlaceholder('Usuario')
  const continuar = page.getByRole('button', { name: 'Sí, continuar' })
  const apertura = page.locator('form').filter({ hasText: 'Apertura de Nuevo Turno' })
  const caja = page.getByPlaceholder('Nombre/Código de Producto')
  await expect(campoUsuario.or(continuar).or(apertura).first()).toBeVisible()
  if (await campoUsuario.isVisible()) {
    await campoUsuario.fill('')
    await campoUsuario.pressSequentially(usuario)
    await page.getByPlaceholder('••••••••').pressSequentially(clave)
    await page.keyboard.press('Enter')
    await expect(continuar.or(apertura).first()).toBeVisible()
  }
  if (await continuar.isVisible()) {
    await continuar.click()
  } else if (await apertura.isVisible()) {
    const campo = apertura.locator('input[type=number]')
    await campo.fill(fondo)
    await campo.press('Enter')
  }
  await expect(page.locator('.modal.d-block')).toHaveCount(0)
  await expect(caja).toBeVisible()
}

/** Monto como lo muestra la caja (₡1 000,50 o 1,000.50): acepta cualquier separador de miles. */
export function monto(n: number) {
  const [entero, decimales] = Math.abs(n).toFixed(2).split('.')
  const grupos = entero.replace(/\B(?=(\d{3})+(?!\d))/g, '|').split('|')
  return new RegExp(`(?<!\\d)${n < 0 ? '-?' : ''}${grupos.join('[\\s.,]?')}(?:[,.]${decimales})?(?!\\d)`)
}

/** Escribe en el buscador de Ventas y presiona Enter, como lo hace el lector de códigos. */
export async function escanear(page: Page, codigo: string) {
  const buscador = page.getByPlaceholder('Nombre/Código de Producto')
  await buscador.click()
  await buscador.pressSequentially(codigo)
  await buscador.press('Enter')
}
