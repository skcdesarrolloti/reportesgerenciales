# Ventas por perfil (API 1.49.0)

Respuesta al documento 322, §3. Todo sale de rutas que ya existían; solo se agregó lo que faltaba.

## Mapa de campos

`reportes/negocios/cerrados?linea=venta&incluir_negocios=1&incluir_publicacion=1`

| Se necesita | Campo | Cuándo es null |
|---|---|---|
| Negocio único | `id_negocio` (`venta:` + su número) | Nunca |
| Venta propia y con soporte | `intermediacion = propia`, `confirmada`, `pendiente` | `pendiente` es null cuando ya tiene soporte |
| Fecha que manda | `fecha_ejecucion` | Nunca |
| Inmueble en la cobertura | `ref`, la misma de `reportes/oferta/cobertura` | Si la venta no tiene inmueble |
| Código comercial | `codigo_inmueble` | Si quien consulta no es gerencia |
| Publicación que terminó | `publicacion {estado, motivo, id_ciclo, id_publicacion, inicio, fin, motivo_fin, dias_publicado}` | Las fechas que no se saben; el motivo lo dice |
| Precio ofertado y pactado | `precio_ofertado`, `precio_venta` | El ofertado, antes del 21-dic-2026: no había historial |
| Perfil al vender | `barrio`, `id_poligono`, `tipo`, `estrato`, `destinacion` | `estrato`, si no se puede comprobar |
| Tarea y búsqueda | `id_tarea`, `id_busqueda` | Si la venta no se registró desde una tarea |

Las que no son nuestras o no se sabe van aparte, en `ventas_por_conciliar`: `clase`, `vendedor`, `motivo_pendiente`, `conflictos`, `fecha`, `fecha_rige` y `publicacion`. No suman en ningún total.

## Reglas

- **Qué fecha manda**: la de la venta registrada. En las demás, la de cierre de la tarea o la de despublicación (`fecha_rige`).
- **Volver a publicar** sin haberlo retirado es la misma publicación. Volver después de un retiro es otra, y no se suman sus días.
- Marcarlo Vendido dos veces en 30 días, sin volver a publicarlo, es un solo final.
- **Por confirmar**: no se sabe cuándo empezó, se retiró por otra razón, no tiene publicación o hay dos ventas en la misma. No se inventan días.
- **Conflictos** (`la_ficha_es_solo_de_arriendo`, `el_motivo_habla_de_arriendo`) solo avisan: no cambian la clase.
- **Mixtos**: entran si tienen venta registrada, una sola vez.
- **Compradores**: sin `id_busqueda` la venta no prueba conversión. Las tareas siguen siendo volumen de actividad.

## Conciliación (copia del 9 de diciembre de 2026)

| | Enero a noviembre | Diciembre |
|---|---|---|
| Propias | 1 (sin soporte) | 0 |
| De otros | 127 | 1 |
| Por confirmar | 6 | 0 |
| Con conflicto de arriendo en el texto | 7 | 1 |
| Ficha solo de arriendo | 3 | 0 |

- Las 6 por confirmar son las del documento: 57371, 49614, 34164, 69723, 67262 y 67254. En todas el motivo dice que la vendimos nosotros y no hay venta registrada. Las seis tienen su publicación con fechas.
- **95470**: publicación del 23 de junio al 24 de agosto, 62 días. Se marcó Vendido otra vez el 31 de agosto, el día de la venta. Le falta el soporte.
- **64395**: en esa copia todavía estaba publicado. Su venta es de diciembre: va en su propio corte.
- **Apartamentos de solo venta** retirados como Vendido: 66 finales de enero a noviembre. 59 los vendieron otros, 4 están por confirmar, 1 es propio y 2 (33774 y 152237) no tienen despublicación que diga quién vendió. No son los 14 de Gestión Financiera, que usa un grupo más pequeño: para cruzarlos hace falta su lista de `ref`.

Una venta retirada por otros, una tarea Vendido sin soporte o una anulada aportan cero cierres propios.
