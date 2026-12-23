# Promoción de propietarios: qué entrega la API

Respuesta a «Promoción y fidelización de propietarios · Integración con Dashboard Comercial». API 1.22.0, 22-dic-2026.

Ruta: `GET reportes/oferta/cobertura` con `incluir_inmuebles=1`.

## Disponible

| Campo de `inmuebles[]` | Qué es |
| --- | --- |
| `ref` | Referencia estable y única. Un código con dos fichas sale una sola vez |
| `modalidad`, `estado_actual`, `situacion_al_corte`, `intervalos[]` | Ya existían; `intervalos[].motivo_fin` es la causa de cierre |
| `fecha_validacion`, `origen_validacion` | Última actualización registrada en el panel, con cualquier motivo, o, sin ella, la publicación. `ficha_actualizada` es la última edición de la ficha |
| `promocion.codigo` | Código comercial. Solo con token de servidor (rol gerencia) o sesión de administrador |
| `promocion.vence_revision` | Fecha local (AAAA-MM-DD) en que el panel lo da por vencido |
| `promocion.estado` | `al_dia`, `alerta`, `vencido` o `no_publico` |
| `promocion.cotizable`, `promocion.motivo_bloqueo` | Si el panel deja cotizarlo hoy y, si no, por qué: `actualizacion_vencida` o `no_publico` |
| `banos`, `parqueaderos`, `amoblado`, `destinacion` | De la ficha de hoy; `null` = sin dato |

`actualizacion` (en la raíz) trae los públicos por estado y modalidad para conciliar con Inmuebles › Actualizaciones del
panel: `publicos` cuenta códigos y `fichas_del_panel`, las fichas como las cuenta el panel. Si no coinciden,
`codigos_con_varias_fichas` dice cuáles son.

## Reglas

- Los plazos son los de Configuración › Inmuebles › Actualizaciones del panel comercial. Si allá cambian, aquí también.
- Cualquier actualización registrada en el panel renueva el plazo, **también la de fotos** (decisión de la inmobiliaria,
  22-dic-2026).
- Un vencido sigue publicado y sale en la respuesta. Solo deja de ser cotizable.
- El estado y el vencimiento son del momento de la extracción, no del corte. Con un corte pasado, use los intervalos.
- El Dashboard decide sobre cotizaciones y cambios de estado; esta ruta es de solo lectura.

## Qué pasó con el inmueble en su ciclo

También en `inmuebles[].promocion`. `null` es «no se puede comprobar»; nunca se cambia por cero.

| Campo | Qué cuenta | Cuándo es `null` |
| --- | --- | --- |
| `desde`, `hasta` | Del inicio del ciclo o de la ventana (`desde` de la consulta), el mayor, al corte o al cierre del ciclo | Nunca |
| `leads`, `toques`, `cotizaciones`, `visitas`, `llamadas`, `casos` | Las cifras del informe al propietario, desde la 1.25.0 | Lo dice `calidad`: ver [informe-propietario.md](informe-propietario.md) |
| `estudios`, `estudios_fechas[]` | Estudios con ese inmueble | Si hubo un estudio sin inmueble en una tarea que lo consultó o lo cotizó |
| `ofertas`, `ofertas_fechas[]` | Ofertas de compra | Si no hay ninguna: el registro está en prueba |
| `retoques` | Retoques del aviso en fachada | Nunca |
| `cierres_arriendo` | Contratos firmados en el ciclo, sin desistidos ni anulados | Nunca |
| `cierres_venta` | Ventas registradas | Si ya no está público y no hay venta registrada |

Con `estudios_fechas` y `ofertas_fechas` se puede aplicar cualquier umbral de días.

`portales` (1.24.0): nombres de los portales donde la lectura diaria del panel de portales vio el inmueble durante el ciclo, una vez cada uno. `null` = en ninguno se pudo comprobar, porque Finca Raíz no siempre entrega todo su listado. `portales_detalle` trae `alta`, `visto_desde` y `baja`; `alta` en `null` = ya estaba en la primera lectura (21-dic-2026) y no se sabe cuándo se publicó. Antes de esa fecha no hay evidencia.

## Contacto con el propietario

El panel comercial le escribe al propietario por correo y WhatsApp antes de que venza la actualización (`docs/avisos-a-propietarios.md` del panel). **En prueba desde el 22-dic-2026**: mientras tanto no hay avisos reales y el campo sale `null`.

`promocion.aviso_al_propietario` es el último: `enviado`, `canales[]`, `vencia`, `respondido`, `respuesta` (`igual`, `cambios`, `precio`, `arrendado`, `suspender`, `retirar`, `llamar`), `respondio` (`propietario` o `equipo`, si lo registró el consultor/a), `cierre` (`renovado`, `retirado`) y `cerrado`. Sin nombres, teléfonos ni lo que escribió.

- Uno por propietario, inmueble y vencimiento; los de prueba no salen.
- Responder no es renovar: `cierre = renovado` solo cuando el inmueble se actualizó en el panel.
- Desde la 1.30.0, `promocion.informe_aprobacion` dice si Mercadeo aprobó el último informe (`estado`: `pendiente`, `aprobado`, `devuelto`, `enviado`, `anulado`; `version`, `preparado`, `decidido`, `enviado`, `vencia`) y `promocion.informe_revision`, cuándo hay que volver a mirar el inmueble (`estado`: `pendiente`, `hecha`, `cancelada`, `sustituida`; `informe_enviado`, `vence`, `resultado`: `bien`, `anuncio`, `visibilidad`, `precio`, `otro`; `motivo`, `cerrada`). `null` = todavía no hay.
- La revisión cuenta desde que el mensaje salió de verdad: preparar, aprobar o descargar el PDF no la crean.
- Como el panel ya le escribe, la bandeja de Gestión Financiera debe revisar este campo antes de sugerir otro contacto.

## `reportes/oferta/promocion`

Renovaciones y retiros por mes de vencimiento y por consultor/a, para medir la retención. Desde 2024: antes no hay historial de actualizaciones.

- Cada publicación o actualización empieza un plazo. Cuenta en el mes en que se cumple, una vez por inmueble y mes, y solo si ya se cumplió.
- `a_tiempo`, `tarde`, `sin_renovar` (sigue público y vencido), `arrendado_o_vendido` y `retirado` (desistido, ocupado o vetado) suman `vencimientos`.
- Se usan los plazos de hoy para todo el período y el consultor/a que tiene hoy el inmueble.
- `avisos` va por fecha de envío. `avisos.calificaciones` cuenta las notas de 1 a 5 que dieron los propietarios a la gestión, una por mensaje.
- `aprobaciones` va por el mes en que se preparó el informe y `revisiones`, por el mes en que toca. `atrasadas` son las pendientes cuyo día ya pasó.
