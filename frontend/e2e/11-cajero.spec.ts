import { expect, test } from '@playwright/test'
import { entrarACaja, escanear, monto, prepararPagina, reiniciarBase } from './ayudantes'

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => prepararPagina(page))

test('cambio de usuario: la cajera abre turno, vende y en pantalla no ve ganancias ni Configuración', async ({ page }) => {
  await entrarACaja(page, 'cajera', 'cajera123', '5000')
  await expect(page.locator('button[title^="Config"]')).toHaveCount(0)
  await escanear(page, '2*01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.locator('input[type=number]').first().fill('1000')
  await cobro.locator('input[type=number]').first().press('Enter')
  await expect(cobro).toBeHidden()
  // Corte de cajero: sus cifras, sin la ganancia
  await page.getByRole('button', { name: /^Corte/ }).first().click()
  await expect(page.getByText(/Corte de Cajero: Cajera Ana/)).toBeVisible()
  await expect(page.locator('table', { hasText: 'Fondo de caja' })).toContainText(monto(6000))
  await expect(page.getByText('Ganancia', { exact: true })).toHaveCount(0)
  // Proveedores: ranking sin columnas de ganancia
  await page.keyboard.press('F4')
  await page.getByRole('button', { name: 'Hoy' }).click()
  await expect(page.locator('body')).toContainText('Panadería Propia')
  await expect(page.getByText(/Ganancia/)).toHaveCount(0)
})
