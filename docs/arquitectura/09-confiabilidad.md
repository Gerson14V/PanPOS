# 9. Confiabilidad y rendimiento

La caja es una sola PC con Windows 10, Core i3 y 4 GB de RAM, sin servidor ni internet. Si la base de datos se daña o una venta se duplica, nadie más lo nota a tiempo. Este capítulo reúne las defensas que tiene el sistema, en qué archivo está cada una y por qué existe.

## 9.1 Respaldos de la base de datos

```mermaid
flowchart LR
    subgraph Disparadores
      A[Primer ingreso del día<br/>POST sistema/respaldo-diario]
      B[Cierre de turno<br/>POST turnos/id/cerrar]
      C[Botón manual<br/>POST sistema/backup]
      D[Lanzador antes de migrar<br/>Iniciar_PanPOS.vbs]
      E[Actualizador<br/>actualizar_panpos.ps1]
    end
    A --> BS[BackupService::generarRespaldo<br/>VACUUM INTO]
    B --> BS
    C --> BS
    BS --> L[(ruta_respaldo_local<br/>o storage/app/backups<br/>máx. 60 archivos)]
    BS -->|si existe y es escribible| U[(ruta_respaldo_usb)]
    D --> R1[(respaldos_actualizacion/<br/>antes_de_iniciar_*.sqlite<br/>+ -wal + -shm)]
    E --> R2[(respaldos_actualizacion/fecha/app<br/>copia completa de app/)]
```

| Respaldo | Cuándo | Cómo | Dónde | Archivo |
|---|---|---|---|---|
| **Diario** | Una vez al día, 3 s después del primer ingreso | `VACUUM INTO` | Local y USB | `panpos_diario_<fecha>.sqlite` |
| **Cierre de turno** | Cada cierre | `VACUUM INTO` | Local y USB | `panpos_cierre_turno_<fecha>.sqlite` |
| **Manual** | Botón en Configuración (solo administradores) | `VACUUM INTO` | Local y USB | `panpos_manual_<fecha>.sqlite` |
| **Antes de iniciar** | Cuando el lanzador regenera las cachés: primera vez, carpeta movida o después de instalar | Copia del archivo con el servidor detenido | `C:\PanPOS\respaldos_actualizacion\` | `antes_de_iniciar_<sello>.sqlite` (+`-wal`, `-shm`) |
| **Antes de actualizar** | Cada actualización | `robocopy` de toda la carpeta `app\` (incluida la base) | `C:\PanPOS\respaldos_actualizacion\<fecha>\` | Carpeta completa |

**Por qué `VACUUM INTO` y no copiar el archivo:** con WAL activo y el servidor sirviendo, copiar `database.sqlite` a mano puede capturar un estado a medias: los últimos cambios viven en el archivo `-wal`. `VACUUM INTO` genera una **copia consistente y compactada** mientras la base está en uso.

**Detalles:**
- **Respaldo diario aparte del ingreso** (`UsuarioConfigController::respaldoDiario`): está en su propia petición para que el ingreso nunca espere la copia. El frontend la envía 3 s después de ingresar, con 120 s de tiempo límite. Nunca lanza error: ante un fallo lo deja en el log y devuelve `null`. **Por qué existe:** un turno puede quedar abierto varios días sin cierre, y sin este respaldo esos días no tendrían copia.
- **Rotación:** se conservan los **60** respaldos locales más recientes (`MAX_RESPALDOS_LOCALES`), aunque la ruta tenga `[ ]`; la carpeta USB no se rota.
- **Nombres únicos:** si dos respaldos caen en el mismo segundo, el segundo lleva `-2` (antes `VACUUM INTO` fallaba y se perdía).
- **USB:** si la llave está conectada pero falta la subcarpeta configurada, se crea. La copia va primero a un `.tmp` y luego se renombra, para que sacar la llave a mitad de la copia no deje un respaldo cortado. Si la llave no está conectada, no se crean carpetas, se anota una advertencia en el log y el respaldo local se hace igual.
- **Al cerrar turno, un respaldo fallido no impide el cierre:** el turno queda cerrado y la respuesta trae una advertencia (`TurnoCajaController::cerrar`).
- **Ruta de respaldo inválida en Windows:** si `ruta_respaldo_local` empieza con `/` (quedó con una ruta de Linux del seeder de versiones anteriores), se usa `storage/app/backups`. Desde la versión 1.2.0 el seeder la deja vacía.
- **Rutas seguras:** la API rechaza rutas de respaldo o Excel dentro de `public/` (quedarían descargables por HTTP), comparando la carpeta completa y resolviendo enlaces. Una ruta como `C:\Users\Public\...` es válida. Si una ruta es inválida, no se guarda ningún cambio de esa pantalla.
- **Un respaldo manual fallido explica el motivo** (por ejemplo, "disco lleno") con 422 en lugar de un error 500.

## 9.2 Integridad de las operaciones

- **Transacciones con bloqueo de fila** en todo lo que mueve dinero o existencias. `VentaService` usa hasta 3 reintentos ante bloqueos. Con SQLite en modo `IMMEDIATE`, las escrituras quedan serializadas.
- **`synchronous = FULL`:** lo confirmado está en disco. Un apagón no pierde la última venta.
- **Validaciones del servidor**, aunque la interfaz ya valide: precio tomado de la base, existencia suficiente, turno abierto, suma de pagos igual al total, abono ≤ deuda, salida ≤ efectivo, cliente activo para fiar o prestar.
- **Un solo turno abierto,** garantizado también por un índice parcial único en la base.
- **El saldo del cliente se recalcula desde el libro** (`recalcularSaldoCliente`) en ventas a crédito y anulaciones, para evitar desvíos acumulados.
- **Escritura atómica del Excel** (`.tmp` y luego renombrar): si Excel tiene el archivo abierto o falla el disco, el archivo anterior queda intacto.

## 9.3 Idempotencia: cobrar una sola vez aunque se reintente

**Problema:** el servidor es de un solo hilo y la PC es lenta. Una venta puede guardarse en el servidor y perder la respuesta (tiempo agotado). Si el cajero vuelve a presionar Cobrar, se registraría dos veces.

**Solución, en tres capas:**

```mermaid
sequenceDiagram
    participant UI as Caja (React)
    participant API as Laravel
    participant DB as SQLite
    UI->>UI: Al abrir el cobro: clave = venta-<UUID>
    UI->>API: POST /ventas {idempotency_key: clave, ...}
    API->>DB: ¿existe venta con esa clave? → no → la crea
    DB-->>API: OK
    API--xUI: (la respuesta se pierde: tiempo agotado)
    UI->>UI: postConReintento: sin respuesta → espera 800 ms
    UI->>API: POST /ventas {misma clave}
    API->>DB: ¿existe venta con esa clave? → sí
    API-->>UI: 201 con la MISMA venta (no crea otra)
```

1. **Clave por operación** en el frontend (`generarClaveIdempotencia`): la clave se genera **al abrir el modal**, no al enviar. Si el cajero reintenta, la clave es la misma.
2. **Reintento automático solo ante falta de respuesta** (`postConReintento`): 2 reintentos (800 ms y 1600 ms). Si el servidor **respondió** con un error, no se reintenta.
3. **Servidor:** `idempotency_key` es **única** en la base (`ventas` y `movimientos_caja`). Antes de crear y otra vez dentro de la transacción, el servicio busca la clave y, si existe, devuelve el registro existente.

Se aplica a ventas, entradas y salidas de caja (F7/F8) y préstamos y abonos de clientes. Las pruebas `test_venta_usa_precio_de_bd_es_idempotente...` y `test_movimiento_de_caja_reintentado_no_se_duplica` lo verifican.

**Protecciones complementarias en la interfaz:**
- `BotonAccion` se bloquea mientras procesa, para que un doble clic no envíe dos veces.
- Los botones rápidos ignoran un segundo clic sobre el mismo botón antes de 250 ms.

## 9.4 Servidor de un solo hilo

En producción PanPOS corre con el **servidor integrado de PHP** (`php -S 127.0.0.1:8000 … server.php`), que **atiende una petición a la vez**. Consecuencias y medidas:

| Consecuencia | Medida |
|---|---|
| Una petición lenta bloquea a las demás | Consultas livianas dedicadas: `GET turnos/{id}/efectivo` en lugar del corte completo para mostrar el efectivo. Tras cada venta, `productos_actualizados` y `cliente_actualizado` evitan recargar los catálogos. |
| Peticiones extra en la primera carga pueden perderse | La fuente de íconos va incrustada en el CSS (plugin `iconosIncrustados` de Vite). |
| El respaldo diario compite con el ingreso | Va aparte, 3 s después, y no bloquea el ingreso. |
| Una respuesta lenta puede llegar después de una más nueva | Contadores de consulta en Corte, Reportes y Clientes descartan respuestas viejas. |
| PHP puede caerse | El **supervisor** (`panpos_supervisor.cmd`) lo reinicia en 1 s, con un máximo de 5 fallos seguidos (ver [10-windows.md](10-windows.md)). |
| Dos ventanas con el mismo usuario se cierran la sesión mutuamente (cada ingreso revoca los tokens previos) | El lanzador garantiza **una sola ventana** de PanPOS. |

**Por qué no Apache o Nginx:** son servicios de Windows que instalar, configurar y mantener en una PC sin soporte técnico cercano. Para una caja con un solo usuario a la vez, un hilo alcanza si cada petición es rápida, y OPcache lo logra.

## 9.5 Optimizaciones para 4 GB de RAM y Core i3

**PHP (`windows/php-panpos.ini`):**
- **OPcache** activo (`zend_extension = opcache`): el código se compila una vez por arranque. `opcache.validate_timestamps=0` (no revisa los archivos en cada petición), 48 MB de memoria y JIT desactivado (inestable y con consumo extra en Windows).
- `realpath_cache_size = 2048K` y `realpath_cache_ttl = 3600`: Windows es lento resolviendo rutas.
- `memory_limit = 128M`, errores solo al log (`display_errors = Off`).
- Los comandos `artisan` del lanzador corren con `-d opcache.enable_cli=0` para no reservar la memoria de OPcache en procesos cortos.

**Laravel:**
- `composer install --no-dev --classmap-authoritative` (en `scripts/preparar_app.sh`): el autoloader no busca archivos en disco.
- `php artisan optimize`: cachés de configuración, rutas, eventos y vistas. El marcador `bootstrap/cache/panpos_ruta.txt` permite regenerarlas solo si cambia la carpeta.
- Sanctum con `last_used_at => false`: no escribe en la base en cada petición. Con `synchronous=FULL`, cada escritura obligaba a sincronizar el disco y volvía lentas hasta las lecturas.
- `guard => []`: no consulta la sesión web en cada petición.
- bcrypt con costo 10, y las contraseñas con costo mayor se vuelven a cifrar al ingresar (con costo 12 el ingreso tardaba mucho).
- SQLite con `cache_size` de unos 8 MB y `temp_store = MEMORY`.
- Índices para las consultas frecuentes (ver [04-base-de-datos.md](04-base-de-datos.md)); `obtenerFechasConTurnos` limita la búsqueda a 120 días.

**Navegador (`Iniciar_PanPOS.vbs`):** Edge en modo `--app` con un perfil propio (`browser_profile`) y opciones de bajo consumo:
- `--disable-gpu` y `--disable-gpu-compositing`: sin el proceso de GPU (unos 100 a 150 MB menos), y evitan cierres por controladores de video integrados antiguos.
- `--disable-extensions`, `--disable-sync`, `--disable-background-mode`, `--disable-background-networking`, `--disable-component-update` y `--disable-features=…` (barra lateral, compras, traductor, etc.).
- Caché de disco de 32 MB, caché de medios de 1 MB y `--js-flags="--max-old-space-size=256"`.

**Frontend:**
- Sin librerías de gráficos ni de enrutamiento.
- Los sonidos se generan con Web Audio y liberan sus nodos al terminar.
- Un solo iframe de impresión reutilizado.
- El catálogo se actualiza en memoria en lugar de volver a descargarse.

## 9.6 Recuperación ante fallas de la interfaz o la sesión

| Falla | Qué pasa |
|---|---|
| La ventana se cierra con la X o Alt+F4 | `beforeunload` pide confirmar. Si se confirma, el carrito queda en `localStorage` y el token también. |
| Se vuelve a abrir con el turno en curso | Se recupera la sesión y pregunta "¿Desea continuar el turno o abrir uno nuevo?". El carrito se restaura. |
| Se vuelve a abrir sin turno | Pide ingresar de nuevo (la sesión recordada se cierra). |
| El token vence (20 h) o se ingresa en otra ventana | 401: vuelve a la pantalla de ingreso conservando el carrito. |
| El turno se cerró o abrió en otra ventana | Un 422 con clave `turno` hace que la caja consulte el turno real. |
| Un error de React tumba la pantalla | `ErrorBoundary`: "Sus ventas ya cobradas están seguras", con opción de recargar o limpiar el carrito. |
| PHP se cae | El supervisor lo reinicia. Si falla 5 veces seguidas, se detiene y el error queda en `php_error.log`. |
| Se cierra un turno con tickets en espera | Se anulan automáticamente con un motivo explícito. |
