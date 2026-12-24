# Mapa oficial y valor contratado por m²

Respuesta a «SKC 2.4A · Geometría» (2.4A.1) y «SKC 2.4B · Valor contratado por m²» (2.4B.1). API 1.28.0, 23-dic-2026.

## 2.4A.1 · Del código del polígono al mapa: disponible

Ruta: `GET barrios/poligonos` (`geometria=0` para recibir solo la correspondencia; `id` para uno o varios).

| Pedido | Dónde |
| --- | --- |
| GeoJSON en WGS84, longitud y latitud | `features[].geometry` (Polygon o MultiPolygon), `sistema` |
| Identificador del polígono y municipio | `id_poligono`, `municipio` (DANE 13001) |
| Vigencia, fuente y versión | `fuente` (MIDAS, territorios 2025), `version` |
| Correspondencia con el directorio | `barrio_ids[]` y `correspondencias[]`: `nombre`, `equivalente` o `aproximada` |
| Sin geometría, fuera de jurisdicción o ambiguas | `sin_poligono[]` (con su motivo) y `aproximados[]` |

- Son los mismos 205 territorios del Mapa de cobertura del panel comercial. `barrios_poligonos.geojson` es una copia: si el
  panel lo regenera, se copia aquí y se sube `VERSION_MAPA`. `tests/BarriosMapaTest.php` lo compara.
- `aproximada`: un sector, o un barrio que MIDAS parte en varios (Olaya). No sirve para conteos exactos por polígono.
- No se inventan puntos. Turbaco, Arjona y los demás municipios no tienen capa.
- No trae clientes ni direcciones.

## 2.2.2 · Mapa de demanda: disponible desde la 1.35.0

Ruta: `GET reportes/demanda/territorio` (token o sesión). Búsquedas únicas por territorio, con la regla de `MarketDemandProfile`:
declarado por el cliente, si no notas y si no anuncio.

- `base`: `busquedas` = `zona_unica` + `con_alternativas` + `sin_zona`, y `zona_unica` = `ubicadas` + `pendientes`.
- `antes_de_homologar`: las mismas zonas contadas por nombre, para comparar con cortes anteriores. Baja `con_alternativas` cuando dos nombres son el mismo barrio.
- `ubicadas_por`: cuántas por nombre exacto, por equivalencia, aproximadas y observadas por las coordenadas del anuncio.
- `bandas` con los códigos de `geoRange`, calculadas con enteros. `pendientes[]` con estado, motivo, fuentes y municipio.
- En el detalle, `incluir_ubicacion=1` da lo mismo por búsqueda (`filas[].ubicacion`), con el texto original, `barrio_ids` e `id_poligono`.
- `barrios/poligonos` agrega la correspondencia `aprobada`: lo que el equipo decidió en el panel. Si el nombre no está en el directorio, `id` es `null`.
- El visor está en el panel comercial, `public/assets/mapa-demanda/` (`LEEME.md`). Cruzar por `id_poligono`, no por nombre.

**Comprobado con los datos reales el 24-dic-2026, enero de 2026.** Arriendo: 161 búsquedas = 122 con una zona + 30 con alternativas + 9 sin zona, igual que el corte
de gerencia. Con las equivalencias quedan 123 + 29 + 9 (una de las alternativas eran dos nombres del mismo barrio) y 113 en el mapa: 99 por
nombre, 11 por equivalencia y 3 por las coordenadas del anuncio. Pendientes 10: Pradera 5, Turbaco 2, Contadora, Villa Grande y Zona norte.
Venta: 20 búsquedas y 11 con una zona. La primera versión daba 12 porque leía llamadas de más de 30 días antes de la tarea; `caracterizacion` y
`territorio` ya usan la misma llamada de origen que el detalle.

`extraerBarrios` ya no recalcula la clave de cada barrio en cada texto: da lo mismo y tarda unas siete veces menos. Con eso
`reportes/demanda/caracterizacion` y `territorio` responden más rápido.

## 2.4B.1 · Resultado económico al cierre: disponible

Ruta: `GET reportes/negocios/cerrados` (token o sesión). `ejemplos=1` da un negocio anónimo por línea.

| Dato | De dónde sale |
| --- | --- |
| Negocio | Contrato con fecha de entrega, sin los desistidos; o venta registrada |
| Canon y administración | Hoja de cierre. Si no está, el mandato. El contrato se reescribe con cada incremento anual: solo se usa antes del primer año |
| Área (`area_construida`) | Mandato firmado. En venta, la ficha en la fecha de la venta |
| Barrio, tipo, destinación | El contrato |
| Estrato | El mandato y, si no, el contrato |
| Amoblado | La ficha en la fecha del cierre |
| Búsqueda | La tarea del cliente y su primera tarea si hubo traslado |

- **Lo que no se sabe al cierre es `null`.** El valor de hoy va aparte (`area_ficha_hoy`, `amoblado_ficha_hoy`) y no entra en `valor_m2`.
- **Lo de la ficha se sabe desde el 21-dic-2026**, cuando el panel empezó a guardar los cambios de cada inmueble. Antes, `amoblado` y el
  área de las ventas son `null`.
- $2.400.000 sin administración y 80 m² son $30.000 por m², una sola vez.
- Las medianas traen `observaciones`; con menos de 5, `muestra_suficiente` es `false`.
- `cobertura` dice, por mes, cuántos negocios tienen cada dato y de dónde salió el área.

**Medido con la base del 9-dic-2026:** 2026, 154 de 154 contratos con canon y área (mediana $20.311 por m²); 2025, 121 de 123. Antes
de 2025 el mandato no siempre estaba ligado al contrato. Hay una sola venta registrada, sin área comprobable.

Pantalla: Reportes › Promoción › Valor contratado por m².

## Pendiente

2.4A.2 (interés sin anuncio) y 2.4B.2 (del formulario al negocio) esperan que gerencia decida si se mide la campaña de origen.

Código: `BarriosMapa.php`, `NegociosCerrados.php`. Pruebas: `tests/BarriosMapaTest.php`, `tests/NegociosCerradosTest.php`.
