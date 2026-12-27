# Calidad de la captación (API 1.47.0)

`GET reportes/captaciones/calidad` y `al_evento.calidad_inicial` de `reportes/captaciones/eventos`. Lo calcula `CaptacionCalidad.php`.

- **Indicador**: 100 × aprobadas ÷ captaciones nuevas válidas del mes de captación. Aprobada = cinco criterios evaluados y 85 puntos o más. Un pendiente sigue en la base.
- **Válida**: captación nueva y publicada. Las recaptaciones, los códigos anulados y las que no se han publicado salen en `excluidas`, con su causa.
- **Mixta**: cuenta en cada línea y una sola vez en `conjunto`, donde necesita las dos aprobadas.
- **Sin registro**: si el panel no guardó cómo entró alguna, el mes sale con `cumplimiento: null` y `motivo_sin_resultado`. No se reconstruye con la ficha de hoy.
- **Validaciones**: primer intento correcto, qué dato falla más, reincidencia, horas hasta publicar y qué se corrigió. `null` si se publicó sin esas validaciones.
- Las metas (85 % arriendo, 80 % venta) las guarda Gestión Financiera. El texto y el archivo de la evidencia no salen, solo su número.

Lee del panel `wp_scm_captation_entries`, `wp_scm_captation_quality`, `wp_scm_property_checks`, `wp_scm_property_price_reviews`, `wp_scm_price_exceptions` y `wp_scm_property_changes`. Los criterios están en `captacion_calidad.json`, copia igual de `resources/captaciones/calidad.json` del panel.
