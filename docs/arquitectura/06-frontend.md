# 6. Frontend (React + TypeScript)

El frontend vive en `frontend/`. Es una **SPA de React 19 escrita en TypeScript y compilada con Vite 8**. Usa Bootstrap 5 para la maquetación, Bootstrap Icons para los íconos y Axios para hablar con la API. No usa enrutador (React Router): los módulos se cambian con un estado (`moduloActivo`) y con las teclas F1 a F4.

```mermaid
flowchart TD
    main[main.tsx] --> EB[ErrorBoundary]
    EB --> App[App.tsx]
    App --> PP[PosProvider<br/>context/PosContext.tsx]
    PP --> ML[MainLayout]
    ML --> LTM[LoginTurnoModal]
    ML --> NAV[Barra superior + módulos]
    NAV --> V[ModuloVentas F1]
    NAV --> CL[ModuloClientes F2]
    NAV --> PI[ModuloProductosInventario F3]
    NAV --> PR[ModuloProveedores F4]
    NAV --> CR[ModuloCorteReportes]
    NAV --> CF[ModuloConfiguracion<br/>solo admin]
    PP <-->|api/client.ts| API[(API /api)]
```

## 6.1 Arranque

| Archivo | Qué hace |
|---|---|
| `index.html` | Página única con `<div id="root">`, los íconos (`/icon-256.png`, `/icon-64.png`, `/favicon.ico`) y el título de la ventana. **El lanzador de Windows busca la ventana por el comienzo de ese título** ("PanPOS - Panader…"), así que cambiarlo exige revisar `windows/Iniciar_PanPOS.vbs` (ver [10-windows.md](10-windows.md)). Al empaquetar se renombra a `public/pos.html`. |
| `src/main.tsx` | Importa el CSS de Bootstrap, Bootstrap Icons y `theme-bakery.css`, y monta `<App />` dentro de `StrictMode` y `ErrorBoundary`. |
| `src/App.tsx` | `App` envuelve todo en `PosProvider`; `MainLayout` dibuja la barra, el modal de ingreso y el módulo activo (ver 6.4). |
| `vite.config.ts` | Plugin propio **`iconosIncrustados`**: quita del CSS de Bootstrap Icons la fuente `.woff` y deja solo `.woff2`, y `assetsInlineLimit` incrusta esa fuente en el CSS. **Por qué:** con el servidor de PHP de un solo hilo, la petición aparte de la fuente a veces se perdía en la primera carga y los íconos salían como cuadros. Así hay cero peticiones extra. |
| `eslint.config.js` | ESLint con `@eslint/js`, `typescript-eslint`, `react-hooks` y `react-refresh` para `**/*.{ts,tsx}`; ignora `dist`. |
| `tsconfig.json`, `tsconfig.app.json`, `tsconfig.node.json` | Configuración por referencias. `tsconfig.app.json` apunta a ES2023 con `noUnusedLocals`, `noUnusedParameters` y `noFallthroughCasesInSwitch`. **No activa `strict`.** |
| `package.json` | Scripts `dev`, `build` (`tsc -b && vite build`), `lint` y `preview`. Dependencias: `react`, `react-dom`, `axios`, `bootstrap` y `bootstrap-icons`. |
| `public/` | `favicon.ico`, `icon-64.png`, `icon-256.png` y `baguettes.png` (marca de agua del fondo, la usa `theme-bakery.css`). |

En desarrollo, la API se llama en `http://127.0.0.1:8000/api` (`import.meta.env.DEV`). En producción se usa `/api`, en el mismo origen, porque Laravel sirve la SPA.

## 6.2 Cliente API (`src/api/client.ts`)

- **`api`**: instancia de Axios con `timeout` de 20 s y encabezados JSON. Un interceptor de petición agrega `Authorization: Bearer <token>`.
- **`setAuthToken` / `getAuthToken`**: guardan el token en **`localStorage`** con la clave `panpos_auth_token`. **Por qué `localStorage` y no `sessionStorage`:** si se cierra la ventana durante un turno, al volver la sesión sigue y se pregunta si continuar el turno. Si el almacenamiento está bloqueado, la sesión dura mientras la ventana esté abierta.
- **Interceptor de respuesta:**
  - Un **401** (salvo en el ingreso) borra el token y emite el evento `panpos:sesion-expirada`. `PosContext` vuelve a la pantalla de ingreso y **conserva el carrito**.
  - Un **422** con error en `turno` o `turno_id` emite `panpos:turno-desactualizado`. `PosContext` consulta el turno real (`GET /turnos/activo`), por si se cerró o abrió en otra ventana.
- **`generarClaveIdempotencia(prefijo)`**: `prefijo-<crypto.randomUUID()>`, o una combinación de fecha y número aleatorio si el navegador no tiene `randomUUID`.
- **`esErrorDeConexion(err)`**: `true` si Axios no obtuvo respuesta (servidor caído u ocupado, o tiempo agotado).
- **`postConReintento(url, data, {reintentos = 2})`**: POST que **se reintenta solo si no hubo respuesta**, esperando 800 ms y 1600 ms. **Solo se usa con operaciones que llevan `idempotency_key`** (ventas, movimientos de caja, operaciones de crédito): si el primer intento sí se guardó, el servidor devuelve el mismo registro.
- **`ErrorApi`**: tipo del error de Axios con el formato de Laravel (`{message, errors}`).
- **`mensajeError(err, porDefecto)`**: traduce cualquier error a un mensaje para la caja:
  - Sin conexión o tiempo agotado: aviso específico ("Revise si la operación quedó registrada antes de repetirla").
  - 401, 403, 429 y ≥ 500: mensaje fijo.
  - Cualquier otro: primer mensaje de `errors`, o `message`, o el texto por defecto.

## 6.3 Estado global: `PosContext` (`src/context/PosContext.tsx`)

Un único contexto de React (`PosProvider` + `usePos()`) guarda el estado que comparten todos los módulos:

| Estado | Contenido |
|---|---|
| `usuario` | Usuario autenticado o `null`. `setUsuario(null)` también borra el token. |
| `turno` | Turno abierto o `null`. |
| `productos`, `departamentos`, `clientes`, `configuracion` | Catálogos en memoria. |
| `carrito` | Líneas del tiquete en curso (`ItemCarrito[]`). |
| `decidirTurno` | `true` cuando hay que preguntar "¿Desea continuar el turno o abrir uno nuevo?". |
| `restaurandoSesion` | `true` mientras se verifica el token guardado al abrir el programa. |

**Funciones expuestas:**
- **`recargarCatalogos()`**: pide en paralelo productos, proveedores, clientes, configuración y turno activo. Sincroniza el carrito con los precios y existencias nuevos. Devuelve el turno abierto, `null` si no hay, o `undefined` si falló.
- **`agregarAlCarrito(prod, cantidad)`**: valida existencia si el producto la controla (cuenta lo que ya está en el carrito). Suma a la línea existente o crea una nueva. Devuelve un mensaje de error o `null`.
- **`agregarArticuloComun(descripcion, precio, cantidad)`**: línea sin producto (`producto_id: null`, código `COMUN`).
- **`cambiarCantidadCarrito(uid, n)`**: si `n ≤ 0`, elimina la línea; si supera la existencia, la recorta al máximo y avisa.
- **`eliminarDelCarrito`**, **`reemplazarCarrito`** (para recuperar un ticket en espera) y **`limpiarCarrito`**.
- **`aplicarStockActualizado(lista)`**: aplica en memoria las existencias que devolvió la API tras vender o anular, **sin volver a descargar el catálogo**.
- **`actualizarSaldoCliente(cliente)`**: actualiza el saldo de un cliente en memoria (así la lista de Clientes refleja el fiado al instante).
- **`setTurno(t)`**: si el carrito guardado pertenecía a **otro turno**, lo vacía.

**Comportamientos importantes:**
- **Respaldo del carrito:** cada cambio del carrito se guarda en `localStorage` (`panpos_carrito_respaldo`) junto con el `turno_id`. Si la ventana se cierra o se cae, el tiquete en curso se recupera. Un carrito de un turno anterior se descarta.
- **Carrito sincronizado con el catálogo** (`sincronizarCarritoConProductos`): actualiza precio, nombre y existencia de cada línea; quita las de productos que ya no existen o se agotaron, y recorta cantidades.
- **Restaurar la sesión al abrir:** si hay token, llama a `GET /auth/me` y recarga los catálogos.
  - Con un turno abierto, entra y activa `decidirTurno`.
  - Sin turno abierto, cierra la sesión (`/auth/logout`) y pide ingresar de nuevo.
  - Si no se pudieron cargar los catálogos, descarta el token y pide ingresar de nuevo, para no entrar con la caja vacía.
  - Sin token o si el token es inválido, carga `GET /sistema/publico` para la pantalla de ingreso.
- **Respaldo diario en segundo plano:** **3 s** después de ingresar envía `POST /sistema/respaldo-diario` (con un tiempo límite de 120 s) para no competir con las primeras peticiones al servidor de un solo hilo.
- Fija `data-bs-theme="light"`: el sistema siempre usa tema claro. La columna `usuarios.tema_preferido` existe en la base y en el tipo `Usuario`, pero ningún componente la usa.

## 6.4 Diseño general (`App.tsx` → `MainLayout`)

- **Barra superior:** nombre del negocio, botones de módulo (**F1 Ventas**, **F2 Clientes / Fiados** solo si `modulo_clientes_activo = '1'`, **F3 Productos/Inventario**, **F4 Proveedores**, **Corte y Reportes** y **Configuración** solo para administradores), el nombre y rol del usuario, y el botón **Salir**.
- **Módulo visible:** si se pide un módulo no permitido (Configuración siendo cajero, o Clientes desactivado), se muestra Ventas.
- **Aviso al cerrar la ventana:** con sesión iniciada, registra `beforeunload`, y Edge pregunta "¿Quieres salir de este sitio?" al presionar la X o Alt+F4.
- **Franja de turno viejo:** si el turno se abrió otro día, muestra "El turno #N está abierto desde el … Se recomienda cerrar el turno al final de cada día", con un botón "Ir al corte". La fecha de hoy se recalcula cada 5 minutos.
- **Salir:**
  - Sin turno: cierra la sesión.
  - Con turno: pide el efectivo esperado (`GET /turnos/{id}/efectivo`, consulta liviana) y abre el modal **"Cerrar Turno y Salir del Sistema"**. Pide el efectivo contado y cuánto dejar en caja (`DejarEnCaja`), muestra sobrante o faltante en vivo, y luego cierra el turno, vacía el carrito, cierra la sesión e informa el resultado del respaldo y del Excel.

## 6.5 Ingreso y turno (`components/LoginTurnoModal.tsx`)

Es un modal de pantalla completa que bloquea el POS hasta que hay usuario, turno y ninguna pregunta pendiente. El panel izquierdo muestra el nombre del negocio y el estado del sistema (turno en curso y artículos del carrito restaurados). El panel derecho muestra **uno de cinco paneles**, cada uno con su propia `key` para que React lo monte de cero y el `autoFocus` funcione siempre:

1. **"Recuperando sesión…"** mientras `restaurandoSesion`.
2. **Ingreso** (`key="login"`):
   - El campo de contraseña es `type="text"` con la clase `.panpos-clave`, que lo enmascara por CSS. **Por qué:** con `type="password"`, Edge autocompletaba la contraseña guardada de **otro** cajero y el ingreso fallaba.
   - Avisa si **Bloq Mayús** está activo y si se usa el teclado numérico con **Bloq Num** apagado (en ese caso bloquea la tecla).
   - El ingreso tiene un tiempo límite de 60 s, porque la primera petición tras encender la PC puede tardar.
   - Después de ingresar, recarga los catálogos y, si hay un turno abierto, activa la pregunta. Si los catálogos no cargan, no entra: muestra "No se pudieron cargar los datos de la caja desde el servidor" y pide intentar de nuevo.
3. **Decisión** (`key="decision"`): "Turno en curso — ¿Desea continuar el turno o abrir uno nuevo?" con los botones **"Sí, continuar"** y **"No, hacer turno nuevo"**.
4. **Cierre para turno nuevo** (`key="cierre"`): pide el efectivo contado (muestra el esperado) y cuánto dejar en caja, cierra el turno, vacía el carrito y pasa a la apertura.
5. **Apertura** (`key="apertura"`):
   - El fondo inicial se prellena con **lo que dejó en caja el turno anterior** (`efectivo_dejado_anterior` de `GET /turnos/activo`) y muestra "El turno anterior dejó ₡X en caja". Sin ese dato, viene de `fondo_inicial_sugerido` o, si no está configurado, es 10000. Es editable: si el monto es distinto a lo dejado, avisa en amarillo que quedará como alerta de arqueo entre turnos.
   - Si ya se cerró un turno **hoy**, pide confirmar antes de abrir otro, para evitar abrir uno por error después del cierre del día.
   - "Volver" cierra la sesión.

## 6.6 Módulos

### F1 Ventas (`components/ModuloVentas.tsx`)
Es la pantalla principal de la caja.
- **Buscador / lector de código de barras:**
  - El foco vuelve siempre al buscador cuando no hay un modal abierto. Hacer clic en una zona vacía también lo enfoca (`mantenerFocoEnLector`).
  - Enter busca primero el **código exacto**; un solo dígito se completa con cero (`1` → `01`).
  - Después busca por nombre: un único resultado se agrega; varios muestran sugerencias que se eligen con ↑ ↓.
  - **`3*código`** agrega 3 unidades.
  - El buscador **no** tiene `autoFocus`. **Por qué:** le robaba el foco a la pantalla de ingreso y lo que se escribía como contraseña iba al buscador oculto.
- **Teclado global:** si el foco no está en un campo, las teclas que envía el lector se redirigen al buscador.
- **Tabla del tiquete:** botones − / + y campo de cantidad (`cambiarCantidadCarrito`), eliminar línea, existencia y botón "Vaciar Ticket".
- **Botones rápidos:** los productos con `mostrar_boton_rapido` (si `panel_botones_rapidos = '1'`) muestran precio y una alerta "Quedan N" o "Agotado" cuando la existencia es ≤ 5. **Un segundo clic sobre el mismo botón antes de 250 ms se ignora.** **Por qué:** un mouse gastado o un doble clic agregaban dos productos.
- **Artículo común:** modal con descripción (por defecto "Pan / Repostería"), precio y cantidad.
- **Cobro (F12):**
  - Métodos: efectivo, SINPE, tarjeta, crédito o mixto.
  - En efectivo: billetes rápidos (₡1000 a ₡20 000), "pago exacto" y cálculo de vuelto.
  - Pago mixto: los cuatro montos deben sumar el total exacto.
  - Crédito: exige elegir cliente y muestra una advertencia (no bloquea) si la deuda resultante supera `limite_credito_default`.
  - La casilla "Imprimir tiquete" viene marcada si `impresion_escpos_activa = '1'`.
  - Al abrir el modal se genera la `idempotency_key` de esa venta, y el envío usa `postConReintento`.
  - El cliente se envía solo si hay crédito o si se guarda en espera.
  - Tras cobrar: limpia el carrito, aplica existencias y saldo, suena, imprime o muestra el botón "Imprimir tiquete", e informa el vuelto.
- **En espera:** guarda el tiquete sin cobrar (`estado: en_espera`). **F6 Recuperar** lista los tiquetes en espera del turno y carga uno en el carrito (`venta_en_espera_id`). Si ese tiquete ya no existe (por ejemplo, se anuló al cerrar el turno), se cobra como venta nueva.
  - Si el tiquete actual tiene artículos, pregunta antes de reemplazarlo.
  - Usa el **precio vigente** del catálogo (el servidor cobra con ese precio y la suma de pagos debe coincidir).
  - **Omite** los productos eliminados (no los convierte en artículo común, que se vendería sin descontar existencias) y los agotados, y recorta las cantidades a la existencia disponible. Avisa qué se omitió o ajustó; si no queda ningún producto, no lo recupera.
- **F7 Entrada / F8 Salida:** registran un movimiento de caja en efectivo con concepto. La salida muestra antes el efectivo disponible. Cada vez que se abren, el monto y el concepto empiezan vacíos, y el monto acepta céntimos.
- **Ventas del día:** se cargan por fecha real (`GET /ventas?fecha=hoy`), con filtro por estado y totales por método. Permite reimprimir (marca "COPIA") y **anular** tiquetes no anulados del turno actual, pidiendo motivo con `window.prompt`.

### F2 Clientes / Fiados (`components/ModuloClientes.tsx`)
- Lista de clientes con búsqueda, filtro "solo deudores" y deuda total.
- Estado de cuenta (`GET /clientes/{id}/estado-cuenta`). Usa un contador de consultas para ignorar respuestas viejas si se cambia rápido de cliente.
- Crear y eliminar clientes. Antes de enviar valida que no deba nada. Los errores al registrar un cliente se muestran dentro del modal.
- **Abono** y **préstamo de efectivo** con método efectivo, SINPE o tarjeta. Antes de enviar valida que el abono no supere la deuda y que el préstamo en efectivo no supere el efectivo de la gaveta (la API lo vuelve a validar). Usa `postConReintento` con clave de idempotencia.

### F3 Productos / Inventario (`components/ModuloProductosInventario.tsx`)
- Formulario para crear o editar: código, nombre, proveedor, precio de compra y de venta, control de existencia, existencia inicial y botón rápido.
- "Código corto" pide `GET /productos/sugerir-codigo-corto`, desactiva el control de existencia y marca botón rápido.
- `stock_minimo` no se expone: al crear se envía 0 y al editar no se envía, para conservar el que tenía (por ejemplo, el importado por CSV).
- Lista con búsqueda, filtro por proveedor y "solo sin existencia".
- Modal de **entrada / ajuste / merma** (`POST /productos/{id}/stock`) y eliminar. El modal abre siempre en "Entrada", para que una merma anterior no quede elegida.
- **Auditoría de Stock** (kardex): solo si `habilitar_bitacora_kardex = '1'` **y** el usuario es administrador.

### F4 Proveedores (`components/ModuloProveedores.tsx`)
- Crear, renombrar y eliminar proveedores.
- **Ranking de proveedores** con `GET /reportes/ventas-periodo` y rangos rápidos (hoy, últimos 7 días, mes actual) o fechas libres. Muestra el detalle de productos del proveedor elegido.
- Las columnas de ganancia **solo se muestran a administradores**.

### Corte y Reportes (`components/ModuloCorteReportes.tsx`)
- **Corte de cajero** (turno actual, `GET /turnos/{id}/resumen`) o **Corte del día** (`GET /turnos/corte-dia?fecha=`), con un selector de días (`fechas-disponibles`) etiquetados EN CURSO / CERRADO / SIN CIERRE.
- Secciones: indicadores, dinero en caja (fondo, ventas en efectivo, abonos, entradas, salidas, préstamos, esperado), ingresos de contado, entradas y salidas detalladas (incluidos los abonos y movimientos por SINPE o tarjeta, marcados "fuera de gaveta": se ven, pero no cambian el efectivo esperado), ventas por proveedor, productos más vendidos, anulaciones y turnos del día con su arqueo. En el corte del día, el dinero en caja agrega "Retirado al cerrar turnos" y "Diferencias de apertura entre turnos" cuando no son cero, y la tabla de turnos tiene la columna "Dif. apertura". En el corte de cajero, un aviso amarillo muestra si la apertura fue distinta a lo dejado por el turno anterior, y al estar cerrado muestra lo dejado en caja y lo llevado a la caja fuerte. Los tiquetes de corte incluyen esos datos y un bloque "ALERTA APERTURA" aparte del sobrante o faltante.
- **Cierre de caja:** conteo opcional por **denominaciones de Costa Rica** (billetes de ₡20 000 a ₡1000 y monedas de ₡500 a ₡5) o monto manual, y cuánto dejar en caja para el siguiente turno (prellenado con lo contado; lo demás va a la caja fuerte). Pide confirmación, cierra el turno, imprime el tiquete de corte si la impresión automática está activa (con el resumen definitivo que se pide al servidor después de cerrar, no con el que estaba en pantalla; incluye "Abonos SINPE" y "Abonos Tarjeta" si los hubo), informa el respaldo y el Excel, y cierra la sesión.
- Botones: "Imprimir Corte" (`window.print()`, hoja carta con estilos `@media print`), "Tiquete de Corte" (impresora térmica), "Actualizar Excel Diario (.XLS)" (descarga `reportes/exportar-excel-diario`) y "Actualizar".
- **Reportes y gráficos:** un día, semana, mes o intervalo. Muestra totales, un gráfico de barras **dibujado a mano con SVG y CSS** (por hora si es un día, por día si es un rango; no usa librerías de gráficos), ventas por método de pago y los 10 productos más vendidos. La ganancia se muestra solo a administradores.
- Contadores de consulta (`consultaCorteRef`, `consultaReporteRef`) para que una respuesta lenta no reemplace a la más reciente.

### Configuración (`components/ModuloConfiguracion.tsx`, solo administradores)
Es un menú de tarjetas con secciones. Cada sección edita una copia (`formConfig`) y la guarda con `PUT /configuracion`. Un campo sin valor guardado se muestra vacío, con el valor sugerido como texto de ayuda gris: no se muestra ni se guarda un valor que nadie escribió. Los errores al editar un usuario se muestran dentro del modal.

| Sección | Qué permite | ¿Tiene efecto? |
|---|---|---|
| Opciones habilitadas | Módulo de clientes, panel de botones rápidos, bitácora kardex | Sí |
| Cajeros | Crear, editar (nombre, usuario, contraseña), cambiar rol y eliminar | Sí |
| Base de Datos | Estado y **respaldo manual** (`POST /sistema/backup`) | Sí |
| Facturación Electrónica | Claves `fe_*`, con la etiqueta **"Próximamente"** | **No** (no implementada) |
| Modificar Folios | `folio_sucursal`, `folio_terminal` | **No** (no se usan) |
| Datos y Logotipo del Negocio | Nombre, cédula, teléfono y dirección | Sí (tiquete y pantalla) |
| Ticket | Encabezado y mensaje final | Sí (tiquete) |
| Formas de Pago | Teléfono SINPE receptor y límite de crédito sugerido | Sí (tiquete y advertencia al fiar) |
| Impuestos (IVA) | `iva_porcentaje`, `iva_canasta_basica` | **No** (los precios ya incluyen todo; no se calcula IVA) |
| Corte de Caja | Fondo inicial sugerido | Sí |
| Símbolo de Moneda | `simbolo_moneda` | **No** (la interfaz usa ₡ fijo) |
| Unidades de Medida | Solo texto informativo | — |
| Impresora de Tickets | Impresión automática, **impresión silenciosa**, ancho 58/80 mm, tiquete de prueba | Sí |
| Lector de Códigos | Sonidos de caja y prueba de tonos | Sí |
| Cajón de Dinero | `abrir_cajon_automatico` y una explicación: la gaveta se abre desde el controlador de la impresora | **No** desde PanPOS |
| Respaldo Automático | Rutas local y USB, respaldo manual | Sí |
| Productos: importar / exportar | `components/ProductosCsv.tsx`: exportar el catálogo (descarga el CSV), elegir un CSV, paso "Asignar columnas", vista previa con errores por fila y aplicar. Al terminar recarga el catálogo de Ventas (`recargarCatalogos`). | Sí |

## 6.7 Componentes reutilizables

- **`BotonAccion`**: botón para acciones pesadas. Mientras `cargando` está activo, se bloquea (evita el doble envío), muestra un indicador y, después de **4 s**, cambia al `textoLento` ("Sigue procesando, por favor espere...").
- **`AvisoFlotante`** (+ tipo `Aviso`): aviso flotante que **no desplaza la tabla de venta**. Se cierra solo según el tipo (éxito e información 6 s, advertencia 9 s, error 15 s) y puede llevar un botón de acción (por ejemplo, "Imprimir tiquete").
- **`ErrorBoundary`**: si un error de React tumba la interfaz, muestra "Sus ventas ya cobradas están seguras en la base de datos" con los botones **Recargar Caja** y **Limpiar Carrito y Recargar** (por si el carrito guardado es la causa).

## 6.8 Utilidades

- **`utils/ticket.ts`**:
  - `numeroTicket(v)` devuelve `numero_dia` o, si no existe, `numero_ticket`; `numeroTurno(t)` hace lo mismo con el turno.
  - `generarHtmlTicket` arma el tiquete térmico: negocio, encabezado, cédula y teléfono, número del día y folio, fecha, cajero, cliente, sello "TIQUETE ANULADO", líneas, total, pagos con recibido y vuelto, mensaje final y teléfono SINPE.
  - `generarHtmlCorte` arma el tiquete de corte: totales, métodos, gaveta, contado, diferencia, proveedores y espacio de firma.
  - `imprimirTicket` e `imprimirCorte` imprimen en un **iframe oculto**:
    - Mantienen una sola instancia de iframe para no acumular memoria.
    - Escapan el HTML.
    - Usan `@page` con el ancho del rollo.
    - Devuelven el foco a la caja después de imprimir, porque si queda dentro del iframe, F12, Esc y el lector dejan de funcionar.
    - Limpian el iframe con `onafterprint` o a los 20 s.
- **`utils/sonidos.ts`**: tonos generados con **Web Audio**, sin archivos (funcionan sin internet): `agregado`, `error` y `cobrado`. Desconecta los nodos al terminar para no acumular memoria en turnos largos. `sonidosActivos(config)` lee `sonidos_caja` (activo si no está configurado).
- **`utils/fechaLocal.ts`**: `fechaLocalISO(fecha)` devuelve `YYYY-MM-DD` en la **hora local**. Se usa en vez de `toISOString()`, que da la fecha UTC: en Costa Rica (UTC−6), después de las 18:00 ya devolvería el día siguiente.

## 6.9 Tipos (`src/types/models.ts`)

Tipos de los catálogos (`Usuario`, `Departamento`, `Producto`, `Cliente`, `TurnoCaja`), del carrito (`ItemCarrito`, `PagoItem`) y de las respuestas de la API: `RespuestaVenta`, `StockActualizado`, `ClienteActualizado`, `VentaApi`, `MovimientoCajaApi`, `MovimientoInventarioApi`, `CuentaCliente`, `TurnoDelDia`, `VentaAnulada`, `ResumenCorte`, `RankingProveedor`, `ProductoDeProveedor` y `ReportePeriodo`. `Monto = number | string` porque Laravel entrega los decimales como texto o como número según la consulta.

## 6.10 Tema visual (`src/theme-bakery.css`)

- **Paleta "panadería":** variables `--bakery-*` (crema, café espresso, verde) y `--bs-primary: #5c4033`. Las clases de Bootstrap (`btn-primary`, `bg-primary`, enlaces, formularios…) se redefinen a café porque Bootstrap fija el azul al compilar.
- **Pensado para 1366×768:** reglas `@media (max-width: 1440px)` y `(max-width: 1279.98px)` compactan la barra (los textos `.panpos-nav-extra` se ocultan para que la barra no se parta en dos líneas).
- Marca de agua de baguettes en el fondo, botones crema para las acciones y los botones rápidos, indicadores del corte (`.panpos-kpi`), aviso flotante, franja de turno viejo, barras de desplazamiento discretas, `.panpos-clave` (contraseña enmascarada) y `@media print` para imprimir el corte limpio.

## 6.11 Atajos de teclado

| Tecla | Dónde | Acción |
|---|---|---|
| F1 / F2 / F3 / F4 | Global, también desde el buscador; se ignoran con un modal abierto | Ventas / Clientes / Productos / Proveedores |
| F12 | Ventas | Abrir el cobro (si hay productos) |
| F6 | Ventas | Recuperar ticket en espera |
| F7 / F8 | Ventas | Entrada / salida de efectivo |
| `N*código` + Enter | Buscador | Agregar N unidades |
| ↑ ↓ + Enter | Buscador | Elegir entre sugerencias |
| Esc | Modales (Ventas, Clientes, Productos, Configuración) | Cerrar (no mientras se guarda, se procesa un cobro o movimiento, o se anula un ticket) |
| Enter | Ventana "Cerrar turno y salir" | Confirmar el cierre (el teclado de Ventas no la intercepta) |
| Esc | Buscador con sugerencias abiertas | Limpiar la búsqueda |
