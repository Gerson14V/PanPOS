# 4. Base de datos

PanPOS guarda todo en **un solo archivo SQLite** (`backend/database/database.sqlite`). El archivo no está en git (`backend/database/.gitignore` ignora `*.sqlite*`). Cada caja tiene el suyo y ningún paquete de actualización lo reemplaza (ver [10-windows.md](10-windows.md)).

## 4.1 Cómo se configura SQLite y por qué

| Ajuste | Dónde | Valor | Por qué |
|---|---|---|---|
| `journal_mode` | `config/database.php` | `WAL` | Lecturas y escritura simultáneas sin bloquearse. Además, `VACUUM INTO` puede copiar la base en uso (ver [09-confiabilidad.md](09-confiabilidad.md)). |
| `synchronous` | `config/database.php` | `FULL` | Cada transacción confirmada queda en disco. Un corte de luz no pierde la última venta. |
| `transaction_mode` | `config/database.php` | `IMMEDIATE` | La transacción toma el candado de escritura al empezar, no a mitad de camino, lo que evita errores "database is locked" al promover una lectura a escritura. |
| `busy_timeout` | `config/database.php` | `5000` ms | Si otra conexión escribe, espera hasta 5 s en lugar de fallar de inmediato. |
| `foreign_keys` | `config/database.php` y `AppServiceProvider` | `ON` | Integridad referencial: SQLite la trae apagada por defecto. |
| `temp_store` | `AppServiceProvider::boot()` | `MEMORY` | Las tablas temporales de `GROUP BY` y `ORDER BY` se arman en RAM, no en disco. |
| `cache_size` | `AppServiceProvider::boot()` | `-8000` (unos 8 MB) | Caché de páginas acorde a una PC de 4 GB. |

Los tres `PRAGMA` de `AppServiceProvider` se aplican en el evento `ConnectionEstablished`: solo cuando una petición abre de verdad la base, no en peticiones que no la usan.

## 4.2 Diagrama entidad-relación

```mermaid
erDiagram
    usuarios ||--o{ turnos_caja : "abre"
    usuarios ||--o{ ventas : "registra"
    usuarios ||--o{ ventas : "anula (anulada_por_usuario_id)"
    usuarios ||--o{ movimientos_caja : "registra"
    usuarios ||--o{ movimientos_inventario : "registra"
    usuarios ||--o{ personal_access_tokens : "tokenable (morph)"
    departamentos ||--o{ productos : "agrupa"
    productos ||--o{ movimientos_inventario : "kardex"
    productos ||--o{ detalle_ventas : "se vende en"
    clientes ||--o{ ventas : "compra / fiado"
    clientes ||--o{ movimientos_caja : "préstamo / abono"
    turnos_caja ||--o{ ventas : "contiene"
    turnos_caja ||--o{ movimientos_caja : "contiene"
    ventas ||--|{ detalle_ventas : "líneas"
    ventas ||--o{ pagos_venta : "pagos"

    usuarios {
        bigint id PK
        string nombre
        string username UK
        string password
        enum rol "admin | cajero"
        bool activo
        enum tema_preferido "light | dark"
    }
    configuracion_sistema {
        bigint id PK
        string clave UK
        text valor
        string descripcion
    }
    departamentos {
        bigint id PK
        string nombre UK
        bool activo
    }
    productos {
        bigint id PK
        bigint departamento_id FK
        string codigo_barras UK
        string nombre
        decimal precio_compra
        decimal precio_venta
        bool controlar_stock
        int stock_actual
        int stock_minimo
        bool mostrar_boton_rapido
        bool activo
    }
    movimientos_inventario {
        bigint id PK
        bigint producto_id FK
        bigint usuario_id FK
        enum tipo
        int cantidad
        int stock_anterior
        int stock_nuevo
        string motivo
        timestamp created_at
    }
    clientes {
        bigint id PK
        string nombre
        string telefono
        text notas
        decimal saldo_deudor
        bool activo
    }
    turnos_caja {
        bigint id PK
        bigint usuario_id FK
        int numero_dia
        datetime fecha_apertura
        datetime fecha_cierre
        enum estado "abierto | cerrado"
        decimal monto_inicial
        decimal total_efectivo_esperado
        decimal total_efectivo_contado
        decimal diferencia_arqueo
        decimal efectivo_dejado_caja
        decimal diferencia_apertura
        text observaciones
    }
    movimientos_caja {
        bigint id PK
        bigint turno_id FK
        bigint usuario_id FK
        bigint cliente_id FK
        enum tipo
        enum metodo_pago
        decimal monto
        string concepto
        string idempotency_key UK
        timestamp created_at
    }
    ventas {
        bigint id PK
        bigint numero_ticket UK
        int numero_dia
        string idempotency_key UK
        bigint turno_id FK
        bigint usuario_id FK
        bigint cliente_id FK
        decimal total
        enum estado "completada | en_espera | anulada"
        string motivo_anulacion
        bigint anulada_por_usuario_id FK
        datetime fecha_anulacion
    }
    detalle_ventas {
        bigint id PK
        bigint venta_id FK
        bigint producto_id FK
        string descripcion_producto
        int cantidad
        decimal costo_unitario_historico
        decimal precio_unitario
        decimal subtotal
    }
    pagos_venta {
        bigint id PK
        bigint venta_id FK
        enum metodo_pago
        decimal monto
        decimal monto_recibido
        decimal vuelto_entregado
    }
    personal_access_tokens {
        bigint id PK
        string tokenable_type
        bigint tokenable_id
        text name
        string token UK
        timestamp expires_at
    }
```

## 4.3 Tablas y columnas

Los montos son `decimal(10,2)` en colones; en SQLite se guardan como número. Las cantidades y existencias son **enteros**: el sistema no vende fracciones (por ejemplo, kilos).

### `usuarios`
Operadores del sistema (modelo `App\Models\Usuario`, autenticable con Sanctum).

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `nombre` | string | Nombre visible (tiquetes, cortes). |
| `username` | string, **único** | El ingreso tolera mayúsculas y espacios (ver [05-backend.md](05-backend.md)). |
| `password` | string | Hash bcrypt. El modelo lo cifra solo (`'password' => 'hashed'`) y nunca lo devuelve en JSON (`$hidden`). |
| `rol` | enum `admin`/`cajero` | Por defecto `cajero`. |
| `activo` | bool | Un usuario eliminado con historial queda `activo = false`. |
| `tema_preferido` | enum `light`/`dark` | Se puede cambiar por API (`actualizarUsuario`), pero el frontend no lo usa: siempre fija el tema claro. |
| `created_at`, `updated_at` | timestamps | |

### `configuracion_sistema`
Pares clave-valor editables desde la pantalla Configuración. `clave` es única y `valor` es texto, siempre como cadena: `'1'`/`'0'` para los interruptores. Las claves que la API acepta están en `UsuarioConfigController::CLAVES_CONFIG_PERMITIDAS` (detalle en [05-backend.md](05-backend.md)). Además, el sistema escribe `ultimo_respaldo_diario` (fecha del último respaldo automático).

### `departamentos`
En la interfaz se llaman **proveedores** (Coca-Cola, Dos Pinos, panadería propia…). `nombre` es único. `activo = false` es el borrado lógico de un proveedor que tuvo productos.

### `productos`

| Columna | Notas |
|---|---|
| `departamento_id` | FK a `departamentos`, `restrictOnDelete`: no se puede borrar físicamente un proveedor con productos. |
| `codigo_barras` | **Único.** Puede ser un código de barras real o un "código corto" de 2 dígitos (`01` a `99`) para teclear rápido. |
| `precio_compra` | Costo; se copia a cada línea de venta como `costo_unitario_historico`. |
| `precio_venta` | Precio que la API **impone** al vender (el precio que manda el navegador se ignora). |
| `controlar_stock` | Si es `false`, existencia infinita (pan del día). |
| `stock_actual`, `stock_minimo` | Enteros. `stock_minimo` se guarda, pero la interfaz no lo muestra: al crear un producto envía 0 y al editarlo conserva el valor que tenía (por ejemplo, el importado por CSV). La alerta "Quedan N" de los botones rápidos usa un umbral fijo de 5. |
| `mostrar_boton_rapido` | El producto aparece en el panel de botones rápidos de Ventas. |
| `activo` | Borrado lógico de productos con ventas. |

Índices: `(activo, mostrar_boton_rapido)` y `(departamento_id, activo)`.

### `movimientos_inventario` (kardex)
Bitácora inmutable de cada cambio de existencia. `tipo` ∈ `entrada`, `ajuste`, `merma`, `venta`, `anulacion`. `cantidad` es la diferencia con signo (negativa en ventas y mermas); `stock_anterior` y `stock_nuevo` guardan la foto antes y después. Solo tiene `created_at` (`UPDATED_AT = null`). Índice `(producto_id, created_at)`.

### `clientes`
Clientes con cuenta de crédito ("fiado"). `saldo_deudor` es un **valor derivado** que se recalcula con `VentaService::recalcularSaldoCliente()` (ver [08-reglas-de-negocio.md](08-reglas-de-negocio.md)). Índice `(activo, nombre)`.

### `turnos_caja`

| Columna | Notas |
|---|---|
| `usuario_id` | Cajero que abrió el turno. |
| `numero_dia` | Número visible del turno; reinicia en 1 cada día. Lo agregó la migración del 29/11. |
| `fecha_apertura`, `fecha_cierre` | Un turno puede quedar abierto varios días. |
| `estado` | `abierto` / `cerrado`. **Solo puede haber un turno abierto** (índice parcial único, ver 4.5). |
| `monto_inicial` | Fondo de caja al abrir. |
| `total_efectivo_esperado` | Lo calcula el sistema al cerrar. |
| `total_efectivo_contado` | Lo cuenta e ingresa el cajero al cerrar. |
| `diferencia_arqueo` | Contado menos esperado: positivo es sobrante, negativo es faltante. |
| `efectivo_dejado_caja` | Lo que se deja en la gaveta al cerrar, para el turno siguiente (sin enviar: todo lo contado). Lo demás (contado − dejado) se lleva a la caja fuerte; es un dato del turno y no cambia su esperado ni su diferencia. Vacío en los turnos cerrados antes de la versión 1.2.2. |
| `diferencia_apertura` | Apertura menos lo que dejó el turno anterior: **alerta de arqueo entre turnos**, aparte de las ventas y del sobrante o faltante. Vacía en el primer turno, en los turnos anteriores a la 1.2.2 y cuando el turno anterior no guardó lo dejado. Lo que sugirió la caja al abrir es `monto_inicial − diferencia_apertura`. |
| `observaciones` | Texto libre al cerrar (máximo 500). |

Índice `(estado, fecha_apertura)`.

### `movimientos_caja`
Dinero que entra o sale de la gaveta sin ser una venta. `tipo` ∈ `entrada`, `salida`, `prestamo_cliente`, `abono_cliente`; `metodo_pago` ∈ `efectivo`, `tarjeta`, `sinpe`. `cliente_id` es obligatorio en préstamos y abonos (lo valida la API). `idempotency_key` es única y nula si no se envía. Solo tiene `created_at`. Índices `(turno_id, tipo)` y `(cliente_id, tipo)`.

### `ventas`

| Columna | Notas |
|---|---|
| `numero_ticket` | **Folio global único** que nunca reinicia. Sirve para auditoría. |
| `numero_dia` | Número visible del tiquete; reinicia cada día (migración del 25/11). |
| `idempotency_key` | Única y nula si no se envía. Evita ventas duplicadas por reintento. |
| `turno_id`, `usuario_id`, `cliente_id` | FK (`restrictOnDelete`). |
| `total` | Lo calcula el servidor con los precios de la base. |
| `estado` | `completada`, `en_espera` (ticket guardado sin cobrar) o `anulada`. |
| `motivo_anulacion`, `anulada_por_usuario_id`, `fecha_anulacion` | Auditoría de anulaciones. |
| `created_at` | **Fecha real de la venta.** Los cortes del día y los reportes filtran por ella. |

Índices: `(turno_id, estado)`, `(cliente_id, estado)`, `(estado, created_at)` y `created_at`.

### `detalle_ventas`
Líneas del tiquete, sin timestamps. `producto_id` es nulo en un **artículo común** (venta sin código). `descripcion_producto`, `precio_unitario` y `costo_unitario_historico` son **copias** del momento de la venta: el tiquete y la ganancia no cambian si después se edita el producto. FK a `ventas` con `cascadeOnDelete`. Índices `venta_id` y `producto_id`.

### `pagos_venta`
Uno o varios pagos por venta (pago mixto). `metodo_pago` ∈ `efectivo`, `tarjeta`, `sinpe`, `credito`. `monto_recibido` y `vuelto_entregado` son opcionales e informativos. `cascadeOnDelete` desde `ventas`. Índice `(venta_id, metodo_pago)`.

### `personal_access_tokens`
Tabla estándar de Laravel Sanctum. Cada ingreso borra los tokens anteriores del usuario y crea uno nuevo, que vence a las 20 h (`config/sanctum.php`).

## 4.4 Migraciones en orden

| # | Archivo | Qué hace | Por qué |
|---|---|---|---|
| 1 | `2026_11_17_152759_create_usuarios_table` | Crea `usuarios`. | Operadores con rol. |
| 2 | `2026_11_17_152800_create_configuracion_sistema_table` | Crea `configuracion_sistema`. | Configuración editable sin tocar archivos. |
| 3 | `2026_11_17_152801_create_departamentos_table` | Crea `departamentos`. | Proveedores. |
| 4 | `2026_11_17_152802_create_productos_table` | Crea `productos` con sus índices. | Catálogo. |
| 5 | `2026_11_17_152803_create_movimientos_inventario_table` | Crea el kardex. | Trazabilidad de existencias. |
| 6 | `2026_11_17_152804_create_clientes_table` | Crea `clientes`. | Fiado. |
| 7 | `2026_11_17_152805_create_turnos_caja_table` | Crea `turnos_caja`. | Turnos y arqueo. |
| 8 | `2026_11_17_152806_create_movimientos_caja_table` | Crea `movimientos_caja`. | Entradas, salidas, préstamos y abonos. |
| 9 | `2026_11_17_152807_create_ventas_table` | Crea `ventas`. | Encabezado del tiquete. |
| 10 | `2026_11_17_152808_create_detalle_ventas_table` | Crea `detalle_ventas`. | Líneas. |
| 11 | `2026_11_17_152809_create_pagos_venta_table` | Crea `pagos_venta`. | Pagos mixtos. |
| 12 | `2026_11_17_165833_create_personal_access_tokens_table` | Tabla de Sanctum. | Tokens de sesión. |
| 13 | `2026_11_20_000001_add_performance_indexes_to_panpos` | **Rendimiento:** índices `ventas(estado, created_at)` y `detalle_ventas(producto_id)`. | Reportes por fecha y ranking por producto sin recorrer tablas completas. |
| 14 | `2026_11_20_000002_harden_ventas_and_turnos_integrity` | **Integridad:** agrega `ventas.idempotency_key` (única) y, solo en SQLite, el índice parcial único `turnos_caja_un_solo_abierto_idx ON turnos_caja(estado) WHERE estado = 'abierto'`. | Ventas sin duplicados por reintento, y la base misma impide dos turnos abiertos aunque falle la validación de la aplicación. |
| 15 | `2026_11_23_000001_add_idempotency_to_movimientos_caja` | **Idempotencia:** `movimientos_caja.idempotency_key` (única) e índice `(cliente_id, tipo)`. Verifica si ya existen antes de crearlos. | Que un reintento de entrada, salida, préstamo o abono no se cobre dos veces; el índice acelera el estado de cuenta. |
| 16 | `2026_11_25_000001_add_numero_dia_to_ventas` | **Número del día:** `ventas.numero_dia` e índice `ventas.created_at`. **Rellena** las ventas existentes numerándolas por día calendario (orden `created_at`, `id`, en bloques de 500, dentro de una transacción). | El cajero ve tiquetes #1, #2… cada día en lugar de un folio que crece sin fin. |
| 17 | `2026_11_29_000001_add_numero_dia_to_turnos_caja` | **Número del día:** `turnos_caja.numero_dia`, rellenado por fecha de apertura. | Mostrar "Turno #2 de hoy" en lugar del id histórico. |
| 18 | `2026_12_11_000002_add_efectivo_dejado_caja_to_turnos_caja` | **Arrastre de caja:** `turnos_caja.efectivo_dejado_caja` (opcional). No toca datos guardados. Mismo esquema que CajaPOS. | Saber cuánto pasa al turno siguiente y cuánto va a la caja fuerte. |
| 19 | `2026_12_11_000003_add_diferencia_apertura_to_turnos_caja` | **Alerta entre turnos:** `turnos_caja.diferencia_apertura` (opcional). No toca datos guardados. Mismo esquema que CajaPOS. | Guardar cuando el cajero entrante abre con un monto distinto a lo dejado. |

Las migraciones 15 a 19 usan `Schema::hasColumn` / `Schema::hasIndex` para poder **ejecutarse de nuevo sin fallar**. Es importante porque el lanzador y el actualizador de Windows corren `migrate --force` en la caja (ver [10-windows.md](10-windows.md)). Todas tienen `down()`. Si se revirtió alguna vez en producción: no determinado.

## 4.5 Garantías de integridad

- **Un solo turno abierto:** se controla en dos niveles. La aplicación lo hace en `TurnoCajaService::abrirTurno` (`lockForUpdate`) y la base con el índice parcial único (migración 14). En otro motor distinto de SQLite el índice no se crea.
- **Sin ventas duplicadas:** `ventas.idempotency_key` y `movimientos_caja.idempotency_key` son únicas.
- **Sin borrar historia:** casi todas las FK son `restrictOnDelete`. Productos, clientes, proveedores y usuarios con historial se **desactivan** en lugar de borrarse, y a productos y usuarios se les renombra el código o usuario con un sufijo `_DEL_<id>_<timestamp>` / `_del_<id>_<timestamp>` para liberar el valor único.
- **Precios congelados:** `detalle_ventas` guarda descripción, precio y costo del momento de la venta.

## 4.6 Datos iniciales (`DatabaseSeeder`)

`php artisan db:seed` (lo usa `empaquetar_windows.sh` para la base de una instalación nueva) crea con `firstOrCreate`, sin duplicar si se corre de nuevo:

- Usuario `admin` / `admin123`, rol administrador. Se debe cambiar al instalar.
- Configuración inicial: `nombre_negocio = 'Panadería'`, `simbolo_moneda = '₡'`, módulos activos, botones rápidos activos, `impresion_escpos_activa = '0'`, `ancho_papel_mm = '80'`, `nombre_impresora = 'POS-80'`, `ruta_respaldo_local` = `storage/app/backups`, rutas de USB y Excel vacías.
- Proveedores de ejemplo: "Panadería Propia", "Coca-Cola", "Dos Pinos" y "Abarrotes".
- Productos de ejemplo `01` "Baguette Tradicional" y `02` "Promo 3 Baguettes", sin control de existencia y con botón rápido.

`ruta_respaldo_local` se siembra **vacía**: cada instalación usa su propio `storage/app/backups`. **Por qué:** la base del instalador se siembra en el equipo de desarrollo, y antes quedaba guardada la ruta de esa máquina. Las bases sembradas con versiones anteriores pueden traer esa ruta; en Windows, si empieza con `/`, `BackupService` la descarta y usa `storage/app/backups` (ver [09-confiabilidad.md](09-confiabilidad.md)).
