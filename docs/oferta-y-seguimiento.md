# Oferta al solicitar y seguimiento

Respuesta a «SKC · 2.2 · Compatibilidad de oferta al recibir una búsqueda». API 1.21.0, 22-dic-2026.

## `reportes/tickets/conversion/detalle` → `filas[].oferta_al_solicitar`

Sale en todas las filas, sin parámetros nuevos, en Arriendo y en Venta.

| Campo | Regla |
| --- | --- |
| `fecha`, `corte` | Día y hora en que se creó esa tarea (Bogotá) |
| `verificada`, `compatibles` | `true` y el número de inmuebles distintos, o `false` y `null` |
| `faltantes[]` | Lo que impidió comprobarlo, o lo que quedó sin comprobar si ya había uno que servía |
| `motivos_descarte{}` | De los publicados en ese barrio y tipo, cuántos se descartaron por cada motivo |
| `publicados_en_barrio_y_tipo`, `por_comprobar` | Cuántos se revisaron y cuántos quedaron en duda |
| `requisitos.fuentes`, `requisitos.confirmado_en` | De dónde salió cada dato y cuándo se confirmó |

- **Cero** solo si se revisó todo y nada servía. Con uno que servía ya es `verificada = true`; `compatibles` es entonces un mínimo si `por_comprobar` no es 0.
- **Filtran siempre** tipo, barrio y presupuesto. Lo demás de la ficha, solo si es Obligatorio. «Le da igual» y «No aplica» no filtran.
- **Lo que pidió:** la llamada que abrió la tarea; si no lo dice, lo primero que confirmó en la ficha; si no, la tarea. Lo del anuncio consultado nunca cuenta.
- La ficha se llena después de crear la tarea. Si se necesita solo lo dicho hasta esa hora, descarte las filas con `requisitos.confirmado_en` posterior al `corte`.
- **Precio de ese día:** del historial de precios del panel, que empieza cuando se suba esta versión. Antes solo se responde si la ficha del inmueble no se ha tocado desde entonces; si no, `canon_historico`.
- **Arrendado:** contrato entregado y sin recibir. Si no tiene fecha de recibo y se volvió a publicar después, queda en duda (`recibo_del_contrato`).
- No se revisa la fecha de disponibilidad del inmueble: el panel no la guarda.

`demanda.oferta_compatible_al_solicitar` (con `incluir_oferta=1`) no cambia.

## Eventos y cotización

- Las gestiones que el consultor/a registra en la tarea (llamada, WhatsApp, correo, presencial) salen como `llamada_saliente` o `intento_humano`, con `detalle.gestion`. La hora es la del registro, no la del contacto.
- Las citas traen `detalle.inmuebles[]` e `inmuebles_fuente`: `reporte_de_la_visita` (los que se mostraron) o `agendados`.
- En Venta, `oferta_compra` con `detalle.paso` y `valor`. Se registra en el panel (en prueba). Sin registro, `hitos.oferta` sigue en `sin_fuente`.
- `hitos.primera_cotizacion` y `conteos.cotizaciones` ya no cuentan las que se sabe que no le salieron al cliente (`conteos.cotizaciones_no_enviadas`). Sin registro del envío se cuentan como antes.

## `reportes/demanda/oferta`

Resumen por búsqueda para la pantalla «Oferta y seguimiento». Plazos de Gestión Financiera: cotizar en 2 horas y volver a contactar en 8, en horas de la jornada comercial (`HorasComerciales`, copia de `CommercialHours`).
