# PanPOS: guía para asistentes de IA

PanPOS es el punto de venta de **una panadería en Costa Rica**, en uso real desde noviembre de 2026.
Corre en una sola caja Windows, sin internet, con datos reales: ventas, turnos, fiados y respaldos.
Responder al dueño **en español y tratándolo de "usted"**.

La documentación técnica completa está en `docs/arquitectura/` (empezar por `README.md`; las reglas
de negocio están en `08-reglas-de-negocio.md`). La fuente de verdad es el código.

## Reglas que no se rompen

1. **Está en producción.** Cualquier cambio llega a la caja como **paquete de actualización**
   (`./empaquetar_actualizacion.sh`). Nunca se reinstala encima: el instalador crea una base vacía.
2. **Las migraciones solo agregan.** No se modifica ninguna migración existente; si algo cambia en la
   base, va en una migración nueva y aditiva. El actualizador respalda, migra, verifica conteos y
   revierte solo si falla.
3. **Las pruebas no tocan archivos reales.** Cerrar un turno escribe el Excel diario en el Escritorio
   y respaldos `.sqlite`. En PHPUnit se simulan `BackupService` y `ReporteExcelDiarioService`
   (`$this->mock(...)`), salvo `BackportRespaldoTest` y `ActualizacionDatosTest`, que usan carpetas
   temporales en `storage/framework/testing`. Las pruebas de punta a punta escriben en `frontend/e2e/.tmp`. En pruebas manuales
   se usa una **copia** de la base con `ruta_respaldo_local` y `ruta_excel_maestro` apuntando a una
   carpeta temporal, y en otro puerto (no el 8000).
4. **Instalador, actualizador y scripts de Windows** (`windows/`, `empaquetar_*.sh`) no se pueden
   probar sin una PC con Windows. Si se ve un problema ahí, se anota (ver
   `docs/arquitectura/12-glosario-y-limites.md`); solo se cambian si el dueño lo pide expresamente.
5. **No se cambian sin pedirlo:** rutas de la API, formato de sus respuestas, estructura de la base ni
   el formato del reporte Excel diario.
6. **Commits y publicación solo cuando el dueño lo pide.** Conventional Commits, en español.
7. **No escribir el nombre del negocio** en el README ni en la documentación: "una panadería en
   Costa Rica". El repositorio es portafolio: "Todos los derechos reservados", sin licencia MIT.

## Stack y comandos

- **Backend:** Laravel 13 (API REST + Sanctum), PHP 8.3, SQLite en WAL. Servidor `php -S` de **un solo
  hilo** en `127.0.0.1:8000` (`app/server.php`).
- **Frontend:** React 19 + TypeScript + Vite + Bootstrap 5. Estado global en
  `src/context/PosContext.tsx`. Se compila y se sirve como `public/pos.html`.
- **Windows:** PHP portable con OPcache, Edge `--app` (una sola ventana), lanzador
  `Iniciar_PanPOS.vbs` con supervisor, instalador Inno Setup (`windows/PanPOS_Setup.iss`).

```bash
cd backend && php artisan test        # 131 pruebas; deben pasar todas
cd backend && ./vendor/bin/pint --test # formato PHP (no formatear migraciones viejas)
cd frontend && npm run lint && npm run build
cd frontend && npm run test:e2e        # 70 pruebas de punta a punta (Playwright, backend real en :8020)
./iniciar.sh                           # desarrollo: backend :8000 + Vite
```

Antes de tocar código: correr estas verificaciones como línea base. Al terminar: volver a
correrlas y releer el diff completo. Cada error de lógica o datos corregido lleva una prueba que
falla antes y pasa después. El frontend se verifica con lint, build y las pruebas de punta a punta
(`frontend/e2e/`, ver `docs/PRUEBAS_FUNCIONALES.md`), que escriben con **teclado real** (así se
encontró en la 1.1.5 que el buscador robaba el foco a la pantalla de ingreso).

## La caja

- PC limitada: Core i3‑540, 4 GB de RAM, SSD, Windows 10, pantallas de 1366×768. El dueño quiere que
  todo sea **instantáneo**: pocas peticiones por operación y nada pesado en el servidor de un hilo
  (los procesos largos, como importar CSV, van en segundo plano).
- Sin internet. Respaldos locales y a USB; Excel diario en el Escritorio; impresión térmica en la
  impresora predeterminada de Windows.

## Decisiones del dueño (no revertir sin preguntarle)

| Fecha | Decisión |
|---|---|
| 23‑nov‑2026 | Se puede mejorar el sistema, pero **respetando la estética**: posición y colores de los botones. Tema claro único (sin modo oscuro). |
| 25‑nov‑2026 | **Tickets numerados por día:** el número visible (`numero_dia`) empieza en 1 cada día; "Ventas del día" cuenta desde el principio del día, no desde el último del día anterior. El folio global (`numero_ticket`) se mantiene para auditoría. Cortes y tickets por día real de venta. |
| 28‑nov‑2026 | Al fiar, la deuda debe verse de inmediato en la lista principal de clientes, no solo en el detalle. |
| 29‑nov‑2026 | **Ingreso instantáneo y correcto** (nunca un falso "credenciales incorrectas"). Al cerrar con la X, preguntar "¿Desea cerrar el programa?". Si el programa se cierra con el turno en curso, al reabrir **solo** se pregunta "¿Desea continuar el turno o abrir uno nuevo?" con **"Sí, continuar"** y **"No, hacer turno nuevo"**. |
| 29‑nov‑2026 | Mostrar el **número de turno del día** (1, 2…) y no el histórico, en el corte y en el ingreso. **Una sola ventana** de PanPOS aunque se abra varias veces el acceso directo. |
| 30‑nov‑2026 | Un clic en un botón rápido agrega **un solo** producto (se ignora un segundo clic en menos de 250 ms). Cambio mínimo, sin tocar otras secciones. |
| 30‑nov‑2026 | Entregables: en el Escritorio solo dos zips, `PanPOS <versión> Actualizacion.zip` y `PanPOS <versión> Instalador.zip`, sin carpetas sueltas. |
| 4‑dic‑2026 | **No actualizar Laravel por ahora** pese a los avisos de seguridad de `composer audit` (riesgo bajo: solo escucha en 127.0.0.1 y sin internet). Queda como mejora futura, probada antes en una copia. |
| 4‑dic‑2026 | README en español para portafolio, sin el nombre del negocio; "Todos los derechos reservados". |
| 9‑dic‑2026 | **Importar productos por CSV** (solo administradores): respaldo antes de aplicar, todo en una transacción, en segundo plano para no bloquear la caja. Los productos existentes se actualizan **sin generar ajustes de existencias**, para no deshacer ventas hechas durante la importación. Existencias solo enteras. |
| 11‑dic‑2026 | **No se puede anular un fiado si los abonos ya cubren parte de esa deuda, y el sistema no maneja saldo a favor.** Por eso tampoco se aplicó la "regla única de deuda" de CajaPOS (ee14e4f): dejaría saldos a favor ocultos. |
| 11‑dic‑2026 | Al traer correcciones de CajaPOS: solo errores confirmados, sin refactors, mejoras, cambios visuales ni funciones nuevas. Un commit por corrección con referencia al commit de CajaPOS. |
| 11‑dic‑2026 | **Arrastre de caja entre turnos:** el efectivo que queda al cerrar un turno es la apertura del siguiente; se arrastra, no se suma. Cada turno se calcula con sus propios datos (sin saldo acumulado). La apertura es un dato del turno, no un movimiento de caja. Al cerrar se guarda lo dejado en caja (`efectivo_dejado_caja`); lo demás va a la caja fuerte como dato del turno, sin cambiar su esperado ni su diferencia. La apertura siguiente se prellena con lo dejado (editable) y, si difiere, se guarda `diferencia_apertura` como alerta aparte. Mismos nombres de columnas que CajaPOS; sin columna `apertura_sugerida` (se deriva). Turnos viejos sin el dato: lo dejado es la apertura siguiente, sin alertas. No se agrega función para reabrir turnos. El Excel diario no cambia. |

## Reglas de negocio que más se tocan

- **Precios:** el servidor cobra con el precio de la base; el que envía el navegador se ignora. La
  suma de pagos debe coincidir con el total (tolerancia ₡0,05).
- **Efectivo esperado** = fondo + ventas en efectivo + entradas + abonos − salidas − préstamos, solo
  en efectivo. SINPE, tarjeta y crédito no entran a la gaveta (en el corte se muestran "fuera de
  gaveta").
- **Corte del día:** empieza con la apertura del **primer** turno; resta lo retirado a la caja fuerte al
  cerrar turnos y suma las diferencias de apertura. Contado = el del último cierre. Contado − esperado
  = suma de las diferencias de cada turno.
- **Saldo del cliente** = fiados + préstamos − abonos, recalculado desde el libro, con mínimo 0. El
  límite de crédito solo advierte.
- **Tickets en espera:** al cerrar el turno se anulan solos y **no cuentan como anulaciones**. Al
  recuperarlos se usa el precio vigente y se omiten productos eliminados o agotados.
- **Turnos:** un solo turno abierto en todo el sistema; una sesión por usuario.
- **Permisos:** el cajero no ve ganancias ni Configuración; siempre queda al menos un administrador
  activo. Usuarios únicos sin distinguir mayúsculas.

## Publicar una versión

1. Subir `MyAppVersion` en `windows/PanPOS_Setup.iss` (es el único lugar con la versión).
2. Commit `chore(release): vX.Y.Z` y etiqueta anotada `git tag -a vX.Y.Z -m "PanPOS X.Y.Z"`.
3. `./empaquetar_actualizacion.sh` y `./empaquetar_windows.sh`: fallan si el código no coincide con
   la etiqueta. Dejan los dos zips en el Escritorio.
4. Verificar el paquete de actualización sobre una copia de una caja con datos antes de entregarlo.
5. Subir a GitHub (`main` y la etiqueta) solo cuando el dueño lo pida.

## Proyecto hermano

CajaPOS (`~/Proyectos/CajaPOS`) nació como copia genérica de PanPOS. Sus correcciones se evalúan
una por una antes de traerlas: PanPOS no tiene sus temas, asistente ni saldo a favor. Ver
`docs/REVISION_BACKPORT.md`.
