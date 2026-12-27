# Historia antes del retiro (API 1.50.0)

Respuesta al documento 322B (fases 39 y 40). `GET reportes/ventas/historia`, solo gerencia. No crea registros: junta lo que ya se guarda.

`?year=2026&month_to=11` trae un caso por inmueble vendido por otros. `clase=pendiente` trae los que faltan por confirmar. `incluir_eventos=1` agrega cada gestión.

## Lo que ya existía y se reutiliza

| Dato | De dónde sale | Fiable desde |
|---|---|---|
| Casos | `ventas_por_conciliar` de `reportes/negocios/cerrados` | abril de 2024 (retiros) |
| Publicación y ciclo | `reportes/captaciones/eventos` | septiembre de 2022 |
| Interesados | Tareas y llamadas | 24 de junio de 2022 |
| Cotizaciones | Cotizaciones de la tarea | 2 de enero de 2024 |
| Visitas | Reporte de la visita y calendario | 2 de agosto de 2022 |
| Contactos con respuesta | Gestiones registradas en la tarea | diciembre de 2026 |
| Portales | Lectura diaria | 21 de diciembre de 2026 |
| Cambios de precio | Historial del panel | 21 de diciembre de 2026 |
| Avisos en fachada y destacados | Historial del inmueble | 2022 y junio de 2024 |

## Se puede recuperar y no se puede

- **Se recupera**: la publicación completa aunque empezara años antes, interesados, cotizaciones, visitas, avisos, destacados y cuántas veces se actualizó.
- **Solo desde ahora**: en qué portal se vio, contactos con respuesta, prueba de que la cotización salió y cambios de precio.
- **No se guarda**: impresiones, vistas y contactos por anuncio en cada portal; de quién era el inmueble antes del primer traslado; el precio en que lo vendió otro.

## Reglas

- `ciclo` va desde que empezó la publicación que terminó; `anual`, desde el 1 de enero del año del retiro.
- Un cero es cero solo si ya se guardaba desde antes. Si no, `parcial` con lo observado, o `sin_registro`.
- `id_empleado` de `ventas_por_conciliar` es **quien lo tenía al retirarlo**. Un traslado dice a quién pasó, no de quién. No se completa con quien lo tiene hoy.
- Los números de personas que ya no están se conservan. El 2854 no existe en Funcionarios: sale con `vigente_hoy: null`. «Asesor de arriendo retirado 2» es el 4.
- Una cotización con varios inmuebles es un envío. `relacion: alternativa` = ese cliente pidió otro inmueble.
- Saber quién vendió no dice por qué no lo vendimos: `causa` queda `sin_determinar`.

## Conciliación (copia del 9 de diciembre de 2026, solo venta, vendidos por otros)

| Año | Sin actividad desde enero | Cotizados sin visita | Del documento |
|---|---|---|---|
| 2024 | 51 | 13 | 50 y 13 |
| 2025 | 35 | 53 | 35 y 50 |
| 2026, a noviembre | 58 | 26 | 54 y 21 |

Son 144 y 92; el documento tiene 139 y 84. La copia es 18 días anterior y no trae la lista de `ref` que usó Gestión Financiera: con ella se explica la diferencia caso por caso.

Al mirar la publicación completa:

| Desde enero | Sin actividad | Solo interés | Cotizado sin visita | Con visita |
|---|---|---|---|---|
| Sin actividad (144) | 75 | 14 | 51 | 4 |
| Cotizado sin visita (92) | 0 | 1 | 87 | 4 |

| Caso | Resultado |
|---|---|
| 22620 Bosque | Pasa de cero a 4 interesados, 16 cotizaciones y 5 visitas. Exacto. De las 16, 10 eran alternativas para clientes de otro inmueble |
| 48263 Cielo Mar | 4 cotizaciones y 3 visitas. Exacto |
| 43867 Manga | 20 cotizaciones sin visita, y 2 más sin prueba de que salieran |
| 46515 Manga | 12 cotizaciones y ningún interesado directo: 10 fueron alternativas y 2 a clientes que no pidieron un inmueble. En el documento son 13 |
| 84316 | Conserva el 2854 |

Con más de 180 días publicados: 62 de los 75 sin actividad y 123 de los 149 cotizados sin visita (con los que en enero solo tenían interés). No prueba una falta del consultor/a.
