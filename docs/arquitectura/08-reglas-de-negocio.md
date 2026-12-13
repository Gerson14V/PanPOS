# 8. Reglas de negocio

Todas las reglas que impone el código, con el archivo donde viven. "Servidor" quiere decir que la API la aplica aunque la interfaz no lo haga. "Interfaz" quiere decir que solo la aplica el frontend.

## 8.1 Turnos de caja

| Regla | Dónde |
|---|---|
| Solo puede haber **un turno abierto** a la vez, en todo el sistema. | Servidor: `TurnoCajaService::abrirTurno` + índice parcial único `turnos_caja_un_solo_abierto_idx` |
| El fondo inicial es ≥ 0. Se sugiere **lo que dejó en caja el turno anterior**; sin ese dato, `fondo_inicial_sugerido` o 10000. Es editable. | Servidor (`TurnoCajaController::abrir`, `turnoActivo`) e interfaz (`LoginTurnoModal`) |
| **La apertura no es un movimiento de caja:** es un dato del turno. No se suma a ventas ni a reportes, y el corte del día solo usa la del primer turno. | Servidor (`obtenerResumenDia`) |
| Si la apertura es distinta a lo que dejó el turno anterior, la diferencia se guarda en `diferencia_apertura` como **alerta de arqueo entre turnos**, aparte de las ventas y del sobrante o faltante. Sin turno anterior, o si este no guardó lo dejado, no hay alerta. | Servidor (`abrirTurno`) |
| `numero_dia` del turno = máximo `numero_dia` de los turnos con fecha de apertura de ese día + 1. Reinicia en 1 cada día. | Servidor (`abrirTurno`) |
| No se vende, ni se registran movimientos, en un turno **cerrado**. | Servidor (`procesarVenta`, `registrarMovimientoCaja`) |
| Un turno puede seguir abierto varios días. La interfaz muestra un aviso y recomienda cerrarlo. | Interfaz (`App.tsx`, franja de turno viejo) |
| Si ya se cerró un turno hoy, abrir otro pide confirmación. | Interfaz (`LoginTurnoModal::handleAbrirTurno`) |
| Al reabrir el programa con un turno en curso, se pregunta si continuarlo o cerrarlo para abrir uno nuevo. Sin turno, se pide ingresar de nuevo. | Interfaz (`PosContext`, `LoginTurnoModal`) |
| **Cierre:** esperado = `calcularEfectivoDisponible`; diferencia = contado − esperado (positiva es sobrante, negativa es faltante). | Servidor (`cerrarTurno`) |
| Al cerrar, los tickets **en espera** del turno se anulan automáticamente. No cuentan como anulaciones en el corte ni en los reportes. | Servidor (`cerrarTurno`, `sinEsperasDescartadas`) |
| Al cerrar se guarda, aparte de lo contado, **lo que se deja en caja** (`efectivo_dejado_caja`, por defecto todo lo contado, nunca más). Lo demás se lleva a la caja fuerte: no cambia el esperado ni la diferencia del turno. | Servidor (`cerrarTurno`) e interfaz (`DejarEnCaja`) |
| Un turno no se cierra dos veces ni se reabre. | Servidor |
| Cerrar el turno también cierra la sesión del cajero. | Interfaz (Salir, Corte, `LoginTurnoModal`) |

## 8.2 Cálculos de dinero

- **Total de una venta:** Σ (cantidad × precio unitario), redondeado a 2 decimales. El **precio de los productos con código sale de la base**; el que envía el navegador se ignora. Solo los artículos comunes usan el precio enviado.
- **Subtotal de línea:** `round(cantidad × precio, 2)`.
- **Pagos:** su suma debe igualar el total con una tolerancia de **₡0,05** (servidor). En la interfaz, el pago mixto debe cuadrar con tolerancia de ₡0,01 y sin montos negativos. En efectivo, lo recibido debe ser ≥ total.
- **Vuelto:** `max(0, recibido − total)`, solo para pagos en efectivo con un único método. Se guarda en `pagos_venta.vuelto_entregado` como dato informativo.
- **Efectivo en gaveta (esperado):** `fondo + ventas en efectivo + entradas + abonos − salidas − préstamos`. Cuenta solo movimientos **en efectivo** y solo ventas **completadas**. Tarjeta, SINPE y crédito no entran en la gaveta.
- **Efectivo al iniciar el día (corte del día):** el del **primer** turno del día: su fondo inicial si abrió ese día, o el efectivo que tenía a las 00:00 si venía abierto de antes (`calcularEfectivoDisponible($t, $desde)`). Las aperturas de los turnos siguientes **no se suman**: son el mismo dinero que dejó el anterior.
- **Esperado del día:** inicio + movimientos en efectivo del día − retirado a la caja fuerte al cerrar turnos (contado − dejado) + diferencias de apertura entre turnos (apertura siguiente − dejado). Para turnos sin el dato de lo dejado (antes de la 1.2.2), lo dejado es la apertura siguiente. Con el día cerrado, **contado del último cierre − esperado del día = suma de las diferencias de cada turno**.
- **Contado del día:** el del último cierre del día (no la suma de los cierres).
- **Ventas totales del corte:** suma de los pagos de ventas completadas (efectivo + tarjeta + SINPE + crédito).
- **Ganancia bruta:** Σ (subtotal − cantidad × `costo_unitario_historico`). El costo se **congela** al momento de vender.
- **Ticket promedio:** ventas totales ÷ cantidad de tickets completados.
- **Diferencia del día en el Excel:** suma de las diferencias de los turnos cerrados ese día. El efectivo mostrado es el contado del **último** cierre del día.

## 8.3 Numeración

| Número | Regla | Dónde |
|---|---|---|
| `ventas.numero_ticket` (folio) | Global, único, `máx + 1`. **Nunca reinicia.** | `VentaService::procesarVenta` |
| `ventas.numero_dia` | `máx(numero_dia)` de las ventas **creadas hoy** + 1. Reinicia cada día. | `VentaService::siguienteNumeroDia` |
| Ticket en espera cobrado otro día | Conserva su folio pero recibe el número del día del **cobro**. | `procesarVenta` |
| `turnos_caja.numero_dia` | Máximo de los turnos con fecha de apertura de ese día + 1. | `TurnoCajaService::abrirTurno` |
| Número mostrado | `numero_dia ?? numero_ticket` / `numero_dia ?? id`. El tiquete muestra también el folio. | `utils/ticket.ts` |
| Datos anteriores | Las migraciones 16 y 17 numeraron por día los registros existentes. | Migraciones |

Los tickets **en espera** también consumen folio y número del día al crearse.

## 8.4 Existencias (stock)

- Las cantidades son **enteros** ≥ 1; no hay ventas fraccionadas.
- Un producto con `controlar_stock = false` tiene existencia **infinita**. No genera movimientos de kardex al venderse.
- Con control de existencia:
  - **Al vender** (solo ventas completadas): la existencia debe alcanzar para la suma de todas las líneas del mismo producto. Se descuenta con un movimiento `venta`.
  - **Al anular** una venta completada: se devuelve con un movimiento `anulacion`.
  - **Entrada** suma, **merma** resta, y **ajuste** suma o resta según el signo. La cantidad debe ser entera y distinta de 0.
  - La existencia **no puede quedar negativa** (error en la clave `stock`).
  - **Toda** variación queda en el kardex con existencia anterior y nueva, usuario y motivo.
  - La existencia inicial al crear un producto se registra como `entrada` "Inventario inicial al crear producto".
  - `stock_actual` no se edita directamente: solo cambia por kardex (`update` no lo acepta).
- **Ticket en espera:** no descuenta existencia hasta que se cobra.
- **Interfaz:** no deja agregar más de lo disponible. El carrito se recorta o vacía si cambia la existencia. Los botones rápidos muestran "Quedan N" (≤ 5) o "Agotado".
- **Productos desactivados:** no se pueden vender (servidor) y salen del catálogo (`index` devuelve solo los activos).

## 8.5 Productos, códigos y botones rápidos

- `codigo_barras` es único. Los **códigos cortos** son de 2 dígitos (`01` a `99`); el sistema sugiere el primero libre (`Producto::siguienteCodigoCortoDisponible`).
- En el buscador, un solo dígito se completa con cero a la izquierda (`1` → `01`). Primero se busca el código exacto (sin distinguir mayúsculas) y luego el nombre contenido.
- `N*término` agrega N unidades (N entero > 0).
- **Botones rápidos:** se muestran los productos con `mostrar_boton_rapido = true`, si `panel_botones_rapidos = '1'`. Un segundo clic **sobre el mismo botón** antes de **250 ms** se ignora, para filtrar el rebote del mouse y el doble clic accidental. Al pedir un código corto, la interfaz marca el botón rápido y desactiva el control de existencia (son valores sugeridos y editables).
- **Artículo común:** sin producto, con precio y descripción libres (por defecto "Artículo Común"; la interfaz sugiere "Pan / Repostería"). En los reportes se agrupa como "Artículo Común".
- **Eliminar un producto:** si tiene ventas, se desactiva, pierde el botón rápido y su código se renombra a `<código>_DEL_<id>_<timestamp>` (así el código queda libre). Si no tiene ventas, se borra junto con su kardex.

## 8.6 Crédito (fiado), préstamos y abonos

- **Saldo del cliente** = Σ pagos a **crédito** de ventas **completadas** + Σ **préstamos** − Σ **abonos**, con mínimo 0. Se recalcula desde el libro en cada venta a crédito y en cada anulación. En abonos y préstamos se ajusta de forma incremental dentro de la misma transacción.
- Una venta a crédito (total o parcial en pago mixto) **exige cliente**, y el cliente debe estar **activo**.
- **Límite de crédito:** `limite_credito_default` solo **advierte** en la interfaz si la deuda resultante lo supera; **no bloquea** la venta.
- **Abono:** el cliente debe tener deuda > 0 y el abono no puede superar la deuda. Puede ser en efectivo, SINPE o tarjeta.
- **Préstamo de efectivo:** el cliente debe estar activo. Si es en efectivo, no puede superar el efectivo disponible en la gaveta. Suma a la deuda.
- **Monto mínimo** de un movimiento de caja o de crédito: ₡1.
- El cliente se asocia a la venta solo si hay crédito o si se guarda en espera. Una venta en efectivo no queda a nombre del cliente elegido antes.
- **No se puede eliminar ni desactivar** (tampoco con `PUT /clientes/{id}`) un cliente con deuda. Con historial se desactiva; sin historial se borra.

## 8.7 Movimientos de caja

- Tipos: `entrada`, `salida`, `prestamo_cliente`, `abono_cliente`. Métodos: efectivo, tarjeta, SINPE.
- Las **salidas y los préstamos en efectivo** no pueden superar el efectivo disponible ("Fondos insuficientes en caja").
- F7 y F8 desde Ventas siempre son **en efectivo** y requieren concepto.
- Todos admiten `idempotency_key`: el mismo movimiento reenviado no se duplica.

## 8.8 Anulaciones

- Exigen **motivo** (máximo 255 caracteres).
- No se anula una venta **ya anulada** ni una de un turno **cerrado**.
- **No se anula un fiado si los abonos del cliente ya cubren parte de esa deuda** (el saldo del libro sin esa venta quedaría bajo cero). Los abonos no se asignan a un fiado en particular: se restan de la deuda total. Si otras deudas del cliente cubren esos abonos, la anulación se permite. **Por qué:** el sistema no maneja saldo a favor; un saldo negativo oculto pagaría en silencio los fiados siguientes.
- En la interfaz solo se ofrecen para los tickets **del turno actual**.
- Devuelven la existencia y recalculan el crédito, como se describe arriba. La venta queda con quién la anuló y cuándo.

## 8.9 Permisos: administrador y cajero

| Acción | Cajero | Admin | Dónde se controla |
|---|---|---|---|
| Vender, cobrar, en espera, anular tickets del turno | ✅ | ✅ | — |
| Entradas, salidas, préstamos y abonos | ✅ | ✅ | — |
| Abrir y cerrar turno, ver el corte de cajero y del día | ✅ | ✅ | — |
| Crear, editar y eliminar clientes | ✅ | ✅ | — |
| Crear, editar y eliminar **productos y proveedores**, ajustar existencias | ✅ | ✅ | **Sin restricción de rol** (ni en la API ni en la interfaz) |
| Reportes por período y ranking de proveedores | ✅ (sin columnas de ganancia) | ✅ | La interfaz oculta la ganancia; **la API `reportes/ventas-periodo` la devuelve a cualquier usuario autenticado** |
| Ver la auditoría de existencias (kardex) | ❌ | ✅ (si `habilitar_bitacora_kardex = '1'`) | API (`EnsureAdmin`) + interfaz |
| Usuarios (crear, editar, cambiar rol, eliminar) | ❌ | ✅ | API (`EnsureAdmin`) |
| Guardar configuración | ❌ | ✅ | API (`EnsureAdmin`); el módulo Configuración solo aparece para administradores |
| Respaldo manual | ❌ | ✅ | API (`EnsureAdmin`) |
| Leer la configuración (`GET /configuracion`) | ✅ | ✅ | La caja la necesita para funcionar |

**Reglas de usuarios** (servidor, `UsuarioConfigController`):
- Siempre debe quedar **al menos un administrador activo**: no se puede degradar, desactivar ni eliminar al último.
- Nadie puede eliminarse a sí mismo.
- No se elimina a un cajero con el turno abierto.
- No se puede **desactivar** (con `PUT`) a uno mismo ni a un usuario con el turno abierto.
- Un usuario con historial se **desactiva** y se renombra (`<usuario>_del_<id>_<timestamp>`).
- Cambiar la contraseña o desactivar a un usuario **cierra sus otras sesiones**.
- Contraseña mínima de 4 caracteres.
- El **ingreso** tolera espacios y mayúsculas en el usuario; la contraseña es exacta.
- El nombre de usuario es **único sin distinguir mayúsculas**: "Ana" y "ana" no pueden ser dos usuarios.
- **Una sesión por usuario:** cada ingreso revoca los tokens anteriores.
- La sesión vence a las **20 h**.
- El ingreso admite como máximo **10 intentos por minuto**.

## 8.10 Proveedores (departamentos)

- El nombre es único entre los proveedores **activos**. Crear uno con el nombre de un proveedor eliminado lo **reactiva**.
- No se elimina ni se desactiva (tampoco con `PUT /departamentos/{id}`) un proveedor con productos **activos**. Con productos inactivos en su historial se desactiva; sin productos se borra.

## 8.11 Fechas y cortes

- Los cortes del día, las ventas del día, los reportes y el Excel usan la **fecha real** (`ventas.created_at`), no la fecha de apertura del turno.
- Estados de un día: `abierto` (hoy, con turno abierto), `sin_cierre` (día pasado cubierto por un turno que sigue abierto) y `cerrado`.
- El selector de días ofrece los días con actividad de los últimos 120 días (máximo 90 entradas).
- En el frontend, "hoy" se calcula con `fechaLocalISO()` (hora local), nunca con `toISOString()` (UTC).
- Zona horaria del servidor: `America/Costa_Rica` (`config/app.php` y `php-panpos.ini`).

## 8.12 Configuración

- Solo se guardan las claves de la lista blanca `CLAVES_CONFIG_PERMITIDAS`; las demás se ignoran.
- Las rutas de respaldo y de Excel no pueden apuntar dentro de `public/` ni contener `..`.
- Varias claves se guardan **sin efecto en el sistema**: `fe_*`, `folio_*`, `iva_*`, `simbolo_moneda`, `abrir_cajon_automatico`, `nombre_impresora` y `modulo_inventario_activo` (detalle en [06-frontend.md](06-frontend.md) y [12-glosario-y-limites.md](12-glosario-y-limites.md)).
