# Oportunidades de Mercadeo y resultados comerciales · respuesta de Reportes gerenciales

Respuesta a la propuesta «SKC | Oportunidades de Mercadeo y resultados comerciales» (fase 1.1, solo lectura). API 1.15.0, 21-dic-2026.

## Qué se entrega

| Ruta | Para qué | Acceso |
| --- | --- | --- |
| `GET reportes/mercadeo/oportunidades` | **Nueva.** Cada tarea de Captación o Recaptación es una oportunidad de propietario, llegue o no a captación: origen, necesidad, gestión, calificación, resultado, cuadro por mes y canal, cobertura de cada campo y catálogo de canales. | Token (`X-Reportes-Token`) o sesión. `rol` = gerencia (por defecto), equipo o consultor. |
| `GET reportes/captaciones/eventos` | Ya existía (1.14.0): captada, publicada, reactivada, retirada, colocada y anulada, con `ref`, `id_ciclo`, `id_captacion`. Las oportunidades usan los mismos identificadores. | Igual. |
| `GET reportes/precaptaciones/conversion` | Ya existía: contactos en ruta y su paso a tarea. Una precaptación sin tarea es un **contacto**, no una oportunidad. | Abierta. |

Las dos primeras quedan registradas en el catálogo como **previstas para cartera** (`ApiCatalogo::CONSUMIDORES_PREVISTOS`). Cuando Gestión Financiera las llame, se pasan a `CONSUMIDORES['cartera']` y a `ReportesApi::RUTAS` de cartera. Documentación viva: `index.php?route=api/docs`.

Sin escrituras: ninguna ruta nueva escribe ni toca presupuestos ni compensación.

## Consulta

```
GET index.php?route=reportes/mercadeo/oportunidades&linea=arriendo&desde=2026-01-01&hasta=2026-11-30&fecha_base=calificada_en&corte=2026-12-31&limite=200
```

| Parámetro | Valores |
| --- | --- |
| `linea` | `arriendo`, `venta` o `todas` (por defecto). La mixta entra en las dos y cuenta una vez en `todas`; sin modalidad conocida solo entra en `todas` (`control.fuera_de_la_linea`). |
| `desde`, `hasta` | Fechas sobre la fecha base (AAAA-MM-DD o ISO 8601, hora de Bogotá). |
| `fecha_base` | `creada_en` (por defecto), `calificada_en` o `updated_at`. |
| `corte` | Los resultados (captación, publicación, colocación) solo cuentan hasta esa fecha. Si es futura se usa hoy y se devuelve `corte_efectivo`. |
| `actualizado_desde` | Sincronización incremental. |
| `estado`, `canal`, `id_empleado` | Filtros (listas separadas por coma). |
| `limite`, `cursor` | Paginación estable por fecha base e id (máximo 500). Confirmar el cursor al completar el lote. |
| `incluir_resumen` | `0` para no calcular el cuadro, la cobertura y los canales. |
| `ejemplos` | `1` devuelve cinco casos seudonimizados: perdida, captada sin publicar, publicada, en gestión y pausada o descartada. |

Control de sincronización: `control.total` y `control.huella` (igual = nada cambió); cada oportunidad trae `version` (cambia si cambia cualquier dato, también una corrección retroactiva) y `control.updated_at`.

## Equivalencias con los campos lógicos de la propuesta

| Grupo | Campo de la propuesta | En la API | Estado |
| --- | --- | --- | --- |
| Identidad | id_oportunidad | `id_oportunidad` = `OP-T<tarea>`; si una tarea tiene varios inmuebles, una por inmueble (`OP-T<tarea>-<ref>`) | Disponible |
| | id_propietario | `id_propietario` (seudónimo HMAC del propietario o de su contacto) | Disponible |
| | línea, modalidad | `linea`, `modalidad` (`modalidad_fuente`: `ficha_del_inmueble`, `tarea`, `texto_de_la_tarea`, `texto_de_la_llamada` o `precaptacion`) | Desde la 1.18.0. El panel la guarda en su columna desde que se instale `modalidad_oferta`; de las anteriores casi ninguna la tiene (16 de 565 en 2026) y salen en `null` |
| | id_inmueble_provisional | `id_inmueble_provisional` = null | **Falta registrarlo** en Comercial |
| | ref | `ref` (la misma de eventos, cobertura y ejecución) | Disponible cuando hay ficha |
| | id_precaptacion, id_ticket_captacion | `id_precaptacion`, `id_ticket_captacion` | Disponible |
| Procedencia | id_canal_origen | `procedencia.id_canal_origen` (el medio de la tarea) | Disponible |
| | medio_contacto | null | **Falta**: el panel guarda un solo medio (origen y medio juntos) |
| | id_campana, area_generadora, evidencia de Mercadeo, fecha de atribución | `id_campana` null, `area_generadora` = `sin_atribuir`, `fecha_atribucion` null | **Falta registrarlo**. El «Origen de Mercadeo» que se agregó al panel el 21-dic-2026 se retiró el mismo día; no hay evidencia guardada |
| | id_responsable, evidencia_origen | `procedencia.id_responsable`, `procedencia.evidencia_origen` | Disponible |
| Necesidad | id_solicitud_mercadeo | null | **Falta registrarlo** |
| | barrio, tipo, estrato, canon o precio | `necesidad.*` con `barrio_ids` del directorio | Valores de **hoy** de la tarea (el panel no guarda historia); estrato de la ficha |
| Gestión | creada_en | `gestion.creada_en` | Disponible |
| | calificada_en | `gestion.calificada_en` = creación de la tarea si cumple el criterio | **Reconstruido** (sin historia de la calificación) |
| | estado, motivo de pérdida | `gestion.estado`, `gestion.motivo_perdida{texto, codigo, categoria}` | Disponible (motivo con código fijo y las ocho categorías del panel) |
| | última gestión, próxima acción, vencimiento | `gestion.ultima_gestion`, `gestion.proxima_accion{tipo, fecha, vencida}` | Fecha de retomar, próxima cita del calendario o recordatorio. `texto`: lo que se hará al retomarla, desde que el panel lo pide (1.23.0) |
| Resultado | ref, id_captacion, id_ciclo, fechas | `resultado.*` desde la historia del inmueble; colocación con `id_colocacion` | Disponible |
| Control | updated_at, versión | `control.updated_at`, `version` | Disponible |
| | anulada_en, id_canónico en fusiones | `control.id_canonico` = la tarea original o donde sigue, si el panel la tiene (1.23.0); las tareas Duplicado o Trasladado salen `descartada` | Disponible para lo que se cierre desde la fase 6. `anulada_en` sigue en null |

La **fecha inicial fiable de cada campo** la calcula la ruta sobre el universo filtrado: `cobertura.<campo>.fiable_desde` es el primer mes desde el cual todos los meses tienen el dato en al menos el 90 % de sus oportunidades (null = nunca). Conviene leerla con `linea=todas&desde=2024-01-01`.

## Definiciones aplicadas

- **Calificada (criterio de gerencia, `gerencia_v2`, desde el 24/12/2026):** contacto, modalidad conocida, inmueble identificable (ref, o tipo y barrio), responsable y, si sigue abierta, próximo paso con fecha sin vencer. La autorización del propietario no se registra y no se exige. `calificacion.faltan` dice qué falta. Hasta la 1.35.0 no se pedían contacto, responsable ni próximo paso.
- **Estado:** `publicada` y `captada` salen de los eventos del inmueble con fecha hasta el corte (o del estado Captado si no hay ficha ligada: `captada_sin_ficha`); `perdida` = cerrada sin captación; `pausada` = postergada; `en_gestion` = abierta.
- **Atribución:** sin evidencia todo es `sin_atribuir`. Compatibilidad o tarea vinculada no prueban gestión de Mercadeo.
- **Cohorte y ejecución:** `resumen.cohorte` va por el mes de la fecha base y `resumen.ejecucion` por el mes de la captación o publicación. No se suman.
- **Conversión a 30 y 60 días:** captadas dentro del plazo desde la calificación ÷ calificadas que ya cumplieron el plazo al corte. Consolidar con numeradores y denominadores.
- **Ejecución oficial:** `ejecucion/mensual` cuenta fichas nuevas por su publicación y tiene otro alcance; se cruza por `ref`.

## Captación: nuevas, recaptaciones y lo que no cuadra (1.23.0, 22-dic-2026)

- **La meta cuenta solo las captaciones nuevas** (decisión de Dirección). `resultado.tipo_captacion` dice `nueva` o `recaptacion` y `resultado.cuenta_para_la_meta` es `true` solo en las nuevas. Una tarea cerrada como Captado o Recaptado sin inmueble sale en `null`: no hay con qué comprobarla. Siempre `captadas = captadas_nuevas + recaptaciones + captadas_sin_comprobar`.
- La cifra oficial de la meta no cambia: `ejecucion/mensual`, `reportes/captaciones` y Compensación ya contaban solo fichas nuevas por su publicación.
- **Corrección de cálculo:** si el inmueble se registró hasta 60 días antes de crear la tarea (código adelantado) y se publicó después, es la misma captación. Antes esas tareas salían `captada_sin_ficha` y sin publicar. En 2026 son 20 más publicadas y la conversión a 30 días pasa de 359 a 378 de 401.
- `conciliacion` dice qué no cuadra entre la tarea y el inmueble y `ref_sugerida` el inmueble que el panel le mencionó al propietario. Es una pista: se corrige en el panel comercial › Captaciones por revisar.
- `gestion.alertas` y `gestion.traslado_por_aceptar_desde` salen de las tablas `wp_scm_captation_*` del panel. Mientras los controles estén en prueba, casi siempre vacíos.
- `revisar=1` trae solo lo que está por conciliar o abierto sin próxima acción.

**568 contra 559:** en la copia del 9 de diciembre hay 559 tareas de captación creadas entre enero y noviembre de 2026 y 568 oportunidades. Las 9 de diferencia son inmuebles adicionales de tareas con más de uno (`OP-T<tarea>-<ref>`).

| Enero a noviembre de 2026, copia del 9 de diciembre | |
| --- | ---: |
| Oportunidades | 568 |
| Captadas | 441 |
| Nuevas (cuentan para la meta) | 403 |
| Recaptaciones | 5 |
| Captadas sin comprobar (sin inmueble ligado) | 33 |
| Por conciliar | 65 |
| Abiertas sin próxima acción | 53 de 54 |

## Pendiente para la primera entrega

- El corte anonimizado enero-noviembre de 2026 y los cinco ejemplos salen de la ruta en producción (`ejemplos=1`) una vez se suba el backend; Reportes no tiene acceso a la base desde el ambiente de desarrollo.
- Para medir el aporte de Mercadeo hace falta que Comercial registre la evidencia de origen (campaña, solicitud, área) al primer contacto. Mientras tanto la proyección de 973 queda como escenario.
- Arrendatarios (segunda entrega): `reportes/tickets/conversion/detalle` ya da `id_busqueda` único con origen, tareas, estudios y contratos.
