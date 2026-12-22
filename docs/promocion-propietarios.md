# Promoción de propietarios: qué entrega la API

Respuesta a «Promoción y fidelización de propietarios · Integración con Dashboard Comercial». API 1.18.0, 22-dic-2026.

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

## Pendiente (no se devuelve; nunca como cero)

`promocion.desde`, `hasta`, `portales`, `leads`, `toques`, `cotizaciones`, `visitas`, `estudios`, `ofertas`, `retoques`,
`cierres_arriendo` y `cierres_venta`. Las visitas no guardan el inmueble y las ofertas de compra no se registran todavía.
