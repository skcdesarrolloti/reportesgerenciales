# Cupos por día y metas aprobadas

API 1.24.0, 22-dic-2026. Completa lo que pide «SKC · Mercadeo 1.1» sobre cupos, historial y metas. Los contratos, el primer canal y el costo por entrega ya estaban desde la 1.17.0.

## Cupos: alertas, historial y ocupación

`GET reportes/portales/cupos` trae siempre `alertas`. Con `desde` y `hasta` (AAAA-MM-DD, máximo un año) trae también `historial`.

| Alerta | Cuándo |
| --- | --- |
| `exceso` | Se usa más de lo contratado |
| `por_perder` | Al ritmo del periodo, no se alcanzarían a usar antes de renovarse o vencer. Roja si faltan 7 días o menos |
| `libres` | Cupos a la vez sin usar |
| `por_vencer`, `vencido` | El contrato vence en 30 días o menos, o ya venció sin otro que lo reemplace |
| `sin_contrato`, `sin_valor` | El portal tiene anuncios y no hay contrato registrado, o al contrato le falta el valor |
| `lectura_atrasada` | La última lectura válida es de hace más de 36 horas |

**Historial.** El panel de portales guarda una foto por día de cada producto (`portal_quota_days`, tarea `portals:contracts`): contratados, usados, rechazados, en espera y de dónde sale el dato. Empieza el día en que se corre su migración y no se puede reconstruir hacia atrás.

**Ocupación.** En los cupos a la vez: cupos-día usados ÷ cupos-día contratados, y la meta es 100 %. Lo que un día pasa de lo contratado no compensa otro día. En los que se gastan (Gold, Asciende, Ciencuadras) no hay ocupación: `gastados` suma lo activado entre un día y el siguiente. Un día sin dato no cuenta como cero: va en `dias_sin_dato`.

No se deben llenar cupos con inmuebles que no están disponibles.

## Metas aprobadas

`GET presupuestos/metas-aprobadas?year=2027` y `POST presupuestos/metas-aprobadas/aprobar`. Pantalla: **Presupuestos › Metas aprobadas**.

- Las metas se siguen cargando en Presupuestos. Aprobar guarda una copia de los 12 meses con versión, quién, cuándo, por qué y de dónde sale (tabla `wp_rg_metas_aprobadas`, se crea sola). Las versiones no se cambian ni se borran.
- Si alguien cambia Presupuestos después, la meta sale como `cambio` hasta que se apruebe otra versión o se devuelva el cambio.
- `null` = no hay meta cargada. `0` = hay una meta en cero, y se puede aprobar así.
- Solo aprueba quien tiene sesión de administrador. Se aprueba lo que la persona vio: si cambió mientras tanto, se rechaza.
- **Compensación, Ejecución y el tablero no cambian**: siguen leyendo Presupuestos.

| Clave | Qué es |
| --- | --- |
| `captaciones_arriendo`, `captaciones_venta` | Captaciones **nuevas**. Las recaptaciones no suman |
| `tareas_arriendo` | Tareas asignadas en arriendo |
| `negocios_arriendo`, `valor_arriendo` | Negocios de arriendo, en cantidad y en pesos |

### Metas de 2027 que salen sin meta (revisado el 23-dic-2026)

No es un error de lectura: esas filas no están cargadas en Presupuestos. Se leyó `presupuestos/list` de 2026 y 2027.

| Meta | Área y tipo en Presupuestos | 2026 | 2027 |
| --- | --- | --- | --- |
| `captaciones_arriendo` | Arrendamientos · Captaciones | 860 | 1.000 |
| `captaciones_venta` | Ventas · Captaciones | 120 | sin filas |
| `tareas_arriendo` | Arrendamientos · Tareas asignadas en colocacion | 1.865 | sin filas |

Las 3.091 tareas de la planeación están escritas en Gestión Financiera (`plan_mercadeo.php`), no en Presupuestos. Hablan de lo mismo, tareas de arrendatarios de la empresa, pero no se copiaron: gerencia debe cargarlas por persona y mes, y después aprobarlas.

## Portales de cada inmueble

`promocion.portales` de `reportes/oferta/cobertura` ya no va en `null`: ver [promocion-propietarios.md](promocion-propietarios.md).

## Lo que sigue pendiente

- El valor del contrato de Ciencuadras y los contratos anteriores de Finca Raíz y Proppit: sin ellos el costo por entrega de 2026 sale en blanco.
- Visitas y contactos: ningún portal los entrega por API; se cargan a mano en el panel de portales.
- Aporte base de Mercadeo, publicaciones aseguradas y tasa objetivo: dependen de definir qué es una oportunidad calificada y de registrar qué trajo Mercadeo.
