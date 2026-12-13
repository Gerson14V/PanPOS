import { expect, test } from '@playwright/test'
import { ingresar, ingresarConTurno, php, prepararPagina, reiniciarBase } from './ayudantes'

test.beforeAll(() => reiniciarBase())
test.beforeEach(async ({ page }) => prepararPagina(page))

test('contraseña incorrecta: mensaje claro y no entra', async ({ page }) => {
  await ingresar(page, 'admin', 'equivocada')
  await expect(page.getByText(/La contraseña de "admin" no es correcta/)).toBeVisible()
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
})

test('usuario inexistente: mensaje claro', async ({ page }) => {
  await ingresar(page, 'nadie', 'x')
  await expect(page.getByText(/No existe el usuario "nadie"/)).toBeVisible()
})

test('usuario con espacios y mayúsculas entra', async ({ page }) => {
  await ingresar(page, '  ADMIN ', 'admin123')
  await expect(page.getByText('Apertura de Nuevo Turno')).toBeVisible()
})

test('cajero: no ve Configuración ni ganancias, y la API le niega rutas de administrador', async ({ page, request }) => {
  await ingresarConTurno(page, '5000', 'cajera', 'cajera123')
  await expect(page.locator('button[title^="Config"]')).toHaveCount(0)
  const token = await page.evaluate(() => localStorage.getItem('panpos_auth_token'))
  const r = await request.get('http://127.0.0.1:8020/api/usuarios', { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })
  expect(r.status()).toBe(403)
})

test('recargar la página con el turno en curso pregunta si continuar', async ({ page }) => {
  await ingresar(page, 'cajera', 'cajera123') // turno abierto por la prueba anterior
  await expect(page.getByRole('button', { name: 'Sí, continuar' })).toBeVisible()
  await page.getByRole('button', { name: 'Sí, continuar' }).click()
  await page.reload()
  await expect(page.getByRole('button', { name: 'Sí, continuar' })).toBeVisible()
  await page.getByRole('button', { name: 'Sí, continuar' }).click()
  await expect(page.getByPlaceholder('Nombre/Código de Producto')).toBeVisible()
})

test('sesión vencida (token borrado en el servidor): vuelve a la pantalla de ingreso', async ({ page }) => {
  await ingresar(page, 'cajera', 'cajera123')
  await page.getByRole('button', { name: 'Sí, continuar' }).click()
  php('DB::table("personal_access_tokens")->delete();')
  await page.reload()
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
})

test('ingresar con otro usuario revoca la sesión anterior del mismo usuario', async ({ page, browser }) => {
  await ingresar(page, 'cajera', 'cajera123')
  await page.getByRole('button', { name: 'Sí, continuar' }).click()
  const otra = await browser.newPage()
  await prepararPagina(otra)
  await ingresar(otra, 'cajera', 'cajera123')
  await expect(otra.getByRole('button', { name: 'Sí, continuar' })).toBeVisible()
  // La primera ventana pierde su sesión al hacer cualquier operación
  await page.reload()
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
  await otra.close()
})

test('si falla la carga de productos al ingresar, no entra con la caja vacía', async ({ page }) => {
  await page.route('**/api/productos?solo_activos=1', (ruta) => ruta.abort('connectionreset'))
  await ingresar(page, 'admin', 'admin123')
  await expect(page.getByText(/No se pudieron cargar los datos de la caja desde el servidor/)).toBeVisible()
  await expect(page.getByPlaceholder('Usuario')).toBeVisible()
  await page.unroute('**/api/productos?solo_activos=1')
})
