import { expect, test, type Page } from '@playwright/test'
import { dialogos, entrarACaja, escanear, monto, php, prepararPagina, reiniciarBase } from './ayudantes'

const saldoJose = () => Number(php('echo App\\Models\\Cliente::where("nombre","José Núñez")->value("saldo_deudor");'))

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
})

async function cobrarTarjeta(page: Page) {
  await page.keyboard.press('F12')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await modal.getByRole('button', { name: 'Tarjeta' }).click()
  await modal.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
  await expect(modal).toBeHidden()
}

async function anularUltimaVenta(page: Page) {
  await page.getByRole('button', { name: 'Ventas del Día' }).click()
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Ventas del Día' })
  await modal.getByRole('button', { name: 'Eliminar' }).first().click()
  return modal
}

test('ticket en espera: guardar, recuperar con F6 y cobrar', async ({ page }) => {
  await escanear(page, '01')
  await page.getByRole('button', { name: 'En Espera' }).click()
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toHaveCount(0)
  await page.keyboard.press('F6')
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Tickets en Espera' })
  await modal.getByText(/Ticket #\d+/).first().click()
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toBeVisible()
  await cobrarTarjeta(page)
  expect(php('echo App\\Models\\Venta::where("estado","en_espera")->count();')).toBe('0')
})

test('ticket en espera recuperado usa el precio vigente', async ({ page }) => {
  await escanear(page, '01')
  await page.getByRole('button', { name: 'En Espera' }).click()
  php('App\\Models\\Producto::where("codigo_barras","01")->update(["precio_venta"=>650]);')
  await page.reload()
  await entrarACaja(page)
  await page.keyboard.press('F6')
  await page.locator('.modal.d-block').getByText(/Ticket #\d+/).first().click()
  await expect(page.locator('text=TOTAL A COBRAR').locator('..')).toContainText(monto(650))
  await cobrarTarjeta(page)
  expect(Number(php('echo App\\Models\\Venta::latest("id")->value("total");'))).toBe(650)
})

test('ticket en espera con producto eliminado: se omite y avisa', async ({ page }) => {
  await escanear(page, '7441001')
  await escanear(page, '01')
  await page.getByRole('button', { name: 'En Espera' }).click()
  php('$p=App\\Models\\Producto::where("codigo_barras","7441001")->first(); app(App\\Http\\Controllers\\Api\\ProductoController::class)->destroy($p);')
  await page.reload()
  await entrarACaja(page)
  await page.keyboard.press('F6')
  await page.locator('.modal.d-block').getByText(/Ticket #\d+/).first().click()
  await expect(page.getByText(/Omitidos: Coca Cola 600ml \(eliminado\)/)).toBeVisible()
  await expect(page.locator('td', { hasText: 'Baguette Tradicional' })).toBeVisible()
  await expect(page.locator('td', { hasText: 'Coca Cola' })).toHaveCount(0)
  await page.getByRole('button', { name: 'Vaciar Ticket' }).click()
})

test('anular una venta devuelve las existencias', async ({ page }) => {
  php('App\\Models\\Producto::create(["departamento_id"=>App\\Models\\Departamento::first()->id,"codigo_barras"=>"5550001","nombre"=>"Leche 1L","precio_compra"=>500,"precio_venta"=>900,"controlar_stock"=>true,"stock_actual"=>10,"stock_minimo"=>0]);')
  await page.reload()
  await entrarACaja(page)
  await escanear(page, '3*5550001')
  await cobrarTarjeta(page)
  const stockLeche = () => Number(php('echo App\\Models\\Producto::where("codigo_barras","5550001")->value("stock_actual");'))
  expect(stockLeche()).toBe(7)
  await anularUltimaVenta(page)
  await expect(page.getByText(/eliminado\/anulado y existencias restauradas/)).toBeVisible()
  expect(stockLeche()).toBe(10)
  expect((await dialogos(page)).some((d) => d.startsWith('prompt:'))).toBe(true)
})

test('anular un fiado sin abonos baja la deuda; con abonos que lo cubren, se impide', async ({ page }) => {
  const fiar = async () => {
    await escanear(page, '01')
    await page.keyboard.press('F12')
    const modal = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
    await modal.getByRole('button', { name: 'Crédito' }).click()
    await modal.locator('select').selectOption({ index: 1 })
    await modal.getByRole('button', { name: 'Confirmar y Registrar Venta' }).click()
    await expect(modal).toBeHidden()
  }
  const precio = Number(php('echo App\\Models\\Producto::where("codigo_barras","01")->value("precio_venta");'))
  const inicial = saldoJose()
  await fiar()
  expect(saldoJose()).toBe(inicial + precio)
  const modal = await anularUltimaVenta(page)
  await expect(page.getByText(/eliminado\/anulado/)).toBeVisible()
  expect(saldoJose()).toBe(inicial)
  await modal.getByRole('button', { name: 'Cerrar' }).click()

  await fiar()
  php('$c=App\\Models\\Cliente::where("nombre","José Núñez")->first(); app(App\\Services\\TurnoCajaService::class)->registrarMovimientoCaja(["turno_id"=>App\\Models\\TurnoCaja::where("estado","abierto")->value("id"),"usuario_id"=>1,"cliente_id"=>$c->id,"tipo"=>"abono_cliente","metodo_pago"=>"sinpe","monto"=>'+(inicial + precio)+',"concepto"=>"Abono"]);')
  await anularUltimaVenta(page)
  await expect(page.getByText(/ya realizó abonos sobre esta deuda/)).toBeVisible()
  expect(php('echo App\\Models\\Venta::latest("id")->value("estado");')).toBe('completada')
})

test('recuperar un ticket en espera con una venta en curso pregunta antes de descartarla', async ({ page }) => {
  await escanear(page, '01')
  await page.getByRole('button', { name: 'En Espera' }).click()
  await escanear(page, '02')
  await page.keyboard.press('F6')
  await page.locator('.modal.d-block').getByText(/Ticket #\d+/).first().click()
  expect((await dialogos(page)).some((d) => /La venta actual \(1 artículos\) se descartará/.test(d))).toBe(true)
  await page.getByRole('button', { name: 'Vaciar Ticket' }).click()
})
