# PanPOS

Sistema de punto de venta hecho a la medida para una panadería real en Costa Rica. Está **en uso diario** en la caja del negocio.

> Todos los derechos reservados. Código publicado solo como portafolio.

<!-- Capturas: guardarlas en docs/capturas/ y descomentar las líneas.
![Pantalla de ventas](docs/capturas/ventas.png)
![Corte de caja](docs/capturas/corte.png)
![Reportes](docs/capturas/reportes.png)
-->

| Ventas | Corte de caja | Reportes |
|---|---|---|
| _(captura pendiente)_ | _(captura pendiente)_ | _(captura pendiente)_ |

---

## El problema

El negocio necesitaba un sistema de caja que funcionara en el equipo que ya tenía. Los requisitos del cliente fueron:

- **Sin internet**: todo corre en la propia computadora de la caja.
- **Hardware modesto**: PC con Windows 10, Core i3 de primera generación y 4 GB de RAM.
- **Reporte Excel diario**: un archivo que el dueño abre en Excel, con una fila por día.
- **Respaldos a USB**: copia de la base de datos en una llave USB, además de la copia local.
- **Impresión térmica**: tiquetes de venta y de corte en impresora de rollo de 58 u 80 mm.
- **Fácil de instalar y actualizar** sin perder las ventas registradas.

## Funciones principales

**Ventas**
- Búsqueda por nombre o código, lector de código de barras y cantidades rápidas (`5*código`).
- Botones rápidos para los productos de mostrador y artículos comunes sin código.
- Cobro en efectivo, SINPE Móvil, tarjeta, crédito o pago mixto, con cálculo de vuelto.
- Tickets en espera, entradas y salidas de efectivo, anulación de tickets con motivo y reimpresión.
- Atajos de teclado (F12 cobrar, F6 recuperar, F7/F8 entradas y salidas).

**Turnos y corte de caja**
- Apertura de turno con fondo inicial y cierre con arqueo (efectivo contado contra esperado).
- Corte de cajero y corte del día. Los tickets y los turnos se numeran por día.
- El corte del día se calcula por la fecha real de cada venta, aunque un turno quede abierto varios días.

**Clientes y crédito**
- Ventas al fiado, abonos, préstamos de efectivo y estado de cuenta por cliente.

**Inventario y proveedores**
- Catálogo con control de existencias opcional por producto.
- Entradas, ajustes y mermas con bitácora (kardex).
- Ventas y ganancia por proveedor.

**Reportes**
- Reporte por período: ventas por hora o por día, métodos de pago y productos más vendidos.
- Ganancia bruta, visible solo para el administrador.
- Excel diario consolidado y tiquete de corte impreso.

**Administración**
- Cajeros con rol de administrador o de cajero.
- Datos del negocio, impresión silenciosa, sonidos de caja y módulos activables.
- Rutas de respaldo local y USB.

## Stack y arquitectura

| Capa | Tecnología |
|---|---|
| API | Laravel 13 (PHP 8.4), Laravel Sanctum (tokens) |
| Interfaz | React 19 + TypeScript, Vite 8, Bootstrap 5, Bootstrap Icons, Axios |
| Base de datos | SQLite en modo WAL |
| Ejecución en Windows | PHP portable con su servidor integrado, Microsoft Edge en modo `--app` |
| Instalación | Inno Setup 6 (instalador) y PowerShell (actualizador) |

```
Edge --app  ──HTTP──▶  php -S 127.0.0.1:8000  ──▶  Laravel (API REST)  ──▶  SQLite
 (React SPA)            (PHP portable + OPcache)     controladores → servicios      (archivo único)
```

- **`backend/`**: API de Laravel. Los controladores validan y delegan a servicios con las reglas del negocio: `VentaService`, `TurnoCajaService`, `InventarioService`, `BackupService` y `ReporteExcelDiarioService`.
- **`frontend/`**: SPA en React. Un contexto global (`PosContext`) guarda la sesión, el turno, el catálogo y el carrito. Hay un módulo por pantalla.
- **`windows/`**: lanzador, configuración de PHP, instalador de Inno Setup y actualizador.
- **`scripts/`, `empaquetar_*.sh`**: compilan el frontend, preparan el backend de producción y generan los zips de instalación y de actualización.

## Decisiones técnicas

- **SQLite en lugar de MySQL.** Hay una sola caja: un archivo único no necesita instalar ni mantener un servidor de base de datos, y se respalda copiándolo. Se usa WAL, `synchronous = FULL` y transacciones `IMMEDIATE` para que un corte de luz no deje ventas a medias.
- **Servidor integrado de PHP en lugar de Apache o IIS.** No se instalan servicios de Windows. Un solo hilo alcanza para una caja, y con OPcache las respuestas son casi instantáneas aun en un i3.
- **Edge en modo aplicación.** Ya viene con Windows 10 y abre una ventana dedicada con perfil propio y opciones de bajo consumo de memoria. Con `--kiosk-printing` los tiquetes salen directo a la impresora térmica, sin diálogo.
- **Un solo HTML con los íconos incrustados.** El frontend compilado se sirve como una página con la fuente de íconos dentro del CSS. Así se evitan peticiones extra que un servidor de un hilo podría perder en la primera carga.
- **Ventas idempotentes.** Cada venta y cada movimiento de caja lleva una clave única y se reintenta automáticamente. Un doble clic o un fallo momentáneo no duplica cobros. El servidor además bloquea el producto mientras descuenta existencias.
- **Respaldos con `VACUUM INTO`.** Generan una copia íntegra aunque la base esté en uso: una diaria automática y otra en cada cierre de turno, local y en USB.
- **Excel sin dependencias pesadas.** El reporte diario es una tabla HTML con extensión `.xls`, que Excel abre directamente. Se escribe de forma atómica (archivo temporal y luego renombrado) para que nunca quede corrupto.
- **Instalación y actualización seguras.** El instalador nunca reemplaza la base de datos ni la configuración de una caja con datos. El actualizador primero respalda, después aplica las migraciones, verifica los conteos de registros y revierte solo si algo falla.
- **Lanzador en VBScript.** Arranca sin consola visible, garantiza un único servidor con un supervisor que lo reinicia y abre una sola ventana del programa.
- **Sesión pensada para la caja.** El token se guarda localmente. Al reabrir el programa con un turno en curso, el sistema pregunta si se continúa ese turno o se abre uno nuevo.

## Desarrollo local

Requisitos: PHP 8.3+ con SQLite, Composer y Node.js 20.19+.

```bash
# API
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # usuario inicial: admin / admin123
php artisan serve --port=8000

# Interfaz (en otra terminal)
cd frontend
npm install
npm run dev
```

`./iniciar.sh` levanta ambos a la vez.

### Pruebas

```bash
cd backend && php artisan test     # API: reglas de negocio, permisos de las 50 rutas, actualización con meses de datos
cd frontend && npm run lint && npm run build
cd frontend && npm run test:e2e    # punta a punta con Playwright: la app compilada en el navegador
```

Las pruebas de punta a punta (`frontend/e2e/`) compilan la interfaz, levantan el backend real en el
puerto 8020 con una base SQLite de prueba que se recrea en cada corrida (`frontend/e2e/.tmp`) y recorren
los flujos con clics y atajos de teclado. Necesitan PHP y un Chromium: usan el del sistema si lo hay
(`/snap/bin/chromium`, `/usr/bin/chromium` o Google Chrome); si no, `npx playwright install chromium`.
Playwright es solo una dependencia de desarrollo: no entra al build ni al instalador. El inventario de
funciones y la cobertura de cada situación están en [docs/PRUEBAS_FUNCIONALES.md](docs/PRUEBAS_FUNCIONALES.md).

### Empaquetado para Windows

- `./empaquetar_actualizacion.sh` genera `PanPOS <versión> Actualizacion.zip`, para una caja que ya tiene datos.
- `./empaquetar_windows.sh` genera `PanPOS <versión> Instalador.zip`. Necesita el zip de PHP para Windows; el `.exe` se compila con Inno Setup.

La versión sale de `windows/PanPOS_Setup.iss`, y los scripts se detienen si el código no coincide con la etiqueta `vX.Y.Z` de git.

## Proyecto derivado

PanPOS fue la base de **[CajaPOS](https://github.com/Gerson14V/CajaPOS)**, su versión genérica para cualquier tipo de comercio.

---

© 2026 Gerson. Todos los derechos reservados. Código publicado solo como portafolio; no se concede licencia de uso, copia ni distribución.
