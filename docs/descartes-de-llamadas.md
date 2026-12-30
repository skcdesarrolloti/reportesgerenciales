# Descartes de llamadas y visitas por portal

API 1.53.0, 30-dic-2026. Dice qué pasó con cada llamada de arriendo y venta, y cuántas visitas se hicieron por cada portal. Solo lectura.

## De dónde sale

El panel comercial guarda cada cambio de un descarte en `wp_scm_call_discards`: solo agrega filas y vale la última. Los motivos están en `descartes_catalogo.json`, copia igual de `resources/llamadas/descartes.json` del panel. Un cambio va en los dos (`tests/DescartesLlamadasTest.php` los compara).

## Los cuatro estados

Recibidas = con tarea + pendientes + descartes validados + históricos sin causa. Una llamada está en uno solo.

- **Históricos:** se marcaron «No merece tarea» antes de que se pidiera el motivo. No se les pone causa.
- **Pendientes:** `espera` dice qué falta: la tarea, los datos, la aprobación o la gestión de un obstáculo.
- Hay dos tasas: `descarte_bruto` (solo validados) y `descarte_historico_observado` (validados + históricos, la que se veía antes).

## Rutas

| Ruta | Qué trae |
| --- | --- |
| `llamadas/estadisticas` | Lo de siempre, más `control_descartes` con los mismos filtros |
| `reportes/llamadas/descartes` | El control con `corte`, `comparar_corte` y, para gerencia, el detalle por ID |
| `reportes/portales/visitas` | Citas por canal y mes de la búsqueda, y cuántas búsquedas con visita cerraron |

## Por qué dos lecturas no dan igual

- `corte=2026-12-29&comparar_corte=2026-12-28` dice qué cambió y por qué: registrada después, tarea creada después, descarte validado después o reabierta.
- `discrepancias` cuenta (y con `incluir_detalle=1` lista) las tareas de llamadas marcadas «No», las tareas eliminadas, dos llamadas con la misma tarea y las tareas de otro mes, operación o medio.
- **Límite:** `merece_ticket`, el medio y el responsable no guardan su historia: salen con su valor de hoy.

## Comprobado con los datos del 30-dic-2026

| 2026 | Llamadas | Con tarea |
| --- | --- | --- |
| Finca Raíz, venta | 389 | 108 |
| Ciencuadras, venta | 150 | 41 |
| Proppit, venta | 169 | 20 |

Noviembre en arriendo: 200 = 106 con tarea + 94 históricos. No hay ningún descarte validado: el registro nuevo está en prueba.

En arriendo una sola tarea viene de una llamada marcada «No», y 58 se crearon en un mes distinto al de su llamada.

## Visitas

- Realizada, cancelada, sin cerrar y programada van por separado.
- **Ausencias sale null:** el calendario no distingue si el cliente no llegó.
- `null` = el calendario no cubre ese mes; `0` = lo cubre y no hay citas.
- El canal es el del primer contacto, como en `reportes/portales/origen`. No se suma con el conteo por medio de la tarea.
