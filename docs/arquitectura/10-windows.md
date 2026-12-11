# 10. Windows: empaquetado, instalación, lanzador y actualización

PanPOS se desarrolla en Linux y se ejecuta en Windows 10. Todo lo que hace falta para correrlo (PHP, la aplicación y los lanzadores) viaja en una carpeta **portable** que se instala en `C:\PanPOS`. No se instalan servicios, bases de datos ni dependencias en el sistema.

## 10.1 Estructura instalada en la caja

```text
C:\PanPOS\
├── app\                          Laravel + frontend compilado (public\pos.html, public\assets\)
│   ├── .env                      Configuración de esta caja (nunca se reemplaza)
│   ├── database\database.sqlite  DATOS DE LA CAJA (nunca se reemplaza)
│   ├── storage\                  Logs, cachés y respaldos automáticos
│   └── VERSION_PANPOS.txt        Versión instalada (la escribe preparar_app.sh)
├── php\                          PHP 8.x portable para Windows + php-panpos.ini
├── Iniciar_PanPOS.vbs            Lanzador silencioso (lo usa el ícono del Escritorio)
├── Detener_PanPOS.bat            Detiene el servidor de PanPOS
├── Instalar_Acceso_Directo.bat   Crea el ícono del Escritorio (instalación sin Inno Setup)
├── panpos.ico
├── browser_profile\              Perfil propio de Edge para PanPOS (se crea al abrir)
├── respaldos_actualizacion\      Respaldos del lanzador y del actualizador
├── php_error.log (+ .old)        Errores de PHP y del supervisor
├── panpos_supervisor.cmd         Lo genera el lanzador en cada arranque
├── servidor_activo.flag          Indica al supervisor que debe seguir vivo
├── iniciando.lock, abriendo_ventana.lock   Candados contra el doble clic
└── impresion_silenciosa.activar  (opcional) Activa --kiosk-printing
```

## 10.2 Empaquetado (en Linux)

```mermaid
flowchart LR
    S[scripts/preparar_app.sh] -->|npm run build| F[frontend/dist]
    S -->|rsync backend sin .env, BD, storage, tests| A[app/]
    S -->|composer install --no-dev --classmap-authoritative| A
    F -->|index.html → public/pos.html| A
    EA[empaquetar_actualizacion.sh] -->|php artisan test| T{¿pruebas OK?}
    T -->|sí| S
    EA --> ZA[PanPOS X.Y.Z Actualizacion.zip]
    EW[empaquetar_windows.sh] --> S
    EW -->|+ PHP Windows + .env + BD nueva con seed| ZI[PanPOS X.Y.Z Instalador.zip]
```

### `scripts/preparar_app.sh <destino>`
Lo usan ambos empaquetadores.
1. `npm run build` del frontend.
2. `rsync` del backend **sin** `.git`, `node_modules`, `tests`, `.env*`, `storage`, `database.sqlite*`, cachés, `phpunit.xml`, `CLAUDE.md`/`AGENTS.md`/`README.md`, `vite.config.js`, `package.json` ni `resources/js|css`. Algunas de estas exclusiones apuntan a archivos que ya no existen en el repositorio; no tienen efecto.
3. `composer install --no-dev --classmap-authoritative`.
4. Copia `frontend/dist` a `public/` y renombra `index.html` a `pos.html`, junto con los íconos.
5. Escribe `VERSION_PANPOS.txt`: la versión de `windows/PanPOS_Setup.iss`, el commit (`git describe`) y la fecha.

**Por qué el paquete nunca lleva `.env`, la base ni `storage/`:** pertenecen a cada caja. Un paquete que los incluyera podría pisar las ventas reales.

### `empaquetar_actualizacion.sh`
1. Lee la versión de `windows/PanPOS_Setup.iss` (`#define MyAppVersion`).
2. **Se detiene** si `backend/`, `frontend/` o `windows/` no coinciden con la etiqueta git `vX.Y.Z` o tienen cambios sin commit. **Por qué:** evita sobrescribir el zip de una versión ya entregada con código distinto.
3. Corre `php artisan test`; si falla, se detiene.
4. Prepara `app/` en una carpeta temporal, **verifica que no contenga `.env`, `database.sqlite` ni `storage/`**, y copia el actualizador, el verificador, el `LEEME`, el lanzador, el detenedor y `php-panpos.ini`.
5. Convierte los finales de línea a CRLF (los `.bat`, `.ps1` y `.vbs` lo necesitan).
6. Genera **solo** `~/Escritorio/PanPOS X.Y.Z Actualizacion.zip` y borra la carpeta temporal.

### `empaquetar_windows.sh [php-8.x-Win32-vs17-x64.zip]`
1. Misma comprobación de versión y etiqueta.
2. Usa el zip de **PHP para Windows (x64 Thread Safe)** que recibe como argumento o el más reciente en `~/Descargas`, y verifica que traiga `php.exe`, OPcache, `pdo_sqlite`, `sqlite3`, `mbstring` y `openssl`.
3. Prepara `PanPOS_Windows/` con `app/` y `php/`.
4. Escribe un **`.env` de producción**: `APP_ENV=production`, `APP_DEBUG=false`, locale `es`, log `single` con nivel `error`, sesión y caché en archivo, cola `sync`.
5. Crea una **base nueva**: `key:generate`, `migrate` y `db:seed` (usuario `admin`/`admin123`). Borra las cachés, porque contienen rutas absolutas y se generan en Windows.
6. Copia los lanzadores, `php-panpos.ini` y el ícono, y los convierte a CRLF.
7. Copia `PanPOS_Setup.iss` y escribe `LEEME_INSTALADOR.txt`.
8. Genera **solo** `~/Escritorio/PanPOS X.Y.Z Instalador.zip`.

El `.exe` se compila **en Windows** con Inno Setup 6, abriendo `PanPOS_Setup.iss` y presionando Ctrl+F9.

### Otros archivos
- `iniciar.sh` levanta en desarrollo `php artisan serve` (puerto 8000) y `npm run dev` a la vez, y los cierra con Ctrl+C.
- `assets/panpos.ico` es el ícono del instalador y del acceso directo.
- `assets/logo.jpg` es el logo del cliente. Si algún script lo usa: no determinado; ninguno lo referencia.

## 10.3 Instalador (`windows/PanPOS_Setup.iss`, Inno Setup 6)

| Sección | Qué hace |
|---|---|
| `[Setup]` | `AppId` **fijo** desde la versión 1.0.0, para que Windows reconozca cada instalador nuevo como actualización. Carpeta por defecto `C:\PanPOS` (reutiliza la anterior), `PrivilegesRequired=lowest` (no exige administrador), compresión `lzma2/ultra64` y español. |
| `[Dirs]` | Crea las carpetas de `storage` y `bootstrap\cache` con **`uninsneveruninstall`**: desinstalar no las borra. |
| `[InstallDelete]` | Borra las cachés `bootstrap\cache\*.php` y `panpos_ruta.txt`, para que el lanzador las regenere con respaldo y migraciones. |
| `[Files]` | Copia todo **excepto** `browser_profile`, logs, `database.sqlite*`, `.env`, `storage\*` y cachés. **La base y el `.env` se copian solo con `onlyifdoesntexist uninsneveruninstall`:** en una caja con datos nunca se reemplazan, y desinstalar no los borra. |
| `[Icons]` | Accesos directos en el menú Inicio y, si se marca la tarea, en el Escritorio. Apuntan a `wscript.exe "C:\PanPOS\Iniciar_PanPOS.vbs"`, así el arranque no muestra consola. |
| `[Run]` | Ofrece "Iniciar PanPOS ahora" al terminar. |
| `[UninstallRun]` | Ejecuta `Detener_PanPOS.bat` antes de desinstalar. |
| `[UninstallDelete]` | Borra solo lo descartable: perfil del navegador, logs, candados, el marcador del servidor y el supervisor. |
| `[Code] PrepareToInstall` | Si PanPOS ya está instalado, ejecuta `Detener_PanPOS.bat` **antes de copiar**, porque PHP mantiene abiertos los archivos. |

**Protección de datos al reinstalar:** instalar el `.exe` encima de una caja en uso conserva la base, el `.env` y los respaldos. En el siguiente arranque el lanzador detecta que faltan las cachés, **respalda la base**, aplica las migraciones pendientes y regenera las cachés.

## 10.4 Lanzador silencioso (`windows/Iniciar_PanPOS.vbs`)

Es un script de VBScript ejecutado con `wscript.exe`, sin ventana de consola.

```mermaid
flowchart TD
    I([Doble clic en el ícono]) --> P{¿php.exe existe?}
    P -->|no| E1[MsgBox: falta php.exe]
    P -->|sí| R{¿GET /api/sistema/publico<br/>responde 200?}
    R -->|sí| W
    R -->|no| L{¿Toma iniciando.lock?}
    L -->|no: otro lanzador arranca| ESP[Espera hasta 30 s a que responda y sale]
    L -->|sí| PR{¿Hay php.exe en 127.0.0.1:8000?}
    PR -->|sí| T[Le da hasta unos 35 s<br/>por si está ocupado] --> C{¿Responde?}
    C -->|no: colgado| K[DetenerServidores: taskkill]
    C -->|sí| OK
    PR -->|no| IS
    K --> IS[IniciarServidor:<br/>RotarLog → PrepararCaches → supervisor]
    IS --> RR{¿Responde en menos de 15 s?}
    RR -->|no| E2[MsgBox: revisar php_error.log]
    RR -->|sí| OK[Libera el candado]
    OK --> W{¿Toma abriendo_ventana.lock?}
    W -->|no y otro clic la abre| WA[Espera la ventana y la trae al frente]
    W -->|sí y ya hay ventana| AF[AppActivate: trae al frente]
    W -->|sí y no hay ventana| N[Abre Edge/Chrome --app<br/>con perfil y opciones de bajo consumo]
```

**Funciones principales:**
- **`ServidorResponde(ms)`**: `GET /api/sistema/publico` con MSXML2; `true` si responde 200.
- **`ProcesosServidor()` / `DetenerServidores()`**: buscan con WMI los `php.exe` cuya línea de comando contiene `127.0.0.1:8000` y los terminan. **No tocan otros programas PHP.**
- **`PrepararCaches()`**: si falta `bootstrap\cache\config.php` o si `panpos_ruta.txt` tiene otra carpeta, ejecuta `RespaldarBaseDatos`, `migrate --force`, `optimize:clear` y `optimize`. **Solo guarda el marcador si la migración y `optimize` terminaron bien.** **Por qué:** las cachés de Laravel guardan rutas absolutas; moverse de carpeta las invalida.
- **`RespaldarBaseDatos()`**: copia `database.sqlite`, `-wal` y `-shm` a `respaldos_actualizacion\antes_de_iniciar_<sello>.sqlite*` (con el servidor detenido).
- **`RotarLog()`**: si `php_error.log` supera 2 MB, lo renombra a `.old`.
- **`IniciarServidor()`**: crea `servidor_activo.flag`, escribe `panpos_supervisor.cmd` y lo ejecuta oculto.
- **`TomarCandado(ruta, segundos)`**: crea el archivo solo si no existe; un candado más viejo que `segundos` se considera abandonado y se descarta. **Por qué:** con un doble clic rápido en el ícono, dos lanzadores levantarían dos servidores o dos ventanas.
- **`EsperarVentana(s)`**: si hay un navegador con el perfil de PanPOS, `AppActivate("PanPOS - Panader")` lo trae al frente. **Busca por el título de la página** (y no solo "PanPOS") para no confundirse con carpetas como "PanPOS_Actualizacion_…" abiertas en el Explorador.

**Supervisor que reinicia PHP (`panpos_supervisor.cmd`, generado):**
```bat
:BUCLE
if not exist servidor_activo.flag exit
php.exe -q -c php-panpos.ini -S 127.0.0.1:8000 -t app\public app\server.php 2>> php_error.log
if not exist servidor_activo.flag exit      ← detenido a propósito
FALLOS += 1  → anota en php_error.log
si FALLOS >= 5 → borra el flag y termina   ← evita un bucle infinito
timeout 1 s → goto BUCLE
```
El marcador `servidor_activo.flag` distingue una **caída** (reiniciar) de una **detención a propósito** (`Detener_PanPOS.bat`, el actualizador o el desinstalador lo borran antes de matar PHP).

**Una sola ventana:** dos ventanas con el mismo usuario se cerrarían la sesión mutuamente, porque cada ingreso revoca los tokens previos. Por eso el lanzador, si ya hay una ventana de PanPOS, la trae al frente en lugar de abrir otra.

**Navegador:** prueba en orden Edge (x86 y x64) y Chrome (x64 y x86) con `--app=http://127.0.0.1:8000 --user-data-dir=browser_profile --start-maximized` más las opciones de bajo consumo (ver [09-confiabilidad.md](09-confiabilidad.md)). Si no encuentra ninguno, abre la URL con el navegador por defecto.

**Perfil propio (`browser_profile`):** aísla la caja del navegador personal del equipo (sin extensiones, sin sincronización, sin contraseñas guardadas de otros usos) y permite identificar la ventana de PanPOS por su línea de comando.

## 10.5 Impresión silenciosa

1. En **Configuración → Impresora de Tickets** se activa "Impresión silenciosa".
2. `UsuarioConfigController::actualizarConfiguracion` crea el archivo `C:\PanPOS\impresion_silenciosa.activar` (o lo borra al desactivarla).
3. El **próximo arranque** del lanzador agrega `--kiosk-printing` a Edge.
4. Desde entonces, `window.print()` del iframe del tiquete imprime **directo en la impresora predeterminada de Windows**, sin diálogo.

El archivo está en el `.gitignore` raíz para que no se suba si se crea al probar en desarrollo. La gaveta de dinero conectada por RJ11 se abre desde el controlador de la impresora, no desde PanPOS.

## 10.6 Detener (`windows/Detener_PanPOS.bat`)

Borra `servidor_activo.flag` (para que el supervisor no reinicie PHP) y termina con PowerShell y CIM **solo** los `php.exe` que escuchan en `127.0.0.1:8000`. Si PowerShell falla, recurre a `taskkill /F /IM php.exe`, que **sí** terminaría cualquier PHP del equipo.

## 10.7 Acceso directo sin Inno Setup (`windows/Instalar_Acceso_Directo.bat`)

Crea `PanPOS.lnk` en el Escritorio, que apunta a `wscript.exe "<carpeta>\Iniciar_PanPOS.vbs"` con el ícono `panpos.ico`, y refresca la caché de íconos (`ie4uinit.exe -show`). Sirve para instalar copiando la carpeta `PanPOS_Windows` a mano.

## 10.8 Actualizador (`windows/actualizacion/`)

| Archivo | Rol |
|---|---|
| `Actualizar_PanPOS.bat` | Ejecuta `actualizar_panpos.ps1` con `-ExecutionPolicy Bypass` **solo para ese proceso** (no cambia la política del sistema) y deja la ventana abierta al final. |
| `actualizar_panpos.ps1` | Actualizador transaccional (ver abajo). |
| `verificar_bd.php` | Verificación **de solo lectura**: `PRAGMA quick_check` y cantidad de registros de las 11 tablas de negocio. Imprime una línea `PANPOS_JSON=…`; el marcador permite encontrarla aunque PHP imprima advertencias antes. |
| `LEEME_ACTUALIZACION.txt` | Instrucciones para el usuario y novedades de la versión. |

**Pasos de `actualizar_panpos.ps1`:**

```mermaid
flowchart TD
    A[¿Paquete descomprimido?<br/>existe app\artisan] -->|no| X1[Error: extraer el zip primero]
    A --> B[¿Instalación en C:\PanPOS?<br/>si no, la pregunta]
    B --> C[¿Permiso de escritura?<br/>si no, se reabre como administrador]
    C --> D[Muestra versión actual y nueva<br/>pide escribir SI]
    D --> S1[Paso 1: Detener PanPOS:<br/>borra flag, mata php :8000, espera hasta 2 min las tareas<br/>de fondo (CSV) y las detiene, y Edge con browser_profile]
    S1 --> S2[Paso 2: verificar_bd.php: integridad y conteos ANTES]
    S2 --> S3[Paso 3: Respaldo: robocopy de app\ completo,<br/>lanzador, detenedor y php.ini<br/>verifica el tamaño de la BD copiada]
    S3 --> S4[Paso 4: Código nuevo: robocopy SIN .env, BD ni storage<br/>vendor y public\assets con /MIR<br/>borra cachés]
    S4 --> S5[Paso 5: artisan migrate --force]
    S5 --> S6[Paso 6: optimize:clear + optimize<br/>copia el lanzador e ini nuevos<br/>Unblock-File, verifica OPcache]
    S6 --> S7[Paso 7: verificar_bd.php DESPUÉS:<br/>ninguna tabla puede tener menos registros]
    S7 --> OK[Listo: abre PanPOS]
    S2 & S3 & S4 & S5 & S6 & S7 -->|error| RB{¿Respaldo listo?}
    RB -->|sí| RS[Restaura: robocopy /MIR del respaldo sobre app\<br/>más lanzador e ini anteriores]
    RB -->|no| NM[No se modificó nada]
```

**Decisiones que vale la pena conocer:**
- **Espera las tareas en segundo plano:** exportar o importar productos corre en un `php.exe` aparte (`artisan panpos:productos-csv`) que no usa el puerto 8000. El paso 1 espera hasta 2 minutos a que termine y, si sigue, lo detiene; así ninguna importación escribe en la base mientras se respalda. Si no logra detenerlo, la actualización se cancela sin tocar nada.
- **PHP se ejecuta desde la carpeta `php\`** porque `php-panpos.ini` usa `extension_dir = "ext"`, una ruta relativa.
- **Se usa el `php-panpos.ini` del paquete** (el nuevo), así una configuración vieja de la caja no muestra advertencias durante la actualización.
- **`$ErrorActionPreference = 'Continue'` dentro de `Ejecutar-Php`:** en PowerShell 5.1, cualquier texto que un programa externo escriba en stderr se convierte en excepción; aquí solo importa el código de salida.
- **La verificación de OPcache usa comillas simples** dentro del código PHP, porque PowerShell 5.1 corrompe las comillas dobles al pasarlas a `php.exe`.
- **`vendor` y `public\assets` se copian con `/MIR`**, que borra las librerías y archivos que ya no existen. El resto de `app\` se copia con `/E`, que no borra: los archivos eliminados del repositorio pueden quedar en la caja sin efecto.
- **`Unblock-File`** quita la marca de "descargado de internet", que mostraría una advertencia de seguridad en cada arranque.
- El registro completo queda en `respaldos_actualizacion\actualizacion_<fecha>.log` (`Start-Transcript`).
- El parámetro `-SinConfirmar` omite la pregunta; `-Elevado` lo agrega el propio script al reabrirse como administrador.

## 10.9 Configuración de PHP (`windows/php-panpos.ini`)

Extensiones: `pdo_sqlite`, `sqlite3`, `mbstring`, `openssl`, `fileinfo`, `gd`, `curl` y `zip`. Zona horaria `America/Costa_Rica`, `memory_limit = 128M`, `max_execution_time = 120`, errores solo al log, caché de rutas y OPcache sin JIT (detalle en [09-confiabilidad.md](09-confiabilidad.md)).

## 10.10 Flujo de una nueva versión

1. Subir `MyAppVersion` en `windows/PanPOS_Setup.iss`.
2. Commit y `git tag -a vX.Y.Z`.
3. `./empaquetar_actualizacion.sh` para las cajas con datos y `./empaquetar_windows.sh` para instalaciones nuevas.
4. En la caja: descomprimir `PanPOS X.Y.Z Actualizacion.zip` y ejecutar `Actualizar_PanPOS.bat`.
