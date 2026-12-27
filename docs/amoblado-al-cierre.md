# Amoblado al cierre (API 1.48.0)

`reportes/negocios/cerrados` dice si cada arriendo se entregó amoblado (documento 318, §2).

- **De dónde sale**: del inventario de entrega del mismo contrato (`jet_cct_inventario.categoria_inventario`, por `id_inventario` y comprobando `id_contrato`). Nunca de la ficha de hoy, el precio ni las fotos.
- **Valores**: `true`, `false`, `"parcial"` o `null`. `false` es «sin amoblar»; `null` es «no se sabe». Antes salía `Si`/`No`.
- **Por confirmar**: `sin_inventario_de_entrega`, `inventario_de_otro_contrato`, `inventario_sin_categoria`, `inventario_contradictorio` (dice amoblado y no lista muebles, o al revés) y `venta_sin_comprobar`.
- **Evidencia**: `amoblamiento_evidencia` es el número del inventario. El documento no sale.
- **Cobertura**: `amoblamiento {amoblado, sin_amoblar, parcial, sin_confirmar}` en el total, por mes y por barrio. Cada negocio va en un solo grupo.
- **Negocios nuevos**: no hay que llenar nada más; el inventario ya pide la categoría. No tiene opción de amoblado en parte: por eso hoy no sale ningún «parcial».

## Conciliación con el corte de gerencia (copia del 9 de diciembre)

Apartamentos de estrato 5, enero a noviembre:

| | 2025 | 2026 |
|---|---|---|
| Crespo | 5 | 3 |
| Manga | 8 | 4 |
| Resto | 5 | 2 |
| **Total** | **18** | **9** |

Todos se entregaron sin amoblar, menos uno por confirmar: contrato 454 (Manga, 2025), cuyo inventario 300 dice «Amoblado» y no lista muebles. Los cinco casos testigo enlazan por su mandato: 467, 607, 589, 574 y 529.

En total: 2025, 7 amoblados, 106 sin amoblar y 2 por confirmar; 2026, 13, 139 y 1.
