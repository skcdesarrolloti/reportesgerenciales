# Resultado de cada búsqueda y desglose de portales

Respuesta a «SKC · 2.3 Demanda insatisfecha» y «SKC · 7A · Desglose por operación y cobertura de archivos». API 1.29.0, 23-dic-2026.
Solo se agregaron campos y filtros: sin ellos, las respuestas son las de antes.

## 2.3 · `reportes/tickets/conversion/detalle`

**`filas[].resultado_busqueda`**: la búsqueda completa hoy, con sus traslados, aunque el negocio o la reapertura sean de otro mes. Es
igual en todas sus tareas.

| Campo | Regla |
| --- | --- |
| `estado` | `negocio`, `perdida`, `sin_respuesta`, `postergada`, `abierta`, `por_aclarar` o `excluida` |
| `negocio_vinculado` | Hay contrato entregado o venta registrada. Prevalece sobre una pérdida |
| `fecha_resultado`, `id_cierre`, `id_tarea` | Cuándo, con qué cierre y en qué tarea |
| `reabierta`, `proxima_gestion` | Se había cerrado y volvió a abrirse; fecha de retoma o de la próxima acción |
| `recuperable` | `false` si pidió que no lo contacten. `null` = no se sabe |

**`filas[].cierre`** suma:

| Campo | Regla |
| --- | --- |
| `codigo_principal` | Los códigos de `MarketUnmet::CAUSES`. `null` si es un silencio, un negocio o solo hay causa inferida |
| `causa_inferida.codigo_principal` | El de la inferida, siempre aparte |
| `causas_secundarias[]` | `competencia` o `directa` cuando se sabe con quién cerró, además del porqué |
| `causa_confirmada_cliente`, `fecha_confirmacion` | Solo si respondió la encuesta de ese cierre. Si su respuesta junta varias causas y no coincide, `null` |
| `respuesta_cliente` | Lo que respondió y si coincide con lo registrado |
| `causa_dicha_por` | `cliente`, `consultor` o `aseguradora`, según quien cerró |
| `sin_respuesta` | `true`, `false` o `null` (solo hay un indicio) |
| `motivo_codigo` | El código del panel (M00 a M26) |

`fiable_desde` dice desde cuándo hay datos de cada uno. `MarketUnmet` los lee sin cambios (`tests/ResultadoBusquedaTest.php`).

## 7A.1 · `reportes/portales/resultados&tema=Arriendo` (o `Venta`)

- Cada contacto va a la operación de su inmueble. El de un inmueble mixto, sin código o desconocido queda en `sin_identificar`.
- `por_operacion` sale siempre. Con `tema`, contactos y personas son los de esa operación, y las personas se cuentan de nuevo.
- Impresiones, visitas y costo no se pueden separar: salen `null` y quedan en `empresa`. `alcance` lo dice por cifra.

## 7A.2 · `portales[].carga`

`estado` (`completo`, `parcial`, `sin_carga`), `solicitados`, `recibidos`, `pendientes` y `ultima_carga`. Un cero cargado cuenta como
recibido y no calcula costo por contacto. `costo_distribuido` es `false`: el gasto es uno solo, de la empresa.

## 7A.3 · `reportes/portales/anuncios&operacion=arriendo` (`venta` o `sin_identificar`)

Filtra antes de paginar: `paginacion.total` y el cursor son los del filtro. `totales` trae cada vista; un anuncio con las dos
operaciones está en ambas y una vez en `empresa`. `causa_rechazo` es el motivo resumido.

## Pruebas

7A.1: 6 contactos → 6, 3, 2 y 1 sin identificar. 7A.2: enero a marzo sin febrero → `parcial`, falta febrero. 7A.3: por prueba
automática con un anuncio de dos operaciones.
