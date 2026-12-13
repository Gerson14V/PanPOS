import { expect, test, type Page } from '@playwright/test'
import { entrarACaja, escanear, php, prepararPagina, reiniciarBase } from './ayudantes'

const saldo = (nombre: string) => Number(php(`echo App\\Models\\Cliente::where("nombre","${nombre}")->value("saldo_deudor");`))

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
  await page.keyboard.press('F2')
  await expect(page.getByText(/F2 — Clientes/)).toBeVisible()
})

async function seleccionar(page: Page, nombre: string) {
  await page.getByPlaceholder(/Buscar cliente/).fill(nombre)
  await page.locator('.list-group-item, tr, button', { hasText: nombre }).first().click()
}

async function operacion(page: Page, boton: string, montoTexto: string, metodo?: string) {
  await page.getByRole('button', { name: boton }).click()
  const modal = page.locator('.modal.d-block')
  await modal.locator('input[type=number]').fill(montoTexto)
  if (metodo) await modal.locator('select').selectOption(metodo)
  await modal.getByRole('button', { name: 'Confirmar Operación' }).click()
  return modal
}

test('crear cliente con tildes, ñ, comillas y espacios alrededor', async ({ page }) => {
  await page.getByRole('button', { name: '+ Nuevo Cliente' }).click()
  const modal = page.locator('.modal.d-block')
  await modal.locator('input').first().fill('  María "La Ñata" Peña  ')
  await modal.getByRole('button', { name: 'Guardar Cliente' }).click()
  await expect(modal).toBeHidden()
  expect(php('echo App\\Models\\Cliente::latest("id")->value("nombre");')).toBe('María "La Ñata" Peña')
})

test('préstamo de efectivo, abono por efectivo, SINPE y tarjeta', async ({ page }) => {
  await seleccionar(page, 'José Núñez')
  let modal = await operacion(page, 'Prestar Efectivo de Caja', '3000')
  await expect(modal).toBeHidden()
  expect(saldo('José Núñez')).toBe(3000)
  for (const [m, resto] of [['efectivo', 2000], ['sinpe', 1500], ['tarjeta', 0]] as const) {
    modal = await operacion(page, 'Abonar a Deuda', m === 'efectivo' ? '1000' : m === 'sinpe' ? '500' : '1500', m)
    await expect(modal).toBeHidden()
    expect(saldo('José Núñez')).toBe(resto)
  }
  const metodos = JSON.parse(php('echo App\\Models\\MovimientoCaja::where("tipo","abono_cliente")->orderBy("id")->pluck("metodo_pago");'))
  expect(metodos).toEqual(['efectivo', 'sinpe', 'tarjeta'])
})

test('sin deuda no se puede abonar; abono mayor a la deuda se rechaza dentro de la ventana', async ({ page }) => {
  await seleccionar(page, 'José Núñez')
  expect(saldo('José Núñez')).toBe(0)
  await expect(page.getByRole('button', { name: 'Abonar a Deuda' })).toBeDisabled()
  await operacion(page, 'Prestar Efectivo de Caja', '500')
  await expect(page.locator('.modal.d-block')).toBeHidden()
  const modal = await operacion(page, 'Abonar a Deuda', '600')
  await expect(modal.getByText(/No se puede abonar más plata de la que se debe/).first()).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(modal).toBeHidden()
  expect(saldo('José Núñez')).toBe(500)
})

test('no se puede eliminar un cliente con deuda', async ({ page }) => {
  await page.keyboard.press('F1')
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.getByRole('button', { name: 'Crédito' }).click()
  await cobro.locator('select').selectOption({ index: 1 })
  await cobro.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(cobro).toBeHidden()
  await page.keyboard.press('F2')
  // La lista principal muestra la deuda al momento (decisión del 28-nov)
  await expect(page.locator('body')).toContainText('José Núñez')
  await page.locator('tr, .list-group-item', { hasText: 'José Núñez' }).first().getByRole('button', { name: /Eliminar/ }).click()
  await expect(page.getByText(/tiene una deuda pendiente/)).toBeVisible()
  expect(php('echo App\\Models\\Cliente::where("nombre","José Núñez")->value("activo");')).toBe('1')
})
