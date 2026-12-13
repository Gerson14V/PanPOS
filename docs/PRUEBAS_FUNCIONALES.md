# Pruebas funcionales de PanPOS

Inventario completo del sistema, sacado del **código** (no de la documentación), con las situaciones
que se prueban y la prueba que cubre cada una. Fecha: 12 de diciembre de 2026, rama
`verificacion/funcional-completa`.

## Cómo leer este documento

| Código | Dónde está la prueba | Cómo se corre |
|---|---|---|
| **B·Archivo** | `backend/tests/Feature/Archivo.php` (PHPUnit, base en memoria o archivo temporal) | `cd backend && php artisan test` |
| **E·NN** | `frontend/e2e/NN-*.spec.ts` (Playwright: la app compilada en el navegador contra el backend real) | `cd frontend && npm run test:e2e` |
| **Manual** | Solo se puede probar en la caja Windows; el motivo va en la fila | Lista de la sección 5 de `docs/INFORME_VERIFICACION.md` |
| **No existe** | La función no está en PanPOS; se anota para que nadie la busque | — |

Archivos E: `00-humo`, `01-sesion`, `02-ventas`, `03-espera-anulaciones`, `04-caja`, `05-clientes`,
`06-productos-proveedores`, `07-corte-reportes`, `08-configuracion`, `09-teclado-recarga`, `10-errores`,
`11-cajero`.

Las pruebas E corren sobre una base SQLite de prueba (`frontend/e2e/.tmp`) que se recrea en cada corrida
y antes de cada archivo, con los usuarios `admin`/`admin123` y `cajera`/`cajera123`, los productos del
seeder, una Coca Cola con 5 unidades y el cliente «José Núñez». Respaldos y Excel van a esa carpeta.

---

## 1. Inventario

### 1.1 Pantallas, botones, campos y ventanas

| Pantalla | Elementos (botones, campos, filtros, pestañas, ventanas) |
|---|---|
| **Ingreso y turno** (`LoginTurnoModal`) | Campos Usuario y Contraseña (enmascarada por CSS, avisa Bloq Mayús y Bloq Num), botón «Ingresar al Sistema»; pregunta «Turno en curso» con «Sí, continuar» y «No, hacer turno nuevo»; cierre para turno nuevo (efectivo contado, «Dejar en caja», observaciones, «Cerrar turno y abrir uno nuevo», «Volver»); apertura («Fondo Inicial en Caja» prellenado con lo dejado por el turno anterior, aviso de diferencia, «Confirmar y Abrir Turno», «Volver»). |
| **Barra superior** (`App`) | F1 Ventas, F2 Clientes (si `modulo_clientes_activo`), F3 Productos, F4 Proveedores, Corte y Reportes, Configuración (solo admin), usuario, «Salir»; franja de turno abierto de otro día con «Ir al corte»; ventana «Cerrar Turno y Salir del Sistema» (efectivo contado, sobrante/faltante en vivo, «Dejar en caja», observaciones, «Cancelar», «Confirmar Cierre y Salir»); aviso del navegador al cerrar la ventana. |
| **F1 Ventas** (`ModuloVentas`) | Buscador «Nombre/Código de Producto» + botón ENTER, sugerencias; tabla del tiquete (−/+/cantidad, eliminar línea, existencia); «Vaciar Ticket»; botones rápidos de panadería; «+ Artículo Común»; «En Espera»; «F6 Recuperar»; «F7 Entrada»; «F8 Salida»; «F12 - Cobrar»; «Ventas del Día». |
| Ventana **Cobro** | Métodos Efectivo, SINPE, Tarjeta, Crédito, Mixto; billetes rápidos ₡1 000–₡20 000 y «Pago Exacto»; «Paga con», vuelto; cliente (crédito/mixto); cuatro montos del mixto; aviso de límite de crédito; casilla «Imprimir tiquete»; «Cancelar (ESC)»; «Confirmar y Registrar Venta». |
| Ventana **Artículo Común** | Descripción, precio, cantidad. |
| Ventana **Tickets en Espera (F6)** | Lista de tiquetes en espera del turno. |
| Ventana **Ventas del Día** | Lista con filtro por estado, reimprimir (COPIA), «Eliminar» (anular con motivo), «Cerrar». |
| Ventana **Entrada/Salida (F7/F8)** | Monto (acepta céntimos), concepto; muestra el efectivo disponible en salidas. |
| **F2 Clientes** (`ModuloClientes`) | Buscador, «solo deudores», deuda total; «+ Nuevo Cliente» (ventana: nombre, teléfono, notas); estado de cuenta; «Abonar a Deuda» y «Prestar Efectivo de Caja» (ventana: monto, método efectivo/SINPE/tarjeta, concepto, «Confirmar Operación»); «Eliminar». |
| **F3 Productos** (`ModuloProductosInventario`) | Formulario (código, «Sugerir 01-99», nombre, proveedor, precio costo y venta, control de existencia, existencia inicial, botón rápido, «Guardar Producto»/«Guardar Cambios», «Cancelar»); lista con búsqueda, filtro por proveedor y «sin existencia»; «Editar», «+/- Stock» (ventana: entrada/merma/ajuste, cantidad, observación), «Eliminar»; kardex (si `habilitar_bitacora_kardex`). |
| **F4 Proveedores** (`ModuloProveedores`) | Nombre (crear/renombrar), lista con «Renombrar» y «Eliminar»; ranking de ventas con «Hoy», «Últimos 7», «Este Mes» o fechas y «Consultar»; detalle por proveedor (ganancia solo admin). |
| **Corte y Reportes** (`ModuloCorteReportes`) | Pestañas «Corte de Caja» y «Reportes y Gráficos»; «Actualizar», «Imprimir Corte», «Tiquete de Corte», «Actualizar Excel Diario (.XLS)»; «Corte de Cajero», «Corte del Día (Hoy)», otro día y lista de días; panel «Contar Billetes y Monedas / Cerrar Turno» (denominaciones, monto directo, «Dejar en caja», observaciones, «Limpiar Conteo», «Cerrar Panel», «Cerrar Turno y Respaldar BD»); reportes «Un Día», «Semana», «Mes Actual», «Varios Días» y «Consultar». |
| **Configuración** (`ModuloConfiguracion`, solo admin) | 17 secciones: Opciones habilitadas, Cajeros (crear, editar, cambiar rol, eliminar), Base de Datos (respaldo y compactar), Facturación Electrónica (sin efecto), Modificar Folios (sin efecto), Datos y Logotipo del Negocio, Ticket (encabezado, mensaje, vista previa), Formas de Pago (SINPE, límite de crédito), Impuestos (sin efecto), Corte de Caja (fondo sugerido), Símbolo de Moneda (sin efecto), Unidades de Medida, Impresora de Tickets, Lector de Códigos (sonidos, probar pitido/error), Cajón de Dinero, Respaldo Automático (rutas local y USB, respaldo inmediato), Productos: importar / exportar. Botón «Guardar Cambios de esta Sección» y «Mostrar todas las opciones». |
| **Productos: importar / exportar** (`ProductosCsv`) | Exportar y descargar, elegir CSV, asignar columnas, vista previa con errores, aplicar con respaldo, cancelar. |

### 1.2 Atajos de teclado

| Tecla | Dónde funciona | Acción |
|---|---|---|
| F1 / F2 / F3 / F4 | Toda la app, también desde el buscador; no con una ventana abierta | Ventas / Clientes / Productos / Proveedores |
| F12 | Ventas, con productos en el tiquete | Abrir el cobro |
| F6 | Ventas | Tiquetes en espera |
| F7 / F8 | Ventas | Entrada / salida de efectivo |
| Enter | Buscador; campos de las ventanas | Agregar producto / confirmar (cobro, movimiento, apertura, cierre en Salir) |
| `N*código` + Enter | Buscador | Agregar N unidades |
| ↑ ↓ + Enter | Buscador con sugerencias | Elegir producto |
| Teclas con el cursor fuera de un campo | Ventas | Van al buscador (lector de códigos) |
| Retroceso con el cursor fuera de un campo | Ventas | Borra en el buscador |
| Esc | Ventanas de Ventas, Clientes, Productos, Configuración y Salir | Cerrar (no mientras se guarda, cobra, mueve caja o anula) |

### 1.3 Rutas de la API (50)

| Método | Ruta (`/api/…`) | Acceso | Controlador |
|---|---|---|---|
| POST | `auth/login` | pública (máx. 10/min) | `UsuarioConfigController@login` |
| POST | `auth/logout` | admin y cajero | `UsuarioConfigController@logout` |
| GET | `auth/me` | admin y cajero | `UsuarioConfigController@me` |
| GET | `clientes` | admin y cajero | `ClienteController@index` |
| POST | `clientes` | admin y cajero | `ClienteController@store` |
| PUT|PATCH | `clientes/{cliente}` | admin y cajero | `ClienteController@update` |
| DELETE | `clientes/{cliente}` | admin y cajero | `ClienteController@destroy` |
| GET | `clientes/{cliente}/estado-cuenta` | admin y cajero | `ClienteController@estadoCuenta` |
| POST | `clientes/{cliente}/operacion-credito` | admin y cajero | `ClienteController@registrarOperacionCredito` |
| GET | `configuracion` | admin y cajero | `UsuarioConfigController@obtenerConfiguracion` |
| PUT | `configuracion` | admin | `UsuarioConfigController@actualizarConfiguracion` |
| GET | `departamentos` | admin y cajero | `DepartamentoController@index` |
| POST | `departamentos` | admin y cajero | `DepartamentoController@store` |
| PUT|PATCH | `departamentos/{departamento}` | admin y cajero | `DepartamentoController@update` |
| DELETE | `departamentos/{departamento}` | admin y cajero | `DepartamentoController@destroy` |
| GET | `inventario/movimientos` | admin | `ProductoController@historialMovimientos` |
| GET | `productos` | admin y cajero | `ProductoController@index` |
| POST | `productos` | admin y cajero | `ProductoController@store` |
| POST | `productos-csv/analizar` | admin | `ProductoCsvController@analizar` |
| POST | `productos-csv/aplicar` | admin | `ProductoCsvController@aplicar` |
| GET | `productos-csv/descargar` | admin | `ProductoCsvController@descargar` |
| POST | `productos-csv/exportar` | admin | `ProductoCsvController@exportar` |
| POST | `productos-csv/subir` | admin | `ProductoCsvController@subir` |
| GET | `productos-csv/tarea` | admin | `ProductoCsvController@tarea` |
| GET | `productos/sugerir-codigo-corto` | admin y cajero | `ProductoController@sugerirCodigoCorto` |
| PUT|PATCH | `productos/{producto}` | admin y cajero | `ProductoController@update` |
| DELETE | `productos/{producto}` | admin y cajero | `ProductoController@destroy` |
| POST | `productos/{producto}/stock` | admin y cajero | `ProductoController@ajustarStock` |
| GET | `reportes/exportar-excel-diario` | admin y cajero | `ReporteBackupController@exportarExcelDiario` |
| GET | `reportes/ventas-periodo` | admin y cajero | `ReporteBackupController@ventasPorPeriodo` |
| POST | `sistema/backup` | admin | `ReporteBackupController@ejecutarBackupManual` |
| GET | `sistema/publico` | pública | `UsuarioConfigController@estadoPublico` |
| POST | `sistema/respaldo-diario` | admin y cajero | `UsuarioConfigController@respaldoDiario` |
| GET | `turnos` | admin y cajero | `TurnoCajaController@index` |
| POST | `turnos/abrir` | admin y cajero | `TurnoCajaController@abrir` |
| GET | `turnos/activo` | admin y cajero | `TurnoCajaController@turnoActivo` |
| GET | `turnos/corte-dia` | admin y cajero | `TurnoCajaController@resumenDia` |
| GET | `turnos/fechas-disponibles` | admin y cajero | `TurnoCajaController@fechasDisponibles` |
| POST | `turnos/{turno}/cerrar` | admin y cajero | `TurnoCajaController@cerrar` |
| GET | `turnos/{turno}/efectivo` | admin y cajero | `TurnoCajaController@efectivoDisponible` |
| GET | `turnos/{turno}/exportar-excel` | admin y cajero | `ReporteBackupController@exportarCorteExcel` |
| POST | `turnos/{turno}/movimientos` | admin y cajero | `TurnoCajaController@registrarMovimiento` |
| GET | `turnos/{turno}/resumen` | admin y cajero | `TurnoCajaController@resumen` |
| GET | `usuarios` | admin | `UsuarioConfigController@listarUsuarios` |
| POST | `usuarios` | admin | `UsuarioConfigController@crearUsuario` |
| PUT | `usuarios/{usuario}` | admin | `UsuarioConfigController@actualizarUsuario` |
| DELETE | `usuarios/{usuario}` | admin | `UsuarioConfigController@eliminarUsuario` |
| GET | `ventas` | admin y cajero | `VentaController@index` |
| POST | `ventas` | admin y cajero | `VentaController@store` |
| POST | `ventas/{venta}/anular` | admin y cajero | `VentaController@anular` |

Las rutas de editar aceptan PUT y PATCH (53 combinaciones). Sin sesión responden 401; un cajero en rutas
de administrador, 403.

### 1.4 Procesos automáticos

| Proceso | Cuándo | Dónde |
|---|---|---|
| Respaldo al cerrar turno (`panpos_cierre_turno_*.sqlite`) | Cada cierre | `TurnoCajaController::cerrar` → `BackupService` (local, copia a USB si está conectada, rota a 60) |
| Respaldo diario (`panpos_diario_*`) | Una vez al día, 3 s después del primer ingreso | `POST sistema/respaldo-diario` |
| Respaldo manual (`panpos_manual_*`) | Botón en Configuración › Base de Datos | `POST sistema/backup` |
| Respaldo antes de importar CSV | Al aplicar una importación | `ProductosCsvService` |
| Respaldo antes de migrar | Al actualizar | Actualizador de Windows (fuera de la app) |
| Excel diario `Ventas_Diarias_PanPOS.xls` | Cada cierre y botón en Corte | `ReporteExcelDiarioService` (ruta configurada o Escritorio; `.tmp` y renombrar) |
| Recarga del catálogo | Al ingresar, al importar CSV y tras operaciones de clientes | `PosContext::recargarCatalogos` |
| Existencias tras vender o anular | Respuesta de cada venta | `productos_actualizados` en `VentaController` |
| Tiquetes en espera descartados | Al cerrar el turno | `TurnoCajaService::cerrarTurno` |
| Reintento sin duplicar | Venta, movimiento, abono o préstamo sin respuesta | `postConReintento` + `idempotency_key` |

### 1.5 Claves de configuración (33)

| Clave | Qué afecta |
|---|---|
| `nombre_negocio`, `cedula_negocio`, `telefono_negocio`, `direccion_negocio` | Pantalla de ingreso, barra y encabezado de los tiquetes |
| `encabezado_ticket`, `mensaje_ticket` | Tiquete de venta |
| `impresion_escpos_activa` | Imprime el tiquete al cobrar y el tiquete de cierre |
| `impresion_silenciosa` | Crea o borra el marcador que hace imprimir sin ventana (lanzador de Windows) |
| `ancho_papel_mm` | Ancho del tiquete (58/80 mm) |
| `modulo_clientes_activo` | Muestra F2 Clientes |
| `panel_botones_rapidos` | Muestra los botones rápidos |
| `habilitar_bitacora_kardex` | Muestra el kardex en Productos |
| `sonidos_caja` | Pitido al agregar y tono de error |
| `sinpe_telefono_receptor` | Número SINPE en el cobro |
| `limite_credito_default` | Aviso (no bloquea) al fiar |
| `fondo_inicial_sugerido` | Apertura cuando no hay lo dejado por el turno anterior |
| `ruta_respaldo_local`, `ruta_respaldo_usb` | Carpetas de respaldo |
| `ruta_excel_maestro` | Carpeta o archivo del Excel diario (no se edita en pantalla) |
| `simbolo_moneda`, `modulo_inventario_activo`, `nombre_impresora`, `abrir_cajon_automatico`, `iva_porcentaje`, `iva_canasta_basica`, `folio_sucursal`, `folio_terminal`, `fe_hacienda_activa`, `fe_ambiente`, `fe_codigo_actividad`, `fe_cabys_default`, `fe_usuario_atv`, `fe_ruta_p12` | Se guardan pero no tienen efecto en el código |

---

## 2. Catálogo de situaciones y cobertura

### 2.1 Sesión

| Situación | Cubre |
|---|---|
| Ingreso correcto; usuario con espacios y mayúsculas | E·01 «usuario con espacios y mayúsculas entra»; B·PanPosCoreTest |
| Contraseña incorrecta y usuario inexistente con mensaje claro | E·01 |
| Usuario desactivado | B·VerificacionFuncionalTest |
| Más de 10 intentos por minuto | B·VerificacionFuncionalTest |
| Cajero sin Configuración; API niega rutas de admin | E·01, E·11; B·RutasPermisosValidacionTest (matriz de 50 rutas) |
| Cajero por pantalla: vende, ve su corte sin ganancia y el ranking sin ganancia | E·11 |
| Sin sesión, cada ruta responde 401 (salvo las 2 públicas) | B·RutasPermisosValidacionTest |
| Recargar con turno en curso pregunta si continuar | E·01, E·09 |
| Sesión vencida (token borrado) vuelve al ingreso | E·01; B·PanPosCoreTest (vence a las 20 h) |
| Ingresar en otra ventana revoca la anterior | E·01 |
| Cambio de usuario: cerrar turno y entrar con otro | E·04 (dos turnos), E·11 (la cajera abre su turno) |
| Falla la carga de catálogos al ingresar: no entra con la caja vacía | E·01 |

### 2.2 Ventas

| Situación | Cubre |
|---|---|
| Lector: código + Enter inmediato | E·02 |
| Escribir con el cursor fuera del buscador | E·09 |
| `N*código`, flechas en sugerencias | E·02, E·09 |
| Código inexistente | E·02 |
| Efectivo con vuelto (paga con ₡5 000) y sin vuelto | E·02 |
| Tarjeta; SINPE | E·02 |
| Mixto que cuadra y que no cuadra | E·02 |
| Fiado: exige cliente, aviso de límite, suma deuda | E·02; B·PanPosCoreTest |
| Fiado a cliente desactivado | B·PanPosCoreTest |
| Pan propio sin control de existencias | E·02 |
| Existencias insuficientes | E·02; B·VerificacionFuncionalTest |
| Artículo común con tildes, comillas y céntimos | E·02 |
| Botón rápido: un producto por clic | E·02 |
| Doble Enter y doble clic: una sola venta | E·02, E·10 |
| Se pierde la respuesta: reintenta sin duplicar | E·10 |
| Servidor apagado: avisa y no pierde el tiquete | E·10 |
| Producto desactivado mientras está en el tiquete | E·10 |
| Turno cerrado | B·PanPosCoreTest |
| Precio desde la base (se ignora el del navegador) | B·PanPosCoreTest |
| Número del día de ventas y de turnos | B·PanPosCoreTest, B·TurnosArrastreCajaTest, E·04 |
| Carrito sobrevive a recargar | E·02 |
| Datos con forma inesperada (listas, textos de 5 000 letras, negativos) | B·RutasPermisosValidacionTest |

### 2.3 Tiquetes en espera y anulaciones

| Situación | Cubre |
|---|---|
| Crear, recuperar con F6 y cobrar | E·03 |
| Recuperar con precio cambiado (usa el vigente) | E·03 |
| Recuperar con producto eliminado (se omite y avisa) | E·03 |
| Recuperar con la venta en curso (pregunta antes de descartarla) | E·03 |
| Ticket de otro día: número y fecha de hoy | B·BackportCajaPosTest |
| Descartados al cerrar no cuentan como anulados | B·BackportCajaPosTest |
| Anular venta: devuelve existencias | E·03; B·PanPosCoreTest |
| Anular fiado sin abonos: baja la deuda | E·03 |
| Anular fiado cubierto por abonos: se impide | E·03; B·BackportCajaPosTest |
| Anular de un turno cerrado o dos veces | B·VerificacionFuncionalTest |

### 2.4 Clientes y fiados

| Situación | Cubre |
|---|---|
| Crear con tildes, ñ, comillas y espacios alrededor | E·05 |
| Préstamo; abono por efectivo, SINPE y tarjeta | E·05 |
| Sin deuda no se puede abonar; abono mayor a la deuda | E·05 |
| Préstamo en efectivo mayor que la gaveta | B·VerificacionFuncionalTest |
| Eliminar o desactivar con deuda (pantalla y API) | E·05; B·BackportCajaPosTest |
| Abono o préstamo repetido por reintento | B·VerificacionFuncionalTest; B·PanPosCoreTest (movimientos de caja) |
| Filtro con deuda | B·VerificacionFuncionalTest |
| La deuda se ve al momento en la lista | E·05 |
| Editar cliente (nombre con tildes y espacios, vacío, muy largo) | B·VerificacionFuncionalTest; la pantalla no tiene edición de clientes |

### 2.5 Productos, proveedores e inventario

| Situación | Cubre |
|---|---|
| Crear con existencia, código con espacios, precio con céntimos; venderlo | E·06 |
| Código repetido | E·06 |
| Editar precio sin perder la existencia mínima | E·06; B·BackportCajaPosTest |
| Entrada, merma, merma mayor a la existencia y ajuste manual negativo | E·06 |
| Eliminar con ventas (desactiva y libera el código) | E·06 |
| Eliminar sin ventas (se borra con su kardex) | B·VerificacionFuncionalTest |
| Código corto sugerido y agotado (01–99) | B·VerificacionFuncionalTest |
| Proveedor: crear con ñ, renombrar, eliminar con productos activos, eliminar vacío | E·06 |
| Proveedor: desactivar por API con productos activos | B·VerificacionFuncionalTest (**error 2 corregido**) |
| Proveedor eliminado y vuelto a crear | B·PanPosCoreTest |
| Kardex | B·VerificacionFuncionalTest |
| Importar y exportar productos (CSV) | B·ProductosCsv* (53 pruebas) |

### 2.6 Caja y turnos

| Situación | Cubre |
|---|---|
| Entrada y salida con céntimos y tildes | E·04 |
| Salida mayor que la gaveta | E·04; B·PanPosCoreTest |
| Monto en cero | E·04 |
| Cierre exacto, con faltante y con sobrante | E·04; B·TurnosArrastreCajaTest |
| Dos turnos el mismo día; apertura prellenada | E·04; B·TurnosArrastreCajaTest |
| Turno que pasa la medianoche | B·TurnosArrastreCajaTest |
| Retiro a caja fuerte y diferencia de apertura | B·TurnosArrastreCajaTest |
| Tiquete de cierre impreso | E·04 |
| Turno cerrado no se reabre ni se cierra otra vez | B·TurnosArrastreCajaTest |

### 2.7 Corte, reportes y Excel

| Situación | Cubre |
|---|---|
| Corte de cajero y del día en pantalla; tiquete de corte | E·07 |
| Reportes por período; ranking de proveedores | E·07; B·BackportCajaPosTest |
| Rango invertido; día futuro | B·VerificacionFuncionalTest |
| Excel: descarga y ruta configurada | E·07, E·04 |
| Excel: mismos totales que el corte | B·TurnosArrastreCajaTest |
| Excel: varios turnos y sumas | B·ActualizacionDatosTest |
| Excel bloqueado (abierto en Excel): el cierre sigue y avisa | B·VerificacionFuncionalTest (simulado con permisos); **Manual** en Windows con el archivo abierto |
| Excel: colores | Manual (se ven al abrirlo en Excel) |

### 2.8 Respaldos

| Situación | Cubre |
|---|---|
| Local al cerrar y manual con el botón | E·04, E·08 |
| Diario una sola vez | B·PanPosCoreTest |
| USB conectada sin la carpeta / desconectada | B·BackportRespaldoTest; **Manual** con una llave real |
| Dos en el mismo segundo; rotación con `[ ]` | B·BackportRespaldoTest |
| Respaldo de una base migrada se puede abrir | B·ActualizacionDatosTest |
| Fallo del respaldo manual explicado | B·PanPosCoreTest |

### 2.9 Configuración

| Situación | Cubre |
|---|---|
| Cada una de las 17 secciones se abre sin errores | E·08 |
| Guardar con tildes y comillas | E·08 |
| Rutas de Windows (`C:\Users\Public` sí; carpeta pública no; nada se guarda a medias) | E·08; B·BackportCajaPosTest |
| Usuarios: crear, repetido sin distinguir mayúsculas, editar, no eliminarse a sí mismo | E·08; B·BackportCajaPosTest (desactivarse por la API) |
| Usuario enviado como lista | B·VerificacionFuncionalTest (**error 1 corregido**) |
| Cajero no guarda configuración por la API | E·08 |
| Impresión térmica activa: imprime al cobrar | E·08 |
| Impresión silenciosa y cajón de dinero | Manual (dependen de Edge `--kiosk-printing` y de la impresora) |
| Cambios sin guardar | No existe: cada sección guarda con su botón y no avisa al salir |
| Tema claro y oscuro | No existe: PanPOS tiene un solo tema claro (decisión del 23‑nov) |

### 2.10 Navegador y teclado

| Situación | Cubre |
|---|---|
| F1–F4 desde el buscador | E·09 |
| Esc en las ventanas de Ventas | E·09 |
| Recargar en cada módulo conserva la sesión | E·09 |
| Recargar en Corte y en Configuración | E·09 |

### 2.11 Actualización

| Situación | Cubre |
|---|---|
| Base con 4 meses de datos: migrar sin perder ni cambiar nada | B·ActualizacionDatosTest |
| Reportes, cortes y Excel iguales tras migrar | B·ActualizacionDatosTest |
| Abrir, vender, fiar, anular y cerrar tras migrar | B·ActualizacionDatosTest |
| Instalar el paquete en Windows con la base real | **Manual** (actualizador y lanzador de Windows) |

---

## 3. Totales

- **Situaciones del catálogo:** 106: 101 con prueba automática (algunas además se revisan a mano en Windows) y 5 solo manuales o que no existen en PanPOS.
- **Pruebas automáticas:** 131 del backend (1 062 comprobaciones) y 70 de punta a punta.
- **Errores encontrados y corregidos:** 2 (ver `docs/INFORME_VERIFICACION.md`).

## 4. Situaciones que no se automatizan y por qué

| Situación | Motivo |
|---|---|
| Excel abierto de verdad en Excel | El bloqueo de archivos es de Windows; en Linux se simula con permisos |
| Colores del Excel | Se ven al abrirlo en Excel |
| USB real conectada y desconectada | Requiere una llave física; en las pruebas es una carpeta |
| Impresión silenciosa, impresora térmica y cajón | Dependen de Edge en Windows y del hardware |
| Instalar el paquete con la base real | Actualizador y lanzador de Windows |
