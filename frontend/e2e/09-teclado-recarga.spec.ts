import { expect, test } from '@playwright/test'
import { entrarACaja, escanear, prepararPagina, reiniciarBase } from './ayudantes'

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
})

test('F1 a F4 cambian de módulo, también con el cursor en el buscador', async ({ page }) => {
  await page.getByPlaceholder('Nombre/Código de Producto').click()
  await page.keyboard.press('F2')
  await expect(page.getByText(/F2 — Clientes/)).toBeVisible()
  await page.keyboard.press('F3')
  await expect(page.getByText(/F3 — Productos/)).toBeVisible()
  await page.keyboard.press('F4')
  await expect(page.getByPlaceholder('Ej: Dos Pinos, Coca-Cola, Bimbo...')).toBeVisible()
  await page.keyboard.press('F1')
  await expect(page.getByPlaceholder('Nombre/Código de Producto')).toBeVisible()
})

test('Esc cierra cobro, artículo común, espera, entrada/salida y ventas del día', async ({ page }) => {
  await escanear(page, '01')
  for (const abrir of [
    () => page.keyboard.press('F12'),
    () => page.getByRole('button', { name: '+ Artículo Común' }).click(),
    () => page.keyboard.press('F6'),
    () => page.keyboard.press('F7'),
    () => page.keyboard.press('F8'),
    () => page.getByRole('button', { name: 'Ventas del Día' }).click(),
  ]) {
    await abrir()
    await expect(page.locator('.modal.d-block')).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.locator('.modal.d-block')).toHaveCount(0)
  }
})

test('flechas y Enter eligen entre varias sugerencias del buscador', async ({ page }) => {
  await escanear(page, 'Baguette')
  await expect(page.getByText(/coinciden con "Baguette"/)).toBeVisible()
  await page.keyboard.press('ArrowDown')
  await page.keyboard.press('Enter')
  await expect(page.locator('tbody tr').filter({ hasText: /Baguette/ })).toHaveCount(1)
})

test('escribir con el cursor fuera del buscador va al buscador (lector de códigos)', async ({ page }) => {
  await page.locator('body').click({ position: { x: 5, y: 300 } })
  await page.keyboard.type('01')
  await page.keyboard.press('Enter')
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toBeVisible()
})

for (const [tecla, comprobar] of [
  ['F1', 'Nombre/Código de Producto'],
  ['F2', 'Buscar cliente'],
  ['F3', 'Buscar código o producto...'],
  ['F4', 'Ej: Dos Pinos, Coca-Cola, Bimbo...'],
] as const) {
  test(`recargar el navegador en ${tecla} conserva la sesión`, async ({ page }) => {
    await page.keyboard.press(tecla)
    await page.reload()
    await entrarACaja(page)
    await expect(page.getByPlaceholder('Nombre/Código de Producto').or(page.getByPlaceholder(comprobar)).first()).toBeVisible()
  })
}

for (const [nombre, abrir, comprobar] of [
  ['Corte', (page: import('@playwright/test').Page) => page.getByRole('button', { name: /^Corte/ }).first().click(), /Corte de Cajero:/],
  ['Configuración', (page: import('@playwright/test').Page) => page.locator('button[title^="Config"]').click(), /Opciones habilitadas/],
] as const) {
  test(`recargar el navegador en ${nombre} conserva la sesión y el módulo vuelve a abrir`, async ({ page }) => {
    await abrir(page)
    await expect(page.getByText(comprobar).first()).toBeVisible()
    await page.reload()
    await entrarACaja(page)
    await abrir(page)
    await expect(page.getByText(comprobar).first()).toBeVisible()
  })
}
