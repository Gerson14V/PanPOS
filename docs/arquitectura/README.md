# Documentación técnica de PanPOS

Documentación de arquitectura de **PanPOS 1.1.8**, el sistema de punto de venta hecho a la medida para **una panadería en Costa Rica**. La fuente de verdad es el código: cada afirmación de estos documentos sale de los archivos del repositorio. Donde el código no permite saber algo, se indica como **"no determinado"**.

## Resumen en una página

**Qué es.** Un POS completo para el mostrador de una panadería: ventas con lector de código de barras y botones rápidos, cobro en efectivo, SINPE Móvil, tarjeta, crédito (fiado) o mixto, turnos de caja con arqueo, clientes con cuenta de crédito, inventario con kardex, proveedores, cortes y reportes. Está en uso diario en la caja del cliente.

**Restricciones que definieron todo el diseño.** Sin internet. Una sola PC con Windows 10, Core i3 y 4 GB de RAM. Sin soporte técnico cercano. Reporte Excel diario, respaldos a USB e impresión térmica.

**Arquitectura.**

```mermaid
flowchart LR
    E[Edge --app<br/>React SPA] -->|HTTP 127.0.0.1:8000| P[PHP portable<br/>servidor integrado + OPcache]
    P --> L[Laravel 13<br/>controladores → servicios]
    L --> D[(SQLite<br/>WAL · FULL)]
    L --> R[[Respaldos .sqlite<br/>local + USB]]
    L --> X[[Excel diario .xls]]
    V[Iniciar_PanPOS.vbs<br/>+ supervisor] -.arranca y vigila.-> P
    V -.abre.-> E
```

- **Frontend:** React 19 + TypeScript + Vite + Bootstrap. Un único contexto global; carrito guardado en el navegador; atajos F1–F12.
- **Backend:** API REST de Laravel 13 con tokens Sanctum. Reglas de negocio en servicios con transacciones y bloqueo de fila.
- **Datos:** un archivo SQLite por caja. 19 migraciones que se pueden volver a ejecutar sin fallar.
- **Windows:** carpeta portable `C:\PanPOS` con PHP y la aplicación. Lanzador VBScript silencioso, supervisor que reinicia PHP, instalador de Inno Setup y actualizador de PowerShell con reversión automática.

**Decisiones clave.**
1. SQLite y servidor integrado de PHP, en lugar de un motor de base y un servidor web instalados.
2. **Operaciones idempotentes:** una venta reintentada nunca se cobra dos veces.
3. Precios, existencias y saldos se validan siempre en el servidor.
4. Numeración por día, con un folio global para auditoría.
5. Cortes por fecha real, aunque un turno dure varios días.
6. Cinco tipos de respaldo.
7. Optimizaciones de memoria en PHP, Laravel y el navegador.
8. Instalación y actualización que nunca tocan los datos de la caja.

## Índice

| # | Documento | Contenido |
|---|---|---|
| 01 | [Visión general](01-vision-general.md) | Qué es, el cliente, el problema, los requisitos y el diagrama de componentes. |
| 02 | [Tecnologías](02-tecnologias.md) | Cada tecnología: para qué, por qué y qué alternativas se descartaron. |
| 03 | [Estructura](03-estructura.md) | Árbol comentado de todos los archivos del repositorio. |
| 04 | [Base de datos](04-base-de-datos.md) | Diagrama ER, tablas, columnas, índices y migraciones en orden. |
| 05 | [Backend](05-backend.md) | Rutas de la API, controladores, servicios, modelos, middleware y errores. |
| 06 | [Frontend](06-frontend.md) | Arranque, PosContext, cliente API, módulos, componentes, tema y atajos. |
| 07 | [Flujos](07-flujos.md) | Diagramas de secuencia de punta a punta de cada operación. |
| 08 | [Reglas de negocio](08-reglas-de-negocio.md) | Cálculos, numeración, existencias, crédito, botones rápidos y permisos. |
| 09 | [Confiabilidad](09-confiabilidad.md) | Respaldos, idempotencia, servidor de un solo hilo y optimizaciones para 4 GB. |
| 10 | [Windows](10-windows.md) | Empaquetado, instalador, lanzador, supervisor, actualizador e impresión silenciosa. |
| 11 | [Pruebas](11-pruebas.md) | Qué cubren las pruebas, cómo correrlas y qué no está cubierto. |
| 12 | [Glosario y límites](12-glosario-y-limites.md) | Términos del negocio, límites conocidos y relación con CajaPOS. |

## Cómo leer esta documentación

**Si va a mantener el sistema**, lea en este orden:
1. [01](01-vision-general.md) y [03](03-estructura.md), para ubicarse.
2. [04](04-base-de-datos.md) y [08](08-reglas-de-negocio.md): las reglas que no se deben romper.
3. [05](05-backend.md), [06](06-frontend.md) y [07](07-flujos.md) según la parte que vaya a tocar.
4. Antes de entregar una versión: [10](10-windows.md) (flujo de versión y empaquetado) y [11](11-pruebas.md).

Reglas de oro:
- La caja tiene **datos reales**: se actualiza solo con el zip de actualización.
- Las pruebas **no deben** escribir respaldos ni el Excel reales (simule `BackupService` y `ReporteExcelDiarioService`).
- Las migraciones nuevas deben poder ejecutarse de nuevo sin fallar (`Schema::hasColumn` / `hasIndex`), porque el lanzador corre `migrate` en cada arranque que regenera las cachés.

**Si es un entrevistador técnico**, este recorrido muestra las decisiones de ingeniería más interesantes:
1. [01 › Requisitos](01-vision-general.md#12-el-problema-y-los-requisitos) y [02](02-tecnologias.md): por qué este stack para estas restricciones.
2. [09 › Idempotencia](09-confiabilidad.md#93-idempotencia-cobrar-una-sola-vez-aunque-se-reintente) y [07 › Venta](07-flujos.md#72-venta-con-pago-mixto): cobro exactamente una vez.
3. [04 › Garantías de integridad](04-base-de-datos.md#45-garantías-de-integridad) y [08](08-reglas-de-negocio.md): el servidor como única fuente de verdad.
4. [10 › Actualizador](10-windows.md#108-actualizador-windowsactualizacion): actualización transaccional con reversión en una PC sin soporte.
5. [12 › Límites](12-glosario-y-limites.md#122-límites-conocidos): qué no hace y por qué.

## Convenciones

- Las rutas de la API se escriben sin el prefijo `/api` cuando el contexto es claro.
- "Servidor" quiere decir que la API aplica la regla; "interfaz" quiere decir que solo la aplica el frontend.
- Los diagramas están en Mermaid; GitHub y la mayoría de los editores Markdown los muestran.
- El nombre del negocio cliente no aparece en esta documentación.
