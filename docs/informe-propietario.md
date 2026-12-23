# Informe al propietario: las cifras de cada inmueble

Respuesta a «API de promoción para informes a propietarios». API 1.25.0, 23-dic-2026.

Ruta: `GET reportes/oferta/cobertura?desde=AAAA-MM-DD&fecha_corte=AAAA-MM-DD&incluir_inmuebles=1`. Todo en una consulta, una fila por código, también los públicos bloqueados por vencidos. Las cifras van en `inmuebles[].promocion`. Código: `CifrasPropietario.php`.

`OwnerReport.php` de Gestión Financiera ya las lee sin cambios: con la copia de datos del 9 de diciembre se generaron los 349 informes por vencer o vencidos, sin errores.

## Qué cuenta cada cifra

| Campo | Qué cuenta |
| --- | --- |
| `leads` | Personas distintas que preguntaron por ese inmueble, en una tarea o en un registro de llamada (también los que llegan de portales y WhatsApp). Es la misma persona si comparte celular o cliente; el correo solo se usa si no hay nada más |
| `toques` | Conversaciones en las que el interesado respondió: misma tarea, mismo canal y mismo día es una. No cuentan intentos, mensajes automáticos, notas ni la nota que deja una visita o una cotización |
| `cotizaciones` | Propuestas de arriendo o venta con ese inmueble que le salieron al cliente. Corregida o reenviada en la misma tarea es una, con la fecha del primer envío |
| `visitas` | Visitas hechas. Una que mostró varios inmuebles cuenta una vez en cada uno. Sin trayectos, visitas de captación, canceladas ni incumplidas |
| `llamadas` | Registros de llamada o interesados con ese código. Son registros, no personas |
| `casos`, `postergados` | Tareas de clientes que preguntaron por el inmueble y cuántas están postergadas hoy |
| `contratos` | Contratos firmados y ventas registradas en el ciclo |
| `destacados` | Destacados activos hoy según la ficha |

- **Qué prueba que una cotización salió:** la cola de envíos (guarda desde el 2 de diciembre de 2026) o que quedó publicada en la tarea del cliente. Las 2.353 cotizaciones de 2026 lo están.
- No cuentan las consultas hechas desde celulares del equipo ni las de tareas de propietarios.
- Lo que pasó en una tarea se le asigna a un inmueble solo si lo nombra o si es el único de esa tarea.

## Cuándo sale `null`

Un número es siempre completo. Si algo quedó en duda la cifra es `null` y el detalle va en `calidad`:

```json
"visitas": null,
"calidad": {"visitas": {"estado": "parcial", "fiable_desde": "2022-08-02", "sin_resolver": 2,
  "motivo": "Hay visitas de una tarea con varios inmuebles que no dicen cuál se mostró", "observadas": 1}}
```

| Cifra | Es `null` si… |
| --- | --- |
| `leads` | un registro no tiene celular, cliente ni correo |
| `toques` | algún interesado no tiene un contacto con respuesta registrado, se cotizó o se mostró y no hay ninguno, el contacto es de una tarea con varios inmuebles, o el período empieza antes de `fiable_desde` |
| `cotizaciones` | hay una sin prueba de envío |
| `visitas` | una visita no dice qué inmueble se mostró, o una cita pasó sin marcar si se hizo |

- **Cero** quiere decir que en el panel no quedó registrado nada, y no hay nada en duda.
- `toques` depende de que el equipo use **Registrar gestión** en la tarea. Lo hablado por teléfono o WhatsApp sin registrarlo no deja rastro: por eso casi siempre será `null` donde hubo interés.
- Desde diciembre de 2026 el reporte de la visita pide el inmueble, así que los `null` de `visitas` irán bajando.

## Ciclo, consultor/a y corte

| Campo | Qué es |
| --- | --- |
| `codigo_inmueble`, `promocion.codigo` | El código web; siempre iguales. Solo con token de servidor o sesión de administrador |
| `promocion.consultor_asignado` | `{id, nombre, vigente}` de quien lo tiene hoy, no de quien hizo cada gestión. `null` = sin asignar. Solo gerencia |
| `promocion.ciclo_id` | El mismo `id_ciclo` de `reportes/captaciones/eventos` |
| `promocion.inicio_ciclo` | Día en que se publicó en este ciclo. `null` = no se sabe |
| `promocion.desde`, `hasta` | El período contado: el mayor entre el inicio del ciclo y `desde`, hasta el corte. Para ver toda la historia del ciclo, pida un `desde` anterior |
| `corte.id` | Cambia solo si cambió algún dato: dos actualizaciones sin cambios dan el mismo |
| `corte.generado_en`, `corte.zona_horaria` | Cuándo se calculó y en qué zona |

## Casos del documento

- **94800** (desde el 7 de abril): 6 registros históricos, 5 en el período, de 5 personas distintas.
- **108352** (desde el 13 de agosto): vencía el 11 de noviembre; 1 caso, postergado, y 1 interesado; ninguna visita y `toques` en `null`. La llamada de 2024 no entra. **Sí tiene cotizaciones: 3.** Una a quien preguntó por él y dos a clientes que preguntaron por otro inmueble y lo recibieron entre las opciones. La cronología de la ficha no las muestra.

Las pruebas de la sección 6 están en `tests/CifrasPropietarioTest.php`.

## Lo que falta

- Visualizaciones por portal: los portales no las entregan solos; se cargan en el panel de portales, en Resultados.
- **Quién le escribe al propietario:** solo el panel comercial (decisión de la inmobiliaria, 22-dic-2026). El informe de Gestión Financiera se revisa y se guarda, pero no se envía aparte.
