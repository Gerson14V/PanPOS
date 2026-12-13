import { expect, test } from '@playwright/test'
import { entrarACaja, escanear, php, prepararPagina, reiniciarBase } from './ayudantes'

const cuenta = (modelo: string) => Number(php(`echo App\\Models\\${modelo}::count();`))

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
})

test('se pierde la respuesta del cobro: la caja reintenta y la venta queda una sola vez', async ({ page }) => {
  const antes = cuenta('Venta')
  let perdidas = 0
  await page.route('**/api/ventas', async (ruta) => {
    if (ruta.request().method() === 'POST' && perdidas === 0) {
      perdidas++
      await ruta.fetch() // el servidor la registra…
      return ruta.abort('connectionreset') // …pero la respuesta no llega
    }
    return ruta.continue()
  })
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.getByRole('button', { name: 'Tarjeta' }).click()
  await cobro.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(cobro).toBeHidden({ timeout: 15_000 })
  expect(perdidas).toBe(1)
  expect(cuenta('Venta')).toBe(antes + 1)
})

test('se pierde la respuesta de una entrada de efectivo: queda registrada una sola vez', async ({ page }) => {
  const antes = cuenta('MovimientoCaja')
  let perdidas = 0
  await page.route('**/api/turnos/*/movimientos', async (ruta) => {
    if (perdidas === 0) {
      perdidas++
      await ruta.fetch()
      return ruta.abort('connectionreset')
    }
    return ruta.continue()
  })
  await page.keyboard.press('F7')
  const modal = page.locator('.modal.d-block')
  await modal.locator('input[type=number]').fill('700')
  await modal.locator('input[type=text]').fill('Monedas')
  await modal.locator('input[type=text]').press('Enter')
  await expect(modal).toBeHidden({ timeout: 15_000 })
  expect(cuenta('MovimientoCaja')).toBe(antes + 1)
})

test('servidor apagado: el cobro avisa y el ticket no se pierde', async ({ page }) => {
  await page.route('**/api/ventas', (ruta) => ruta.abort('connectionrefused'))
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.getByRole('button', { name: 'Tarjeta' }).click()
  await cobro.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(page.getByText(/No hay conexión con el servidor de PanPOS/).first()).toBeVisible({ timeout: 20_000 })
  await page.unroute('**/api/ventas')
  await page.keyboard.press('Escape')
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toBeVisible()
  await page.getByRole('button', { name: 'Vaciar Ticket' }).click()
})

test('doble clic en Confirmar registra una sola venta', async ({ page }) => {
  const antes = cuenta('Venta')
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.getByRole('button', { name: 'Tarjeta' }).click()
  await cobro.getByRole('button', { name: 'Confirmar y Registrar Venta' }).dblclick()
  await expect(cobro).toBeHidden()
  await page.waitForTimeout(500)
  expect(cuenta('Venta')).toBe(antes + 1)
})

test('producto desactivado mientras está en el ticket: el cobro lo explica y no vende', async ({ page }) => {
  const antes = cuenta('Venta')
  await escanear(page, '7441001')
  php('App\\Models\\Producto::where("codigo_barras","7441001")->update(["activo"=>false]);')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.getByRole('button', { name: 'Tarjeta' }).click()
  await cobro.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(page.getByText(/fue eliminado o desactivado del catálogo/).first()).toBeVisible()
  expect(cuenta('Venta')).toBe(antes)
})
