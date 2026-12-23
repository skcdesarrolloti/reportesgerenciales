# Llamadas de cada tarea y comisionistas

Respuesta a «SKC · 2.2 Vínculo histórico entre Llamadas y tareas». API 1.32.0 y 1.33.0, 23-dic-2026. No hay ruta nueva: son dos parámetros de
`reportes/tickets/conversion/detalle`. Sin ellos la respuesta es la de antes, más `resumen.recurrentes`.

- `incluir_llamadas=1`: agrega lo de abajo a cada fila. Solo `rol=gerencia`; consultor o equipo reciben **403**.
- `recurrentes=1`: solo las tareas de contactos con dos o más búsquedas en el filtro. El resumen queda sobre ellas.

Corte pedido: `tema=Arriendo&year=2026&month_from=1&month_to=11&compradores=1&recurrentes=1&incluir_llamadas=1`.

| Campo | Qué trae |
| --- | --- |
| `filas[].llamadas_vinculadas[]` | Todas las llamadas ligadas, también posteriores o sin fecha: `fecha`, `estado_fecha` (real, inferida, desconocida), `motivo`, `medio`, `relacion`, `vinculo`, la marca de comisionista y su `inmueble` |
| `es_comisionista` | `true` o `false` solo si lo dijo el cliente o se comprobó. `null` = sin confirmar |
| `origen_marca` | `automatico`, `declaracion`, `verificacion`, `sin_respuesta` o `sin_registro`. `fecha_validacion` solo con `verificacion` |
| `filas[].intermediacion` | Lo que se sabe de la tarea: manda lo comprobado. `contradictoria` si hay respuestas distintas |
| `filas[].inmuebles_busqueda` | `consultado`, `cotizados[]` y `entregados[]` por separado, y `discrepancias[]` con la llamada o la ficha |
| `entregados[].id_contrato` | Opaco. Si se repite, es el mismo contrato: una sola entrega |
| `resumen.recurrentes` | `contactos`, `busquedas` y `tareas`; con `incluir_llamadas=1`, cuántos son comisionistas o están por confirmar, y los contratos distintos |

Reglas:
- Una tarea trasladada y la que la reemplaza son una búsqueda. Dos búsquedas del mismo anuncio son dos.
- El contacto se reconoce por los últimos 10 números del celular; si no hay, por el cliente o el correo (`por_base`). Un teléfono compartido junta a varias personas.
- El **No** de antes del 23-dic-2026 lo ponía solo el formulario: sale `null` con `valor_registrado = "No"`.
- `ficha.comprobada = false`: el inmueble no tenía historial en esa fecha y se muestra la ficha de hoy.
- Antes de noviembre de 2026 se podía abrir otra tarea con la misma llamada, y esta quedaba apuntando solo a la última (`id_tarea_en_llamada`). Aquí la llamada sale en las dos tareas: en la primera, con `vinculo = solo_tarea`. Desde entonces una llamada abre una sola tarea.
- Los cambios de responsable van en `asignaciones` y los traslados en `ticket_anterior` y `ticket_destino`.
- Una tarea finalizada sin resultado conocido: `resultado_busqueda.estado = por_aclarar`.
- Sin nombres, teléfonos, correos, direcciones ni observaciones.

## Revisión con datos reales (23-dic-2026)

Corte de enero a noviembre de 2026, arriendo: **18 contactos, 36 búsquedas y 36 tareas**, las mismas del documento de gerencia. 5 contactos con 6 contratos distintos.

- **Comisionistas:** ninguno confirmado. 29 llamadas dicen el No que ponía el formulario, 6 no tienen respuesta y la tarea 11434 no tiene llamada.
- **Misma llamada:** en 12 de los 18, la segunda tarea se abrió con la llamada de la primera. No quedó registrada otra.
- **9842:** su llamada no tiene fecha. La del registro es de junio de 2022 y es la misma de la 8313.
- **10354 y 10631:** la tarea y la llamada dicen Apartamento; la ficha dice Local y Apartaestudio.
- **10630 y 10631:** son dos contratos distintos, pero cruzados: la 10630 preguntó por el 82718 y su contrato es del 82542, y la 10631 al revés.
- **11461:** finalizada sin resultado conocido (`por_aclarar`).

Ejemplo (datos ficticios):

```json
{
  "id": 5236, "id_busqueda": 5236, "id_cliente_anonimo": "c_2e68…",
  "llamadas_vinculadas": [
    {"id": "ll:95236", "fecha": "2026-12-13T17:41:05-05:00", "estado_fecha": "real", "motivo": "Arriendo", "medio": "Proppit", "relacion": "origen", "vinculo": "coincide",
     "es_comisionista": true, "origen_marca": "declaracion", "valor_registrado": "Si", "fecha_marca": null, "fecha_validacion": null,
     "inmueble": {"ref": "i_…", "codigo_inmueble": "70011", "tipo": "Apartamento", "barrio": null, "ficha": {"tipo": "Local", "barrio": "Bocagrande", "comprobada": false}}}
  ],
  "intermediacion": {"es_comisionista": true, "origen_marca": "declaracion", "fecha_validacion": null, "id_llamada": "ll:95236", "contradictoria": false},
  "inmuebles_busqueda": {"entregados": [], "discrepancias": [{"campo": "tipo_inmueble", "contra": "llamada", "en_tarea": "Local", "en_llamada": "Apartamento", "id_llamada": "ll:95236"}]}
}
```

La fuente de cada marca la guarda el panel comercial en `wp_scm_broker_marks` (`BrokerMarks.php`): un cambio de columnas o de fuentes va en los dos.
