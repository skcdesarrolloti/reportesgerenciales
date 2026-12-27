# Red de referidos: conteo único de personas y los 17 segmentos

Respuesta a «SKC Red 01» y «SKC Red 02». API 1.44.0, 27-dic-2026. Reglas en `RedReferidos.php`; permisos en `PermisosContacto.php`. Pantalla: Reportes › Comercial › Red de referidos.

Ruta: `GET reportes/mercadeo/red-referidos/resumen`. Solo gerencia (sesión de administrador, o token con `rol=gerencia`). Solo lectura: no crea tareas, no envía nada y nunca trae nombres, teléfonos, correos ni documentos.

## Quién es la misma persona

| Caso | Qué se hace |
| --- | --- |
| Mismo documento en dos fichas | Una persona |
| Empresa | Se reconoce por su NIT, con o sin dígito de verificación. Sus representantes no suman otra |
| Un contacto de Llamadas o de una tarea | Se sabe quién es si la tarea del contrato (`id_ticket_cliente`) o la tarea con que se captó el inmueble (`inmuebles.id_ticket`) lo une a una ficha **y además** coincide el celular o el correo |
| Mismo celular, sin documento ni vínculo | **No se unen.** Van en `por_verificar`, y `posibles_repetidos` dice cuántos sobrarían si fueran la misma persona |
| Un contacto que corresponde a dos fichas | Queda por verificar (`control.contactos_en_conflicto`) |
| Documento de relleno (1234567, 1111111…) | No identifica a nadie |
| Celular o correo de un funcionario o de la empresa | No es de la persona: no cuenta como canal |

`identidades = personas_resueltas + organizaciones + por_verificar`. Las filas por papel, barrio o segmento no se suman: una persona está en varias y en el total una sola vez.

## Vínculos

- **Contrato:** vigente desde la entrega hasta el recibo. Recibido sin fecha, o abierto con fecha de recibo: sin confirmar. Desistido y por entregar no cuentan.
- **Ficha del inmueble:** publicado o en cierre es vigente; vendido o desistido, anterior. **Arrendado sin un contrato nuestro vigente: sin confirmar.** Una venta no dice quién es el nuevo dueño.
- **Mandato:** suma a los demás titulares. Usufructuario, tenedor o poseedor no es propietario.
- **Llamada:** deja a la persona como interesada; nunca como arrendataria, oportunidad ni autorizada.
- **Barrio:** `inmueble` (su inmueble o contrato), `anuncio` (por el que preguntó) y `copropiedad` (donde trabaja el aliado) van aparte. El barrio que pidió está en `reportes/demanda/territorio`.

## Los 17 segmentos

`estado`: `calculado`, `parcial` (altas nuevas: es la primera observada, lo anterior al historial no se ve) o `pendiente` (ninguna fuente lo guarda: `identidades` es `null`, nunca cero).

Pendientes: 7, 11 y 15 (no hay registro de convenios con copropiedades) y 17 (falta definir quién es asesor frecuente y desde cuántas oportunidades). En el 2 no se distingue a quien está por comprar.

El 3 son los suscriptores con tipo «Usuario voluntario», suscritos y con la política aceptada.

## A quién se le puede escribir

`habilitados_unicos`: autorización con prueba para esa `finalidad` (`referidos`, `ofertas` o `esencia`) y ese medio, sin bajas ni pausas y con un dato que no comparte otra persona. Un contrato no autoriza, tampoco a un codeudor. No incluye el Registro de Números Excluidos: se consulta antes de enviar. Responder lo que la persona pidió no es publicidad y no necesita estar aquí.

## Segmentos con más condiciones (API 1.45.0, fase 31)

- `GET …/red-referidos/segmentos/catalogo`: qué se puede pedir, con `version_catalogo`.
- `GET …/red-referidos/segmentos/consulta`: cuántas personas cumplen una regla. No guarda nada.

Reglas en `RedSegmentos.php`:

- `segmentos` se unen; las demás condiciones se cumplen todas.
- Barrio, ruta, conjunto, relación, negocio, tipo, uso, estrato, área y valor los cumple **un mismo vínculo**: no se junta el barrio de un inmueble con el canon de otro.
- El inmueble de un interesado es el del anuncio por el que preguntó. Su `presupuesto` es otro valor: no es el canon ni el precio.
- El rango incluye el mínimo y no el máximo.
- «Ex» se mira en toda la empresa; en `resumen` con `barrios`, solo en esos barrios.
- `recencia`, `historial` y `canal` son de la persona, no del vínculo.
- `sin_dato`: cumplen lo demás, pero su registro no dice esa condición. No entran.
- `version_catalogo` distinta: 409, para que la regla se revise.

Las reglas las guarda el panel comercial en Promoción › Segmentos (`wp_scm_segments`). Gestión Financiera puede consultar con las mismas rutas; sus criterios guardados en el navegador no se traen solos.

No se puede pedir todavía: representantes de copropiedades, porque ninguna fuente los guarda.

## Conciliación con la copia del 9-dic-2026

- **Inmuebles:** 2.918 (el 26 eran 2.923). Manga 385, Castillogrande 34 y Parque Heredia 1: 420, como en la revisión. En esos tres barrios, 108 públicos, 199 arrendados, 81 vendidos y 32 en otros estados (el 26: 107, 201, 80 y 32).
- **Red inmobiliaria:** 3.052 identidades: 2.765 personas, 273 empresas y 14 por verificar. En los tres barrios, 471.
- **Llamadas:** 25.769, 6.314 con tarea. La lista de Llamadas del panel muestra una fila por celular, no por llamada: el 27-dic-2026 decía 25.492 y aquí, por ID, 25.887. Traen 25.130 contactos que no están en la red con un vínculo comprobado.
- **Club PPH:** 987 fichas; solo 50 tienen documento.
- **Propietarios sin confirmar:** 554 solo tienen inmuebles arrendados sin contrato nuestro registrado, o en un estado que no permite saberlo.

## Límites

- **Grupos pequeños.** Sin sesión de Reportes, de 1 a 4 personas sale `null`.
- **Corte anterior.** Contratos, llamadas y altas se reconstruyen por fecha; el estado de cada inmueble, los permisos y los aliados activos son los de hoy (`parcial: true`).
- **Copia de 15 minutos.** `sin_cache=1` la salta.

## Qué debe conectar Gestión Financiera

La ruta está en `CONSUMIDORES_PREVISTOS`. Reemplaza las cifras de la simulación: `union`, `universos`, `segmentos` y `por_barrio`. Un `null` se muestra como «no se muestra» o con su `falta`, nunca como cero.

## Ejemplo (cifras inventadas)

```json
{ "success": true, "version": 1, "corte": "2026-12-27", "parcial": false,
  "filtros": { "barrios": [ { "barrio_id": 7, "nombre": "Manga" } ], "finalidad": "referidos" },
  "inventario": { "inmuebles_unicos": 380, "inmuebles_con_vinculo": 378, "inmuebles_sin_vinculo": 2 },
  "union": { "identidades": 1500, "personas_resueltas": 390, "organizaciones": 40, "por_verificar": 1070, "con_celular": 1450, "con_correo": 1200, "con_ambos": 1160, "con_algun_canal": 1490, "sin_canal": 10, "posibles_repetidos": 60, "habilitados_unicos": 0, "motivos": { "sin_autorizacion_probada": 1490, "sin_canal": 10 } },
  "segmentos": [ { "numero": 4, "clave": "propietarios_activos", "estado": "calculado", "identidades": 180, "en_administracion": 60, "con_inmueble_publicado": 130, "sin_confirmar": 90 }, { "numero": 7, "clave": "copropiedades_activas", "estado": "pendiente", "identidades": null } ] }
```
