import { expect, test } from '@playwright/test'
import { entrarACaja, escanear, impresos, monto, php, prepararPagina, reiniciarBase } from './ayudantes'

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
})

test('corte de cajero y del día en pantalla y tiquete de corte', async ({ page }) => {
  await escanear(page, '2*01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.locator('input[type=number]').first().fill('1000')
  await cobro.locator('input[type=number]').first().press('Enter')
  await expect(cobro).toBeHidden()
  await page.getByRole('button', { name: /^Corte/ }).first().click()
  await expect(page.getByText(/Corte de Cajero: Administrador/)).toBeVisible()
  const dinero = page.locator('table', { hasText: 'Fondo de caja' })
  await expect(dinero).toContainText(monto(10000))
  await expect(dinero).toContainText(monto(11000))
  await page.getByRole('button', { name: 'Corte del Día (Hoy)' }).click()
  await expect(page.getByText(/Corte del Día —/)).toBeVisible()
  await expect(page.locator('table', { hasText: 'Efectivo al iniciar el día' })).toContainText(monto(11000))
  await page.getByRole('button', { name: 'Tiquete de Corte' }).click()
  await expect.poll(async () => (await impresos(page)).join('')).toMatch(/CORTE DEL DÍA/)
})

test('reportes por período y ranking de proveedores', async ({ page }) => {
  await page.getByRole('button', { name: /^Corte/ }).first().click()
  await page.getByRole('button', { name: /Reportes y Gráfi/ }).click()
  await expect(page.getByText(/Ventas totales|Total vendido|Ventas del período/i).first()).toBeVisible()
  await page.keyboard.press('F4')
  await page.getByRole('button', { name: 'Hoy' }).click()
  await expect(page.locator('body')).toContainText('Panadería Propia')
  await expect(page.locator('body')).toContainText(monto(1000))
})

test('Excel diario desde Corte: se descarga y queda en la ruta configurada', async ({ page }) => {
  await page.getByRole('button', { name: /^Corte/ }).first().click()
  const descarga = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Actualizar Excel Diario (.XLS)' }).click()
  const archivo = await descarga
  expect(archivo.suggestedFilename()).toBe('Ventas_Diarias_PanPOS.xls')
  expect(php('echo file_exists(base_path("../frontend/e2e/.tmp/excel/Ventas_Diarias_PanPOS.xls")) ? "si" : "no";')).toBe('si')
})
