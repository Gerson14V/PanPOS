# 12. Glosario, límites conocidos y relación con CajaPOS

## 12.1 Glosario

| Término | Significado en PanPOS |
|---|---|
| **Turno (de caja)** | Periodo de trabajo de un cajero, desde la apertura con un fondo inicial hasta el cierre con arqueo (`turnos_caja`). Solo puede haber uno abierto a la vez y puede durar varios días. |
| **Número de turno del día** | `numero_dia` del turno: 1, 2… y reinicia cada día. El `id` es el número interno. |
| **Fondo inicial** | Efectivo con el que arranca la gaveta al abrir el turno (`monto_inicial`). |
| **Gaveta** | Cajón del dinero en efectivo. |
| **Efectivo esperado** | Lo que debería haber en la gaveta: fondo + ventas en efectivo + entradas + abonos − salidas − préstamos. |
| **Arqueo** | Contar el efectivo real al cerrar y compararlo con el esperado. |
| **Sobrante / faltante** | Diferencia del arqueo: positiva (sobra dinero) o negativa (falta). "Caja exacta" si es 0. |
| **Corte de cajero** | Resumen de un turno: ventas por método, gaveta, movimientos, proveedores, productos y anulaciones. |
| **Corte del día** | El mismo resumen, pero de todas las ventas con **fecha real** de un día, aunque el turno venga de un día anterior. |
| **Sin cierre** | Día pasado cubierto por un turno que sigue abierto (aún no tiene arqueo). |
| **Tiquete / ticket** | Comprobante de una venta (`ventas` + `detalle_ventas` + `pagos_venta`). |
| **Folio** | `numero_ticket`: número global único de la venta, que nunca reinicia. |
| **Número del día** | `numero_dia` de la venta: el número que ve el cajero; reinicia cada día. |
| **Ticket en espera** | Venta guardada sin cobrar (`estado = en_espera`) para atender a otro cliente; se recupera con F6. |
| **Anulación** | Revertir una venta con motivo: devuelve la existencia y el crédito, y la venta queda registrada como `anulada`. |
| **Fiado / crédito** | Venta cobrada a la cuenta de un cliente (`metodo_pago = credito`), que aumenta su `saldo_deudor`. |
| **Préstamo** | Efectivo que sale de la gaveta prestado a un cliente; suma a su deuda (`prestamo_cliente`). |
| **Abono** | Pago de un cliente a su deuda (`abono_cliente`). |
| **Entrada / salida (F7 / F8)** | Efectivo que entra o sale de la gaveta sin ser una venta (por ejemplo, pago a un proveedor o ingreso de monedas). |
| **Pago mixto** | Venta pagada con varios métodos a la vez. |
| **SINPE Móvil** | Transferencia bancaria inmediata por teléfono, muy usada en Costa Rica. |
| **₡ (colón)** | Moneda de Costa Rica. Denominaciones del conteo: billetes de ₡20 000 a ₡1000 y monedas de ₡500 a ₡5. |
| **Proveedor (departamento)** | Agrupación de productos por proveedor o marca. En la base y en la API se llama `departamentos`. |
| **Código corto** | Código de 2 dígitos (`01` a `99`) para teclear rápido productos sin código de barras. |
| **Botón rápido** | Producto con botón propio en la pantalla de Ventas (`mostrar_boton_rapido`). |
| **Artículo común** | Línea de venta sin producto del catálogo (precio y descripción libres). |
| **Control de existencia** | Si un producto descuenta inventario (`controlar_stock`); si no, la existencia es infinita. |
| **Kardex** | Bitácora de movimientos de inventario con existencia anterior y nueva (`movimientos_inventario`). |
| **Merma** | Producto perdido o dañado que se descuenta del inventario. |
| **Ajuste** | Corrección manual de existencia, positiva o negativa. |
| **Idempotencia** | Propiedad por la que repetir la misma operación (misma `idempotency_key`) no la registra dos veces. |
| **Respaldo** | Copia de la base: diaria, al cerrar el turno, manual, antes de iniciar y antes de actualizar. |
| **Impresión silenciosa** | Imprimir sin el diálogo del navegador (`--kiosk-printing`). |
| **Lanzador** | `Iniciar_PanPOS.vbs`: arranca el servidor y abre la ventana. |
| **Supervisor** | `panpos_supervisor.cmd`: reinicia PHP si se cae. |

## 12.2 Límites conocidos

Todo lo que sigue sale del código revisado. Ninguno de estos puntos es un error que haga perder datos; son restricciones de diseño o detalles pendientes.

### Alcance funcional
1. **Una sola caja.** Solo puede haber un turno abierto en todo el sistema (índice único) y una sesión por usuario. No hay soporte para varias cajas simultáneas.
2. **Cantidades enteras.** No se venden fracciones ni se pesa producto.
3. **Sin impuestos ni factura electrónica.** No se calcula IVA. La sección "Facturación Electrónica" (Hacienda) está marcada como **"Próximamente"** y sus claves `fe_*` no tienen efecto.
4. **Configuración sin efecto:** `iva_porcentaje`, `iva_canasta_basica`, `folio_sucursal`, `folio_terminal`, `simbolo_moneda` (la interfaz usa ₡ fijo), `abrir_cajon_automatico` (la gaveta la abre el controlador de la impresora), `nombre_impresora` (se imprime en la predeterminada) y `modulo_inventario_activo` (sembrada, no se usa).
5. **Columnas sin uso en la interfaz:** `productos.stock_minimo` (no se muestra; se crea en 0 y al editar se conserva el valor importado por CSV) y `usuarios.tema_preferido` (el tema es siempre claro).
6. **El límite de crédito solo advierte**, no bloquea.
7. **La impresión depende de Windows:** imprime en la impresora **predeterminada**; no hay control directo ESC/POS.

### Permisos
8. **Un cajero puede crear, editar y eliminar productos y proveedores, y ajustar existencias**: esas rutas no exigen rol de administrador ni en la API ni en la interfaz.
9. **`GET /api/reportes/ventas-periodo` devuelve la ganancia a cualquier usuario autenticado.** Solo la interfaz la oculta a los cajeros.

### Detalles técnicos
10. **Servidor de un solo hilo:** una operación lenta (por ejemplo, un respaldo grande) demora a las demás mientras dura.
11. **`GET /api/turnos/{turno}/exportar-excel` ignora el turno** y descarga el mismo Excel maestro que `reportes/exportar-excel-diario`.
12. **`GET /api/ventas` sin filtros devuelve todas las ventas.** La interfaz siempre filtra por fecha o por turno y estado.
13. **El índice "un solo turno abierto" solo se crea en SQLite.** Con otro motor de base, la protección queda solo en la aplicación.
14. **`config/auth.php` apunta a `App\Models\User`, que no existe.** No tiene efecto porque Sanctum resuelve el usuario desde el token.
15. **En el ingreso, el rehash de la contraseña ocurre antes de comprobar si el usuario está activo.** Un usuario desactivado con contraseña correcta igual queda rechazado.
16. **Los respaldos no rotan fuera de la carpeta local:** la carpeta USB y `C:\PanPOS\respaldos_actualizacion\` (respaldos del lanzador y del actualizador) crecen sin límite.
17. **`Detener_PanPOS.bat`**, si falla PowerShell, recurre a `taskkill /F /IM php.exe`, que terminaría **cualquier** PHP del equipo.
18. **El actualizador copia `app\` con `/E`**, que no borra: los archivos que se eliminan del repositorio quedan en la caja, sin efecto. Solo `vendor` y `public\assets` se reemplazan completos.
19. *(Corregido en la 1.2.1: la sección "Novedades" de `LEEME_ACTUALIZACION.txt` ya describe la versión actual.)*
20. **El título de la ventana incluye el nombre del negocio** y el lanzador lo usa para encontrarla (`AppActivate("PanPOS - Panader")`). Cambiar el título exige ajustar `Iniciar_PanPOS.vbs`.
21. **TypeScript sin modo `strict`.**
22. **Sin pruebas automáticas de los scripts de Windows** ni de lo que depende de Windows (impresión silenciosa, impresora, cajón, USB física). La interfaz tiene pruebas de punta a punta desde la 1.2.3 (ver [11-pruebas.md](11-pruebas.md)).
23. **Dependencias con avisos de seguridad:** `composer audit` (diciembre de 2026) reporta avisos en `laravel/framework` 13.43 (corregido en 13.44.1) y en `symfony/http-kernel`, `symfony/mailer` y `symfony/routing`. El riesgo práctico es bajo porque el servidor solo escucha en `127.0.0.1`, sin internet y sin correo, pero conviene actualizar en una versión futura y probarla antes en una copia.

## 12.3 Relación con CajaPOS

PanPOS fue la **base de CajaPOS**, su **versión genérica posterior**, pensada para cualquier tipo de comercio: <https://github.com/Gerson14V/CajaPOS>.

Esta documentación describe solo PanPOS. Qué partes se conservaron, cambiaron o generalizaron en CajaPOS no se puede determinar desde este repositorio.
