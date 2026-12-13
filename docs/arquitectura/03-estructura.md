# 3. Estructura del repositorio

Árbol comentado de **todos** los archivos que versiona git (`git ls-files`). Lo que no está en git (`vendor/`, `node_modules/`, `dist/`, `.env`, `database.sqlite`, `storage/` con datos) se genera o pertenece a cada caja.

```text
PanPOS/
├── .gitignore                  (raíz) Ignora impresion_silenciosa.activar (marcador que se crea al
│                               activar la impresión silenciosa; ver 10-windows.md)
├── README.md                   Presentación del proyecto (portafolio)
├── iniciar.sh                  Desarrollo: levanta `php artisan serve` (:8000) y `npm run dev`
│                               a la vez; Ctrl+C cierra ambos
├── empaquetar_actualizacion.sh Genera "PanPOS X.Y.Z Actualizacion.zip" (cajas con datos)
├── empaquetar_windows.sh       Genera "PanPOS X.Y.Z Instalador.zip" (instalación nueva con PHP)
├── assets/
│   ├── logo.jpg                Logo del cliente (no lo referencia ningún script ni componente)
│   └── panpos.ico              Ícono del instalador, del acceso directo y de la desinstalación
├── scripts/
│   └── preparar_app.sh         Compila el frontend y arma app/ de producción (sin datos de la caja)
├── CLAUDE.md                   Guía para asistentes de IA: reglas del sistema y decisiones del dueño
├── docs/
│   ├── arquitectura/           Esta documentación
│   ├── REVISION_BACKPORT.md    Correcciones de CajaPOS llevadas a PanPOS (1.2.0) y qué probar en Windows
│   ├── PRUEBAS_FUNCIONALES.md  Inventario de funciones, situaciones a probar y la prueba que cubre cada una
│   └── INFORME_VERIFICACION.md Verificación funcional completa (1.2.3): errores corregidos y qué probar en Windows
├── backend/                    API Laravel 13 (ver 05-backend.md)
├── frontend/                   SPA React 19 + TypeScript + Vite (ver 06-frontend.md)
└── windows/                    Lanzador, instalador y actualizador de Windows (ver 10-windows.md)
```

## 3.1 `backend/`

```text
backend/
├── artisan                         CLI de Laravel (migrate, optimize, test…)
├── server.php                      Router para `php -S`: sirve archivos reales de public/ y el resto
│                                   va a Laravel (con protección contra ../)
├── composer.json                   Dependencias PHP, autoload (App\, Database\Seeders\), scripts de
│                                   composer; licencia "proprietary"
├── composer.lock                   Versiones exactas instaladas
├── phpunit.xml                     Suites Unit y Feature; SQLite :memory:, bcrypt 4, caché array
├── pint.json                       Preset laravel; excluye database/migrations
├── .env.example                    Plantilla de entorno para desarrollo (la de Laravel)
├── .editorconfig                   UTF-8, LF, 4 espacios (2 en YAML)
├── .gitattributes                  Finales de línea LF y drivers de diff por tipo de archivo
├── .gitignore                      (backend/.gitignore) Ignora vendor/, .env, *.log, node_modules,
│                                   cachés de IDE, etc.
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Controller.php      Clase base vacía (plantilla)
│   │   │   └── Api/
│   │   │       ├── UsuarioConfigController.php  Ingreso, sesión, usuarios, configuración, respaldo diario
│   │   │       ├── VentaController.php          Ventas, ticket en espera, anulación (+ existencias actualizadas)
│   │   │       ├── TurnoCajaController.php      Turnos, efectivo, movimientos, cierre con respaldo y Excel
│   │   │       ├── ClienteController.php        Clientes, estado de cuenta, préstamos y abonos
│   │   │       ├── ProductoController.php       Productos, códigos cortos, ajustes de existencia, kardex
│   │   │       ├── DepartamentoController.php   Proveedores (con reactivación)
│   │   │       ├── ProductoCsvController.php    Exportar e importar productos en CSV (solo admin)
│   │   │       └── ReporteBackupController.php  Reporte por período, Excel, respaldo manual
│   │   └── Middleware/
│   │       └── EnsureAdmin.php     403 si el usuario no es admin
│   ├── Models/                     Eloquent: Usuario, ConfiguracionSistema, Departamento, Producto,
│   │                               MovimientoInventario, Cliente, TurnoCaja, MovimientoCaja, Venta,
│   │                               DetalleVenta, PagoVenta (un archivo .php por modelo)
│   ├── Providers/
│   │   └── AppServiceProvider.php  PRAGMAs de SQLite al abrir cada conexión
│   └── Services/
│       ├── VentaService.php              Venta, anulación, numeración y saldo de crédito
│       ├── TurnoCajaService.php          Turnos, efectivo, movimientos, cortes de cajero y del día
│       ├── InventarioService.php         Kardex y existencias
│       ├── BackupService.php             VACUUM INTO, rotación, USB y respaldo diario
│       ├── CsvService.php                Lectura/escritura de CSV (codificación, separador, números)
│       ├── ProductosCsvService.php       Importar/exportar el catálogo con vista previa
│       ├── ProcesoSegundoPlano.php       Lanza un comando artisan como proceso aparte
│       └── ReporteExcelDiarioService.php Excel maestro diario (HTML .xls, escritura atómica)
├── bootstrap/
│   ├── app.php                     Rutas, middleware y errores JSON en api/*
│   ├── providers.php               Registra AppServiceProvider
│   └── cache/.gitignore            Carpeta de cachés de optimize (no se versionan)
├── config/                         app.php (zona horaria y locale), auth.php, cache.php,
│                                   cors.php (orígenes locales para desarrollo con Vite),
│                                   database.php (SQLite WAL/FULL/IMMEDIATE), filesystems.php,
│                                   hashing.php (bcrypt 10), logging.php, mail.php, queue.php,
│                                   sanctum.php (solo tokens, 20 h, sin last_used_at),
│                                   services.php, session.php
├── database/
│   ├── .gitignore                  Ignora *.sqlite* (la base es de cada caja)
│   ├── migrations/                 19 migraciones (ver 04-base-de-datos.md):
│   │                               2026_11_17_152759_create_usuarios_table.php
│   │                               2026_11_17_152800_create_configuracion_sistema_table.php
│   │                               2026_11_17_152801_create_departamentos_table.php
│   │                               2026_11_17_152802_create_productos_table.php
│   │                               2026_11_17_152803_create_movimientos_inventario_table.php
│   │                               2026_11_17_152804_create_clientes_table.php
│   │                               2026_11_17_152805_create_turnos_caja_table.php
│   │                               2026_11_17_152806_create_movimientos_caja_table.php
│   │                               2026_11_17_152807_create_ventas_table.php
│   │                               2026_11_17_152808_create_detalle_ventas_table.php
│   │                               2026_11_17_152809_create_pagos_venta_table.php
│   │                               2026_11_17_165833_create_personal_access_tokens_table.php
│   │                               2026_11_20_000001_add_performance_indexes_to_panpos.php
│   │                               2026_11_20_000002_harden_ventas_and_turnos_integrity.php
│   │                               2026_11_23_000001_add_idempotency_to_movimientos_caja.php
│   │                               2026_11_25_000001_add_numero_dia_to_ventas.php
│   │                               2026_11_29_000001_add_numero_dia_to_turnos_caja.php
│   │                               2026_12_11_000002_add_efectivo_dejado_caja_to_turnos_caja.php
│   │                               2026_12_11_000003_add_diferencia_apertura_to_turnos_caja.php
│   └── seeders/
│       └── DatabaseSeeder.php      admin/admin123, configuración inicial, proveedores y productos de ejemplo
├── lang/
│   ├── es.json                     Traducción de "(and :count more errors)"
│   └── es/validation.php           Mensajes de validación y nombres de campos en español
├── public/
│   ├── index.php                   Punto de entrada HTTP de Laravel
│   ├── .htaccess                   Reescritura para Apache (plantilla; en producción no se usa Apache)
│   ├── favicon.ico                 (backend/public/favicon.ico) Lo reemplaza el ícono del frontend al empaquetar
│   └── robots.txt                  Plantilla
│   (al empaquetar se agregan pos.html y assets/ desde frontend/dist)
├── resources/
│   └── views/.gitkeep              Mantiene la carpeta: `artisan optimize` (view:cache) falla si no existe
├── routes/
│   ├── api.php                     Todas las rutas /api (ver 05-backend.md)
│   ├── web.php                     Cualquier ruta que no sea /api → public/pos.html
│   └── console.php                 `inspire` (plantilla) y `panpos:productos-csv {accion}`
├── storage/                        Solo se versionan sus .gitignore, para conservar la estructura:
│                                   storage/app/.gitignore, storage/app/private/.gitignore,
│                                   storage/app/public/.gitignore, storage/framework/.gitignore,
│                                   storage/framework/cache/.gitignore,
│                                   storage/framework/cache/data/.gitignore,
│                                   storage/framework/cache/locks/.gitignore,
│                                   storage/framework/sessions/.gitignore,
│                                   storage/framework/testing/.gitignore,
│                                   storage/framework/views/.gitignore, storage/logs/.gitignore
│                                   (en la caja aquí viven storage/app/backups y los logs)
└── tests/
    ├── TestCase.php                Clase base
    ├── Feature/PanPosCoreTest.php  20 pruebas de integración del negocio (ver 11-pruebas.md)
    ├── Feature/ExampleTest.php     GET /api/sistema/publico responde 200
    ├── Feature/ProductosCsvImportarTest.php, Feature/ProductosCsvTest.php,
    │   Feature/ProductosCsvTareaTest.php, Feature/ProductosCsvRespaldoTest.php,
    │   Feature/ProductosCsvPanposTest.php   Importar/exportar productos (53 pruebas)
    ├── Feature/BackportCajaPosTest.php      Correcciones traídas de CajaPOS (13 pruebas)
    ├── Feature/BackportRespaldoTest.php     Respaldos reales: USB, mismo segundo, rotación (4 pruebas)
    ├── Feature/TurnosArrastreCajaTest.php   Arrastre de caja entre turnos y corte del día (18 pruebas)
    ├── Feature/RutasPermisosValidacionTest.php  Las 50 rutas sin sesión, como cajero y admin, y datos raros (9 pruebas)
    ├── Feature/ActualizacionDatosTest.php   Migrar una base con 4 meses de datos sin perder nada (2 pruebas)
    ├── Feature/VerificacionFuncionalTest.php  Errores y casos de la verificación funcional (10 pruebas)
    └── Unit/ExampleTest.php        Prueba de plantilla (assertTrue)
```

## 3.2 `frontend/`

```text
frontend/
├── index.html              Página única; su <title> lo usa el lanzador para encontrar la ventana
├── package.json            Scripts dev/build/lint/preview/test:e2e y dependencias (Playwright solo de desarrollo)
├── playwright.config.ts    Pruebas de punta a punta: Chromium del sistema, pantalla 1366×768, dos servidores de prueba
├── e2e/                    Pruebas de punta a punta (ver 11-pruebas.md)
│   ├── *.spec.ts           Sesión, ventas, espera, anulaciones, caja, clientes, productos, corte, configuración, teclado, errores, cajero
│   ├── ayudantes.ts        Ingresar, abrir turno, escanear, montos y PHP sobre la base de prueba
│   ├── reiniciar-base.sh   Base SQLite de prueba nueva en e2e/.tmp (nunca la de desarrollo)
│   ├── servidor-api.sh     Backend real en 127.0.0.1:8020 sobre esa base
│   ├── datos.php           Datos base: cajera, Coca Cola con 5 unidades, cliente y rutas temporales
│   └── vite.e2e.config.ts  vite preview en 127.0.0.1:4173 reenviando /api al backend de prueba
├── package-lock.json       Versiones exactas de npm
├── vite.config.ts          Plugin iconosIncrustados (fuente woff2 dentro del CSS)
├── eslint.config.js        ESLint + typescript-eslint + react-hooks + react-refresh
├── tsconfig.json           Referencias a tsconfig.app.json y tsconfig.node.json
├── tsconfig.app.json       TypeScript del código de src/ (ES2023, sin strict)
├── tsconfig.node.json      TypeScript de vite.config.ts
├── .gitignore              (frontend/.gitignore) node_modules, dist, logs, editores
├── public/
│   ├── favicon.ico         (frontend/public/favicon.ico) Íconos de la ventana
│   ├── icon-64.png
│   ├── icon-256.png
│   └── baguettes.png       Marca de agua del fondo (theme-bakery.css)
└── src/
    ├── main.tsx            Monta <App/> con StrictMode y ErrorBoundary; importa Bootstrap y el tema
    ├── App.tsx             MainLayout: barra, módulos, F1–F4, Salir con cierre, aviso de turno viejo
    ├── theme-bakery.css    Tema café/crema, ajustes para 1366×768, impresión del corte
    ├── api/client.ts       Axios, token en localStorage, interceptores, reintento idempotente, mensajes
    ├── context/PosContext.tsx  Estado global: sesión, turno, catálogos, carrito persistente
    ├── types/models.ts     Tipos de catálogos, carrito y respuestas de la API
    ├── utils/
    │   ├── ticket.ts       Tiquetes de venta y de corte (HTML) e impresión por iframe
    │   ├── sonidos.ts      Tonos con Web Audio
    │   ├── dejadoCaja.ts   Cálculo de lo que se deja en caja al cerrar (lo usa DejarEnCaja)
    │   └── fechaLocal.ts   Fecha local YYYY-MM-DD (no UTC)
    └── components/
        ├── LoginTurnoModal.tsx           Ingreso, continuar o cerrar turno, apertura
        ├── ModuloVentas.tsx              F1: caja, cobro, espera, F7/F8, ventas del día
        ├── ModuloClientes.tsx            F2: clientes, estado de cuenta, préstamos y abonos
        ├── ModuloProductosInventario.tsx F3: productos, existencias, kardex
        ├── ModuloProveedores.tsx         F4: proveedores y ranking de ventas
        ├── ModuloCorteReportes.tsx       Corte de cajero y del día, cierre, reportes
        ├── ModuloConfiguracion.tsx       Configuración (solo admin)
        ├── ProductosCsv.tsx              Configuración › Productos: importar / exportar
        ├── BotonAccion.tsx               Botón con estado de carga y aviso "lento"
        ├── DejarEnCaja.tsx               Campo "Dejar en caja para el siguiente turno" de los tres cierres
        ├── AvisoFlotante.tsx             Aviso que no desplaza la pantalla
        └── ErrorBoundary.tsx             Pantalla de recuperación ante errores de React
```

## 3.3 `windows/`

```text
windows/
├── Iniciar_PanPOS.vbs          Lanzador silencioso: un servidor, supervisor, cachés, una ventana
├── Detener_PanPOS.bat          Detiene solo el PHP de PanPOS (puerto 8000)
├── Instalar_Acceso_Directo.bat Crea PanPOS.lnk en el Escritorio (instalación sin Inno Setup)
├── php-panpos.ini              Extensiones, zona horaria, OPcache sin JIT, caché de rutas
├── PanPOS_Setup.iss            Script de Inno Setup 6 (versión de la app: MyAppVersion)
└── actualizacion/
    ├── Actualizar_PanPOS.bat       Ejecuta el actualizador de PowerShell
    ├── actualizar_panpos.ps1       Respaldo → código nuevo → migrar → verificar → revertir si falla
    ├── verificar_bd.php            quick_check y conteos de las tablas de negocio (línea PANPOS_JSON=)
    └── LEEME_ACTUALIZACION.txt     Instrucciones para el usuario de la caja
```

## 3.4 Lo que se genera y no está en git

| Ruta | Origen |
|---|---|
| `backend/vendor/` | `composer install` |
| `frontend/node_modules/`, `frontend/dist/` | `npm install`, `npm run build` |
| `backend/.env` | Copia de `.env.example` (desarrollo) o el que escribe `empaquetar_windows.sh` (producción) |
| `backend/database/database.sqlite` | Creado a mano en desarrollo o por el empaquetador del instalador |
| `backend/bootstrap/cache/*.php`, `panpos_ruta.txt` | `artisan optimize` y el lanzador |
| `backend/public/pos.html`, `backend/public/assets/` | `scripts/preparar_app.sh` |
| `app/VERSION_PANPOS.txt` (en el paquete) | `scripts/preparar_app.sh` |
| `C:\PanPOS\browser_profile`, `php_error.log`, `*.lock`, `servidor_activo.flag`, `panpos_supervisor.cmd`, `respaldos_actualizacion\` | El lanzador y el actualizador, en la caja |
