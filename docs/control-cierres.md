# Control mensual de cierres y retomas

Respuesta a «SKC 2.3A · Control mensual de cierres y retomas». API 1.27.0, 23-dic-2026.

Ruta: `GET reportes/tickets/control-cierres` (token o sesión). Parámetros: `linea` (arriendo o venta), `year`,
`month_from`, `month_to`, `id_empleado`, `rol`, `incluir_eventos=0` para solo el resumen y `ejemplos=1` para un caso anónimo de
cada tipo por línea.

## 2.3A.1 · Eventos únicos: disponible

| Pedido | Campo de `eventos[]` |
| --- | --- |
| Identificador estable | `id_evento` (`cierre:<id>`, `postergacion:<id>`; `cierre:tarea-<n>` si la tarea se cerró sin dejar fila) |
| Búsqueda y tarea | `id_busqueda` (la primera tarea de la cadena de traslados), `id_tarea` |
| Tipo y fecha | `tipo`, `fecha` (Bogotá, ISO 8601), `fecha_inferida` |
| Anulación y revisión vigente | `anulado`, `revision_vigente`, `replicas` |
| Motivo registrado y válido | `motivo`, `motivo_codigo`, `motivo_valido`, `razon` |
| Fecha de retoma válida | `fecha_retoma`, `pausa_acordada`, `fecha_retoma_valida`, `razon` |

- **Editar conserva el id.** Corregir la fecha de retoma, o postergar otra vez el mismo día una tarea que seguía postergada, sube
  `revision_vigente`. Una postergación en otro día es otro evento.
- **Réplicas.** Un cierre sobre una tarea que ya estaba cerrada no suma. El panel no anula eventos: `anulado` siempre es `false`.
- **Motivo válido:** concreto y elegido o escrito por el equipo. No valen vacío, «Motivo desconocido» ni «Otro» sin escribir.
- **Fecha válida:** posterior al día del evento y con el acuerdo registrado: el cliente estuvo de acuerdo o es una pausa nuestra. «No
  hemos podido hablarlo con el cliente» no vale. Sin ese dato queda `por_comprobar`.
- Repetidas y trasladadas van en `aparte`. No entran captaciones ni avalúos.

## 2.3A.2 · Pérdidas sin causa sustentada: disponible

`lineas[].total.perdidas` y `por_mes[].perdidas`, con el detalle en `desenlaces[]`. Cuenta cada búsqueda una vez, por su último
desenlace y con el estado de hoy. Máximo 5 %.

- **Sustentada:** el motivo es concreto y lo dijo el cliente o la aseguradora, o el cliente lo confirmó en la encuesta. `evidencia`
  dice cuál.
- **Sin sustentar** (`razon`): sin motivo, motivo genérico, por confirmar, es lo que cree el equipo o el cliente dijo otra cosa y
  no se ha revisado, o se revisó y la causa es otra.
- **Por comprobar:** se cerró sin preguntar quién dijo el motivo. Deja la medida en `pendiente`. El total va desde
  `fiable_desde.fuente_del_motivo`.
- `exitos`, `silencios` y `por_aclarar` no entran en el denominador. `hoy` trae las búsquedas abiertas, postergadas y reabiertas.
- No es el porcentaje de la vista histórica 2.3, que agrupa por creación de la tarea.

## Estados y cobertura

`estado`: `con_datos`, `sin_base` (no hubo) o `pendiente` (falta cobertura). Con los dos últimos el porcentaje es `null`.
`fiable_desde` dice por línea desde cuándo existe el motivo, el registro de eventos, quién dijo el motivo y el acuerdo de la pausa.

- **Arriendo:** formulario «¿Qué pasó con el cliente?» desde el 21-dic-2026.
- **Venta:** cada cierre y postergación queda registrado desde que se instala la fase 10. Si se acordó la pausa y quién dijo el
  motivo solo se saben con el formulario nuevo, en prueba (panel comercial › Configuración › Seguimiento y calidad › Activación ›
  Cierre de ventas). Mientras tanto las postergaciones y las pérdidas de venta salen `pendiente`.

Código: `ControlCierres.php`. Pruebas: `tests/ControlCierresTest.php`, con los tres casos de aceptación del documento.

## Retomas por clase y causas con soporte (1.31.0)

- `postergaciones.por_clase` separa `acordada` (con el cliente y con su soporte), `interna` (pausa nuestra) y `reintento` (sin haber hablado con él, no se mide como acuerdo). `sin_clase` son las de antes de que se preguntara.
- Cada evento trae `clase_retoma`, `soporte`, `registrado_por` y `motivo_secundario`.
- Una fecha acordada o una causa que dijo el cliente sin soporte no cumple (`acuerdo_sin_soporte`, `lo_dijo_sin_soporte`). Si el panel todavía no lo pedía queda por comprobar (`no_se_pidio_el_soporte`).
- Una tarea Vendido sin una venta nuestra registrada no es un éxito: es pérdida si compró por fuera, o `por_aclarar` (`VentasConciliadas.php`).

## Ingreso recuperado por Mercadeo (SKC 2.3B, API 1.39.0)

`lineas[].total.recuperacion_mercadeo`, también con `incluir_eventos=0`. Solo gerencia: a los demás les llega `pendiente` con `razon: sin_permiso`.

```json
{"estado":"conciliado","moneda":"COP","negocios":2,"ingreso_cop":960000,"razon":null,"cobertura":{"corte":"2027-03-31","comercial_desde":"2027-01-01T00:00:00-05:00","financiera_hasta":"2027-03-31"}}
```

**¿Ya existía un cruce igual?** No. `reportes/tickets/intervenciones` guarda lo que hace supervisión en tareas sin atender, no lo de Mercadeo, y no llega al contrato ni al dinero. Gestión Financiera tiene los recaudos por totales del mes, no por contrato.

### Qué es un negocio recuperado

Las cuatro cosas, en este orden y de la misma línea:

1. La búsqueda se cerró perdida o se postergó (`wp_scm_task_closures`).
2. Mercadeo hizo algo con el cliente y lo registró con su soporte: una gestión, un mensaje o una cotización de esa persona en esa tarea (`wp_scm_marketing_recoveries`, panel comercial). Reportes vuelve a comprobar el soporte.
3. La búsqueda se reactivó: alguien la activó, o el mismo cliente abrió otra tarea, hasta 90 días después.
4. Se entregó el contrato o se registró la venta.

No cuenta (`descartado`): la que ya estaba activa, la que volvió sola en su fecha (`retoma_ordinaria`), la que hizo su propio responsable, la que se volvió a perder antes del negocio y la reactivada después de 90 días. Los 90 días son criterio nuestro (`VENTANA_DIAS`), **por confirmar con gerencia**. Un negocio cuenta una vez aunque tenga varias tareas o intervenciones.

### Estados

`conciliado` pide las dos partes completas hasta el corte, que es el último mes cerrado del período. Si algo falta, `negocios` e `ingreso_cop` van en `null`:

| Estado | `razon` | Qué falta |
| --- | --- | --- |
| pendiente | `registro_de_mercadeo_sin_activar` | El registro sigue en prueba en el panel |
| pendiente | `sin_recaudos_de_financiera` | Gestión Financiera no ha enviado nada del período |
| pendiente | `periodo_abierto` | El mes no ha terminado |
| pendiente o parcial | `antes_del_registro_de_mercadeo` | Todo el período, o una parte, es de antes del registro |
| parcial | `recaudos_incompletos` | Faltan días por conciliar |
| parcial | `negocios_sin_conciliar` | Falta un negocio recuperado en los envíos |
| parcial | `negocios_por_enlazar` | Hay un negocio y falta comprobar un enlace |

Cero solo sale si se concilió el período y no hubo cobros. **Para que un año completo salga conciliado, el registro de Mercadeo debe estar activo desde el 1 de enero.**

### Cómo entrega los cobros Gestión Financiera

1. `GET reportes/negocios/recaudos` dice qué negocios conciliar y desde qué día (`conciliar_desde`, `conciliado_hasta`), con el código del inmueble.
2. `POST reportes/negocios/recaudos/registrar`, con el token, una vez al mes y por línea:

```json
{"id_corte":"arriendo-2027-03","linea":"arriendo","desde":"2027-03-01","hasta":"2027-03-31","negocios":["contrato:900"],
 "movimientos":[{"id_movimiento":"RC-100","linea_concepto":"1","id_negocio":"contrato:900","concepto":"honorarios_administracion","tipo":"cobro",
   "fecha":"2027-03-10T09:00:00-05:00","ingreso_propio_cop":160000,"impuestos_cop":30400,"terceros_cop":1809600}]}
```

- `negocios` lleva todos los que se revisaron, tengan o no cobros. Un mes sin nada se envía con las dos listas vacías.
- Un negocio recuperado después de haber cerrado el mes pide otro envío del mismo período con ese negocio.
- Devoluciones y anulaciones: valor negativo, en su propia fecha, con `ajusta` y `motivo`. No se puede devolver más de lo cobrado.
- Arriendo suma `honorarios_administracion`; venta, `comision_venta`. Nunca el canon, el precio ni un presupuesto.

Tablas `wp_rg_recaudos_cortes` y `wp_rg_recaudos_movimientos`: se crean con el primer envío y nada se borra. Código: `RecuperacionMercadeo.php`. Pruebas: `tests/RecuperacionMercadeoTest.php`, con los casos de aceptación del documento.
