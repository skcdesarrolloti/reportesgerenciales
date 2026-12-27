# Lotes y datos por tipo (SKC 3.1.9.5) · API 1.46.0

`reportes/oferta/cobertura?incluir_inmuebles=1` agrega a cada inmueble los campos que pidió Gestión Financiera. No quita ni cambia `area_m2` ni `area_privada_m2`. Todo es de hoy, no del corte.

| Campo | Qué es |
|---|---|
| `area_terreno_ofrecida_m2` | La porción que corresponde al precio, o null. |
| `terreno_validado` | true solo si alguien autorizado la comprobó con su documento y desde entonces no cambiaron el precio ni el área. |
| `area_terreno_total_m2` | La del predio, o null si nadie la ha declarado. |
| `alcance_oferta` | total, fraccion, conjunto o por_confirmar. |
| `base_precio` | total_ofrecido, por_m2 (ya es unitario: no dividir otra vez) o por_confirmar. |
| `fuente_terreno`, `fecha_validacion_terreno` | escritura, certificado_tradicion, catastro o plano, y la fecha. Solo si está validado. |
| `terreno` | null si no es lote, casa lote ni finca. Trae `estado`, `superficie_ficha_m2` (pista: nunca valida), `conjunto_de` y `por_operacion`. |
| `piso`, `frente_m`, `altura_m` | Número o null. |
| `ascensor`, `acceso_carga`, `administracion_incluida` | true, false o null. null no es «no». |
| `no_aplica` | Campo y motivo, cuando no aplica de forma excepcional. |

- **Arriendo y venta con porciones distintas:** la medida común sale null y sin validar; use `terreno.por_operacion`.
- **Conjunto:** el total va solo en el lote que lleva el precio. Los demás dicen `en_conjunto` y traen `conjunto_de`. Los vinculados van como `ref`, sin código.
- **Versión:** `por_operacion.*.version` cambia con cada corrección. `corte.id` también cambia.
- **Control:** `terrenos` cuenta los lotes disponibles al corte, por línea y estado. Un mixto está en las dos líneas y una vez en el total.

Sin documentos, nombres, direcciones ni la nota. Lo guarda el panel comercial (`wp_scm_property_land`, `wp_scm_property_type_data`): `DatosPorTipo.php`. La regla está en `TerrenoOfrecido.php`, copia de `LandState`, y las dos cumplen `terreno_casos.json`.
