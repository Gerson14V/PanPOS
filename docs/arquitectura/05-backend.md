# 5. Backend (API Laravel)

El backend vive en `backend/`. Es una aplicación **Laravel 13** que expone una **API REST JSON** bajo `/api` y además sirve la SPA compilada (`public/pos.html`) en cualquier otra ruta.

```mermaid
flowchart LR
    R[routes/api.php] --> MW{{auth:sanctum<br/>EnsureAdmin<br/>throttle}}
    MW --> C[Controladores<br/>app/Http/Controllers/Api]
    C -->|validan y delegan| S[Servicios<br/>app/Services]
    C -->|CRUD simple| M[Modelos Eloquent<br/>app/Models]
    S --> M
    S --> DB[(SQLite)]
    M --> DB
    S --> FS[[Archivos:<br/>respaldos .sqlite<br/>Excel .xls]]
```

**Patrón:** los controladores validan la entrada (`$request->validate`) y delegan. Las reglas que tocan dinero, existencias o turnos viven en **servicios** con transacciones y bloqueos de fila (`lockForUpdate`). El CRUD sencillo (clientes, proveedores, productos) se hace directo con Eloquent en el controlador.

## 5.1 Arranque y configuración

| Archivo | Qué hace |
|---|---|
| `artisan` | CLI de Laravel. El lanzador de Windows lo usa para `migrate`, `optimize` y `optimize:clear`. |
| `public/index.php` | Punto de entrada HTTP estándar de Laravel. |
| `server.php` | **Router para el servidor integrado de PHP** (`php -S … server.php`). Si la ruta pedida es un archivo real dentro de `public/`, responde `false` y PHP lo sirve directo. Valida con `realpath` que el archivo esté dentro de `public/`, lo que evita salir de la carpeta con `../`. Cualquier otra ruta entra a Laravel. |
| `bootstrap/app.php` | Registra las rutas `web`, `api` y `console` y el chequeo de salud `/up`. Configura las excepciones para que **toda ruta `api/*` (o petición que espera JSON) responda errores en JSON**. |
| `bootstrap/providers.php` | Registra `AppServiceProvider`. |
| `app/Providers/AppServiceProvider.php` | Aplica `PRAGMA foreign_keys`, `temp_store` y `cache_size` al abrir cada conexión SQLite (ver [04-base-de-datos.md](04-base-de-datos.md)). |
| `config/database.php` | SQLite por defecto con WAL, `synchronous=FULL`, `IMMEDIATE` y `busy_timeout=5000`. |
| `config/sanctum.php` | `guard => []` (solo tokens Bearer, sin sesión web), `expiration => 1200` (20 h) y `last_used_at => false` (no escribe en la base en cada petición). |
| `config/hashing.php` | bcrypt con `rounds` 10 por defecto (`BCRYPT_ROUNDS`). |
| `config/app.php` | Zona horaria por defecto `America/Costa_Rica`, locale por defecto `es`. |
| `config/cors.php` | CORS solo para `api/*`, desde `http://127.0.0.1:5173`, `localhost:5173`, `127.0.0.1:8000` y `localhost:8000`; métodos GET, POST, PUT, DELETE y OPTIONS; encabezados `Content-Type`, `Accept`, `Authorization` y `X-Requested-With`; expone `Content-Disposition` (nombre del Excel descargado); sin credenciales (cookies). **Por qué:** en desarrollo, Vite (:5173) llama a la API en :8000; en producción todo está en el mismo origen. |
| `config/auth.php` | Configuración estándar de Laravel. El proveedor `users` apunta a `App\Models\User`, que **no existe** en el proyecto. No afecta porque Sanctum resuelve el usuario desde el token (`tokenable` = `Usuario`) y el guard web nunca se usa. |
| `config/cache.php`, `filesystems.php`, `logging.php`, `mail.php`, `queue.php`, `services.php`, `session.php` | Configuración estándar de Laravel. En producción, el `.env` que genera `empaquetar_windows.sh` fija `CACHE_STORE=file`, `SESSION_DRIVER=file`, `QUEUE_CONNECTION=sync` y `LOG_CHANNEL=single` con nivel `error`. Correo, colas y almacenamiento externo no se usan. |
| `lang/es/validation.php`, `lang/es.json` | Mensajes de validación en español y nombres legibles de los campos (`departamento_id` → "proveedor", `monto_inicial` → "fondo inicial"…). |
| `.env.example` | Plantilla estándar de Laravel para desarrollo. El `.env` de producción lo escribe `empaquetar_windows.sh`. |
| `routes/console.php` | Solo el comando de ejemplo `inspire` de la plantilla. |
| `routes/web.php` | `GET /{any?}` (excepto `api…`): devuelve `public/pos.html`, o un 404 con "PanPOS frontend no encontrado. Ejecute el empaquetado." si no existe. Así, en producción, la SPA y la API comparten origen; CORS solo se usa en desarrollo (ver `config/cors.php`). |

## 5.2 Rutas de la API

Todas bajo el prefijo `/api`. "Sanctum" significa `auth:sanctum` (token Bearer obligatorio). "Admin" significa además `EnsureAdmin`.

| Método | Ruta | Middleware | Controlador@método | Qué hace |
|---|---|---|---|---|
| GET | `sistema/publico` | — | `UsuarioConfigController@estadoPublico` | Datos de la pantalla de ingreso: nombre del negocio, fondo sugerido, turno abierto y último cierre. |
| POST | `auth/login` | `throttle:10,1` | `UsuarioConfigController@login` | Ingreso; devuelve usuario y token. Máximo 10 intentos por minuto. |
| GET | `auth/me` | Sanctum | `UsuarioConfigController@me` | Usuario del token (valida la sesión guardada). |
| POST | `auth/logout` | Sanctum | `UsuarioConfigController@logout` | Borra el token actual. |
| GET | `configuracion` | Sanctum | `UsuarioConfigController@obtenerConfiguracion` | Todas las claves de configuración. |
| POST | `sistema/respaldo-diario` | Sanctum | `UsuarioConfigController@respaldoDiario` | Respaldo automático una vez al día. |
| GET | `departamentos` | Sanctum | `DepartamentoController@index` | Proveedores activos. |
| POST | `departamentos` | Sanctum | `DepartamentoController@store` | Crea un proveedor o reactiva uno eliminado con ese nombre. |
| PUT/PATCH | `departamentos/{departamento}` | Sanctum | `DepartamentoController@update` | Edita nombre o activo. |
| DELETE | `departamentos/{departamento}` | Sanctum | `DepartamentoController@destroy` | Elimina (lógico o físico). |
| GET | `productos/sugerir-codigo-corto` | Sanctum | `ProductoController@sugerirCodigoCorto` | Primer código `01`–`99` libre. |
| POST | `productos/{producto}/stock` | Sanctum | `ProductoController@ajustarStock` | Entrada, ajuste o merma de existencia. |
| GET | `productos` | Sanctum | `ProductoController@index` | Productos activos (`?bajo_stock=1` filtra los agotados). |
| POST | `productos` | Sanctum | `ProductoController@store` | Crea un producto con su existencia inicial. |
| PUT/PATCH | `productos/{producto}` | Sanctum | `ProductoController@update` | Edita un producto. |
| DELETE | `productos/{producto}` | Sanctum | `ProductoController@destroy` | Elimina (lógico si tiene ventas). |
| GET | `clientes/{cliente}/estado-cuenta` | Sanctum | `ClienteController@estadoCuenta` | Fiados, préstamos y abonos del cliente. |
| POST | `clientes/{cliente}/operacion-credito` | Sanctum | `ClienteController@registrarOperacionCredito` | Préstamo de efectivo o abono. |
| GET | `clientes` | Sanctum | `ClienteController@index` | Clientes activos (`?con_deuda=1`). |
| POST | `clientes` | Sanctum | `ClienteController@store` | Crea un cliente. |
| PUT/PATCH | `clientes/{cliente}` | Sanctum | `ClienteController@update` | Edita un cliente. |
| DELETE | `clientes/{cliente}` | Sanctum | `ClienteController@destroy` | Elimina (si no debe nada). |
| GET | `turnos` | Sanctum | `TurnoCajaController@index` | Últimos 90 turnos (`?fecha=`). |
| GET | `turnos/activo` | Sanctum | `TurnoCajaController@turnoActivo` | Turno abierto o `null`. |
| GET | `turnos/fechas-disponibles` | Sanctum | `TurnoCajaController@fechasDisponibles` | Días con ventas o turnos (para el selector del corte). |
| GET | `turnos/corte-dia` | Sanctum | `TurnoCajaController@resumenDia` | Corte del día (`?fecha=Y-m-d`, por defecto hoy). |
| POST | `turnos/abrir` | Sanctum | `TurnoCajaController@abrir` | Abre un turno con fondo inicial. |
| GET | `turnos/{turno}/resumen` | Sanctum | `TurnoCajaController@resumen` | Corte de cajero de un turno. |
| GET | `turnos/{turno}/efectivo` | Sanctum | `TurnoCajaController@efectivoDisponible` | Efectivo esperado en gaveta ahora. |
| POST | `turnos/{turno}/movimientos` | Sanctum | `TurnoCajaController@registrarMovimiento` | Entrada o salida de caja (también préstamo o abono). |
| POST | `turnos/{turno}/cerrar` | Sanctum | `TurnoCajaController@cerrar` | Cierra con arqueo, respaldo y Excel. |
| GET | `turnos/{turno}/exportar-excel` | Sanctum | `ReporteBackupController@exportarCorteExcel` | Descarga el Excel maestro (ver nota en 5.3). |
| GET | `ventas` | Sanctum | `VentaController@index` | Ventas (`?fecha=`, `?turno_id=`, `?estado=`). |
| POST | `ventas` | Sanctum | `VentaController@store` | Registra una venta completada o en espera. |
| POST | `ventas/{venta}/anular` | Sanctum | `VentaController@anular` | Anula con motivo. |
| GET | `reportes/ventas-periodo` | Sanctum | `ReporteBackupController@ventasPorPeriodo` | Reporte por rango de fechas. |
| GET | `reportes/exportar-excel-diario` | Sanctum | `ReporteBackupController@exportarExcelDiario` | Regenera y descarga el Excel diario. |
| GET | `usuarios` | Admin | `UsuarioConfigController@listarUsuarios` | Usuarios activos. |
| POST | `usuarios` | Admin | `UsuarioConfigController@crearUsuario` | Crea un cajero o administrador. |
| PUT | `usuarios/{usuario}` | Admin | `UsuarioConfigController@actualizarUsuario` | Edita un usuario. |
| DELETE | `usuarios/{usuario}` | Admin | `UsuarioConfigController@eliminarUsuario` | Elimina o desactiva un usuario. |
| PUT | `configuracion` | Admin | `UsuarioConfigController@actualizarConfiguracion` | Guarda la configuración. |
| GET | `inventario/movimientos` | Admin | `ProductoController@historialMovimientos` | Últimos 200 movimientos del kardex. |
| POST | `sistema/backup` | Admin | `ReporteBackupController@ejecutarBackupManual` | Respaldo manual. |
| GET | `productos-csv/tarea` | Admin | `ProductoCsvController@tarea` | Estado de la última tarea de productos CSV. |
| POST | `productos-csv/exportar` | Admin | `ProductoCsvController@exportar` | Lanza la exportación en segundo plano (202). |
| GET | `productos-csv/descargar` | Admin | `ProductoCsvController@descargar` | Descarga el último catálogo exportado. |
| POST | `productos-csv/subir` | Admin | `ProductoCsvController@subir` | Recibe el CSV a importar (máx. 5 MB) y lanza su análisis (202). |
| POST | `productos-csv/analizar` | Admin | `ProductoCsvController@analizar` | Paso "Asignar columnas": vuelve a analizar con la asignación elegida (202). |
| POST | `productos-csv/aplicar` | Admin | `ProductoCsvController@aplicar` | Respalda la base y aplica la importación revisada (202). |
| GET | `/up` | — | (Laravel) | Chequeo de salud. Si algún script lo usa: no determinado; el lanzador no lo usa. |

Los `{modelo}` usan *route model binding*: un id inexistente responde **404**.

## 5.3 Controladores (`app/Http/Controllers/Api/`)

`app/Http/Controllers/Controller.php` es la clase base vacía de la plantilla.

### `UsuarioConfigController`
- **`estadoPublico()`**: devuelve `configuracion` (solo `nombre_negocio` y `fondo_inicial_sugerido`), `turno_activo` (id, numero_dia, fecha_apertura, estado) y `ultimo_cierre` (id, numero_dia, fecha_cierre). Es pública porque la pantalla de ingreso la necesita antes de tener sesión.
- **`login(Request)`**: valida `username` y `password`.
  1. Recorta espacios del usuario. Busca primero exacto y, si no lo encuentra, con `LOWER(username)`, así "Admin " entra como "admin". La contraseña es exacta.
  2. Los errores van en la clave `credenciales` y distinguen "No existe el usuario …" de "La contraseña de … no es correcta. Revise que Bloq Mayús esté apagado.".
  3. Si el hash fue creado con otro costo (por ejemplo 12), lo vuelve a cifrar con el costo actual (`Hash::needsRehash` + `forceFill`). **Por qué:** bcrypt con costo 12 tarda mucho en un Core i3 viejo. Esto ocurre antes de comprobar `activo`.
  4. Rechaza usuarios inactivos.
  5. **Borra todos los tokens previos** del usuario y emite uno nuevo (`panpos-terminal`): una sesión por usuario.
- **`respaldoDiario(BackupService)`**: llama a `respaldoDiarioSiFalta()` y devuelve el nombre del archivo, o `null` si ya existía o falló. Es una petición aparte, **después** del ingreso, para que el ingreso nunca espere la copia de la base.
- **`me(Request)`**: devuelve el usuario autenticado.
- **`logout(Request)`**: borra el token actual.
- **`listarUsuarios()`**: usuarios activos ordenados por nombre.
- **`crearUsuario(Request)`**: `nombre` (máx. 100), `username` único **sin distinguir mayúsculas** ("Ana" y "ana" no pueden ser dos usuarios; máx. 50), `password` (mín. 4) y `rol` (`admin`/`cajero`).
- **`actualizarUsuario(Request, Usuario)`**: todos los campos opcionales; si `password` viene vacío, no se cambia. **Impide degradar o desactivar al único administrador activo**, desactivarse a sí mismo y desactivar a un usuario con el turno abierto (las mismas reglas que eliminar). El `username` es único sin distinguir mayúsculas. Si cambia la contraseña o se desactiva el usuario, borra sus otros tokens (conserva el de quien hace el cambio).
- **`eliminarUsuario(Request, Usuario)`**: impide eliminarse a sí mismo, eliminar al único administrador activo o eliminar a un cajero con turno abierto. Borra sus tokens. Si tiene historial (turnos, ventas, anulaciones, movimientos de caja o de inventario) lo **desactiva y renombra** el `username` con `_del_<id>_<timestamp>`; si no, lo borra.
- **`obtenerConfiguracion()`**: todas las claves como objeto `{clave: valor}`.
- **`actualizarConfiguracion(Request)`**: recibe `configuraciones` (objeto). **Ignora en silencio las claves fuera de `CLAVES_CONFIG_PERMITIDAS`.** Las rutas (`ruta_respaldo_local`, `ruta_respaldo_usb`, `ruta_excel_maestro`, `fe_ruta_p12`) se rechazan si contienen `..` o si apuntan a la carpeta `public/` de PanPOS o dentro de ella. Se compara la carpeta completa (una ruta como `C:\Users\Public\Respaldos` es válida) y se resuelve la carpeta existente más cercana, para detectar enlaces que lleven a `public/`. **Primero se validan todas las claves y luego se guardan juntas en una transacción:** si una ruta es inválida, no se guarda ningún cambio. Cada valor debe ser texto (una lista responde 422). **Por qué:** un respaldo dentro de `public/` quedaría descargable por HTTP. Al guardar `impresion_silenciosa` crea o borra el archivo marcador `impresion_silenciosa.activar` junto a la carpeta `app/`, que el lanzador de Windows lee para abrir Edge con `--kiosk-printing` (ver [10-windows.md](10-windows.md)).

**Claves de configuración permitidas.** Las claves `fe_*` (factura electrónica de Hacienda), `cedula_negocio`, `telefono_negocio`, `direccion_negocio`, `encabezado_ticket`, `mensaje_ticket`, `sinpe_telefono_receptor`, `limite_credito_default`, `iva_*`, `folio_*` y `abrir_cajon_automatico` se pueden guardar, pero **el backend no las usa en ningún cálculo**. Para el uso de cada una en el frontend, ver [06-frontend.md](06-frontend.md). La factura electrónica **no está implementada**.

### `ProductoController`
- **`index(Request)`**: productos activos con su proveedor, ordenados por nombre. `?bajo_stock=1` devuelve los que controlan existencia y tienen `stock_actual <= 0`.
- **`sugerirCodigoCorto()`**: `{codigo_sugerido}` con el primer código de 2 dígitos libre, o `null`.
- **`store(Request)`**: valida proveedor existente, código único (máx. 50), nombre (máx. 150), precios ≥ 0, `controlar_stock`, `stock_actual` y `stock_minimo` ≥ 0 y `mostrar_boton_rapido`. En una transacción crea el producto con existencia 0 y, si controla existencia y trae `stock_actual > 0`, registra un movimiento de kardex `entrada` "Inventario inicial al crear producto". Así **toda existencia tiene su movimiento**.
- **`update(Request, Producto)`**: edita campos (no `stock_actual`: la existencia solo cambia por kardex).
- **`destroy(Producto)`**: si el producto tiene ventas, lo desactiva, le quita el botón rápido y renombra el código (`_DEL_<id>_<timestamp>`) para liberarlo. Si no, borra sus movimientos de kardex y el producto.
- **`ajustarStock(Request, Producto)`**: `tipo` ∈ `entrada`/`ajuste`/`merma`, `cantidad` entera distinta de 0, `motivo` opcional. Delega en `InventarioService::registrarMovimiento`.
- **`historialMovimientos()`** (admin): últimos 200 movimientos de kardex con producto y usuario.

### `ClienteController`
- **`index(Request)`**: activos por nombre; `?con_deuda=1` devuelve los que tienen saldo > 0.
- **`store` / `update`**: nombre (máx. 150), teléfono (máx. 30) y notas (máx. 500). `saldo_deudor` no se puede editar. `update` con `activo = false` se rechaza si el cliente tiene deuda (la misma regla que `destroy`).
- **`destroy(Cliente)`**: rechaza si el cliente debe algo. Con historial lo desactiva; sin historial lo borra.
- **`estadoCuenta(Cliente)`**: ventas completadas con algún pago a crédito (con líneas, pagos y cajero) y todos sus movimientos de caja.
- **`registrarOperacionCredito(Request, Cliente)`**: `turno_id`, `tipo` (`prestamo_cliente`/`abono_cliente`), `metodo_pago` (efectivo/tarjeta/sinpe), `monto` ≥ 1, `concepto` e `idempotency_key` opcional. Delega en `TurnoCajaService::registrarMovimientoCaja` y devuelve el movimiento y el cliente actualizado.

### `DepartamentoController` (proveedores)
- **`index()`**: activos por nombre.
- **`store(Request)`**: el nombre debe ser único **entre los activos**. Si existe uno inactivo con ese nombre, lo **reactiva** en lugar de crear otro, porque la columna es única en la base.
- **`update(Request, Departamento)`**: nombre único y `activo`. Desactivar (`activo = false`) aplica la misma regla que `destroy`: se rechaza si tiene productos activos (error en `proveedor`).
- **`destroy(Departamento)`**: rechaza si tiene productos activos. Si tuvo productos (inactivos) lo desactiva; si no, lo borra.

### `TurnoCajaController`
- **`index(Request)`**: hasta 90 turnos recientes con su cajero (`?fecha=` en formato `Y-m-d` filtra por fecha de apertura).
- **`fechasDisponibles()`**: ver `TurnoCajaService::obtenerFechasConTurnos`.
- **`resumenDia(Request)`**: `fecha` opcional con formato `Y-m-d` (por defecto hoy); ver `obtenerResumenDia`.
- **`turnoActivo()`**: `{turno_activo, efectivo_dejado_anterior}`. El segundo (solo si no hay turno abierto) es lo que dejó en caja el último turno cerrado, para prellenar la apertura; `null` si no hay dato.
- **`abrir(Request)`**: `monto_inicial` ≥ 0; responde 201.
- **`resumen(TurnoCaja)`**: corte de cajero.
- **`efectivoDisponible(TurnoCaja)`**: `{turno_id, efectivo_disponible}`. Es una consulta liviana que la caja usa antes de una salida (F8).
- **`registrarMovimiento(Request, TurnoCaja)`**: `tipo` ∈ `entrada`/`salida`/`prestamo_cliente`/`abono_cliente`; `cliente_id` obligatorio en préstamos y abonos; `metodo_pago`; `monto` ≥ 1; `concepto` (máx. 255); `idempotency_key` (máx. 80).
- **`cerrar(Request, TurnoCaja)`**: `total_efectivo_contado` ≥ 0, `efectivo_dejado_caja` opcional (≥ 0 y no mayor que lo contado; sin enviar: todo lo contado) y `observaciones` (máx. 500).
  1. Cierra con `TurnoCajaService::cerrarTurno`.
  2. Genera el respaldo `cierre_turno`.
  3. Actualiza el Excel maestro.

  Los pasos 2 y 3 están en `try/catch`: **si fallan, el turno igual queda cerrado** y la respuesta trae `advertencias` (por ejemplo "verifique que no esté abierto en Excel").

### `VentaController`
- **`index(Request)`**: ventas con líneas, pagos, cliente, cajero y quién anuló, de la más reciente a la más antigua. Filtros: `fecha` (`Y-m-d`, por día calendario real), `turno_id` y `estado` (`completada`, `en_espera` o `anulada`). **Sin filtros devuelve todas las ventas.**
- **`store(Request)`**: si no viene `estado`, usa `completada`. Valida `idempotency_key`, `venta_en_espera_id`, `turno_id`, `cliente_id` (los identificadores deben ser enteros), `estado` (`completada`/`en_espera`), `items` (mín. 1; `producto_id` o `precio_unitario`; `cantidad` entera ≥ 1) y `pagos` (obligatorios si está completada; `monto` ≥ 0.01). Delega en `VentaService::procesarVenta` y responde 201 con `conStockActualizado`.
- **`anular(Request, Venta)`**: exige `motivo_anulacion` (máx. 255). Delega en `VentaService::anularVenta`.
- **`conStockActualizado(Venta)`** (privado): agrega a la respuesta `productos_actualizados` (`[{id, stock_actual}]` de los productos del tiquete) y `cliente_actualizado` (`{id, saldo_deudor}`). **Por qué:** la caja actualiza su catálogo en memoria sin volver a descargar todos los productos y clientes después de cada cobro, lo que pesa en una PC lenta.

### `ReporteBackupController`
- **`ventasPorPeriodo(Request)`**: `desde`/`hasta` opcionales (`Y-m-d`, por defecto hoy; si vienen al revés, los intercambia). Devuelve totales, número de ventas, promedio, ganancia (precio menos costo histórico), desglose por método de pago, ventas por día y por hora (`strftime('%H')`), ventas por proveedor, **ranking de proveedores** con el detalle de cada producto activo (incluidos los que vendieron 0) y de los productos y proveedores **eliminados que vendieron en el rango** (sin ellos el ranking no cuadra con el total), artículos comunes agrupados como un proveedor virtual "Artículo Común (Sin Código)" con id 0, los 10 productos más vendidos y las anulaciones del rango (sin los tickets en espera descartados al cerrar el turno). Lo usan las pantallas Reportes y Proveedores.
- **`exportarExcelDiario()`**: regenera el archivo maestro y lo descarga como `application/vnd.ms-excel`.
- **`exportarCorteExcel(TurnoCaja)`**: **ignora el turno** y descarga el mismo Excel maestro que `exportarExcelDiario`.
- **`ejecutarBackupManual()`** (admin): respaldo con prefijo `manual`. Si falla, responde 422 con la clave `respaldo` y el detalle del error.

## 5.4 Servicios (`app/Services/`)

### `VentaService`
- **`procesarVenta(array $datos): Venta`**: el corazón del sistema. Ver el diagrama en [07-flujos.md](07-flujos.md).
  1. **Idempotencia:** si llega `idempotency_key` y ya existe una venta con ella, la devuelve sin crear otra. Lo revisa antes de la transacción y otra vez dentro de ella.
  2. Transacción con **hasta 3 reintentos** (`DB::transaction(..., 3)`).
  3. Bloquea el turno (`lockForUpdate`); si está cerrado, error en `turno_id`.
  4. **Ticket en espera:** si llega `venta_en_espera_id`, lo bloquea y verifica que siga `en_espera` y sea del mismo turno. Borra sus líneas y pagos y reutiliza su `numero_ticket`. Conserva su `numero_dia` si se creó **hoy**; si no, toma el siguiente de hoy. Al completarla, `created_at` pasa a ser la hora del cobro. Si se vuelve a guardar en espera **otro día**, también toma la fecha de hoy, para que el número de hoy no quede con la fecha de otro día.
  5. **Venta nueva:** `numero_ticket = max + 1` (folio global) y `numero_dia = siguienteNumeroDia()`.
  6. Por cada línea: cantidad > 0. Si tiene `producto_id`, bloquea el producto y exige que esté **activo**. **El precio y el nombre salen de la base** (el precio que envía el navegador se ignora) y copia el costo. Sin `producto_id` es un artículo común con el precio y la descripción enviados (por defecto "Artículo Común").
  7. Si la venta queda completada: total > 0 y existencia suficiente por producto (suma las líneas repetidas del mismo producto).
  8. Guarda la venta y sus líneas. Por cada producto con control de existencia, registra un movimiento `venta` en el kardex.
  9. Pagos (solo completada): suma y redondea. Un pago `credito` exige cliente **activo**. **La suma de pagos debe coincidir con el total con tolerancia de ₡0,05.** Si hubo crédito, recalcula el saldo del cliente.
  10. Devuelve la venta con líneas, pagos, cliente y cajero.

  Cualquier `ValidationException` revierte toda la transacción: no queda venta a medias.
- **`siguienteNumeroDia()`** (privado): `max(numero_dia)` de las ventas creadas hoy, más 1.
- **`anularVenta(Venta, int $usuarioId, string $motivo): Venta`**: en transacción con 3 reintentos. Bloquea la venta; rechaza si ya está anulada o si su turno está **cerrado**. **Rechaza anular un fiado si los abonos del cliente ya cubren parte de esa deuda:** calcula el saldo del libro sin esta venta y, si quedaría bajo cero, lo impide. **Por qué:** el sistema no maneja saldo a favor; anularlo escondería un saldo negativo que pagaría en silencio los fiados siguientes. Si estaba completada, devuelve la existencia al inventario (movimiento `anulacion` por línea con control de existencia). La marca `anulada` con motivo, usuario y fecha. Si tenía crédito, recalcula el saldo del cliente.
- **`recalcularSaldoCliente(int $clienteId): void`**: reconstruye el saldo **desde el libro**: pagos a crédito de ventas completadas, más préstamos, menos abonos, con mínimo 0. **Por qué:** el saldo nunca se desvía por una suma o resta incremental mal hecha; se puede recalcular siempre.

### `TurnoCajaService`
- **`abrirTurno(int $usuarioId, float $montoInicial): TurnoCaja`**: en transacción bloquea y rechaza si hay un turno abierto (error en `turno`). Asigna `numero_dia` = máximo `numero_dia` entre los turnos con `fecha_apertura` de hoy, más 1. Guarda `diferencia_apertura` = apertura − lo que dejó el último turno cerrado (`efectivoDejadoPorUltimoTurno()`); sin ese dato queda vacía (sin alerta).
- **`efectivoDejadoPorUltimoTurno(): ?float`**: `efectivo_dejado_caja` del último turno cerrado (por `fecha_cierre`), o `null`.
- **`calcularEfectivoDisponible(TurnoCaja, ?Carbon $hasta = null): float`**: fondo + ventas en efectivo (completadas) + entradas + abonos − salidas − préstamos, todo **en efectivo** y del turno. Con `$hasta`, calcula el efectivo en un momento pasado; se usa para saber con cuánto efectivo empezó un día un turno que venía de días anteriores. Tarjeta y SINPE no cuentan para la gaveta.
- **`registrarMovimientoCaja(array $datos): MovimientoCaja`**: idempotente igual que las ventas. En transacción bloquea el turno (debe estar abierto) y:
  - Salida o préstamo **en efectivo** no pueden superar el efectivo disponible.
  - Préstamo y abono exigen cliente.
  - Abono: el cliente debe tener deuda y el abono no puede superarla; resta del saldo.
  - Préstamo: el cliente debe estar activo; suma al saldo.
  - Crea el movimiento.
- **`obtenerResumenTurno(TurnoCaja): array`**: `construirBloquesResumen` filtrado por el turno, con `es_corte_dia: false`.
- **`obtenerFechasConTurnos(): array`**: días de los **últimos 120** con ventas completadas o turnos abiertos ese día; devuelve como máximo 90, del más reciente al más antiguo. Por cada día da `cantidad_tickets` y `estado`:
  - `cerrado`: ningún turno abierto lo alcanza.
  - `abierto`: hoy, con turno abierto.
  - `sin_cierre`: un día pasado cubierto por un turno que sigue abierto.
- **`obtenerResumenDia(string $fecha): array`**: **corte del día por fecha real.**
  1. Toma los turnos que estuvieron abiertos ese día.
  2. Si el día es futuro o no hay ni turnos ni ventas, devuelve `sin_datos: true`.
  3. El **efectivo al iniciar el día** es el del **primer** turno: su fondo si abrió ese día, o el efectivo calculado al inicio del día si venía abierto de antes. **Por qué:** la apertura de los turnos siguientes es el mismo dinero que dejó el anterior; hasta la 1.2.1 se sumaban todas y ese efectivo se contaba dos veces.
  4. Entre cada cierre y la apertura siguiente calcula `retiros_cierre_turnos` (contado − dejado: lo llevado a la caja fuerte) y `diferencias_apertura_turnos` (apertura siguiente − dejado). Si el turno no guardó lo dejado (cierres anteriores a la 1.2.2), lo dejado es la apertura siguiente. El esperado del día resta los retiros y suma las diferencias de apertura; así, contado del último cierre − esperado = suma de las diferencias de cada turno.
  5. Calcula los bloques por rango de fechas y un `turno` sintético: estado `cerrado`/`abierto`/`sin_cierre`, **contado del último cierre del día** (como el Excel diario), diferencia sumada de los turnos cerrados ese día, y cajeros.
  6. Agrega `turnos_del_dia`, con el detalle por turno (incluye `viene_de_otro_dia`, `efectivo_dejado_caja` y `diferencia_apertura`).
- **`filtrarAlcance(...)`** (privado): filtra por `turno_id IN (...)` o por `created_at BETWEEN`.
- **`construirBloquesResumen(array $alcance, float $montoInicial): array`** (privado): pagos por método (solo ventas completadas), movimientos de caja, **efectivo esperado**, ventas por proveedor con ganancia, **los 8 productos más vendidos**, estadísticas (tickets, promedio, artículos, primera y última venta) y anulaciones. Las anulaciones **no incluyen** los tickets en espera descartados al cerrar (`sinEsperasDescartadas`), porque no eran ventas.
- **`cerrarTurno(TurnoCaja, float $efectivoContado, ?string $observaciones, ?float $efectivoDejado): TurnoCaja`**: rechaza dejar más de lo contado o un monto negativo. En transacción bloquea; rechaza si ya está cerrado. **Anula automáticamente los tickets en espera** del turno con el motivo `MOTIVO_ESPERA_DESCARTADA` ("Ticket en espera descartado automáticamente al cerrar turno"), que no cuentan como anulaciones en el corte ni en los reportes, calcula el esperado y guarda contado, diferencia y lo dejado en caja (por defecto, todo lo contado).

### `InventarioService`
- **`sugerirCodigoCorto(): ?string`**: delega en `Producto::siguienteCodigoCortoDisponible()`.
- **`registrarMovimiento(Producto, int $usuarioId, string $tipo, int $cantidad, ?string $motivo): Producto`**: en transacción bloquea el producto. Calcula la diferencia: `entrada` y `anulacion` suman el valor absoluto, `merma` y `venta` restan el valor absoluto, y `ajuste` usa el valor con su signo. Si controla existencia y quedaría negativa, rechaza (clave `stock`). Guarda la nueva existencia (mínimo 0) y el movimiento con existencia anterior y nueva.

### `ProductosCsvService` y `CsvService` (importar/exportar productos)
Portados de CajaPOS. Cada acción (`exportar`, `analizar`, `aplicar`) corre como **proceso aparte**: `ProcesoSegundoPlano::artisan()` lanza `php artisan panpos:productos-csv {accion}` sin esperar (`start /B` en Windows), porque el servidor `php -S` atiende una petición a la vez y la caja no debe quedarse esperando. El estado queda en `storage/app/importaciones/tarea.json` y la pantalla lo consulta cada 0,7 s.
- **`CsvService`:** escribe CSV en UTF-8 con BOM, separador `;` y coma decimal; antepone `'` a las celdas que empiezan con `= + - @` (inyección de fórmulas) y lo quita al leer. Al leer detecta la codificación (UTF-8 con o sin BOM, Windows-1252, UTF-16; rechaza `.xlsx` y binarios) y el separador (`;`, `,` o tabulación), y `leerNumero()` entiende `1500`, `1.500,50`, `1,500.50`, `0,50` y `₡1 500`.
- **`exportar` / `guardarExportacion`:** todos los productos (también inactivos) con las columnas `codigo_barras;nombre;departamento;precio_compra;precio_venta;controlar_stock;stock_actual;stock_minimo;mostrar_boton_rapido;activo`.
- **`detectar` / `analizar`:** si el archivo trae esas columnas (PanPOS o CajaPOS) se asigna solo; si no, sugiere la asignación por nombres comunes ("código", "descripción", "precio", "costo", "existencia", "categoría"…). La vista previa marca por fila: crear, actualizar (con los cambios), sin cambios o error (código vacío o repetido, precio inválido o negativo, existencias no enteras o negativas, textos demasiado largos) y los proveedores a crear (mismo proveedor aunque cambien mayúsculas o tildes).
- **`aplicar`:** el análisis va **antes** de la transacción; luego, en **una sola transacción**, crea proveedores (o reactiva los inactivos), inserta los productos nuevos por lotes (con su existencia inicial como `entrada` en el kardex si controlan existencia) y actualiza solo los campos que cambian de los existentes **sin tocar nunca su existencia**, para no deshacer ventas hechas mientras tanto. Antes, `aplicarArchivoSubido` hace un respaldo `importacion_csv`; **si el respaldo falla, no se importa nada**.

### `BackupService`
- **`generarRespaldo(string $prefijo = 'cierre'): array`**: `VACUUM INTO` a `panpos_<prefijo>_<Y-m-d_H-i-s>.sqlite` en `ruta_respaldo_local` (o en `storage/app/backups` si está vacía o, en Windows, empieza con `/`). Si ya existe un archivo con ese nombre (dos respaldos en el mismo segundo), agrega `-2`, `-3`… Conserva los **60** más recientes (lista los archivos sin `glob()`, para que una ruta con `[ ]` no impida rotar). **USB:** si la subcarpeta de `ruta_respaldo_usb` no existe pero la unidad (o la carpeta padre) está conectada y se puede escribir, la crea; copia primero a `.tmp` y luego renombra, para no dejar un respaldo cortado si se saca la llave. Si la USB no está disponible o la copia falla, lo deja en el log como advertencia sin romper. Devuelve archivo, ruta, si se copió a USB y fecha.
- **`respaldoDiarioSiFalta(): ?array`**: si `ultimo_respaldo_diario` no es hoy, hace un respaldo `diario` y guarda la fecha. Nunca lanza error: devuelve `null`.

### `ReporteExcelDiarioService`
- **`obtenerRutaArchivo(): string`**: usa `ruta_excel_maestro` si es una carpeta (le agrega `Ventas_Diarias_PanPOS.xls`) o un archivo en una carpeta escribible. Si no, busca el Escritorio del usuario (OneDrive\Escritorio, OneDrive\Desktop, %USERPROFILE%\Escritorio, Desktop, $HOME…) y como último recurso usa `storage/app/reportes`.
- **`generarHtmlMaestro(): string`**: tabla HTML con estilos que Excel abre como hoja. **Una fila por día calendario** con ventas o cierres: total del día, efectivo contado (el del último cierre del día) y el estado SOBRANTE / FALTANTE / EXACTO (suma de diferencias del día). Si no hubo cierre, muestra TURNO ABIERTO (hoy) o SIN CIERRE (el turno continuó), y al final el total acumulado.
- **`actualizarArchivoMaestro(): array`**: escribe un `.tmp` con `LOCK_EX` y lo renombra sobre el archivo final (**escritura atómica**). Si Excel tiene el archivo abierto, falla en silencio con `guardado: false`. Devuelve también el HTML para la descarga.

## 5.5 Modelos (`app/Models/`)

| Modelo | Tabla | Relaciones | Detalles |
|---|---|---|---|
| `Usuario` | `usuarios` | `turnos`, `ventas` | `Authenticatable` + `HasApiTokens`; `password` con cast `hashed` y oculto. |
| `ConfiguracionSistema` | `configuracion_sistema` | — | Clave-valor. |
| `Departamento` | `departamentos` | `productos` | `activo` booleano. |
| `Producto` | `productos` | `departamento`, `movimientosInventario` | Casts decimales, booleanos y enteros. `siguienteCodigoCortoDisponible()` recorre `01`–`99` y devuelve el primero que no use un código de largo 2. |
| `MovimientoInventario` | `movimientos_inventario` | `producto`, `usuario` | Sin `updated_at`. |
| `Cliente` | `clientes` | `ventas`, `movimientosCaja` | `saldo_deudor` decimal. |
| `TurnoCaja` | `turnos_caja` | `usuario`, `ventas`, `movimientosCaja` | Fechas como `datetime`. |
| `MovimientoCaja` | `movimientos_caja` | `turno`, `usuario`, `cliente` | Sin `updated_at`. |
| `Venta` | `ventas` | `turno`, `usuario`, `cliente`, `anuladaPor`, `detalles`, `pagos` | |
| `DetalleVenta` | `detalle_ventas` | `venta`, `producto` | Sin timestamps. |
| `PagoVenta` | `pagos_venta` | `venta` | Sin timestamps. |

## 5.6 Middleware

- **`auth:sanctum`** (Laravel Sanctum): exige el encabezado `Authorization: Bearer <token>` válido y no vencido (20 h). Sin él responde **401**.
- **`EnsureAdmin`** (`app/Http/Middleware/EnsureAdmin.php`): si el usuario no tiene `rol === 'admin'`, responde **403** con "Acceso denegado. Esta acción requiere permisos de Administrador.".
- **`throttle:10,1`** en el ingreso: más de 10 intentos por minuto responde **429**.

## 5.7 Validación y manejo de errores

| Situación | Código | Forma de la respuesta |
|---|---|---|
| Validación de entrada o regla de negocio (`ValidationException`) | 422 | `{"message": "...", "errors": {"campo": ["mensaje"]}}` en español. |
| Sin token o token vencido | 401 | JSON (`bootstrap/app.php` fuerza JSON en `api/*`). |
| No es administrador | 403 | `{"message": "Acceso denegado..."}`. |
| Registro inexistente (*model binding*) | 404 | JSON. |
| Demasiados intentos de ingreso | 429 | JSON. |
| Error no controlado | 500 | JSON. Con `APP_DEBUG=false` no expone detalles; el error queda en `storage/logs/laravel.log`. |

**Las reglas de negocio se expresan como `ValidationException` con una clave conocida** (`turno`, `turno_id`, `items`, `pagos`, `cliente_id`, `monto`, `stock`, `credenciales`, `usuario`, `respaldo`…). El frontend reconoce algunas: por ejemplo, un 422 con clave `turno` o `turno_id` dispara la recarga del turno (ver [06-frontend.md](06-frontend.md)).

**Transacciones y bloqueos:** toda operación que mueve dinero, existencias o turnos corre en `DB::transaction` con `lockForUpdate` sobre las filas que lee y luego escribe. Con SQLite en modo `IMMEDIATE`, la transacción toma el candado de escritura de toda la base al empezar, así que en la práctica se serializa.
