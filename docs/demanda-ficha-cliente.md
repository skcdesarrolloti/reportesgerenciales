# Demanda: ficha del cliente y caracterización

Respuesta a «SKC · 2.1 · Datos pendientes para caracterizar la demanda». API 1.19.0, 22-dic-2026.

## De dónde salen los requisitos

El panel comercial tiene la **Ficha del cliente** en cada tarea abierta de arriendo o venta. Cada dato lleva su estado:
`obligatorio`, `deseable`, `sin_preferencia`, `no_aplica` o `por_confirmar`. Solo los dos primeros traen valor. Está **en prueba**:
la usan los cargos que se marquen en Permisos. Cada cambio queda guardado, así que se puede leer como estaba en una fecha.

## En `reportes/tickets/conversion/detalle` → `filas[].demanda`

| Campo | Regla |
| --- | --- |
| `tipo_inmueble`, `destinacion` | Lo que pide el cliente. `tipo_inmueble_consultado` sigue siendo el del anuncio |
| `barrios_aceptados[]`, `barrios_pedidos[]`, `preferencia_barrio` | De la ficha si existe; si no, de la tarea o la llamada |
| `canon_minimo`, `canon_tope`, `canon_incluye_administracion` | Arriendo, por mes |
| `precio_compra_minimo`, `precio_compra_maximo` | Venta, total |
| `habitaciones`, `banos`, `parqueaderos` | Mínimos. `0` solo si lo dijo el cliente |
| `area_m2_minima`, `area_m2_maxima` | m². `area_m2` solo si el mínimo y el máximo son iguales |
| `estratos_aceptados[]` | Enteros de 1 a 6 |
| `amoblado` | `true`, `false`, `"indiferente"` o `null` |
| `caracteristicas_especiales[]` | De una lista fija, sin texto libre |
| `urgencia_dias` | Desde la creación de la tarea; `0` = inmediata |
| `fecha_mudanza` | De la ficha, AAAA-MM-DD. Sin ficha puede venir el nombre del mes que dio en la llamada |
| `plazo_compra`, `forma_pago`, `financiacion_preaprobada` | Solo Venta |
| `confirmacion` | `actualizada_en`, `campos{estado, fecha}` y `por_confirmar[]`. `null` si no hay ficha |

- La ficha gana a la tarea y a la llamada. En un traslado se hereda la de la tarea anterior.
- `ficha_al=AAAA-MM-DD` devuelve la ficha como estaba al final de ese día.
- `null` es desconocido. Lo anterior a la ficha no se completa.

## `reportes/demanda/caracterizacion`

Agregado por característica y por mes. Cada búsqueda cuenta una vez y `declarado + indicio + anuncio + sin_dato` suma las
búsquedas. Mismo universo que el detalle con `compradores=1`. Es lo que muestra Reportes en Gestión comercial › Demanda.

## Pendiente

Municipio de cada barrio aceptado, versión de la ficha del inmueble al momento de la consulta y fecha de cada consulta.
