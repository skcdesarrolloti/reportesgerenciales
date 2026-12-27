# Club PPH: padrón y calidad de las fichas

Respuesta a «SKC Red 03», punto 1, y «SKC Red 04», punto 1. API 1.40.0, 27-dic-2026. Reglas en `ClubPphFicha.php`.

Ruta: `GET reportes/club-pph` (la misma de siempre). `year`, `month_from` y `month_to` siguen filtrando las afiliaciones del período.

## Por qué no llegaba el desglose

La respuesta no traía `success` ni `error`, y `ReportesApi::valid` de Gestión Financiera descarta lo que no los trae. Ya los trae. `por_barrio` y `por_activo` conservan sus nombres.

## Qué trae

| Campo | Qué es |
| --- | --- |
| `por_barrio`, `por_activo`, `por_copropiedad`… | Altas del período. `por_barrio` es donde **vive** el aliado |
| `padron` | El Club como está hoy: cargo, activos, barrio oficial de trabajo y de residencia por separado, conjunto e identidad |
| `calidad` | Fichas con y sin alerta, por qué, campo por campo, faltantes a la vez y tarjeta física, con la versión de la regla |
| `calidad.marca_anterior` | Lo mismo con la marca «Información incompleta» de antes, para conciliar |

Cada grupo (barrio, conjunto, cargo, activo) trae `fichas`, `activas`, `con_alerta`, `sin_tarjeta` y cuántas les falta cada dato en `faltan`.

Dos consultas: `texto=Manga` busca en el conjunto y en su barrio, como el listado del panel; `barrio_id=` usa el id de `barrios/listar` (con `territorio=residencia`, donde viven). También `cargo`, `padron_activo` y `alta_hasta`.

## Conciliación con la búsqueda del 26-dic-2026

Con la copia del 9-dic: Parque Heredia 26 fichas y 21 con la marca de antes, 11 de ellas sin tarjeta y 0 sin cumpleaños, igual que en la revisión. Castillogrande 24 de 24. Manga 173 de 193 (el 26 eran 176 de 196). En toda la empresa la marca salía en 908 de 987; con la regla que sí mira los datos son 232, y en 212 de ellas solo falta sexo, cumpleaños o dónde vive. En Parque Heredia a ninguna le falta nada obligatorio.

`sin_cumpleanos_en_el_listado` cuenta también a quienes nacieron antes de 1970: el listado no mostraba su fecha, pero sí está. `sin_cumpleanos` es el dato que de verdad falta.

## Límites

- **Sin datos personales.** Los miembros con nombre (`recientes`) y `search` piden una sesión de Reportes. A los demás sistemas les llegan totales.
- **El fondo, igual.** `reportes/fondo-club-pph` entregaba sin sesión el nombre, documento, teléfono y correo de los aliados. Desde la 1.41.0 sus cinco listas con personas y `search` también piden sesión.
- **Grupos pequeños.** De 1 a 4 fichas sale `null`, también lo que se sabría por resta. Los grupos chicos van juntos en `grupos_pequenos`.
- **Personas únicas.** Solo se une a dos fichas con el mismo documento, y casi ninguna lo tiene: la mayoría queda en `identidad_por_verificar`. Un teléfono repetido se informa, no se une.
- **Corte.** No hay historial de las fichas: un corte anterior no se puede reconstruir. `alta_hasta` solo deja fuera a quienes entraron después.
- **Confirmado** y **prefiere no informar** salen de las revisiones del piloto (abajo).
- **Conjuntos.** El barrio de un conjunto lo decide el equipo en el panel (`wp_scm_pph_buildings`). Mientras nadie ubique los de Parque Heredia, por `barrio_id` casi todos cuentan en Ternera, como están escritos.

## Qué debe conectar Gestión Financiera

`MarketNetwork::summary` lee `por_barrio` y `por_activo` del período. Para el Club completo, leer `padron.por_barrio_trabajo.items` (`barrio_id`, `nombre`, `fichas`, `con_alerta`) y `calidad`. Un `null` se muestra como «menos de 5», nunca como cero.

Para el piloto, leer `piloto.indicadores`: si `estado` es `sin_evaluar`, mostrar `motivo`, nunca cero.

## Piloto de revisión y revista Esencia (API 1.43.0, fase 29)

Respuesta a «SKC Red 04», puntos 2 y 3. Reglas en `ClubPphPiloto.php`; el panel anota y aquí se cuenta. `piloto` es `null` mientras no se guarde la lista. No cambia con los filtros del período ni del padrón.

| Campo | Qué es |
| --- | --- |
| `lista` | Cohorte, versión, fuente, cuándo se guardó, inicio y fin de los 30 días, fichas y grupos (una ficha puede estar en dos) |
| `avance` | Revisadas, resueltas, pendientes, no contactables, repetidas, activas e inactivas |
| `indicadores` | `numerador`, `denominador`, `valor`, `unidad`, `meta`, `fuente`, `estado` y `motivo` |
| `control` | Publicidad que salió a los aliados de la lista y cuánta no pasó por la revisión antes de enviar. Debe ser cero |
| `por_mes` | Revisadas (primera vez), resueltas, horas confirmadas y jornadas, por la fecha en que se guardaron |
| `revista_esencia` | Qué decidieron, en la lista y en todo el Club |

| Indicador | Numerador | Denominador | Meta |
| --- | --- | --- | --- |
| Eficacia | Fichas con revisión guardada en los 30 días | Fichas de la lista | 100 % |
| Eficiencia | Horas confirmadas por otra persona | Fichas resueltas | Sale del piloto |
| Productividad | Fichas revisadas por primera vez en esas jornadas | Jornadas: una persona en un día con horas confirmadas | 12, como referencia |
| Efectividad | Aliados activos con lugar de trabajo y medio confirmados y vigentes, sin bloqueo | Aliados activos de la lista | Primero la línea de base |

- Resueltas: quedó al día, es la misma persona de otra ficha o ya no está en el Club.
- Efectividad cuenta personas: une las fichas que alguien anotó como repetidas y las que tienen el mismo documento.
- La revista exige prueba para contar como aceptada. No es meta. Sin sesión de Reportes, los grupos de menos de 5 salen `null`, también lo que se sabría por resta.

## Ejemplo (cifras inventadas)

```json
{ "success": true, "padron": { "corte": "2026-12-27T09:00:00-05:00", "fichas": 246, "activas": 230, "inactivas": 16,
    "por_barrio_trabajo": { "items": [ { "barrio_id": 7, "nombre": "Manga", "fichas": 190, "activas": 180, "con_alerta": 60, "con_marca_anterior": 170, "sin_tarjeta": 26, "faltan": { "cumpleanos": 48, "telefono": null } } ],
      "grupos_pequenos": { "grupos": 4, "fichas": 9 }, "sin_asignar": 0, "no_aplican": 7 } },
  "calidad": { "regla": { "version": 2, "desde": "2026-12-26" }, "con_alerta": 71, "sin_alerta": 175,
    "por_campo": [ { "campo": "cumpleanos", "clase": "respuesta", "causa_alerta": true, "ausente": 52, "formato_invalido": 6, "sin_verificar": 188, "no_aplica": 0, "confirmado": null } ] } }
```
