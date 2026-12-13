# Informe de la verificación funcional completa de PanPOS

Fecha: 12 de diciembre de 2026. Rama: `verificacion/funcional-completa` (sin unir a `main`).
Versión resultante: **1.2.3** (etiqueta local `v1.2.3`). Base: `main` en `v1.2.2`.

El inventario de funciones, las situaciones probadas y qué prueba cubre cada una están en
[PRUEBAS_FUNCIONALES.md](PRUEBAS_FUNCIONALES.md).

## 1. Totales

| | Antes | Después |
|---|---|---|
| Pruebas del backend (`php artisan test`) | 110 | **131** (1 062 comprobaciones) |
| Pruebas de punta a punta (Playwright) | 0 | **70** |
| `npm run lint` | sin errores | sin errores |
| `npm run build` | correcto | correcto, sin advertencias nuevas |
| Situaciones del catálogo | — | **106**: 101 con prueba automática, 5 solo manuales o que no existen en PanPOS |
| Errores encontrados | — | **2** |
| Errores corregidos | — | **2** |

La suite completa (backend con la prueba de actualización, punta a punta, Pint, lint y build) pasó **dos
veces seguidas** sin fallos al cierre.

Las pruebas que ya existían no se modificaron. No se tocaron migraciones, estructura de la base, rutas,
formato del Excel diario, puerto, instalador, lanzador ni actualizador: `git diff main -- windows
backend/database empaquetar_*.sh scripts` solo muestra el número de versión en `windows/PanPOS_Setup.iss`.

## 2. Errores corregidos

| # | Qué pasaba | Cómo se corrigió | Prueba | Commit |
|---|---|---|---|---|
| 1 | Crear o editar un usuario enviando el nombre de usuario como lista respondía **error 500** («Array to string conversion»), en vez de un mensaje de validación. Lo causaba la regla de usuarios únicos sin distinguir mayúsculas que se agregó en la 1.2.0 (commit `c7d3f1d`). Solo se llega llamando a la API directo. | La regla compara solo si el valor es texto; la regla `string` ya rechaza lo demás. | `VerificacionFuncionalTest::test_usuario_enviado_como_lista_responde_422_y_no_500` y `RutasPermisosValidacionTest` (datos raros en las 50 rutas) | `0225251` |
| 2 | Desactivar un proveedor con productos activos con `PUT /api/departamentos/{id}` (`activo: false`) se aceptaba, aunque eliminarlo lo prohíbe: sus productos seguían a la venta con el proveedor oculto de las listas. La pantalla no usa ese camino. | `update` aplica la misma regla que `destroy`. Renombrar sigue igual. | `VerificacionFuncionalTest::test_desactivar_un_proveedor_con_productos_activos_por_put_se_rechaza_como_al_eliminarlo` | `3278325` |

Cada prueba falló antes de su corrección y pasa después; tras cada corrección se corrió toda la suite.

## 3. Qué se agregó para probar

- **Backend** (`backend/tests/Feature/`):
  - `RutasPermisosValidacionTest`: las 50 rutas sin sesión, como cajero y como administrador, y con datos de forma inesperada (listas, listas anidadas, textos de 5 000 letras, negativos), sin ningún error 500.
  - `ActualizacionDatosTest`: base SQLite en archivo con el esquema de la versión instalada y 4 meses de datos (más de 3 000 ventas, fiados, abonos, préstamos, anulaciones y tickets en espera descartados). Aplica las migraciones nuevas, compara la huella de todas las tablas, los reportes, los cortes y el Excel, y luego abre, vende, anula y cierra. Incluye un respaldo real de la base migrada.
  - `VerificacionFuncionalTest`: los 2 errores y casos sin cobertura (usuario desactivado, límite de ingresos, Excel bloqueado, consultas, existencias por la API, préstamo mayor que la gaveta, abono repetido, anulaciones rechazadas).
- **Punta a punta** (`frontend/e2e/`, Playwright solo como dependencia de desarrollo): la app compilada en Chromium contra el backend real en el puerto 8020, con una base SQLite de prueba que se recrea en cada corrida. Recorre sesión, ventas, espera, anulaciones, caja, clientes, productos, proveedores, corte, configuración, teclado, recargas y errores de red.

## 4. Documentos actualizados

- `README.md`: cómo correr las pruebas, incluidas las de Playwright.
- `CLAUDE.md`: comandos y número de pruebas, archivos que escriben las pruebas.
- `docs/arquitectura/02-tecnologias.md` (Playwright), `03-estructura.md` (e2e y pruebas nuevas), `05-backend.md` y `08-reglas-de-negocio.md` (regla de desactivar proveedores), `11-pruebas.md` (pruebas nuevas y sección 11.5 de punta a punta), `12-glosario-y-limites.md` (límite 22).
- `docs/PRUEBAS_FUNCIONALES.md` (nuevo) y este informe.

## 5. Mejoras vistas y no hechas (no son errores confirmados o cambiarían el comportamiento)

1. **Renombrar un proveedor con el nombre de uno eliminado** responde «ya ha sido registrado», aunque el eliminado no se ve. Crear uno con ese nombre sí lo reactiva.
2. **Proveedores que solo cambian en mayúsculas o tildes** («panadería propia» y «Panadería Propia») se pueden crear duplicados en la pantalla, mientras la importación por CSV los trata como el mismo.
3. **Por la API** se puede crear o editar un producto con un proveedor desactivado y ajustar existencias de un producto eliminado. La pantalla no lo permite.
4. **`ruta_excel_maestro` no se edita en pantalla.** Si se configura en la base con una carpeta que no existe, el Excel se escribe como un archivo sin extensión con el nombre de esa carpeta.
5. **El texto de ayuda de la ruta USB** en Configuración menciona una carpeta del equipo de desarrollo (`/media/…/USB`).
6. **En el cobro, Enter con el foco en un botón de billete** vuelve a pulsar ese botón (comportamiento normal del navegador). El flujo con teclado es escribir el monto en «Paga con» y presionar Enter.
7. **`GET /api/ventas` sin filtros devuelve todas las ventas** (la pantalla siempre filtra).
8. **`npm audit`** marca 2 avisos en dependencias de desarrollo de ESLint (`cross-spawn` crítico, `minimatch` bajo) que ya estaban en `main`. Las dependencias de producción no tienen avisos. Se pueden actualizar en una versión aparte.
9. **14 claves de configuración se guardan sin efecto** (IVA, folios, facturación electrónica, nombre de impresora, cajón, símbolo de moneda, módulo de inventario).
10. Los límites ya conocidos siguen en `docs/arquitectura/12-glosario-y-limites.md` (por ejemplo, la carpeta USB no se rota y `Detener_PanPOS.bat` puede cerrar todos los PHP del equipo).

## 6. Riesgos

- **Windows no se probó:** las pruebas de punta a punta usan Chromium en Linux, no Edge `--app` en Windows. La impresión silenciosa, la impresora térmica, el cajón, la llave USB real y el Excel abierto de verdad en Excel quedan para la lista de la sección 7.
- **No se probó con la base real de la panadería:** la prueba de actualización usa datos generados con la forma de los reales. Esta versión **no agrega migraciones**: sobre una caja en 1.2.2 solo cambia el código. Sobre una caja en 1.1.9 a 1.2.1 se aplican las 2 migraciones de la 1.2.2, que es justo lo que prueba `ActualizacionDatosTest`.
- **La corrección 2 cambia la respuesta de la API** en un caso: `PUT /api/departamentos/{id}` con `activo: false` y productos activos ahora responde 422. La pantalla no usa ese camino.
- Las pruebas de punta a punta dependen de un Chromium en el equipo de desarrollo (`/snap/bin/chromium` aquí) o de `npx playwright install chromium`.

## 7. Qué probar en Windows antes de actualizar

Con una **copia** de la base real (nunca la de la caja), en otra computadora o con PanPOS detenido.

**Preparar**
1. En la caja, cierre PanPOS con `Detener_PanPOS.bat` y copie `C:\PanPOS\app\database\database.sqlite` (y `-wal`/`-shm` si existen) a una USB. Vuelva a abrir PanPOS en la caja.
2. En el equipo de prueba, instale la misma versión que tiene la caja y reemplace su base por la copia.
3. En Configuración › Respaldo Automático, apunte la ruta local y la USB a carpetas de prueba.
4. Descomprima `PanPOS 1.2.3 Actualizacion.zip` (está en el Escritorio del equipo de desarrollo) y aplique la actualización con `Actualizar_PanPOS.bat`. Confirme que termina sin errores y que la versión dice 1.2.3.
5. Revise que los clientes y sus saldos, los productos, los turnos y las ventas de los últimos días son los mismos que en la caja.

**Uso diario**
6. Ingrese con un cajero y con el administrador; con el cajero, confirme que no aparece Configuración.
7. Abra turno (la apertura debe venir con lo dejado por el último turno) y venda con el lector: efectivo con vuelto, tarjeta, SINPE, mixto y fiado.
8. Ponga un tiquete en espera, recupérelo con F6 y cóbrelo.
9. Anule una venta desde «Ventas del Día» y confirme que vuelve la existencia.
10. Registre F7 y F8, un abono por SINPE y un préstamo.
11. Pruebe F1 a F4 desde el buscador, Esc en cada ventana y recargue la ventana (F5) con el turno abierto: debe preguntar si continuar.

**Lo que solo se ve en Windows**
12. Con la impresión térmica activa, cobre una venta: el tiquete sale por la impresora predeterminada. Con impresión silenciosa, sin ventana de diálogo.
13. Cierre el turno desde Corte con la llave USB conectada: respaldo local y copia en la USB. Repita con la llave desconectada: el cierre funciona y avisa.
14. Abra `Ventas_Diarias_PanPOS.xls` en Excel y, **con el archivo abierto**, cierre otro turno: el turno debe cerrar igual y avisar que no pudo actualizar el Excel. Ciérrelo en Excel, use «Actualizar Excel Diario» y revise colores y sumas.
15. En Configuración › Respaldo Automático, guarde una ruta como `C:\Users\Public\Respaldos`: se acepta. Use «Ejecutar Respaldo Inmediato Ahora».
16. Pruebe el cajón de dinero si la impresora lo abre.

Si todo esto se cumple, haga un respaldo de la base real justo antes e instale el paquete en la caja.
