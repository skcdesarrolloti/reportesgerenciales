# Avisos en fachada: directorio, listado y rendimiento (fase 24)

Todo es de solo lectura y sale de `AvisosFachada.php`. Lo que falta es `null` con su motivo, nunca cero.

| Ruta | Qué entrega | Quién |
|---|---|---|
| `barrios/listar?detalle=1` | Todos los barrios con su ruta maestra, su punto y su polígono, y las rutas aunque no tengan barrios, con quién responde | Como antes |
| `reportes/avisos-en-fachada/listar?detalle=1` | Cada aviso al corte: identificadores, ruta operativa y maestra, responsable, consultor/a, fechas y qué le falta | Token o sesión; un consultor solo ve los suyos |
| `reportes/avisos-en-fachada/rendimiento` | Llamadas, búsquedas, negocios, días puestos y cumplimiento, por mes, línea, ruta, barrio y origen | Solo gerencia |

Sin `detalle=1`, los dos listados responden exactamente lo mismo que antes.

## Reglas del rendimiento

- **Tres lecturas que no se suman**: `busquedas_primer_contacto` (el aviso fue el primer contacto comprobado o se corrigió con soporte), `busquedas_provisionales` (solo lo dice el medio de la primera tarea) y `busquedas_ultima_tarea`.
- **Un negocio cuenta para el aviso solo si fue el primer contacto** de su búsqueda. Si llegó primero por un portal, la llamada del aviso cuenta como llamada y nada más.
- **La ruta es la del aviso que vio el cliente**, la que tenía ese día. Si no se anotó, va a la fila `sin_codigo`. Nunca se deduce por el barrio ni por el inmueble consultado; eso va aparte, en `provisional`, y no se suma.
- **Los totales se cuentan otra vez**: un aviso de arriendo o venta va en las dos líneas y una vez en el total.
- **Días puestos**: uno por código y día. El día del retiro no cuenta. Si el aviso cambió de ruta, cada una tiene sus días.
- **Puntualidad**: lo hecho a tiempo entre lo que vencía en el período, incluido lo que sigue vencido. Un retoque no se exige si el aviso se quitó antes. Se usan los plazos de hoy.
- **Productividad**: búsquedas de primer contacto por cada 100 días puestos. Por ruta y por barrio solo sale cuando se sabe qué aviso vio el 80 % de las búsquedas (`COBERTURA_MINIMA`).

## Desde cuándo es fiable cada dato

| Dato | Desde |
|---|---|
| Días puestos | `fiable_desde.dias_expuestos`: el primer registro de avisos. Los meses anteriores van en `null` |
| Qué aviso vio el cliente | 26 de diciembre de 2026, cuando se empezó a preguntar en la llamada (en prueba) |
| Ruta maestra de cada barrio | `historial_de_rutas_desde`. Lo anterior no se sabe: `ruta_desde` es `null` |
| Primer contacto | Lo calcula el panel de portales por tarea |

## Diferencias con el informe de siempre

- El listado sin `detalle` llama «ok» a los avisos sin colocar y a los puestos sin fecha. Con `detalle=1` son `por_instalar`, `instalacion_atrasada` y `sin_fecha`. Los retoques coinciden.
- `funcionario` del listado anterior es el consultor/a del inmueble, no quien responde por la ruta. Con `detalle=1` van separados: `consultor_id` y `responsable_id`.
- `fecha_asignacion` y `fecha_retiro` van en `null`: no se registran. `fecha_solicitud` es la captación. `sector` va en `null`: el catálogo no lo tiene.

## Ejemplo (datos ficticios)

Un cliente llama por el aviso de la ruta 4, después escribe por Finca Raíz y firma un contrato en otro barrio. Otro hace lo mismo al revés.

```json
{"ruta_id": 4, "nombre": "4", "llamadas": 3, "busquedas_primer_contacto": 1, "busquedas_con_cierre": 1, "negocios_unicos_atribuidos": 1, "dias_expuestos": 32,
 "productividad": {"valor": null, "motivo": "Solo se sabe qué aviso vieron 1 de 2 búsquedas"}}
```

El primero es de la ruta 4. El segundo es de Finca Raíz y el aviso solo asistió.

## De dónde sale

Tablas del panel comercial: `wp_scm_sign_periods`, `wp_scm_call_signs`, `wp_scm_sign_incidents` y `wp_scm_route_changes`. Un cambio de columnas o de valores va en los dos proyectos. El estado del aviso copia `Signs\SignState` del panel. Prueba: `php tests/AvisosFachadaTest.php`.
