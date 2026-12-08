# 1. Visión general

## 1.1 Qué es PanPOS

PanPOS es un **sistema de punto de venta (POS) hecho a la medida** para **una panadería en Costa Rica**, donde está **en uso diario en la caja**. Cubre la operación completa de mostrador:

- **Ventas:** lector de código de barras, botones rápidos de panadería, tiquetes en espera y anulaciones.
- **Cobro:** efectivo con vuelto, SINPE Móvil, tarjeta, crédito ("fiado") y pagos mixtos.
- **Caja:** turnos con fondo inicial, entradas y salidas de efectivo, **arqueo** al cierre (contado contra esperado), corte de cajero y corte del día.
- **Clientes:** cuentas de crédito, préstamos de efectivo y abonos.
- **Inventario:** productos por proveedor, control opcional de existencias y bitácora (kardex).
- **Reportes:** ventas por período, por hora o día, por método de pago y por proveedor; productos más vendidos y ganancia.
- **Continuidad:** respaldos automáticos (local y USB), reporte Excel diario e impresión térmica de tiquetes.

## 1.2 El problema y los requisitos

El negocio necesitaba un sistema de caja que funcionara en el equipo que ya tenía. Los requisitos que el código atiende son:

| Requisito | Cómo lo resuelve el sistema |
|---|---|
| **Funcionar sin internet** | Todo corre en la propia PC: PHP portable, SQLite y Edge en modo aplicación apuntando a `127.0.0.1`. No hay servicios externos, fuentes web ni CDN: los íconos van incrustados y los sonidos se generan con Web Audio. |
| **PC modesta: Windows 10, Core i3 y 4 GB de RAM** | OPcache sin JIT, autoloader autoritativo, cachés de Laravel, SQLite con caché acotada, navegador sin GPU ni extensiones y con memoria de JavaScript limitada, consultas livianas y actualización del catálogo en memoria (ver [09-confiabilidad.md](09-confiabilidad.md)). |
| **Reporte Excel diario** | `ReporteExcelDiarioService` mantiene `Ventas_Diarias_PanPOS.xls` con una fila por día (ventas, efectivo y sobrante o faltante). Se actualiza en cada cierre de turno y a pedido. |
| **Respaldos a USB** | Cada respaldo (diario, al cerrar el turno y manual) se copia a `ruta_respaldo_usb` si la llave está conectada. |
| **Impresión térmica** | Tiquetes de venta y de corte en HTML con el ancho del rollo (58 u 80 mm), impresos en la impresora predeterminada de Windows; opcionalmente sin diálogo (`--kiosk-printing`). |
| **No perder ventas** (cortes de luz, cierres de ventana, reintentos) | SQLite `synchronous=FULL`, transacciones con bloqueo, operaciones idempotentes, carrito persistido en el navegador, supervisor que reinicia PHP y actualizador con reversión automática. |
| **Instalar y actualizar sin perder datos** | El instalador de Inno Setup nunca reemplaza la base ni el `.env`. El actualizador respalda, migra, verifica los conteos y revierte si falla. |

## 1.3 Diagrama general de componentes

```mermaid
flowchart TB
    subgraph PC["PC de la caja (Windows 10, sin internet)"]
        direction TB
        ICON([Ícono del Escritorio]) --> VBS[Iniciar_PanPOS.vbs<br/>lanzador silencioso]
        VBS -->|genera y ejecuta| SUP[panpos_supervisor.cmd<br/>reinicia PHP si cae]
        SUP --> PHP[php.exe -S 127.0.0.1:8000<br/>PHP portable + OPcache]
        VBS -->|abre una sola ventana| EDGE[Microsoft Edge --app<br/>perfil browser_profile]

        subgraph APP["C:\PanPOS\app (Laravel)"]
            WEB[routes/web.php<br/>sirve pos.html]
            APIR[routes/api.php<br/>API REST JSON]
            SRV[Servicios<br/>Venta · TurnoCaja · Inventario<br/>Backup · ReporteExcel]
        end

        PHP --> WEB
        PHP --> APIR
        APIR --> SRV
        SRV --> DB[(database.sqlite<br/>WAL · FULL)]
        SRV --> BK[(Respaldos .sqlite<br/>local + USB)]
        SRV --> XLS[[Ventas_Diarias_PanPOS.xls<br/>Escritorio]]

        EDGE -->|HTTP local| PHP
        EDGE -->|window.print| PRN[[Impresora térmica<br/>predeterminada]]
    end

    subgraph DEV["Equipo de desarrollo (Linux)"]
        PKG[empaquetar_actualizacion.sh<br/>empaquetar_windows.sh] --> ZIP[PanPOS X.Y.Z Actualizacion.zip<br/>PanPOS X.Y.Z Instalador.zip]
    end
    ZIP -.->|USB| UPD[actualizar_panpos.ps1 / Inno Setup]
    UPD -.-> APP
```

## 1.4 Arquitectura en una frase por capa

- **Interfaz:** una SPA de React (`frontend/`) con un único estado global (`PosContext`), pensada para teclado y lector de código de barras en un monitor de 1366×768.
- **API:** Laravel (`backend/`). Los controladores validan y los servicios aplican las reglas de negocio dentro de transacciones con bloqueo de fila.
- **Datos:** un archivo SQLite por caja, con migraciones que se pueden volver a ejecutar sin fallar.
- **Ejecución:** carpeta portable `C:\PanPOS` con PHP, la app y scripts de Windows (VBScript, Batch y PowerShell). No instala servicios.
- **Distribución:** zips generados en Linux; el instalador `.exe` se compila con Inno Setup en Windows.

## 1.5 Usuarios del sistema

- **Cajero:** vende, cobra, abre y cierra turnos, registra movimientos de caja, gestiona clientes y fiados, y ve cortes y reportes sin ganancia.
- **Administrador:** todo lo anterior, más usuarios, configuración, respaldo manual, ganancia en los reportes y auditoría de existencias.

Detalle en [08-reglas-de-negocio.md](08-reglas-de-negocio.md#89-permisos-administrador-y-cajero).

## 1.6 Datos del proyecto

- Inicio del repositorio: 17/11/2026 (primer commit y primeras migraciones).
- Versión documentada: **1.1.8** (`windows/PanPOS_Setup.iss`, etiqueta `v1.1.8`).
- Proyecto derivado: **CajaPOS**, su versión genérica posterior (ver [12-glosario-y-limites.md](12-glosario-y-limites.md#123-relación-con-cajapos)).
