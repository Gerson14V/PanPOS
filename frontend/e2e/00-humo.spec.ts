import { expect, test } from '@playwright/test'
import { ingresarConTurno, prepararPagina, reiniciarBase } from './ayudantes'

test.beforeAll(() => reiniciarBase())

test('ingresa, abre turno y ve la caja', async ({ page }) => {
  await prepararPagina(page)
  await ingresarConTurno(page, '10000')
  await expect(page.getByRole('button', { name: 'F1 Ventas' })).toBeVisible()
  await expect(page.getByText('Baguette Tradicional')).toBeVisible()
})
