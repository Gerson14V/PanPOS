import { expect, test, type Page } from '@playwright/test'
import { entrarACaja, php, prepararPagina, reiniciarBase } from './ayudantes'

const config = (clave: string) => php(`echo App\\Models\\ConfiguracionSistema::where("clave","${clave}")->value("valor");`)

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => {
  await prepararPagina(page)
  await entrarACaja(page)
  await page.locator('button[title^="Config"]').click()
})

async function abrirSeccion(page: Page, titulo: string) {
  await page.locator('button', { hasText: titulo }).first().click()
}

test('guardar una sección: Ticket con tildes y comillas', async ({ page }) => {
  await abrirSeccion(page, 'Ticket')
  await page.getByPlaceholder('Pan Fresco Recién Horneado').fill('  Pan "del día" con piña  ')
  await page.getByRole('button', { name: /Guardar Cambios de esta Sección/ }).click()
  await expect(page.getByText(/guardad|actualizad/i).first()).toBeVisible()
  expect(config('encabezado_ticket')).toBe('Pan "del día" con piña')
})

test('rutas de Windows: C:\\Users\\Public se acepta; la carpeta pública de PanPOS no', async ({ page }) => {
  await abrirSeccion(page, 'Respaldo Automático')
  const usb = page.getByPlaceholder(/E:\\Respaldos_PanPOS/)
  await usb.fill('C:\\Users\\Public\\Respaldos')
  await page.getByRole('button', { name: /Guardar Cambios de esta Sección/ }).click()
  await expect(page.getByText(/guardad|actualizad/i).first()).toBeVisible()
  expect(config('ruta_respaldo_usb')).toBe('C:\\Users\\Public\\Respaldos')
  const publica = php('echo public_path("respaldos");')
  await usb.fill(publica)
  await page.getByRole('button', { name: /Guardar Cambios de esta Sección/ }).click()
  await expect(page.getByText(/no pueden apuntar dentro del directorio público/)).toBeVisible()
  expect(config('ruta_respaldo_usb')).toBe('C:\\Users\\Public\\Respaldos')
  await usb.fill('')
  await page.getByRole('button', { name: /Guardar Cambios de esta Sección/ }).click()
})

test('respaldo manual con el botón', async ({ page }) => {
  await abrirSeccion(page, 'Base de Datos')
  const boton = page.getByRole('button', { name: /Ejecutar Respaldo Inmediato Ahora|Compactar \(VACUUM\)/ }).first()
  await boton.click()
  await expect(page.getByText(/panpos_manual_/).first()).toBeVisible()
  expect(Number(php('echo count(glob(base_path("../frontend/e2e/.tmp/respaldos/panpos_manual_*.sqlite")));'))).toBeGreaterThan(0)
})

test('usuarios: crear, repetido sin distinguir mayúsculas, editar y no desactivarse a sí mismo', async ({ page }) => {
  await abrirSeccion(page, 'Cajeros')
  await page.getByPlaceholder('Nombre completo').fill('Luis Peña')
  await page.getByPlaceholder('Usuario login').fill('luis')
  await page.getByPlaceholder('Contraseña').fill('clave1234')
  await page.getByPlaceholder('Contraseña').press('Enter')
  await expect(page.getByText('Luis Peña').first()).toBeVisible()
  await page.getByPlaceholder('Nombre completo').fill('Otro Luis')
  await page.getByPlaceholder('Usuario login').fill('LUIS')
  await page.getByPlaceholder('Contraseña').fill('clave1234')
  await page.getByPlaceholder('Contraseña').press('Enter')
  await expect(page.getByText(/Ya existe un registro con ese usuario|ya ha sido registrado/).first()).toBeVisible()
  expect(php('echo App\\Models\\Usuario::whereRaw("LOWER(username)=?",["luis"])->count();')).toBe('1')
  // Editar el nombre
  const fila = page.locator('tr', { hasText: 'Luis Peña' })
  await fila.getByRole('button', { name: 'Editar' }).click()
  const modal = page.locator('.modal.d-block').filter({ hasText: 'Editar Usuario' })
  await modal.locator('label', { hasText: 'Nombre Completo' }).locator('..').locator('input').fill('Luis Peña Núñez')
  await modal.getByRole('button', { name: 'Guardar Cambios' }).click()
  await expect(modal).toBeHidden()
  expect(php('echo App\\Models\\Usuario::where("username","luis")->value("nombre");')).toBe('Luis Peña Núñez')
  // No puede eliminarse a sí mismo
  await expect(page.locator('tr', { hasText: 'admin' }).first().getByRole('button', { name: 'Eliminar' })).toBeDisabled()
})

test('cajero: la API rechaza guardar configuración aunque se llame directo', async ({ page, request }) => {
  const r = await request.post('http://127.0.0.1:8020/api/auth/login', { data: { username: 'cajera', password: 'cajera123' }, headers: { Accept: 'application/json' } })
  const token = (await r.json()).token
  const put = await request.put('http://127.0.0.1:8020/api/configuracion', { data: { configuraciones: { nombre_negocio: 'X' } }, headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })
  expect(put.status()).toBe(403)
  await expect(page.locator('body')).toBeVisible()
})

test('cada sección de Configuración se abre sin errores', async ({ page }) => {
  const errores: string[] = []
  page.on('pageerror', (e) => errores.push(e.message))
  const titulos = ['Opciones habilitadas', 'Cajeros', 'Base de Datos', 'Facturación Electrónica', 'Modificar Folios',
    'Datos y Logotipo del Negocio', 'Ticket', 'Formas de Pago', 'Impuestos (IVA)', 'Corte de Caja', 'Símbolo de Moneda',
    'Unidades de Medida', 'Impresora de Tickets', 'Lector de Códigos', 'Cajón de Dinero', 'Respaldo Automático', 'Productos: importar / exportar']
  for (const titulo of titulos) {
    await abrirSeccion(page, titulo)
    await expect(page.getByText(/Se detectó un error en pantalla/)).toHaveCount(0)
    await page.getByRole('button', { name: /Mostrar todas las opciones/ }).click()
  }
  expect(errores).toEqual([])
})

test('impresión térmica activa: la venta imprime su tiquete al cobrar', async ({ page }) => {
  await abrirSeccion(page, 'Impresora de Tickets')
  const activar = page.locator('input[type=checkbox]').first()
  if (!(await activar.isChecked())) await activar.check()
  await page.getByRole('button', { name: /Guardar Cambios de esta Sección/ }).click()
  await expect(page.getByText(/guardad|actualizad/i).first()).toBeVisible()
  expect(config('impresion_escpos_activa')).toBe('1')
  await page.keyboard.press('F1')
  const buscador = page.getByPlaceholder('Nombre/Código de Producto')
  await buscador.click()
  await buscador.pressSequentially('01')
  await buscador.press('Enter')
  await page.keyboard.press('F12')
  const cobro = page.locator('.modal.d-block').filter({ hasText: 'Confirmar Cobro' })
  await cobro.locator('input[type=number]').first().fill('500')
  await cobro.locator('input[type=number]').first().press('Enter')
  await expect(cobro).toBeHidden()
  await expect.poll(async () => (await page.evaluate(() => (window as unknown as { __impresos: string[] }).__impresos)).join('')).toMatch(/Baguette Tradicional/)
})
