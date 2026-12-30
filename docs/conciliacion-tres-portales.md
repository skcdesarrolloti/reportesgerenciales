# Conciliación de los tres portales

Corte: 30 de diciembre de 2026. Responde a `SKC-Conciliacion-tres-portales`. Solo lectura: no se cambió ningún registro.

## Diferencias por tarea

Cada búsqueda cuenta en el portal del **primer contacto**. El medio de la tarea puede ser otro, porque la persona volvió a escribir.

| Operación | Portal | Por primer origen | Por medio de la tarea | Qué lo explica |
| --- | --- | ---: | ---: | --- |
| Arriendo | Finca Raíz | 685 | 686 | Entran 9464, 10079 y 10735 (medio Referido y Aviso, primero Finca Raíz). Salen 9783 y 9985 (primero Proppit). 11855 y 11856 son de hoy y todavía no tienen primer origen calculado |
| Arriendo | Ciencuadras | 102 | 102 | Iguales |
| Arriendo | Proppit | 93 | 92 | Entran 9783 y 9985. 11854 es de hoy |
| Venta | Finca Raíz | 128 | 129 | Sale 10578 (primero Proppit) |
| Venta | Ciencuadras | 45 | 45 | Iguales |
| Venta | Proppit | 24 | 23 | Entra 10578 |

El 684 y el 685 del documento eran la misma diferencia un día antes. No se suman: son dos formas de contar lo mismo.

Las llamadas (389, 150 y 169 en venta) cuentan solicitudes, no búsquedas: una persona puede llamar varias veces. `reportes/llamadas/descartes` separa por estado y trae las discrepancias por identificador.

## Venta de Proppit

La única tarea de venta de 2026 con venta registrada es la **10051**, de Proppit (inmueble 95470, El Country). La tarea no tiene escrito el inmueble. Sigue sin soporte de cierre: Jefatura Comercial debe reunirlo y se confirma en Ventas por revisar. Hasta entonces no se cuenta su margen.

## Visitas

`reportes/portales/visitas` separa realizadas, canceladas, programadas y sin cerrar, por portal y mes. Las ausencias no se registran: salen sin dato, no en cero.

## Lo que falta y quién lo entrega

| Qué | Quién |
| --- | --- |
| Valor y factura de Ciencuadras (4-nov-2026 a 4-feb-2027) | Administración |
| Contratos de Finca Raíz antes del 29-sep-2026 y de Proppit antes del 10-dic-2026 | Administración |
| Facturas, abonos, notas crédito y egresos por proveedor | Financiera |
| Contactos y visitas de cada portal, cada mes | Mercadeo: ningún portal los entrega por API y hoy hay 0 cargados |
| Reparto del costo entre arriendo y venta en las fichas mixtas | Decide Gerencia: por cupo usado o por días de anuncio |

Mientras falten, el costo por búsqueda, el costo por entrega y el retorno salen sin base, nunca en cero.
