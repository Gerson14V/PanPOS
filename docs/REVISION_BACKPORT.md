# Revisión: correcciones de CajaPOS llevadas a PanPOS

Fecha: 11 de diciembre de 2026. Base: commit `279e788` (PanPOS 1.1.9 publicado).

PanPOS está en producción, así que solo se corrigieron errores confirmados en el código de PanPOS.
No se hicieron refactors, cambios visuales ni funciones nuevas. Tampoco se tocaron migraciones, rutas,
la estructura de la base de datos, el reporte Excel diario, el puerto 8000, el instalador ni el actualizador.

Fuentes: `CajaPOS/docs/REVISION_CLAUDE.md`, `CajaPOS/docs/REVISION_ANTIGRAVITY.md` y los 41 commits
`fix` de CajaPOS (`git log --grep=fix`).

## Resultado

| | Antes | Después |
|---|---|---|
| `php artisan test` | 75 pruebas | 92 pruebas (592 aserciones), todas pasan; las 75 originales sin cambios |
| `npm run lint` | sin errores | sin errores |
| `npm run build` | correcto | correcto |
| Commits | — | 25, uno por corrección, cada uno con `Ref. CajaPOS <commit>` |

## 1. Clasificación de los 41 commits `fix` de CajaPOS

**APLICA**: el error existe en PanPOS y se corrigió. **YA CORREGIDO**: PanPOS ya no tiene el error.
**NO APLICA**: el código afectado no existe en PanPOS o el cambio no corrige un error de PanPOS.

| CajaPOS | Error | Clasificación | Motivo |
|---|---|---|---|
| 76b2725 | Configuración guardaba solo el tema y descartaba el resto | NO APLICA | PanPOS no tiene `tema_color`; su `actualizarConfiguracion` siempre recorrió todas las claves |
| b57ba36 | Contraste de los 8 temas | NO APLICA | PanPOS tiene un solo tema fijo (`theme-bakery.css`) |
| c18d78a | F1–F4 no funcionan con el cursor en el buscador | APLICA | Corregido en `a680eee` |
| 8d467d4 | Reactivar el departamento eliminado al importar CSV | YA CORREGIDO | La importación CSV se trajo a PanPOS (1.1.9) con esta corrección (`ProductosCsvService::aplicar`) |
| ee14e4f | Calcular la deuda del cliente con una sola regla | NO APLICA (no se hace) | Ver sección 3: en PanPOS dejaría saldo a favor oculto en clientes con historial negativo |
| 0ecd9f4 | Formato de montos de Costa Rica | NO APLICA | Cambio solo visual (se pidió no hacer cambios visuales) |
| e1c0f2a | Se pierde un respaldo si dos caen en el mismo segundo | APLICA | Corregido en `080b5a1` |
| 71ab260 | Error 500 en vez de 422 ante entradas con listas | APLICA | Corregido en `7b855cd` |
| 3684c4a | Tickets en espera y edición de productos pierden datos | APLICA | Corregido en `a2be5bf` |
| 458108f | El seeder guarda la ruta de respaldos del equipo que arma el instalador | APLICA | Corregido en `578d9a1` |
| 58a9d22 | Fórmulas peligrosas en los CSV exportados | YA CORREGIDO | `CsvService` ya antepone `'` a `= + - @` |
| a7922dd | "1.500" se leía como 1,5 al importar CSV | YA CORREGIDO | `CsvService::leerNumero` ya lo trata como miles |
| 6c1b4db | Billetes y monedas del corte con formato de Costa Rica | NO APLICA | Cambio solo visual |
| 9a7f5c1 | `iniciar.sh` con ruta fija | YA CORREGIDO | El `iniciar.sh` de PanPOS ya usa la carpeta del script |
| 845bda0 | Contraste del texto rojo/verde por tema | NO APLICA | Un solo tema fijo |
| d4d9a6a | Importar CSV reemplazaba existencias de productos existentes | YA CORREGIDO | PanPOS excluye `stock_actual` al actualizar productos existentes |
| 106c0b5 | Condición de carrera en existencias al importar CSV | YA CORREGIDO | La parte dañina (sobrescribir existencias de productos ya existentes) no existe en PanPOS |
| bfe245e | Se podía anular un fiado que ya tenía abonos | APLICA | Corregido en `a2002f7`, sin saldo a favor |
| 4538fa4 | Miles con coma y decimales "0.500" en CSV | YA CORREGIDO | `CsvService::leerNumero` ya lo cubre |
| e48da8c | La USB no recibe respaldo si falta la subcarpeta; copia no atómica | APLICA | Corregido en `8920950` |
| e8a3698 | Abonos por SINPE/tarjeta no aparecen en el corte | APLICA | Corregido en `39b8eb8`, solo en el frontend (la API ya enviaba los movimientos) |
| 09c3b08 | El ranking omite productos y proveedores eliminados con ventas | APLICA | Corregido en `9699ff0` |
| d788dc6 | Rutas: se bloqueaba `C:\Users\Public` y se guardaba a medias | APLICA | Corregido en `043be52` (sin la exigencia de ruta absoluta de CajaPOS, que cambiaría lo que hoy se acepta) |
| 7bd0b89 | Por PUT se desactivaba a un cliente con deuda o a un usuario con turno abierto | APLICA | Corregido en `b55a832` (sin el cambio de `EnsureAdmin`, que afecta la autorización) |
| 38b67c1 | Usuarios repetidos que difieren en mayúsculas | APLICA | Corregido en `c7d3f1d` (PanPOS ya recortaba espacios con `TrimStrings`) |
| ed4645b | Producto eliminado se convierte en artículo común al recuperar espera | APLICA | Corregido en `ffb0e26` |
| 483d8ab | Se ingresa con catálogos vacíos si falla la carga | APLICA | Corregido en `07dd5cb` |
| 66ea902 | Configuración muestra y guarda valores por defecto falsos | APLICA | Corregido en `d123ad3` (no se tocaron los campos de facturación electrónica, que no se usan) |
| c253eb0 | Aviso permanente de cambios sin guardar tras cambiar el logo | NO APLICA | PanPOS no tiene ese aviso en Configuración |
| 2fb69f0 | El tiquete de cierre imprime el resumen viejo de la pantalla | APLICA | Corregido en `28ff1c3` |
| c1c391d | Consulta periódica del CSV sin cancelar al salir | YA CORREGIDO | `ProductosCsv.tsx` ya cancela la consulta y recarga el catálogo |
| dceb0d4 | Botón cerrar invisible en modo oscuro | NO APLICA | PanPOS siempre usa tema claro |
| 7bce09b | Errores escondidos detrás de los modales de cliente y usuario | APLICA | Corregido en `0692ac3` |
| 9bad153 | Entrada/Salida conserva datos y no acepta céntimos | APLICA | Corregido en `d0f4535` |
| d9c48a4 | Esc no cierra varios modales y cierra Ventas del día durante una anulación | APLICA | Corregido en `14c388e` |
| f23a88e | El ajuste de existencias abre con el tipo anterior (merma) | APLICA | Corregido en `c899da2` |
| d2c3985 | Validaciones `confirmed`, `file`, `mimes` y `max.file` en inglés | APLICA | Corregido en `8cb0ba6` |
| 52ef229 | Los tickets en espera descartados cuentan como anulaciones | APLICA | Corregido en `291daa1` |
| 0cad869 | Ticket en espera viejo vuelto a guardar conserva la fecha vieja | APLICA | Corregido en `7e7d23b` |
| 758338f | La rotación de respaldos falla si la ruta tiene corchetes | APLICA | Corregido en `172b65b` |
| 6aa9edd | Enter no cierra el turno desde la ventana de Salir | APLICA | Corregido en `78a69eb` |

Resumen: 25 APLICA, 8 YA CORREGIDO y 8 NO APLICA. Uno de los NO APLICA (ee14e4f) es una decisión, explicada en la sección 3.

## 2. Qué se corrigió

### Backend (cada corrección lleva una prueba que falla antes del cambio y pasa después)

Pruebas en `backend/tests/Feature/BackportCajaPosTest.php` y `BackportRespaldoTest.php`.

| Commit | Corrección | Prueba |
|---|---|---|
| a2002f7 | No se puede anular un tiquete fiado si los abonos del cliente ya cubren parte de esa deuda (anularlo dejaría la deuda bajo cero). No se agrega saldo a favor. | `test_no_se_puede_anular_un_fiado_que_ya_tiene_abonos`, `test_se_puede_anular_un_fiado_si_los_abonos_quedan_cubiertos_por_otras_deudas` |
| 8920950 | Si la llave USB está conectada pero sin la subcarpeta configurada, la crea; copia a `.tmp` y renombra para no dejar respaldos cortados; sin USB no inventa carpetas | `test_crea_la_subcarpeta_configurada_en_la_usb_conectada`, `test_sin_usb_conectada_no_crea_carpetas` |
| 080b5a1 | Dos respaldos en el mismo segundo ya no fallan (el segundo lleva `-2`) | `test_dos_respaldos_en_el_mismo_segundo_no_se_pierden` |
| 172b65b | La rotación de respaldos funciona aunque la ruta tenga `[ ]` | `test_rota_los_respaldos_aunque_la_ruta_tenga_corchetes` |
| 9699ff0 | El ranking de ventas por proveedor incluye productos y proveedores eliminados que vendieron en el período | `test_ranking_de_proveedores_incluye_productos_y_proveedores_eliminados_con_ventas` |
| 043be52 | Rutas de respaldo/Excel: se compara la carpeta pública completa (ya no se rechaza `C:\Users\Public\...`), se detectan enlaces hacia `public/`, y si una ruta es inválida no se guarda ningún cambio | `test_rutas_con_public_en_el_nombre_se_aceptan_y_las_de_la_carpeta_publica_no`, `test_si_una_ruta_es_invalida_no_se_guarda_ningun_cambio` |
| b55a832 | Por PUT no se puede desactivar a un cliente con deuda, a un usuario con turno abierto ni a uno mismo (mismas reglas que eliminar) | `test_no_se_desactiva_por_put_un_cliente_con_deuda`, `test_no_se_desactiva_por_put_un_usuario_con_turno_abierto_ni_uno_mismo` |
| c7d3f1d | "Ana" y "ana" ya no pueden ser dos usuarios | `test_usuarios_sin_espacios_ni_duplicados_por_mayusculas` |
| 7b855cd | Entradas con listas donde se espera un número o texto responden 422 con mensaje, no 500 | `test_entradas_con_listas_responden_422_y_no_500` |
| 291daa1 | Los tickets en espera descartados al cerrar el turno no cuentan como anulaciones (corte y reporte) | `test_tickets_en_espera_descartados_al_cerrar_no_cuentan_como_anulaciones` |
| 7e7d23b | Un ticket en espera de otro día vuelto a guardar en espera toma la fecha de hoy junto con el número de hoy | `test_ticket_en_espera_viejo_guardado_otra_vez_en_espera_toma_la_fecha_de_hoy` |
| 8cb0ba6 | Mensajes de validación de contraseña y archivos en español | `test_mensajes_de_validacion_de_archivos_en_espanol` |
| 578d9a1 | La base del instalador ya no trae la ruta de respaldos del equipo donde se armó (vacío = `storage/app/backups` de cada caja) | `test_la_base_sembrada_no_trae_la_ruta_de_respaldos_del_equipo_donde_se_armo` |

### Frontend (sin pruebas automáticas: el proyecto no tiene corredor de pruebas de frontend; verificado con lint, build y en el navegador)

| Commit | Corrección | Verificado en el navegador |
|---|---|---|
| 39b8eb8 | El corte lista los abonos por SINPE/tarjeta marcados "fuera de gaveta" y el tiquete de corte los suma | Sí: abono SINPE ₡1.500 visible con la marca; la gaveta no cambia |
| 28ff1c3 | El tiquete de cierre se imprime con el resumen definitivo del servidor | Sí: pantalla desactualizada (₡500, "sobrante ₡500"); el tiquete salió con ₡1.000, "CAJA EXACTA" y "Abonos SINPE ₡2.000" |
| 07dd5cb | Si falla la carga de catálogos, no se ingresa con la caja vacía | Solo el caso normal (ingreso correcto) |
| a2be5bf | Recuperar un ticket en espera pregunta antes de descartar la venta en curso y usa el precio vigente; editar un producto conserva su existencia mínima | Sí: aparece la pregunta |
| ffb0e26 | Al recuperar un ticket en espera se omiten productos eliminados y agotados, y se recortan cantidades a lo disponible, con aviso | Sí: "Omitidos: Producto Borrable (eliminado). Cantidad ajustada por existencias: coca (40 → 31)" |
| d123ad3 | Configuración ya no muestra ni guarda valores falsos (p. ej. límite de crédito 25000, encabezado "Pan Fresco Recién Horneado") | Sí: campos vacíos con ayuda gris |
| 0692ac3 | Los errores de los modales de nuevo cliente y editar usuario aparecen dentro del modal | Sí (nuevo cliente) |
| d0f4535 | Entrada/Salida se abre limpia y acepta céntimos | Sí |
| 14c388e | Esc cierra los modales de cliente, abono/préstamo, ajuste, kardex y editar usuario; no cierra Ventas del día durante una anulación | Sí (nuevo cliente y ajuste) |
| c899da2 | El ajuste de existencias abre siempre en "Entrada" | Sí: tras elegir merma y cerrar, vuelve a abrir en Entrada |
| a680eee | F1–F4 cambian de módulo aunque el cursor esté en el buscador (con un modal abierto se ignoran) | Sí: F2 desde el buscador |
| 78a69eb | Enter en "Cerrar turno y salir" confirma el cierre desde Ventas | Sí: el turno quedó cerrado |

La prueba en el navegador se hizo con una copia aislada de la app y de la base de desarrollo, en `127.0.0.1:8010`.
El Excel y los respaldos de esa prueba se escribieron en una carpeta temporal.

## 3. Visto y no corregido

**Decisiones sobre correcciones de CajaPOS**

- **ee14e4f (una sola regla de deuda).** En PanPOS, `saldo_deudor` se recalcula desde el libro (fiados + préstamos − abonos) y se recorta en 0. Usar el libro sin ese recorte haría que un cliente con más abonos que deuda en su historial (por ejemplo, por anulaciones anteriores a esta revisión) tenga saldo a favor oculto: su siguiente fiado quedaría "pagado". Eso es la función de saldo a favor que se pidió no agregar. La corrección de anulación (`a2002f7`) evita que el caso nuevo se produzca.
- **d788dc6, parte de ruta absoluta.** CajaPOS exige ahora rutas absolutas. En PanPOS eso rechazaría valores que hoy se aceptan y podría impedir guardar la configuración de una caja ya instalada.
- **7bd0b89, parte de `EnsureAdmin`.** CajaPOS además bloquea a administradores desactivados en el middleware. Es un cambio de autorización, no la corrección del PUT.
- **0ecd9f4 y 6c1b4db.** Formato de montos: son cambios visuales.

**Hallazgos de las revisiones de CajaPOS que también están en PanPOS (sin commit `fix` en CajaPOS)**

- **El cajero ve costo y ganancia por unidad en Productos** (Antigravity n.º 7). La API entrega `precio_compra` a los cajeros. En CajaPOS se dejó así por decisión del negocio; cambiarlo cambia respuestas de la API.
- **`aplicarStockActualizado` llama a `setCarrito` dentro del actualizador de `setProductos`** (n.º 19). Es un patrón incorrecto de React, pero no se ha visto que falle; corregirlo es un refactor.
- **Pie del login: último cierre y efectivo** (n.º 24, punto 5). Solo se consulta tras iniciar sesión; es un detalle de presentación.
- **Mejoras de robustez** (n.º 27): verificar el retorno de `putFileAs()`, transacción en `ProductoController::destroy()` y redondeos. Son mejoras, no errores confirmados.
- **Claves de configuración sin efecto** (folio de sucursal/terminal, etc.). Quitarlas es un cambio funcional.

**Respaldos en USB (anotado, no corregido)**

- La carpeta de la USB no se rota: solo se rota la carpeta local. Con el tiempo la llave se puede llenar. En CajaPOS tampoco está corregido.

**Instalador, actualizador y scripts de Windows (no se tocaron, como se pidió)**

- `windows/Detener_PanPOS.bat` línea 6: si PowerShell falla, `taskkill /F /IM php.exe` cierra **todos** los PHP del equipo.
- `windows/Iniciar_PanPOS.vbs` (supervisor): `FALLOS` nunca vuelve a 0. Cinco caídas repartidas en varios días detienen el servidor hasta reiniciar PanPOS.
- Empaquetado del instalador: no se hace `PRAGMA wal_checkpoint(TRUNCATE)` antes de copiar `database.sqlite`. Si quedara un `-wal` sin vaciar, la base del instalador podría salir incompleta.
- ~~El actualizador no detiene ni espera procesos `artisan` en segundo plano (exportación/importación CSV) antes de respaldar la base.~~ Corregido en la 1.2.1, con autorización del dueño: espera hasta 2 minutos y luego los detiene.
- La `APP_KEY` se genera una vez por instalador: todas las cajas instaladas con el mismo ZIP la comparten. Hoy no cifra datos sensibles.
- `PanPOS_Setup.iss`: la limpieza de archivos viejos de `public/assets` al reinstalar es incompleta.

**Nota de proceso.** Al dar formato con Pint, el commit del seeder modificó el formato de 15 migraciones existentes. Ese commit se rehízo sin esos cambios antes de cerrar: hoy `git diff 279e788 -- backend/database/migrations` está vacío.

## 4. Qué probar en Windows antes de instalar en la panadería

Use una **copia** de la base real, nunca la de la caja. Hágalo en otra computadora o con PanPOS detenido.

**Preparar**

1. En la caja, cierre PanPOS con `Detener_PanPOS.bat`. Copie `database.sqlite` (y `-wal`/`-shm` si existen) de la carpeta de datos de PanPOS a una memoria USB. Vuelva a iniciar PanPOS en la caja.
2. En el equipo de prueba, instale la versión actual (1.1.9) y reemplace su `database.sqlite` por la copia.
3. En la copia, en Configuración, cambie la ruta de respaldo USB a una carpeta de prueba y la ruta del Excel a otra carpeta de prueba. Así el Excel diario real no se modifica.
4. Aplique el paquete de actualización nuevo con el actualizador.
5. Confirme que PanPOS abre, que los clientes y sus saldos son los mismos de antes y que el último turno aparece en Corte.

**Ventas, espera y fiados**

6. Ponga en espera una venta con dos productos. Cambie el precio de uno en Productos y recupere el ticket: debe usar el precio nuevo y cobrarse sin error.
7. Con un producto en la venta actual, recupere otro ticket en espera: debe preguntar antes de descartar la venta.
8. Ponga en espera un ticket con un producto y luego elimine ese producto. Al recuperarlo debe avisar "Omitidos: … (eliminado)" y no agregarlo como artículo común.
9. Haga una venta fiada a un cliente, registre un abono y trate de anular ese fiado: debe rechazarlo con el mensaje de abonos. Un fiado sin abonos debe poder anularse.
10. Con el cursor en el buscador de Ventas, pulse F2, F3 y F4: deben cambiar de módulo. F1 vuelve a Ventas.
11. F7: escriba un monto con céntimos (1500,50) y un concepto, cancele con Esc, abra F8: debe estar vacío.

**Corte y cierre**

12. Registre un abono por SINPE: en Corte debe verse con la marca "fuera de gaveta" y el efectivo esperado no debe cambiar.
13. Con la impresión activa, cierre un turno desde Corte: el tiquete debe coincidir con el resumen final (ventas, esperado, contado, diferencia) e incluir "Abonos SINPE".
14. Cierre otro turno desde "Salir" escribiendo el efectivo y pulsando Enter: debe cerrar el turno.
15. Revise que los tickets en espera descartados al cerrar no aparezcan como anulados en el corte.
16. Revise la carpeta de respaldos local de la copia: debe haber un respaldo por cierre, y la rotación debe borrar solo los más viejos.

**Respaldos en USB**

17. Conecte una llave sin la subcarpeta configurada (p. ej. `E:\Respaldos_PanPOS`) y cierre un turno: debe crearse la carpeta con el respaldo dentro.
18. Sin la llave conectada, cierre un turno: no debe fallar el cierre ni crearse carpetas en otra unidad.

**Configuración, clientes y usuarios**

19. En Configuración → Ticket, los campos vacíos deben mostrar solo la ayuda gris. Guarde otra sección y confirme que esos campos siguen vacíos.
20. Ponga una ruta de respaldo como `C:\Users\Public\Respaldos`: debe aceptarse. Ponga una ruta dentro de la carpeta `public` de PanPOS: debe rechazarse sin guardar ningún otro cambio de esa pantalla.
21. Cree un usuario "Prueba" y luego otro "prueba": el segundo debe rechazarse con el error dentro del modal.
22. Intente desactivar a un cliente con deuda y a un usuario con turno abierto: ambos deben rechazarse.
23. En Productos, edite un producto que tenga existencia mínima (p. ej. importada por CSV) y guarde: la existencia mínima no debe volver a 0.
24. Abra el ajuste de existencias, elija "merma", ciérrelo con Esc y ábralo en otro producto: debe abrir en "Entrada".
25. En Reportes, revise un período en que se vendió un producto que luego se eliminó: debe aparecer en el ranking.

Si todo esto se cumple, instale el paquete de actualización en la caja, con un respaldo de la base hecho justo antes.
