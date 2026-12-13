# 11. Pruebas

## 11.1 Qué hay

| Archivo | Tipo | Pruebas |
|---|---|---|
| `backend/tests/Feature/PanPosCoreTest.php` | Integración HTTP (Laravel + PHPUnit) | 20 |
| `backend/tests/Feature/ExampleTest.php` | Integración | 1: `GET /api/sistema/publico` responde 200. |
| `backend/tests/Unit/ExampleTest.php` | Unitaria de plantilla | 1: `assertTrue(true)`. |
| `backend/tests/Feature/ProductosCsvImportarTest.php`, `ProductosCsvTest.php`, `ProductosCsvTareaTest.php`, `ProductosCsvRespaldoTest.php` | Importar/exportar productos (portadas de CajaPOS) | 48 |
| `backend/tests/Feature/ProductosCsvPanposTest.php` | Reglas propias de PanPOS al importar/exportar | 5 |
| `backend/tests/Feature/BackportCajaPosTest.php` | Correcciones traídas de CajaPOS: anulación de fiados con abonos, ranking con eliminados, rutas de configuración, desactivar por `PUT`, usuarios sin distinguir mayúsculas, 422 ante listas, tickets en espera descartados y de otro día, mensajes en español y seeder | 13 |
| `backend/tests/Feature/BackportRespaldoTest.php` | `BackupService` **real** en una carpeta temporal de `storage/framework/testing`: subcarpeta en la USB, sin USB no crea carpetas, dos respaldos en el mismo segundo y rotación con `[ ]` en la ruta | 4 |
| `backend/tests/Feature/TurnosArrastreCajaTest.php` | Arrastre de caja entre turnos: corte del día sin doble conteo, retiros a la caja fuerte, faltante y sobrante, diferencia de apertura, comparación con el Excel diario, medianoche, primer turno, apertura en cero, anulaciones, céntimos, montos grandes, turno cerrado que no se reabre y turno en curso que se continúa | 18 |
| `backend/tests/Feature/RutasPermisosValidacionTest.php` | Las 50 rutas de la API: sin sesión (401 salvo las 2 públicas), como cajero (403 en las 13 de administrador) y como administrador; y cada ruta con datos de forma inesperada (listas, listas anidadas, textos de 5 000 letras, negativos) sin ningún error 500 | 9 |
| `backend/tests/Feature/ActualizacionDatosTest.php` | Prueba de actualización: base SQLite en archivo con el esquema de la versión instalada y 4 meses de datos de panadería; aplica las migraciones nuevas y compara la huella de todas las tablas, reportes, cortes y Excel; después abre, vende, anula y cierra. Y un respaldo real de la base migrada | 2 |
| `backend/tests/Feature/VerificacionFuncionalTest.php` | Errores y casos de la verificación funcional: usuario como lista, desactivar proveedor por `PUT`, usuario desactivado, límite de ingresos, Excel bloqueado, consultas y filtros, existencias por la API, préstamo mayor que la gaveta, abono repetido, anulaciones rechazadas, editar cliente | 10 |
| `backend/tests/TestCase.php` | Clase base | — |

En total son **131 pruebas del backend**. El frontend tiene además **70 pruebas de punta a punta** con Playwright (11.5) y su verificación estática: `npm run lint` (ESLint) y `npm run build` (que primero compila con `tsc -b`). El inventario de funciones y qué prueba cubre cada situación está en [docs/PRUEBAS_FUNCIONALES.md](../PRUEBAS_FUNCIONALES.md).

## 11.2 Cómo se ejecutan

```bash
cd backend
php artisan test                         # todas
php artisan test --filter=numero_dia     # por nombre
./vendor/bin/pint --test                 # estilo PHP (excluye database/migrations, ver pint.json)

cd frontend
npm run lint
npm run build
npm run test:e2e                         # punta a punta (Playwright)
```

`phpunit.xml` configura el entorno de prueba:
- `DB_DATABASE=:memory:`: una base SQLite en RAM, nueva en cada prueba gracias a `RefreshDatabase`.
- `BCRYPT_ROUNDS=4`: el hashing es rápido.
- Caché, sesión y correo en memoria (`array`) y cola síncrona.

`empaquetar_actualizacion.sh` **corre `php artisan test` antes de empaquetar**. Si una prueba falla, no se genera el paquete (`set -euo pipefail`).

### Regla importante: las pruebas no tocan archivos reales

Cerrar un turno escribe el Excel diario en el Escritorio y un respaldo `.sqlite`. Por eso las pruebas que cierran turnos **simulan** `BackupService` y `ReporteExcelDiarioService` con `$this->mock(...)`. Una prueba sin esos mocks escribiría en el Escritorio de quien la ejecuta.

## 11.3 Qué cubre cada prueba de `PanPosCoreTest`

| Prueba | Qué verifica |
|---|---|
| `test_api_protegida_con_sanctum_y_roles` | Sin token: 401. Un cajero puede listar productos (200) pero no usuarios (403). |
| `test_venta_usa_precio_de_bd_es_idempotente_y_recalcula_credito` | Se envía un precio falso (₡1) y la API usa el de la base (total ₡1000). La misma `idempotency_key` dos veces devuelve **la misma venta**. La existencia baja de 10 a 8 y el saldo del cliente sube a ₡1000. Al anular, la existencia vuelve a 10 y el saldo a 0. |
| `test_venta_devuelve_existencias_actualizadas_para_la_caja` | La respuesta de venta y de anulación trae `productos_actualizados` con la existencia correcta. |
| `test_movimiento_de_caja_reintentado_no_se_duplica` | El mismo movimiento con la misma clave crea **un solo registro**, y `GET turnos/{id}/efectivo` da ₡3500. |
| `test_salida_mayor_al_efectivo_disponible_es_rechazada` | Retirar más efectivo del que hay responde 422 en `monto`. |
| `test_corte_incluye_estadisticas_y_productos_mas_vendidos` | Corte de cajero: tickets, artículos, producto más vendido, total, promedio y efectivo esperado. El corte del día incluye el turno. Al cerrar, la diferencia de arqueo es −100. |
| `test_respaldo_diario_va_aparte_del_login_y_se_hace_una_vez` | El ingreso **no** responde con un respaldo. `POST sistema/respaldo-diario` lo hace la primera vez y devuelve `null` la segunda. |
| `test_turno_cerrado_o_duplicado_responde_con_errores_de_turno` | Abrir con otro turno abierto, cerrar dos veces, o vender o mover dinero en un turno cerrado responde 422 con las claves `turno` / `turno_id`. `sistema/publico` refleja el último cierre. |
| `test_eliminar_cajero_con_solo_movimientos_lo_desactiva_sin_error` | Un cajero con historial se desactiva y sus tokens se borran. |
| `test_cambiar_contrasena_cierra_las_otras_sesiones_del_usuario` | Cambiar la contraseña revoca sus tokens. |
| `test_proveedor_eliminado_se_puede_volver_a_crear` | Un proveedor eliminado (inactivo) se **reactiva** con el mismo id al crearlo de nuevo, y un duplicado activo da el error en español. |
| `test_errores_de_validacion_en_espanol` | Los mensajes de `unique` y `numeric` salen en español, con el nombre legible del campo. |
| `test_respaldo_manual_fallido_explica_el_problema` | Si el respaldo falla ("disco lleno"), responde 422 en `respaldo`. |
| `test_turno_de_varios_dias_numera_y_corta_por_dia` | Un turno abierto dos días: `numero_dia` reinicia en 1 y `numero_ticket` continúa. `ventas?fecha=` filtra por día real y rechaza un formato inválido. El corte de hoy calcula el efectivo inicial con lo que venía de ayer (5000 + 1400 − 400 = 6000) y el de ayer queda `sin_cierre`. `fechas-disponibles` y el HTML del Excel reflejan ambos días. Una fecha futura responde `sin_datos`. |
| `test_ticket_en_espera_cobrado_otro_dia_toma_el_numero_de_ese_dia` | Un tiquete puesto en espera ayer, al cobrarse hoy, recibe el número del día de hoy. |
| `test_auditoria_estabilidad_productos_clientes_fechas_y_autoeliminacion` | `stock_minimo` se guarda. Vender un producto desactivado da error en `items`. Una venta a crédito devuelve `cliente_actualizado` y el abono deja el saldo en 0. El crédito sin cliente o el préstamo a un cliente inactivo dan error en `cliente_id`. El reporte con fecha inválida responde 422. Un administrador no puede eliminarse a sí mismo. |
| `test_ingreso_tolera_mayusculas_y_espacios_y_explica_el_error` | "  Ana " entra como `ana`, y los mensajes distinguen contraseña incorrecta de usuario inexistente. |
| `test_ingreso_actualiza_contrasenas_con_costo_alto` | Un hash con costo 12 se vuelve a cifrar con el costo actual al ingresar. |
| `test_sesion_recordada_vence_a_las_20_horas` | El token sigue válido a las 19 h y responde 401 a las 21 h. |
| `test_numero_de_turno_reinicia_cada_dia` | Los turnos del mismo día son #1 y #2, y al día siguiente vuelve a #1. Se refleja en `sistema/publico` y en el corte del día. |

Las pruebas que dependen de fechas usan `Carbon::setTestNow(...)` o `$this->travel(...)` y restauran el reloj al final.

## 11.4 Qué NO está cubierto

**Backend sin prueba automática** (lo que antes figuraba aquí y ya se cubre está en `VerificacionFuncionalTest`, `RutasPermisosValidacionTest` y las pruebas de punta a punta):
- La tolerancia de ₡0,05 entre pagos y total por la API (la pantalla de cobro sí se prueba).
- La migración 16 (relleno de `numero_dia`) contra una base con datos: `ActualizacionDatosTest` parte del esquema ya con esa columna.
- `actualizarConfiguracion`: lista blanca de claves y el marcador `impresion_silenciosa.activar` (las rutas sí se prueban en `BackportCajaPosTest`).
- Las cifras de `reportes/ventas-periodo` y los artículos comunes (del ranking solo se prueba que incluya productos y proveedores eliminados con ventas).
- El contenido descargado de `turnos/{id}/exportar-excel` (la descarga del Excel diario sí se prueba en el navegador).
- `BackupService` real con una USB física y con cortes a mitad de copia. `BackportRespaldoTest` prueba el servicio real en carpetas temporales (USB simulada con una carpeta); las demás pruebas lo simulan.
- `ReporteExcelDiarioService::obtenerRutaArchivo` (búsqueda del Escritorio) y la escritura atómica real.

**Fuera del backend:**
- Del frontend, lo que depende de Windows: impresión silenciosa con Edge `--kiosk-printing`, impresora térmica real, cajón de dinero, llave USB física y el Excel abierto de verdad en Excel. El resto de la interfaz lo cubren las pruebas de punta a punta (11.5).
- **Scripts de Windows** (`.vbs`, `.ps1`, `.bat`, `.iss`) y empaquetadores `.sh`. Se verifican a mano en una PC con Windows; esa verificación no queda registrada en el repositorio.
- Rendimiento en el equipo objetivo (4 GB de RAM, Core i3).

## 11.5 Pruebas de punta a punta (Playwright)

`frontend/e2e/` tiene 70 pruebas que usan la app **compilada** en Chromium contra el **backend real**:

- `playwright.config.ts` levanta dos servidores: `e2e/servidor-api.sh` (Laravel con `php -S 127.0.0.1:8020` sobre una base SQLite de prueba en `e2e/.tmp`, con `CACHE_STORE=array` para que el límite de ingresos no se acumule) y `vite preview` en `127.0.0.1:4173` con `e2e/vite.e2e.config.ts`, que reenvía `/api` al backend de prueba. La configuración del build no se toca.
- `e2e/reiniciar-base.sh` recrea la base (migraciones, seeder y `e2e/datos.php`) al arrancar y antes de cada archivo. Respaldos y Excel van a `e2e/.tmp`: nunca a la base de desarrollo ni al Escritorio.
- Pantalla de 1366×768, zona horaria de Costa Rica, un solo proceso (una sola caja). Usa el Chromium del sistema si existe; si no, el de `npx playwright install chromium`.
- Los diálogos nativos (`confirm`, `prompt`, `alert`) se responden solos y quedan anotados; la impresión se intercepta para leer el tiquete (`e2e/ayudantes.ts`).
- Se escribe con el teclado (`pressSequentially`) y se usan los atajos reales.

| Archivo | Qué recorre |
|---|---|
| `00-humo` | Ingresar, abrir turno y ver la caja |
| `01-sesion` | Contraseña y usuario incorrectos, espacios y mayúsculas, cajero sin Configuración, recarga con turno, sesión vencida, otra ventana, falla de catálogos |
| `02-ventas` | Lector, vuelto, pago exacto, tarjeta, SINPE, mixto, fiado con límite, pan propio, existencias, artículo común, botón rápido, doble Enter, código inexistente, carrito tras recargar |
| `03-espera-anulaciones` | Espera y F6, precio vigente, producto eliminado, pregunta con venta en curso, anular y devolver existencias, fiado con y sin abonos |
| `04-caja` | F7/F8, salida mayor que la gaveta, monto cero, cierre exacto, faltante, sobrante, dos turnos, tiquete de cierre, Excel y respaldo |
| `05-clientes` | Crear con tildes, préstamo, abonos por cada medio, abono sin deuda o mayor a la deuda, eliminar con deuda |
| `06-productos-proveedores` | Crear, editar conservando el mínimo, código repetido, entrada, merma y ajuste, eliminar con ventas, proveedores (crear, renombrar, eliminar) |
| `07-corte-reportes` | Corte de cajero y del día, tiquete de corte, reportes, ranking, Excel |
| `08-configuracion` | Guardar con tildes, rutas de Windows, respaldo manual, usuarios (crear, repetido, editar, no eliminarse), cajero sin permiso, las 17 secciones, impresión al cobrar |
| `09-teclado-recarga` | F1–F4 desde el buscador, Esc, flechas, lector con el cursor fuera, recarga en cada módulo, en Corte y en Configuración |
| `10-errores` | Respuesta perdida sin duplicar, servidor apagado, doble clic, producto desactivado durante la venta |
| `11-cajero` | La cajera abre su turno, vende y por pantalla no ve ganancias ni Configuración |
