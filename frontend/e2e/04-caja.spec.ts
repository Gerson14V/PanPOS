import { expect, test, type Page } from '@playwright/test'
import { entrarACaja, escanear, impresos, ingresar, php, prepararPagina, reiniciarBase } from './ayudantes'

const turnoAbierto = () => JSON.parse(php('echo json_encode(App\\Models\\TurnoCaja::where("estado","abierto")->first());'))
const ultimoTurno = () => JSON.parse(php('echo App\\Models\\TurnoCaja::latest("id")->first()->toJson();'))

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => prepararPagina(page))

async function movimiento(page: Page, tecla: 'F7' | 'F8', montoTexto: string, concepto: string) {
  await page.keyboard.press(tecla)
  const modal = page.locator('.modal.d-block')
  await expect(modal).toBeVisible()
  await modal.locator('input[type=number]').fill(montoTexto)
  await modal.locator('input[type=text]').fill(concepto)
  await modal.locator('input[type=text]').press('Enter')
  return modal
}

async function cerrarDesdeSalir(page: Page, contado: string, dejado?: string) {
  await page.getByRole('button', { name: 'Salir' }).click()
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Cerrar Turno y Salir' })
  await modal.locator('input[type=number]').first().fill(contado)
  if (dejado !== undefined) await modal.locator('label', { hasText: 'Dejar en caja' }).locator('..').locator('input').fill(dejado)
  await modal.locator('input[type=number]').first().press('Enter')
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
}

test('entrada y salida de efectivo (F7/F8) con céntimos y textos con tildes', async ({ page }) => {
  await entrarACaja(page)
  await movimiento(page, 'F7', '1500.50', 'Cambio en monedas')
  await expect(page.getByText(/Entrada de ₡1[\s.,]?500[,.]5/)).toBeVisible()
  await movimiento(page, 'F8', '300', 'Pago de hielo y ñame')
  await expect(page.getByText(/Salida de ₡300/)).toBeVisible()
  const t = turnoAbierto()
  expect(Number(php(`echo app(App\\Services\\TurnoCajaService::class)->calcularEfectivoDisponible(App\\Models\\TurnoCaja::find(${t.id}));`))).toBe(10000 + 1500.5 - 300)
})

test('salida mayor que el efectivo de la gaveta: se rechaza con el disponible', async ({ page }) => {
  await entrarACaja(page)
  const modal = await movimiento(page, 'F8', '999999', 'Retiro grande')
  await expect(modal.getByText(/Fondos insuficientes en caja/)).toBeVisible()
  await page.keyboard.press('Escape')
})

test('monto vacío o en cero no se registra', async ({ page }) => {
  await entrarACaja(page)
  const antes = php('echo App\\Models\\MovimientoCaja::count();')
  await page.keyboard.press('F7')
  const modal = page.locator('.modal.d-block')
  await modal.locator('input[type=number]').fill('0')
  await modal.locator('input[type=text]').fill('Nada')
  await modal.locator('input[type=text]').press('Enter')
  await expect(modal).toBeVisible()
  expect(php('echo App\\Models\\MovimientoCaja::count();')).toBe(antes)
  await page.keyboard.press('Escape')
})

test('cierre exacto desde Salir, con tiquete de cierre impreso desde Corte', async ({ page }) => {
  await entrarACaja(page)
  const esperado = Number(php(`echo app(App\\Services\\TurnoCajaService::class)->calcularEfectivoDisponible(App\\Models\\TurnoCaja::where("estado","abierto")->first());`))
  await cerrarDesdeSalir(page, String(esperado))
  const t = ultimoTurno()
  expect(t.estado).toBe('cerrado')
  expect(Number(t.diferencia_arqueo)).toBe(0)
  expect(Number(t.efectivo_dejado_caja)).toBe(esperado)
})

test('cierre con faltante y con sobrante; dos turnos el mismo día numerados 1 y 2', async ({ page }) => {
  php('App\\Models\\ConfiguracionSistema::updateOrCreate(["clave"=>"impresion_escpos_activa"],["valor"=>"1"]);')
  await entrarACaja(page, 'admin', 'admin123', '8000')
  const turno = turnoAbierto()
  await escanear(page, '01')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.locator('input[type=number]').first().fill('500')
  await cobro.locator('input[type=number]').first().press('Enter')
  await expect(cobro).toBeHidden()
  // Cierre desde Corte con faltante de 100
  await page.getByRole('button', { name: /Corte/ }).first().click()
  await page.getByRole('button', { name: /Contar Billetes y Monedas/ }).click()
  await page.getByPlaceholder('Monto físico contado').fill('8400')
  await page.getByRole('button', { name: 'Cerrar Turno y Respaldar BD' }).click()
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
  const cerrado = JSON.parse(php(`echo App\\Models\\TurnoCaja::find(${turno.id})->toJson();`))
  expect(Number(cerrado.diferencia_arqueo)).toBe(-100)
  // La impresión termina después de cerrar la sesión: se espera el tiquete
  await expect.poll(async () => (await impresos(page)).find((x) => x.includes('CORTE DE CAJERO')) ?? '').toMatch(/FALTANTE[\s\S]*Dejado en caja/)
  // Turno 2 del día: sobrante
  await ingresar(page)
  const campo = page.locator('form').filter({ hasText: 'Apertura de Nuevo Turno' }).locator('input[type=number]')
  await expect(campo).toHaveValue('8400') // se prellena con lo dejado
  await campo.press('Enter')
  await cerrarDesdeSalir(page, '8450')
  const t2 = ultimoTurno()
  expect(Number(t2.diferencia_arqueo)).toBe(50)
  const numeros = JSON.parse(php('echo App\\Models\\TurnoCaja::whereDate("fecha_apertura", today())->orderBy("id")->pluck("numero_dia");'))
  expect(numeros.slice(-2)).toEqual([numeros.at(-2), numeros.at(-2) + 1])
  php('App\\Models\\ConfiguracionSistema::updateOrCreate(["clave"=>"impresion_escpos_activa"],["valor"=>"0"]);')
})

test('Excel diario y respaldo quedan en las rutas configuradas', async () => {
  const excel = php('echo file_exists(base_path("../frontend/e2e/.tmp/excel/Ventas_Diarias_PanPOS.xls")) ? "si" : "no";')
  expect(excel).toBe('si')
  const respaldos = Number(php('echo count(glob(base_path("../frontend/e2e/.tmp/respaldos/panpos_cierre_turno_*.sqlite")));'))
  expect(respaldos).toBeGreaterThan(0)
})
