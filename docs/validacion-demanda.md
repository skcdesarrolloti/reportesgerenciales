# Validación de Demanda 2.1 a 2.4

Respuesta a «Traslado 02», página de validación. Se hizo con la copia del 9 de diciembre de 2026 y la API 1.51.0. Los datos del documento son del 27 de diciembre: las diferencias en los desenlaces son tareas que cambiaron en esos 18 días.

## Conciliación, enero a noviembre de 2026

| | Arriendo, documento | Arriendo, copia | Venta, documento | Venta, copia |
|---|---|---|---|---|
| Búsquedas únicas | 1.736 | 1.737 | 331 | 330 |
| Pérdidas | 1.097 | 1.094 | 121 | 117 |
| Postergadas | 329 | 318 | 51 | 33 |
| Por confirmar | 164 | 155 | 134 | 109 |
| Con negocio | 140 | 140 | 1 | 1 |
| Otras o abiertas | 6 | 30 | 24 | 70 |

En las dos fuentes los desenlaces suman las búsquedas. Para igualarlo del todo hay que repetirlo en producción con el mismo corte.

## Por punto

| Punto | Estado | Dónde |
|---|---|---|
| 2.1 Identidad de la búsqueda | Disponible | `id_busqueda` en `reportes/tickets/conversion/detalle` |
| 2.1 Fuente y fecha de cada dato | Disponible: declarado, indicio, anuncio y sin dato | `reportes/demanda/caracterizacion` |
| 2.1 Ficha completa y ficha incompleta | Disponible en el panel, en prueba. En la copia ninguna búsqueda tenía ficha: por eso «los seis datos en la ficha» da 0 | Ficha del cliente |
| 2.1 Desconocido y no aplica | Disponible: `sin_dato`, `no_aplican` y `sin_definir` por aparte | `caracterizacion` |
| 2.1 Precio consultado no es presupuesto | Disponible: el precio del anuncio nunca cuenta como declarado | `caracterizacion` |
| 2.2 Primer medio | Disponible: 1.596 de 1.737 en arriendo y 303 de 330 en venta tienen origen | `origen`, `primer_contacto` |
| 2.2 Barrios por equivalencias | Disponible | `reportes/demanda/territorio` |
| 2.2 Oferta que servía ese día | Disponible; lo que no se puede comprobar sale por verificar | `oferta_al_solicitar` |
| 2.2 Repetida por portal | Disponible: no crea otra búsqueda | `id_busqueda` |
| 2.3 Una pérdida principal | Disponible: un solo `codigo_principal`; las secundarias no suman | `cierre` |
| 2.3 Causa | **Falta en el origen**: 963 de 1.094 pérdidas de arriendo no dicen por qué (509 sin detalle y 454 sin respuesta del cliente) y en venta ninguna de las 117 | Se corrige activando «Cierre de ventas» y «Soporte de retomas y motivos» |
| 2.3 Potencial e ingreso recuperado | Disponible por aparte | `reportes/negocios/recaudos` |
| 2.4 Negocio de venta | Disponible. **Es el mismo caso**, ver abajo | `reportes/negocios/cerrados` |
| 2.4 Competencia y fuentes externas | Parcial: muestras de otras inmobiliarias en el panel, en prueba | Muestras del valor por m² |

## El negocio de venta de 2.3 y el registro apartado de 2.4.2 son el mismo

Se comprueba por identificador: la tarea 10051 y el negocio `venta:1`, ejecutado el 31 de agosto. En 2.3 cuenta como negocio porque la venta está registrada. En 2.4.2 queda apartado porque no tiene soporte (`confirmada: false`, `pendiente: sin_soporte`). Al subir la promesa o la escritura en Ventas por revisar, pasa a confirmada en los dos.

## Cortes

| Prueba | Resultado |
|---|---|
| Mes cerrado (noviembre de 2026) | 122 búsquedas, `periodo_abierto: false` |
| Corte parcial (diciembre) | 28 en la copia, `periodo_abierto: true` |
| Mes que no ha empezado (enero de 2027) | 0 búsquedas, coberturas en `null` y `periodo_abierto: true`: ese cero no es un resultado |

**Error corregido (1.51.0).** Si se pedía solo `month_to` o solo `month_from`, el filtro se ignoraba y sumaba el año completo, aunque el corte dijera noviembre (1.765 en vez de 1.737). Ahora el otro extremo es enero o diciembre. Pidiendo los dos meses, como hace Gestión Financiera, siempre estuvo bien.
