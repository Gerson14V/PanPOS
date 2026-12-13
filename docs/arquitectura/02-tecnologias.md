# 2. Tecnologías

Para cada pieza: **para qué se usa**, **por qué se eligió** y **qué alternativas se descartaron**.

> **Sobre las alternativas:** el código no deja registro de qué otras opciones se evaluaron, salvo donde un comentario lo dice; en esos casos se cita el archivo. En el resto, las alternativas de cada tabla son las habituales para ese problema y se explica por qué no encajan con los requisitos (sin internet, una sola PC con 4 GB de RAM y sin soporte técnico cercano). Deben leerse como análisis, no como historia del proyecto.

Las versiones son las fijadas en `backend/composer.lock` y `frontend/package-lock.json` al momento de escribir esto.

## 2.1 Backend

| Tecnología | Versión | Para qué | Por qué | Alternativas descartadas |
|---|---|---|---|---|
| **PHP** | `^8.3` (composer). En producción, el zip de PHP para Windows x64 Thread Safe que reciba `empaquetar_windows.sh`; la versión exacta instalada en la caja: no determinado. | Lenguaje del backend. | Se distribuye como un **zip portable** que corre sin instalarse (`php.exe` + `php-panpos.ini`) y trae servidor HTTP integrado y SQLite. | Node.js o .NET también son portables, pero el resto del stack (Laravel) es PHP. |
| **Laravel** | 13 (`v13.43.0` en el lock) | Framework de la API: rutas, validación, Eloquent, transacciones, migraciones, pruebas. | Las migraciones versionadas permiten actualizar la base de cada caja con `artisan migrate`. Trae validación con mensajes traducibles y pruebas HTTP integradas. | Un micro-framework (Slim, Lumen) exigiría armar a mano migraciones, validación y pruebas. |
| **Laravel Sanctum** | `v4.5.0` | Autenticación con **tokens Bearer** (`personal_access_tokens`). | Es liviano y nativo de Laravel. Configurado solo con tokens (`guard => []`), sin sesión web ni CSRF, y con vencimiento a 20 h. | Laravel Passport (OAuth2) es excesivo para un solo cliente local. La sesión con cookies obligaría a manejar CSRF. |
| **SQLite** | Incluida en PHP | Base de datos. | Un solo archivo y nada que instalar. Se respalda con `VACUUM INTO`. WAL + `synchronous=FULL` + `IMMEDIATE` dan durabilidad y escrituras serializadas, suficientes para una sola caja (ver [04-base-de-datos.md](04-base-de-datos.md)). | MySQL o PostgreSQL: un servicio más que instalar, mantener y respaldar en la PC de la caja, sin beneficio para un único usuario concurrente. |
| **OPcache** | Incluido en PHP | Caché del código compilado. | Con `validate_timestamps=0`, cada petición usa el código ya compilado. Comentario en `php-panpos.ini`: "Laravel + PanPOS usa ~20-25 MB reales de bytecode". | **JIT**, desactivado explícitamente: "evitar inestabilidad y consumo extra en Windows" (`php-panpos.ini`). |
| **Servidor integrado de PHP** (`php -S`) | — | Servidor HTTP en producción, en `127.0.0.1:8000` con `server.php`. | No requiere instalación. El lanzador lo supervisa y reinicia (ver [10-windows.md](10-windows.md)). | Apache, Nginx o IIS: servicios de Windows que configurar y mantener. `php artisan serve` (usado solo en desarrollo por `iniciar.sh`) agrega un proceso intermedio. |
| **Laravel Tinker** | `v3.1.0` | Consola interactiva (dependencia de producción de la plantilla). | Diagnóstico manual. | — |
| **PHPUnit** | `12.5.44` | Pruebas (ver [11-pruebas.md](11-pruebas.md)). | Estándar de Laravel. | — |
| **Mockery** | `1.6.15` | Simula `BackupService` y `ReporteExcelDiarioService` en las pruebas. | Evita escribir respaldos y Excel reales. | — |
| **Laravel Pint** | `v1.32.3` | Formato del código PHP (`pint.json` excluye `database/migrations`). | Estilo uniforme. Las migraciones ya aplicadas en producción no se tocan. | — |
| Laravel Pail, Laravel Pao, Collision, Faker | dev | Paquetes de desarrollo de la plantilla de Laravel. | Si se usan en el flujo de trabajo: no determinado. Faker no lo usa ningún archivo del proyecto. | — |

## 2.2 Frontend

| Tecnología | Versión | Para qué | Por qué | Alternativas descartadas |
|---|---|---|---|---|
| **React** | `19.3.1` | Interfaz de la caja. | Estado reactivo para el carrito, los modales y los cortes, con un único contexto global (`PosContext`). | Vistas Blade con recarga de página: cada clic iría al servidor de un solo hilo. |
| **TypeScript** | `6.0.3` | Tipado del frontend, incluidas las respuestas de la API (`types/models.ts`). | Detecta errores al compilar (`tsc -b` antes de cada build). No usa modo `strict`. | JavaScript sin tipos. |
| **Vite** | `8.3.8` (+ `@vitejs/plugin-react 6.3.0`) | Servidor de desarrollo y compilación. | Compila rápido. El plugin propio `iconosIncrustados` deja **cero peticiones extra** para la fuente de íconos (ver [06-frontend.md](06-frontend.md)). | El andamiaje de Vite que trae la plantilla de Laravel se eliminó del backend: el frontend vive aparte, en `frontend/`. |
| **Bootstrap** | `5.3.9` | Maquetación y componentes (modales, tablas, formularios). | Sin dependencias de JavaScript propias en este uso: los modales se dibujan con React (`modal d-block`). Tematizado a café en `theme-bakery.css`. | Tailwind (requiere configurar la compilación); una librería de componentes de React (más peso). |
| **Bootstrap Icons** | `1.13.2` | Íconos. | Fuente única, incrustada en el CSS. | Íconos SVG sueltos. |
| **Axios** | `1.21.1` | Cliente HTTP. | Interceptores para el token, la sesión vencida (401) y el turno desactualizado (422), tiempos límite y detección de "sin respuesta" para reintentar. | `fetch`: habría que reimplementar los interceptores y los tiempos límite. |
| **ESLint** + `typescript-eslint`, `react-hooks`, `react-refresh` | `10.15.0` / `8.73.0` / `7.1.1` | Análisis estático. | `npm run lint` sin errores; los patrones intencionales se documentan en su línea. | — |
| **Web Audio API** | Navegador | Sonidos de caja. | Genera los tonos en código, sin archivos de audio y sin internet. | Archivos `.mp3`/`.wav`. |
| **Gráficos con SVG y CSS a mano** | — | Gráfico de ventas por hora o día en Reportes. | Sin dependencia extra para un gráfico de barras. | Chart.js, Recharts (más peso en una PC de 4 GB). |

| **Playwright** (`@playwright/test`) | `1.66.0`, solo desarrollo | Pruebas de punta a punta: la app compilada en Chromium contra el backend real. | Prueba clics, atajos de teclado e impresión como en la caja. No entra al build ni al instalador. | — |

**Lo que el frontend no usa:** enrutador (React Router), librería de estado (Redux, Zustand), librería de gráficos ni de formularios.

## 2.3 Ejecución e instalación en Windows

| Tecnología | Para qué | Por qué | Alternativas descartadas |
|---|---|---|---|
| **Microsoft Edge en modo `--app`** (Chrome como respaldo) | Ventana dedicada de la caja, sin barra de direcciones. | Viene con Windows 10. Usa un perfil propio (`browser_profile`) y opciones de bajo consumo. `--kiosk-printing` imprime sin diálogo. Comentario en `Iniciar_PanPOS.vbs`: "evitar cierres repentinos en PCs con 4GB de RAM y Core i3". | Electron: empaqueta otro Chromium completo (más RAM y disco). Una pestaña normal del navegador expone la barra de direcciones y se mezcla con la navegación personal. |
| **Inno Setup 6** (`PanPOS_Setup.iss`) | Genera el instalador `.exe`. | Gratuito y scriptable. Permite reglas como "copiar la base solo si no existe" (`onlyifdoesntexist`) y "no borrar al desinstalar" (`uninsneveruninstall`). | MSI/WiX (más complejo). Un zip sin instalador queda como opción: `Instalar_Acceso_Directo.bat`. |
| **VBScript** (`Iniciar_PanPOS.vbs`) | Lanzador silencioso: un solo servidor, supervisor, cachés, una sola ventana. | `wscript.exe` corre sin mostrar consola y viene con Windows. | Un `.bat` mostraría una ventana de consola. PowerShell también abre consola y su política de ejecución puede bloquear scripts. |
| **Batch (`.cmd`/`.bat`)** | Supervisor generado (`panpos_supervisor.cmd`), `Detener_PanPOS.bat`, `Actualizar_PanPOS.bat` e `Instalar_Acceso_Directo.bat`. | Lo más simple para bucles y para invocar otros programas. | — |
| **PowerShell 5.1** (`actualizar_panpos.ps1`) | Actualizador transaccional con respaldo, verificación y reversión. | Viene con Windows 10. Trae `robocopy`, CIM/WMI, elevación a administrador (`-Verb RunAs`) y `Start-Transcript`. Se ejecuta con `-ExecutionPolicy Bypass` solo para ese proceso. | Un `.bat` no permite manejar errores ni revertir de forma confiable. |
| **WMI / CIM** | Encontrar los `php.exe` de PanPOS (por puerto en la línea de comando) y la ventana de Edge con su perfil. | Permite cerrar **solo** los procesos de PanPOS, sin tocar otros PHP ni el navegador personal. | `taskkill /IM php.exe`: mataría cualquier PHP del equipo. `Detener_PanPOS.bat` lo usa solo como último recurso. |
| **robocopy** | Respaldo y copia del código en el actualizador. | Viene con Windows. `/MIR` deja carpetas idénticas (`vendor`, `public\assets`, reversión) y `/XF`/`/XD` excluyen los datos de la caja. | `Copy-Item`: sin exclusiones ni espejo confiables. |

## 2.4 Herramientas de empaquetado (Linux)

| Herramienta | Para qué |
|---|---|
| **Bash** (`empaquetar_*.sh`, `scripts/preparar_app.sh`, `iniciar.sh`) | Compilar, preparar `app/`, generar los zips y levantar el entorno de desarrollo. |
| **rsync** | Copiar el backend a `app/` con exclusiones. |
| **Composer** | `install --no-dev --classmap-authoritative` para producción. |
| **npm** | `npm run build` del frontend. |
| **zip / unzip** | Generar los entregables y extraer el PHP de Windows. |
| **sed** | Convertir los scripts de Windows a CRLF y leer la versión del `.iss`. |
| **git** | `describe` para `VERSION_PANPOS.txt` y comprobación de la etiqueta `vX.Y.Z` antes de empaquetar. |
