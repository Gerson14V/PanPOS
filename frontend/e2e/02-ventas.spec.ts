import { expect, test, type Page } from '@playwright/test'
import { entrarACaja, escanear, monto, php, prepararPagina, reiniciarBase } from './ayudantes'

const total = (page: Page) => page.locator('text=TOTAL A COBRAR').locator('..')
const ultimaVenta = () => JSON.parse(php('echo App\\Models\\Venta::with("pagos")->latest("id")->first()->toJson();'))
const cuentaVentas = () => Number(php('echo App\\Models\\Venta::count();'))

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
})

async function cobrar(page: Page, metodo: string, ajustar?: () => Promise<void>) {
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await expect(modal).toBeVisible()
  if (metodo !== 'Efectivo') await modal.getByRole('button', { name: metodo }).click()
  if (ajustar) await ajustar()
  await modal.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(modal).toBeHidden()
}

test('lector de códigos: código + Enter inmediato agrega el producto', async ({ page }) => {
  await escanear(page, '7441001')
  await expect(page.locator('td', { hasText: 'Coca Cola 600ml' })).toBeVisible()
  await expect(total(page)).toContainText(monto(1000))
})

test('efectivo con vuelto: paga con ₡5000 una venta de ₡1500', async ({ page }) => {
  const antes = cuentaVentas()
  await escanear(page, '01')
  await escanear(page, '01')
  await escanear(page, '01') // 3 baguettes de 500
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  // El cajero escribe con cuánto paga y presiona Enter
  await modal.locator('input[type=number]').first().fill('5000')
  await expect(modal).toContainText(monto(3500))
  await modal.locator('input[type=number]').first().press('Enter')
  await expect(modal).toBeHidden()
  expect(cuentaVentas()).toBe(antes + 1)
  const v = ultimaVenta()
  expect(Number(v.total)).toBe(1500)
  expect(v.pagos[0].metodo_pago).toBe('efectivo')
  expect(Number(v.pagos[0].vuelto_entregado)).toBe(3500)
})

test('efectivo sin vuelto (Pago Exacto)', async ({ page }) => {
  await escanear(page, '01')
  await cobrar(page, 'Efectivo', async () => {
    await page.locator('.modal.d-block').getByRole('button', { name: 'Pago Exacto' }).click()
  })
  expect(Number(ultimaVenta().pagos[0].vuelto_entregado)).toBe(0)
})

for (const [boton, metodo] of [['Tarjeta', 'tarjeta'], ['SINPE', 'sinpe']] as const) {
  test(`pago con ${boton}`, async ({ page }) => {
    await escanear(page, '01')
    await cobrar(page, boton)
    const v = ultimaVenta()
    expect(v.pagos).toHaveLength(1)
    expect(v.pagos[0].metodo_pago).toBe(metodo)
  })
}

test('pago mixto que cuadra y que no cuadra', async ({ page }) => {
  await escanear(page, '7441001') // 1000
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await modal.getByRole('button', { name: 'Mixto' }).click()
  const campo = (etiqueta: string) => modal.locator('div.col-6', { hasText: etiqueta }).locator('input')
  await campo('Efectivo').fill('300')
  await campo('SINPE').fill('300')
  await expect(modal.getByText(/debe coincidir con el total/)).toBeVisible()
  await expect(modal.getByRole('button', { name: 'Confirmar y Registrar Venta' })).toBeDisabled()
  await campo('Tarjeta').fill('400')
  await modal.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(modal).toBeHidden()
  const metodos = ultimaVenta().pagos.map((p: { metodo_pago: string }) => p.metodo_pago).sort()
  expect(metodos).toEqual(['efectivo', 'sinpe', 'tarjeta'])
})

test('fiado: exige cliente, avisa límite de crédito y suma la deuda', async ({ page }) => {
  php('App\\Models\\ConfiguracionSistema::updateOrCreate(["clave"=>"limite_credito_default"],["valor"=>"400"]);')
  await page.reload()
  await entrarACaja(page)
  await escanear(page, '01') // 500
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await modal.getByRole('button', { name: 'Crédito' }).click()
  await expect(modal.getByText('Debe seleccionar un cliente')).toBeVisible()
  await expect(modal.getByRole('button', { name: 'Confirmar y Registrar Venta' })).toBeDisabled()
  await modal.locator('select').selectOption({ label: /José Núñez/ as unknown as string })
    .catch(async () => modal.locator('select').selectOption({ index: 1 }))
  await expect(modal.getByText(/más que el\s+límite sugerido/)).toBeVisible()
  await modal.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(modal).toBeHidden()
  expect(Number(php('echo App\\Models\\Cliente::where("nombre","José Núñez")->value("saldo_deudor");'))).toBe(500)
})

test('producto sin control de existencias (pan propio) se vende sin límite', async ({ page }) => {
  await escanear(page, '50*01')
  await expect(total(page)).toContainText(monto(25000))
  await cobrar(page, 'Tarjeta')
  expect(Number(ultimaVenta().total)).toBe(25000)
})

test('existencias insuficientes: no deja vender más de lo disponible', async ({ page }) => {
  const stock = Number(php('echo App\\Models\\Producto::where("codigo_barras","7441001")->value("stock_actual");'))
  await escanear(page, `${stock + 1}*7441001`)
  await expect(page.getByText(`Solo hay ${stock} unidad(es) disponible(s)`)).toBeVisible()
  await expect(page.locator('td', { hasText: 'Coca Cola 600ml' })).toHaveCount(0)
})

test('artículo común: descripción con tildes y precio con céntimos', async ({ page }) => {
  await page.getByRole('button', { name: '+ Artículo Común' }).click()
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Artículo Común' })
  await modal.locator('input').first().fill('Queque de piña "especial"')
  await modal.locator('input[type=number]').first().fill('1250.50')
  await modal.locator('input[type=number]').first().press('Enter')
  await expect(page.locator('td', { hasText: 'Queque de piña "especial"' })).toBeVisible()
  await cobrar(page, 'Tarjeta')
  const v = JSON.parse(php('echo App\\Models\\Venta::with("detalles")->latest("id")->first()->toJson();'))
  expect(v.detalles[0].descripcion_producto).toBe('Queque de piña "especial"')
  expect(Number(v.total)).toBe(1250.5)
})

test('botón rápido de panadería agrega un producto por clic', async ({ page }) => {
  await page.locator('button', { hasText: 'Baguette Tradicional' }).first().click()
  await expect(total(page)).toContainText(monto(500))
})

test('doble Enter en el cobro no registra la venta dos veces', async ({ page }) => {
  const antes = cuentaVentas()
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  const pagaCon = modal.locator('input[type=number]').first()
  await pagaCon.fill('500')
  await pagaCon.press('Enter')
  await pagaCon.press('Enter').catch(() => {}) // el segundo Enter llega con el cobro en curso
  await expect(modal).toBeHidden()
  await page.waitForTimeout(500)
  expect(cuentaVentas()).toBe(antes + 1)
})

test('código inexistente avisa y no agrega nada', async ({ page }) => {
  await escanear(page, '999999999')
  await expect(page.getByText(/No se encontr|no existe|Sin resultados/i).first()).toBeVisible()
  await expect(total(page)).toContainText(monto(0))
})

test('el carrito sobrevive a recargar la página', async ({ page }) => {
  await escanear(page, '01')
  await page.reload()
  await entrarACaja(page)
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toBeVisible()
  await page.getByRole('button', { name: 'Vaciar Ticket' }).click()
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toHaveCount(0)
})
