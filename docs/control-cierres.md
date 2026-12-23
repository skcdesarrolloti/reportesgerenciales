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
