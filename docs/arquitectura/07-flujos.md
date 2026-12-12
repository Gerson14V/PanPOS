# 7. Flujos de punta a punta

Cada diagrama sigue una operación real desde la pantalla hasta la base de datos. Los nombres de funciones y rutas son los del código.

## 7.1 Ingreso y apertura de turno

```mermaid
sequenceDiagram
    actor C as Cajero
    participant UI as LoginTurnoModal
    participant Ctx as PosContext
    participant API as UsuarioConfigController / TurnoCajaController
    participant S as TurnoCajaService
    participant DB as SQLite

    Note over Ctx: Al abrir el programa
    Ctx->>API: GET /auth/me (si hay token en localStorage)
    alt token válido y turno abierto
        API-->>Ctx: usuario
        Ctx->>Ctx: decidirTurno = true
    else sin token, inválido o sin turno
        Ctx->>API: GET /sistema/publico
        API-->>UI: nombre del negocio, turno_activo, ultimo_cierre
    end

    C->>UI: usuario + contraseña
    UI->>API: POST /auth/login (throttle 10/min)
    API->>DB: busca usuario (exacto o sin mayúsculas)
    API->>API: Hash::check + needsRehash + ¿activo?
    API->>DB: borra los tokens previos, crea uno nuevo
    API-->>UI: {usuario, token}
    UI->>Ctx: setAuthToken + recargarCatalogos()
    Ctx->>API: GET productos, departamentos, clientes, configuracion, turnos/activo (en paralelo)
    Note over Ctx: 3 s después: POST /sistema/respaldo-diario (segundo plano)

    alt hay turno abierto
        UI-->>C: "¿Desea continuar el turno o abrir uno nuevo?"
        alt Sí, continuar
            C->>UI: continuar → entra a Ventas
        else No, hacer turno nuevo
            UI->>API: GET /turnos/{id}/efectivo
            C->>UI: efectivo contado
            UI->>API: POST /turnos/{id}/cerrar (ver 7.7)
        end
    end
    C->>UI: fondo inicial (sugerido: fondo_inicial_sugerido)
    UI->>API: POST /turnos/abrir {monto_inicial}
    API->>S: abrirTurno(usuario, monto)
    S->>DB: BEGIN IMMEDIATE · ¿turno abierto? (lockForUpdate)
    S->>DB: numero_dia = máx. de hoy + 1 · INSERT turnos_caja
    S-->>UI: turno → entra a Ventas
```

## 7.2 Venta con pago mixto

```mermaid
sequenceDiagram
    actor C as Cajero
    participant V as ModuloVentas
    participant Ctx as PosContext
    participant API as VentaController
    participant S as VentaService
    participant I as InventarioService
    participant DB as SQLite

    C->>V: escanea "3*7501234" / toca un botón rápido
    V->>Ctx: agregarAlCarrito(prod, 3) → valida existencia local
    Ctx->>Ctx: guarda el carrito en localStorage
    C->>V: F12
    V->>V: idempotencyKey = venta-UUID
    C->>V: Mixto: efectivo ₡2000 + SINPE ₡1500 (debe sumar el total exacto)
    V->>API: postConReintento POST /ventas {idempotency_key, turno_id, items, pagos}
    API->>API: valida (items, pagos, estado)
    API->>S: procesarVenta(datos)
    S->>DB: ¿existe idempotency_key? → no
    S->>DB: BEGIN · lock turno (¿abierto?)
    S->>DB: folio = máx(numero_ticket)+1 · numero_dia = máx(hoy)+1
    loop cada línea
        S->>DB: lock producto · ¿activo? · precio y costo DE LA BD
    end
    S->>S: total > 0 · existencia suficiente
    S->>DB: INSERT ventas, detalle_ventas
    S->>I: registrarMovimiento('venta') por producto con control de existencia
    I->>DB: lock · stock -= n · INSERT movimientos_inventario
    S->>DB: INSERT pagos_venta (efectivo, sinpe)
    S->>S: |Σ pagos − total| ≤ ₡0,05
    S->>DB: COMMIT
    API->>DB: existencias actuales de los productos del tiquete
    API-->>V: venta + productos_actualizados + cliente_actualizado
    V->>Ctx: limpiarCarrito · aplicarStockActualizado
    V-->>C: sonido "cobrado", aviso "Venta #N registrada", imprime si está activo
```

Si la respuesta se pierde, `postConReintento` reenvía la **misma** clave y el servicio devuelve la venta ya creada (ver [09-confiabilidad.md](09-confiabilidad.md)).

## 7.3 Venta a crédito (fiado) y abono

```mermaid
sequenceDiagram
    actor C as Cajero
    participant V as ModuloVentas
    participant CL as ModuloClientes
    participant API as VentaController / ClienteController
    participant VS as VentaService
    participant TS as TurnoCajaService
    participant DB as SQLite

    C->>V: Cobro → pestaña Crédito → elige cliente
    V->>V: advierte si la deuda resultante supera limite_credito_default (no bloquea)
    V->>API: POST /ventas {cliente_id, pagos:[{credito, total}]}
    API->>VS: procesarVenta
    VS->>DB: ¿cliente activo? · INSERT venta y pago 'credito'
    VS->>VS: recalcularSaldoCliente(cliente)
    VS->>DB: saldo = Σ créditos completados + préstamos − abonos (mín. 0)
    API-->>V: cliente_actualizado {id, saldo_deudor}
    V->>V: actualizarSaldoCliente → la lista de Clientes ya muestra la deuda

    Note over C,CL: Días después
    C->>CL: cliente → Abono ₡X (efectivo, SINPE o tarjeta)
    CL->>CL: valida X ≤ deuda
    CL->>API: postConReintento POST /clientes/{id}/operacion-credito {tipo: abono_cliente, turno_id, idempotency_key}
    API->>TS: registrarMovimientoCaja
    TS->>DB: lock turno (abierto) · lock cliente
    TS->>TS: ¿deuda > 0? · ¿X ≤ deuda?
    TS->>DB: saldo −= X · INSERT movimientos_caja (abono_cliente)
    API-->>CL: movimiento + cliente
    CL->>API: recarga catálogos, estado de cuenta y efectivo (en paralelo)
```

El **préstamo de efectivo** sigue el mismo camino con `tipo: prestamo_cliente`: el cliente debe estar activo y, si el préstamo es en efectivo, el monto no puede superar el efectivo de la gaveta. El monto **suma** al saldo.

## 7.4 Anulación de un tiquete

```mermaid
sequenceDiagram
    actor C as Cajero
    participant V as ModuloVentas (Ventas del Día)
    participant API as VentaController
    participant S as VentaService
    participant I as InventarioService
    participant DB as SQLite

    C->>V: Ventas del día → Anular ticket #N (solo del turno actual)
    V->>C: window.prompt("Motivo")
    V->>API: POST /ventas/{id}/anular {motivo_anulacion}
    API->>S: anularVenta(venta, usuario, motivo)
    S->>DB: BEGIN · lock venta · ¿ya anulada? → error
    S->>DB: lock turno · ¿cerrado? → error "No se puede anular un ticket de un turno cerrado"
    alt estaba completada
        loop cada línea con producto que controla existencia
            S->>I: registrarMovimiento('anulacion', cantidad) → devuelve la existencia
        end
    end
    S->>DB: estado = anulada, motivo, anulada_por, fecha_anulacion
    opt tenía pago a crédito
        S->>S: recalcularSaldoCliente
    end
    S->>DB: COMMIT
    API-->>V: venta + productos_actualizados + cliente_actualizado
    V->>V: actualiza la fila y las existencias en memoria
```

Una venta anulada **no se borra**: sigue contando en las anulaciones del corte y conserva su folio.

Un **fiado** no se puede anular si los abonos del cliente ya cubren parte de esa deuda: `anularVenta` calcula el saldo del libro sin esta venta y, si quedaría bajo cero, responde con un error. El sistema no maneja saldo a favor.

## 7.5 Ticket en espera

```mermaid
sequenceDiagram
    actor C as Cajero
    participant V as ModuloVentas
    participant API as VentaController
    participant S as VentaService
    participant DB as SQLite

    C->>V: botón "En Espera" (sin cobrar)
    V->>API: POST /ventas {estado: en_espera, items, cliente_id?}
    API->>S: procesarVenta → INSERT venta en_espera (folio y número del día)<br/>sin descontar existencia y sin pagos
    Note over C,V: Atiende a otro cliente...
    C->>V: F6 Recuperar
    V->>API: GET /ventas?turno_id=T&estado=en_espera
    C->>V: elige el ticket → reemplazarCarrito(líneas)
    C->>V: F12 → cobra
    V->>API: POST /ventas {venta_en_espera_id, estado: completada, pagos}
    API->>S: procesarVenta
    S->>DB: lock venta · ¿sigue en_espera? · ¿mismo turno?
    S->>DB: borra líneas y pagos viejos · reutiliza el folio
    S->>S: numero_dia: el mismo si se creó hoy, si no el siguiente de hoy
    S->>DB: guarda líneas nuevas, existencia, pagos · created_at = ahora
```

Al **cerrar el turno**, los tickets que quedaron en espera se **anulan automáticamente** con el motivo "Ticket en espera descartado automáticamente al cerrar turno". No cuentan como anulaciones en el corte ni en los reportes: nunca fueron ventas.

Al recuperar un ticket, la interfaz usa el precio vigente, omite los productos eliminados o agotados y recorta las cantidades a la existencia, avisando al cajero. Si un ticket en espera de otro día se vuelve a guardar en espera, toma el número **y la fecha** de hoy.

## 7.6 Movimientos de caja (F7 entrada / F8 salida)

```mermaid
sequenceDiagram
    actor C as Cajero
    participant V as ModuloVentas
    participant API as TurnoCajaController
    participant S as TurnoCajaService
    participant DB as SQLite

    C->>V: F8 Salida
    V->>V: clave = salida-UUID
    V->>API: GET /turnos/{id}/efectivo (muestra el disponible)
    C->>V: monto + concepto ("Pago a proveedor")
    V->>API: postConReintento POST /turnos/{id}/movimientos {tipo: salida, metodo_pago: efectivo, monto, concepto, idempotency_key}
    API->>S: registrarMovimientoCaja
    S->>DB: ¿clave existente? → devuelve el mismo movimiento
    S->>DB: BEGIN · lock turno (¿abierto?)
    S->>S: calcularEfectivoDisponible(turno)
    S->>S: ¿monto ≤ efectivo? si no → "Fondos insuficientes en caja"
    S->>DB: INSERT movimientos_caja
    API-->>V: 201 → aviso "Salida de ₡X registrada en gaveta"
```

**Efectivo disponible** = fondo inicial + ventas en efectivo + entradas + abonos − salidas − préstamos (solo efectivo, solo del turno).

## 7.7 Cierre de turno

```mermaid
sequenceDiagram
    actor C as Cajero
    participant UI as Corte / Salir / LoginTurnoModal
    participant API as TurnoCajaController
    participant S as TurnoCajaService
    participant B as BackupService
    participant X as ReporteExcelDiarioService
    participant DB as SQLite
    participant FS as Disco

    C->>UI: cuenta la gaveta (monto o denominaciones ₡20 000 … ₡5)
    C->>UI: indica cuánto deja en caja (lo demás va a la caja fuerte)
    UI->>API: POST /turnos/{id}/cerrar {total_efectivo_contado, efectivo_dejado_caja, observaciones} (tiempo límite 60 s)
    API->>S: cerrarTurno
    S->>DB: BEGIN · lock turno · ¿ya cerrado? → error
    S->>DB: tickets en_espera → anulada
    S->>S: esperado = calcularEfectivoDisponible · diferencia = contado − esperado
    S->>DB: estado = cerrado, fecha_cierre, esperado, contado, diferencia, dejado · COMMIT
    API->>B: generarRespaldo('cierre_turno')
    B->>FS: VACUUM INTO local · copia a USB si existe
    API->>X: actualizarArchivoMaestro()
    X->>FS: .tmp → rename Ventas_Diarias_PanPOS.xls
    API-->>UI: {turno, respaldo, excel_diario, advertencias}
    UI->>UI: imprime el tiquete de corte (si la impresión automática está activa)
    UI->>API: POST /auth/logout
    UI-->>C: "Turno #N cerrado. Respaldo: … Excel: …" → pantalla de ingreso
```

Si fallan el respaldo o el Excel, **el turno igual queda cerrado** y se informa en `advertencias`.

**Turno siguiente:** la pantalla de apertura pide `GET /turnos/activo` y prellena el fondo con `efectivo_dejado_anterior`. Al abrir, `abrirTurno` guarda `diferencia_apertura` = apertura − dejado (vacía si no hay dato), que el corte muestra como alerta entre turnos.

## 7.8 Respaldo diario automático

```mermaid
sequenceDiagram
    participant Ctx as PosContext
    participant API as UsuarioConfigController
    participant B as BackupService
    participant DB as SQLite
    participant FS as Disco

    Note over Ctx: usuario.id cambia (ingreso)
    Ctx->>Ctx: setTimeout 3 s
    Ctx->>API: POST /sistema/respaldo-diario (timeout 120 s, errores ignorados)
    API->>B: respaldoDiarioSiFalta()
    B->>DB: configuracion_sistema.ultimo_respaldo_diario == hoy?
    alt ya se hizo hoy
        B-->>API: null
    else falta
        B->>DB: VACUUM INTO panpos_diario_<fecha>.sqlite
        B->>FS: rota (máx. 60) · copia a USB
        B->>DB: ultimo_respaldo_diario = hoy
        B-->>API: {archivo, ...}
    end
    API-->>Ctx: {respaldo_diario: nombre o null}
```

## 7.9 Reporte Excel diario

```mermaid
sequenceDiagram
    actor A as Usuario
    participant CR as ModuloCorteReportes
    participant API as ReporteBackupController
    participant X as ReporteExcelDiarioService
    participant T as TurnoCajaService
    participant DB as SQLite
    participant FS as Disco

    A->>CR: "Actualizar Excel Diario (.XLS)" (o automático al cerrar el turno)
    CR->>API: GET /reportes/exportar-excel-diario (responseType blob)
    API->>X: actualizarArchivoMaestro()
    X->>DB: ventas completadas agrupadas por fecha real
    X->>DB: turnos cerrados agrupados por fecha de cierre
    loop cada día
        alt hubo cierre
            X->>X: efectivo contado del último cierre · Σ diferencias → SOBRANTE/FALTANTE/EXACTO
        else turno abierto hoy
            X->>T: calcularEfectivoDisponible → "TURNO ABIERTO (EN CURSO)"
        else
            X->>X: "SIN CIERRE (EL TURNO CONTINUÓ)"
        end
    end
    X->>X: tabla HTML con estilos + TOTAL ACUMULADO
    X->>FS: obtenerRutaArchivo() (ruta configurada o Escritorio) · .tmp → rename
    API-->>CR: archivo application/vnd.ms-excel
    CR-->>A: descarga Ventas_Diarias_PanPOS.xls
```

El archivo tiene **una fila por día calendario**. Un turno abierto varios días reparte sus ventas en cada día, en lugar de sumarlas todas al día en que se abrió.
