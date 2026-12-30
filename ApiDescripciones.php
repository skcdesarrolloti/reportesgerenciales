<?php
// ApiDescripciones.php - Textos de la documentación de la API (los usa ApiCatalogo.php).
// Rutas, métodos y parámetros se leen solos del código; aquí solo va lo que el código no dice.
return [
  // ===== Documentación de la API =====
  'api/version' => [
    'descripcion' => 'Versión registrada del contrato de la API, huella actual de las rutas y si hay cambios sin registrar.',
    'respuesta' => 'success, nombre, version, huella, huella_registrada, al_dia, registrada_el, total_rutas, sin_registrar',
  ],
  'api/catalogo' => [
    'descripcion' => 'Catálogo completo de la API en JSON: cada ruta con grupo, métodos, si escribe datos, parámetros (leídos del código), descripción y quién la consume.',
    'parametros' => ['accesos' => '1 para incluir quién llamó en los últimos 7 días (conteos por sistema y rutas sin token; sin IP)'],
    'respuesta' => 'success, nombre, estado, convenciones, consumidores, cartera, historial, rutas[] (ruta, grupo, metodos, escribe, descripcion, parametros[], fijos, respuesta, manejador, usada_por)',
  ],
  'api/docs' => [
    'descripcion' => 'Página HTML legible con la documentación de la API (la misma información de api/catalogo).',
    'respuesta' => 'HTML (no JSON)',
  ],

  // ===== Informe financiero =====
  'reportes/financiero' => [
    'descripcion' => 'Créditos colocados a propietarios e ingresos por intereses (cuenta 42100502) e incumplimiento de contratos (cuenta 42100501), mes a mes, del año pedido y del anterior. Lee las cifras de cartera (finanzas_otros_indicadores_mensual área 3 y cuentas_proyeccion_mensual área 1): primero por la API de cartera (financiero/resumen, si CARTERA_API_CLAVE está configurada) y, si no, en su base de datos; si no conecta responde 503.',
    'parametros' => ['year' => 'Año del informe (por defecto el actual; también trae year-1). Entre 2000 y el año siguiente al actual.'],
    'respuesta' => 'success=true, error=false, year, previous_year, credits{label, source, area_id, updated_at, monthly[] (year, month, budget_count, placed_count, budget_value, placed_value)}, income{label, account_code, account_label, catalog_label, source, area_id, updated_at, monthly[] (year, month, budget, income)}, breach_income{mismo formato que income}, connection_source (cartera_api o la conexión usada), aviso_cartera_api (si la API falló)',
  ],

  // ===== Áreas =====
  'areas/list' => [
    'descripcion' => 'Lista las áreas de presupuesto (tabla jet_cct_areas_presupuesto), sin repetidos y ordenadas por nombre.',
    'respuesta' => 'success, areas[] (_ID, nombre_area, descripcion, _origen y demás columnas de la tabla)',
  ],
  'areas/create' => [
    'descripcion' => 'Crea un área de presupuesto. No valida duplicados (para eso está presupuestos/catalogo/area-guardar).',
    'parametros' => ['nombre_area' => 'Nombre del área (obligatorio)'],
    'respuesta' => 'success, message, _ID (HTTP 201)',
  ],
  'areas/update' => [
    'descripcion' => 'Actualiza nombre o descripción de un área. No propaga el cambio de nombre a los presupuestos que la usan (presupuestos/catalogo/area-guardar sí lo hace).',
    'parametros' => ['_ID' => '_ID del área (también se acepta id)'],
    'respuesta' => 'success, message',
  ],
  'areas/delete' => [
    'descripcion' => 'Elimina un área por _ID sin comprobar si tiene tipos o presupuestos (presupuestos/catalogo/area-eliminar sí lo comprueba).',
    'parametros' => ['_ID' => '_ID del área (también se acepta id)'],
    'respuesta' => 'success, message',
  ],

  // ===== Contexto macroeconómico =====
  'macro/schema/status' => [
    'descripcion' => 'Mantenimiento: indica si existen las tablas de indicadores y valores macroeconómicos y si hace falta crearlas.',
    'parametros' => ['area_id' => 'Área económica a usar (si no, se busca por area_nombre)', 'area_nombre' => 'Nombre del área económica (por defecto «Gestion Economica»)'],
    'respuesta' => 'success, schema{indicadores_table, valores_table, has_indicadores_table, has_valores_table, needs_setup}, area{id, nombre}, indicadores_count',
  ],
  'macro/schema/setup' => [
    'descripcion' => 'Mantenimiento: crea las tablas del contexto macroeconómico y carga la semilla de indicadores.',
    'parametros' => ['area_id' => 'Área económica a usar', 'area_nombre' => 'Nombre del área económica (por defecto «Gestion Economica»)'],
    'respuesta' => 'success, message, area_id, seed',
  ],
  'macro/indicadores/list' => [
    'descripcion' => 'Lista los indicadores macroeconómicos (IPC, tasas, etc.) del área económica, con su configuración y textos académicos.',
    'parametros' => ['include_inactive' => '1 para incluir los inactivos', 'area_id' => 'Área económica', 'area_nombre' => 'Nombre del área económica'],
    'respuesta' => 'success, area_id, indicadores[] (needs_setup=true si faltan las tablas)',
  ],
  'macro/indicadores/seed' => [
    'descripcion' => 'Mantenimiento: carga o completa la semilla de indicadores macroeconómicos (la misma del módulo de cartera).',
    'parametros' => ['area_id' => 'Área económica', 'area_nombre' => 'Nombre del área económica'],
    'respuesta' => 'success, area_id, seed',
  ],
  'macro/indicadores/update' => [
    'descripcion' => 'Actualiza los textos académicos y de alerta de un indicador macroeconómico.',
    'parametros' => ['indicador_id' => 'Id del indicador (también indicator_id)'],
    'respuesta' => 'success, message, indicador',
  ],
  'macro/valores/list' => [
    'descripcion' => 'Valores históricos de un indicador macroeconómico, con textos ejecutivos, contenido académico y estadísticas.',
    'parametros' => ['indicador_id' => 'Id del indicador (obligatorio)', 'limit' => 'Máximo de periodos (por defecto 120)'],
    'respuesta' => 'success, valores[], indicador, exec_texts, academic, stats',
  ],
  'macro/valores/upsert' => [
    'descripcion' => 'Crea o reemplaza el valor de un indicador macroeconómico en un periodo (mes o trimestre).',
    'parametros' => ['indicador_id' => 'Id del indicador', 'periodo_anio' => 'Año del periodo', 'periodo_mes' => 'Mes 1-12 (indicadores mensuales)', 'periodo_trimestre' => 'Trimestre 1-4 (indicadores trimestrales)', 'valor' => 'Valor numérico', 'fuente_url' => 'Enlace a la fuente'],
    'respuesta' => 'success, message, payload{indicador_id, periodo_anio, periodo_mes, periodo_trimestre, periodo_orden, valor}',
  ],
  'macro/sync/indicator' => [
    'descripcion' => 'Descarga de su fuente externa y guarda los valores de un indicador macroeconómico.',
    'parametros' => ['indicator_id' => 'Id del indicador', 'codigo' => 'Código del indicador (alternativa al id)'],
    'respuesta' => 'success, area_id, indicator_id, codigo, nombre, status, detail, sync',
  ],
  'macro/sync/all' => [
    'descripcion' => 'Descarga de sus fuentes externas y guarda los valores de todos los indicadores macroeconómicos activos.',
    'respuesta' => 'success, area_id, summary{total, ok, warning, error}, results[]',
  ],
  'macro/migrate/from-cartera' => [
    'descripcion' => 'Mantenimiento: copia indicadores y valores macroeconómicos desde la base de datos antigua de cartera. Acepta credenciales de base de datos por parámetro.',
    'parametros' => ['source_area_id' => 'Área de origen en cartera', 'source_area_nombre' => 'Nombre del área de origen (por defecto «Gestion Economica»)', 'legacy_db_host' => 'Host de la BD de cartera (si no, se usan las de entorno o config)', 'legacy_db_user' => 'Usuario de la BD de cartera', 'legacy_db_pass' => 'Clave de la BD de cartera', 'legacy_db_name' => 'Nombre de la BD de cartera', 'legacy_db_port' => 'Puerto (por defecto 3306)'],
    'respuesta' => 'success, message, payload',
  ],

  // ===== Tipos =====
  'tipos/list' => [
    'descripcion' => 'Lista los tipos de indicador (tipos de presupuesto) de todas las áreas, sin repetidos (mismo nombre y área).',
    'respuesta' => 'success, tipos[] (_ID, nombre_tipo, descripcion, area: nombre del área, y demás columnas de jet_cct_tipos_presupuesto)',
  ],
  'tipos/area' => [
    'descripcion' => 'Lista los tipos de indicador de un área.',
    'parametros' => ['area' => 'Nombre exacto del área (obligatorio)'],
    'respuesta' => 'success, tipos[]',
  ],
  'tipos/create' => [
    'descripcion' => 'Crea un tipo de indicador. No valida duplicados (presupuestos/catalogo/tipo-guardar sí).',
    'parametros' => ['nombre_tipo' => 'Nombre del tipo (obligatorio)', 'area' => 'Nombre del área a la que pertenece'],
    'respuesta' => 'success, message, _ID (HTTP 201)',
  ],
  'tipos/update' => [
    'descripcion' => 'Actualiza nombre, descripción o área de un tipo. No propaga el cambio a los presupuestos (presupuestos/catalogo/tipo-guardar sí).',
    'parametros' => ['_ID' => '_ID del tipo (también id)'],
    'respuesta' => 'success, message',
  ],
  'tipos/delete' => [
    'descripcion' => 'Elimina un tipo por _ID sin comprobar si tiene presupuestos (presupuestos/catalogo/tipo-eliminar sí lo comprueba).',
    'parametros' => ['_ID' => '_ID del tipo (también id)'],
    'respuesta' => 'success, message',
  ],

  // ===== Presupuestos (metas) =====
  'presupuestos/id' => [
    'descripcion' => 'Un presupuesto anual (funcionario + año + área + tipo + cantidad/valor) armado a partir de una de sus filas mensuales, con los 12 meses.',
    'parametros' => ['_ID' => '_ID de cualquiera de las 12 filas mensuales del presupuesto'],
    'respuesta' => 'success, presupuesto{_ID, id_empleado, id_sucursal, nombre_funcionario, year, id_area, id_tipo, area, tipo_presupuesto, tipo_valor, currency, mes_1 … mes_12}',
  ],
  'presupuestos/list' => [
    'descripcion' => 'Lista las metas (presupuestos) mensuales por funcionario, área e indicador: una fila por mes. Todos los filtros son opcionales; sin filtros devuelve toda la tabla.',
    'parametros' => [
      'year' => 'Año de las metas',
      'id_empleado' => 'id_empleado del funcionario (numérico)',
      'id_sucursal' => 'Sucursal',
      'id_area' => 'Id del área (tiene prioridad sobre area)',
      'area' => 'Nombre del área (se resuelve a id_area si existe; también compara el nombre guardado)',
      'id_tipo' => 'Id del tipo de indicador (tiene prioridad sobre tipo_presupuesto)',
      'tipo_presupuesto' => 'Nombre del tipo de indicador',
      'tipo_valor' => 'cantidad o valor',
      'debug_sql' => '1 para añadir _debug con la consulta SQL',
    ],
    'respuesta' => 'success, presupuestos[] (_ID, id_empleado, id_sucursal, nombre_funcionario, year, month 1-12, id_area, id_tipo, area, tipo_presupuesto, tipo_valor, cantidad, amount, currency, value: cantidad o amount según tipo_valor), ordenadas por área, tipo y mes',
  ],
  'presupuestos/resumen-general' => [
    'descripcion' => 'Totales de metas de un año por área, por tipo, por funcionario y por mes. Suma en un mismo total metas en cantidad y en pesos.',
    'parametros' => ['year' => 'Año (por defecto el actual)', 'debug_sql' => '1 para añadir _debug'],
    'respuesta' => 'success, year, totales_area{area: total}, totales_tipo{tipo: total}, totales_funcionario{"id||nombre": total}, totales_mensuales{1..12}, total_global',
  ],
  'presupuestos/create' => [
    'descripcion' => 'Crea (o reemplaza si ya existe) la meta anual de un funcionario para un área e indicador: borra las 12 filas existentes del mismo funcionario + año + área + tipo + cantidad/valor e inserta 12 nuevas. Recalcula el resumen anual. Cuerpo JSON o formulario.',
    'parametros' => [
      'id_empleado' => 'id_empleado del funcionario (obligatorio)',
      'year' => 'Año de la meta (por defecto el actual)',
      'id_area' => 'Id del área (o area con el nombre). Se exige área',
      'area' => 'Nombre del área (si no se envía id_area)',
      'id_tipo' => 'Id del tipo de indicador (o tipo_presupuesto con el nombre). Se exige tipo',
      'tipo_presupuesto' => 'Nombre del tipo de indicador (si no se envía id_tipo)',
      'tipo_valor' => 'cantidad (por defecto) o valor: dice si mes_N va a la columna cantidad o amount',
      'mes_1' => 'Meta de enero; igual mes_2 … mes_12 (vacío = 0)',
      'id_sucursal' => 'Sucursal del funcionario',
      'nombre_funcionario' => 'Nombre que se guarda con la meta',
      'currency' => 'Moneda (por defecto COP)',
    ],
    'respuesta' => 'success, insertados (12), reemplazado (true si ya existía y se sustituyó), resumen_actualizado',
  ],
  'presupuestos/update' => [
    'descripcion' => 'Cambia los datos base (funcionario, sucursal, año, área, tipo, moneda) de las 12 filas de un presupuesto. No cambia los valores mensuales.',
    'parametros' => ['_ID' => '_ID de una de las filas del presupuesto (obligatorio)'],
    'respuesta' => 'success, message, affected_rows, resumen_actualizado',
  ],
  'presupuestos/update-month' => [
    'descripcion' => 'Cambia el valor de un mes de un presupuesto (columna cantidad o amount según su tipo_valor) y recalcula el resumen anual.',
    'parametros' => ['_ID' => '_ID de una fila del presupuesto', 'value' => 'Nuevo valor', 'month' => 'Mes 1-12 a cambiar (por defecto el de la fila _ID)'],
    'respuesta' => 'success, message, col, month, value, year, resumen_actualizado',
  ],
  'presupuestos/update-multiple-months' => [
    'descripcion' => 'Cambia varios meses de varios presupuestos en una sola petición y recalcula el resumen anual.',
    'parametros' => ['_IDs' => 'Texto JSON con la lista de _ID, p. ej. [12,15]', 'meses' => 'Texto JSON {mes: valor}, p. ej. {"1":10,"2":12}'],
    'respuesta' => 'success, message, actualizado, errores[], resumen_actualizado',
  ],
  'presupuestos/vincular' => [
    'descripcion' => 'Pasa los presupuestos de un id de asesor no registrado (origen) a un funcionario del catálogo (destino). No mezcla: si el destino ya tiene el mismo presupuesto responde 409 y no cambia nada.',
    'parametros' => ['id_origen' => 'id_empleado sin registrar en funcionarios', 'id_destino' => 'id_empleado de un funcionario del catálogo', 'year' => 'Solo ese año (0 o vacío = todos)'],
    'respuesta' => 'success, filas, nombre, years[], resumen_actualizado (409: conflictos[])',
  ],
  'presupuestos/metas-aprobadas' => [
    'descripcion' => 'Metas mensuales aprobadas por gerencia, con versiones: captaciones nuevas de arriendo y de venta, tareas asignadas en arriendo, y negocios de arriendo en cantidad y en pesos. Compara lo que hoy está cargado en Presupuestos con la última copia aprobada y conserva todas las anteriores. null = no hay meta cargada; 0 = hay una meta en cero. No cambia Compensación ni Ejecución, que siguen leyendo Presupuestos.',
    'parametros' => ['year' => 'Año (por defecto el actual)'],
    'respuesta' => 'success, version, generado, year, puede_aprobar, metas[] {clave, nombre, unidad (cantidad, COP), ayuda, estado (sin_meta, por_aprobar, aprobada, cambio), meses_sin_meta, total_cargado, total_aprobado, version, meses[] {mes, cargado, aprobado, estado}, versiones[] {version, valores{1..12}, justificacion, fuente, aprobada_por, aprobada_en}}, meta',
  ],
  'presupuestos/metas-aprobadas/aprobar' => [
    'descripcion' => 'Aprueba una meta del año tal como está cargada en Presupuestos y guarda una versión nueva; las anteriores no se tocan. Solo con sesión de administrador. Responde 409 si la meta cambió mientras se revisaba, si no hay nada cargado o si ya estaba aprobada igual.',
    'parametros' => ['year' => 'Año', 'clave' => 'captaciones_arriendo, captaciones_venta, tareas_arriendo, negocios_arriendo o valor_arriendo', 'valores' => 'Los 12 valores que vio la persona, de enero a diciembre (null donde no hay meta)', 'justificacion' => 'Por qué se aprueba (obligatoria)', 'fuente' => 'De dónde sale: acta, correo o reunión (opcional)'],
    'respuesta' => 'success, version, message',
  ],
  'presupuestos/delete' => [
    'descripcion' => 'Elimina un presupuesto completo: borra las 12 filas mensuales del mismo funcionario + año + área + tipo + cantidad/valor, sin confirmación. Recalcula el resumen anual.',
    'parametros' => ['_ID' => '_ID de una de las filas del presupuesto'],
    'respuesta' => 'success, message, resumen_actualizado',
  ],
  'presupuestos/resumen' => [
    'descripcion' => 'Resumen anual de metas por área y tipo (tabla jet_cct_presupuestos_anuales): calculadas desde el detalle o ajustes manuales que las reemplazan.',
    'parametros' => ['year' => 'Año (por defecto el actual)'],
    'respuesta' => 'success, year, resumen[] (year, id_area, id_tipo, area, tipo_presupuesto, tipo_valor, currency, origen: sistema|manual, meses{1..12}, total, agregacion: suma|saldo|porcentaje, reemplaza_calculado)',
  ],
  'presupuestos/resumen/manual-create' => [
    'descripcion' => 'Crea o reemplaza un ajuste manual del total de un área + tipo + cantidad/valor en el resumen anual (sustituye al calculado).',
    'parametros' => ['year' => 'Año', 'id_area' => 'Id del área (o area)', 'id_tipo' => 'Id del tipo (o tipo_presupuesto)', 'tipo_valor' => 'cantidad o valor', 'mes_1' => 'Valor de enero; igual mes_2 … mes_12'],
    'respuesta' => 'success, message, resumen_actualizado',
  ],
  'presupuestos/catalogo' => [
    'descripcion' => 'Catálogo de áreas con sus tipos de indicador y cuántos presupuestos usa cada uno (incluye áreas y tipos que solo existen en presupuestos).',
    'respuesta' => 'success, areas[] (_ID, nombre_area, descripcion, presupuestos, en_catalogo, tipos[] (_ID, nombre_tipo, descripcion, area, presupuestos, anos[]))',
  ],
  'presupuestos/catalogo/area-guardar' => [
    'descripcion' => 'Crea un área o la renombra; al renombrar actualiza también sus tipos, presupuestos y resumen anual. No permite nombres repetidos (409).',
    'parametros' => ['_ID' => '_ID del área a renombrar (vacío = crear)', 'nombre_area' => 'Nombre', 'descripcion' => 'Descripción'],
    'respuesta' => 'success, message, _ID (al crear)',
  ],
  'presupuestos/catalogo/area-eliminar' => [
    'descripcion' => 'Elimina un área solo si no tiene tipos ni presupuestos (si no, 409). «Consolidado empresa» no se puede eliminar.',
    'parametros' => ['_ID' => '_ID del área'],
    'respuesta' => 'success, message',
  ],
  'presupuestos/catalogo/tipo-guardar' => [
    'descripcion' => 'Crea un tipo de indicador o lo renombra/mueve de área; al hacerlo actualiza también sus presupuestos y el resumen anual. No permite el mismo tipo dos veces en un área (409).',
    'parametros' => ['_ID' => '_ID del tipo (vacío = crear)', 'nombre_tipo' => 'Nombre', 'area' => 'Nombre del área', 'descripcion' => 'Descripción'],
    'respuesta' => 'success, message, _ID (al crear)',
  ],
  'presupuestos/catalogo/tipo-eliminar' => [
    'descripcion' => 'Elimina un tipo de indicador solo si no tiene presupuestos (si no, 409).',
    'parametros' => ['_ID' => '_ID del tipo'],
    'respuesta' => 'success, message',
  ],
  'presupuestos/resumen/manual-delete' => [
    'descripcion' => 'Elimina el ajuste manual de un área + tipo + cantidad/valor del resumen anual; vuelve a regir el total calculado.',
    'parametros' => ['year' => 'Año (obligatorio)', 'area' => 'Nombre del área (obligatorio)', 'tipo_presupuesto' => 'Nombre del tipo (obligatorio)', 'tipo_valor' => 'cantidad o valor'],
    'respuesta' => 'success, message, resumen_actualizado',
  ],
  'presupuestos/resumen/sync' => [
    'descripcion' => 'Mantenimiento: recalcula el resumen anual de un año desde el detalle. Ya no hace falta: se recalcula solo al guardar; se deja por compatibilidad.',
    'parametros' => ['year' => 'Año a regenerar (obligatorio)'],
    'respuesta' => 'success, message',
  ],

  // ===== Gestión inmobiliaria =====
  'gestion-inmobiliaria/list' => [
    'descripcion' => 'Lista todas las variables de gestión inmobiliaria (tabla jet_cct_gestion_inmobiliaria), por año y nombre.',
    'respuesta' => 'success, items[]',
  ],
  'gestion-inmobiliaria/variables' => [
    'descripcion' => 'Nombres distintos de variables de gestión inmobiliaria.',
    'respuesta' => 'success, variables[]',
  ],
  'gestion-inmobiliaria/tipos' => [
    'descripcion' => 'Tipos distintos de variables de gestión inmobiliaria.',
    'respuesta' => 'success, tipos[]',
  ],
  'gestion-inmobiliaria/years' => [
    'descripcion' => 'Años con variables de gestión inmobiliaria.',
    'respuesta' => 'success, years[]',
  ],
  'gestion-inmobiliaria/valores' => [
    'descripcion' => 'Valores distintos registrados en las variables de gestión inmobiliaria.',
    'respuesta' => 'success, valores[]',
  ],
  'gestion-inmobiliaria/create' => [
    'descripcion' => 'Crea una variable de gestión inmobiliaria.',
    'respuesta' => 'success, message, _ID',
  ],
  'gestion-inmobiliaria/update' => [
    'descripcion' => 'Actualiza una variable de gestión inmobiliaria.',
    'parametros' => ['_ID' => '_ID de la variable'],
    'respuesta' => 'success, message',
  ],
  'gestion-inmobiliaria/delete' => [
    'descripcion' => 'Elimina una variable de gestión inmobiliaria por _ID, sin confirmación.',
    'parametros' => ['_ID' => '_ID de la variable'],
    'respuesta' => 'success, message',
  ],

  // ===== Ejecución =====
  'ejecucion/anual' => [
    'descripcion' => 'Meta, ejecutado y cumplimiento del año completo de un tipo de indicador (empresa o un funcionario).',
    'parametros' => ['year' => 'Año (obligatorio)', 'tipo' => 'Tipo de indicador, p. ej. Precaptaciones (por defecto), Captaciones, Numero de negocios; ver ejecucion/tipos-catalogo', 'tipo_valor' => 'cantidad o valor (vacío = el que define el tipo)', 'id_empleado' => 'Solo ese funcionario', 'area' => 'Área de operación a filtrar', 'categoria' => 'Categoría (si el tipo la admite)'],
    'respuesta' => 'success, year, tipo, meta, ejecutado, cumplimiento (%)',
  ],
  'ejecucion/mensual' => [
    'descripcion' => 'Meta (de presupuestos) y resultado real mes a mes de un tipo de indicador, para la empresa o un funcionario, con cumplimiento mensual y acumulado y el detalle de registros de cada mes.',
    'parametros' => [
      'year' => 'Año (obligatorio; sin él responde 400)',
      'tipo' => 'Tipo de indicador tal como está en ejecucion/tipos-catalogo (p. ej. Precaptaciones, Captaciones, Numero de negocios, Estudios a la aseguradora, Desocupaciones del Mes en Numeros). Por defecto Precaptaciones',
      'tipo_valor' => 'cantidad (conteo de registros) o valor (suma en pesos si el tipo lo permite). Vacío = el que define el tipo',
      'id_empleado' => 'Solo ese funcionario: filtra la meta y el ejecutado',
      'area' => 'Área de operación a filtrar (meta y ejecutado)',
      'categoria' => 'Categoría del registro (si el tipo tiene campo de categoría)',
      'debug_sql' => '1 para añadir _debug con las consultas',
    ],
    'respuesta' => 'Con tipo Captaciones e incluir_detalle=1 cada fila trae además ref (la seudónima de reportes/oferta/cobertura), id_captacion (el de reportes/captaciones/eventos), fecha_captacion y fecha_publicacion (ISO 8601, Bogotá); _ID es la ficha del inmueble y fecha_evento es la última publicación en la hora de la base (UTC). success, tipo, items[12] (month, meta, ejecutado, cumplimiento % o null si no hay meta, cumplimiento_acumulado, detalle[] registros del mes), meta_total, ejecutado_total, cumplimiento_total. Error: error=true, message, tipo (400 si falta year o el tipo no existe)',
  ],
  'ejecucion/funcionarios' => [
    'descripcion' => 'Ejecutado del año por funcionario para un tipo de indicador (sin metas). En Oferta inmobiliaria en cantidad es un saldo al mes de corte.',
    'parametros' => ['year' => 'Año (obligatorio)', 'tipo' => 'Tipo de indicador (por defecto Precaptaciones)', 'tipo_valor' => 'cantidad o valor', 'area' => 'Área de operación', 'categoria' => 'Categoría'],
    'respuesta' => 'success, tipo, items[] (funcionario, ejecutado), es_saldo, mes_corte',
  ],
  'ejecucion/funcionario-mensual' => [
    'descripcion' => 'Ejecutado mes a mes de un funcionario para un tipo de indicador (sin metas).',
    'parametros' => ['year' => 'Año (obligatorio)', 'id_empleado' => 'Funcionario (obligatorio)', 'tipo' => 'Tipo de indicador (por defecto Precaptaciones)', 'tipo_valor' => 'cantidad o valor'],
    'respuesta' => 'success, tipo, items[] (month, ejecutado)',
  ],
  'ejecucion/sucursales' => [
    'descripcion' => 'Ejecutado del año por sucursal para un tipo de indicador (solo tipos con campo de sucursal).',
    'parametros' => ['year' => 'Año (obligatorio)', 'tipo' => 'Tipo de indicador', 'tipo_valor' => 'cantidad o valor'],
    'respuesta' => 'success, tipo, items[] (sucursal, ejecutado)',
  ],
  'ejecucion/semanas' => [
    'descripcion' => 'Ejecutado del año por semana ISO para un tipo de indicador.',
    'parametros' => ['year' => 'Año (obligatorio)', 'tipo' => 'Tipo de indicador', 'tipo_valor' => 'cantidad o valor'],
    'respuesta' => 'success, tipo, items[] (semana, ejecutado)',
  ],
  'ejecucion/tipos-catalogo' => [
    'descripcion' => 'Tipos de indicador que sabe calcular la ejecución, con su área, si admiten cantidad y valor y su origen.',
    'parametros' => ['full' => '1 para incluir la configuración completa de cada tipo', 'include_disabled' => '1 para incluir los deshabilitados'],
    'respuesta' => 'success, items[] (tipo, label, area, tipo_presupuesto, permite_cantidad, permite_valor, enabled, origen, config si full=1)',
  ],
  'ejecucion/tipos-config' => [
    'descripcion' => 'Mantenimiento: configuración de los tipos de ejecución (la fija en el código y la efectiva).',
    'respuesta' => 'success, defaults[], overrides[], effective[], mode, runtime_use_saved, using_saved_only, has_saved_config',
  ],
  'ejecucion/visibilidad-tipos' => [
    'descripcion' => 'Visibilidad de cada tipo de indicador en las vistas de empresa y funcionario, y qué roles o cargos lo ven.',
    'respuesta' => 'success, items[] (tipo, showInEmpresa, showInFuncionario, rolesPermitidos, cargosPermitidos, idsCargoPermitidos, tipoValorFijo), origen',
  ],
  'ejecucion/visibilidad-tipos/save' => [
    'descripcion' => 'Guarda (reemplaza completa) la visibilidad de los tipos de indicador. Cuerpo JSON {items: [...]} o la lista directa.',
    'parametros' => ['items' => 'Lista de {tipo, showInEmpresa, showInFuncionario, rolesPermitidos[], cargosPermitidos[], idsCargoPermitidos[], tipoValorFijo}'],
    'respuesta' => 'success, items[], origen',
  ],
  'ejecucion/tipos-config/save' => [
    'descripcion' => 'Alias antiguo de ejecucion/visibilidad-tipos/save: guarda la visibilidad de los tipos de indicador.',
    'parametros' => ['items' => 'Lista de {tipo, showInEmpresa, showInFuncionario, rolesPermitidos[], cargosPermitidos[], idsCargoPermitidos[], tipoValorFijo}'],
    'respuesta' => 'success, items[], origen',
  ],
  'ejecucion/snapshot-mes' => [
    'descripcion' => 'Saldo acumulado al cierre de un mes (todo lo registrado hasta ese día) frente a la meta de ese mes. Para indicadores de inventario como Oferta inmobiliaria.',
    'parametros' => ['year' => 'Año (obligatorio)', 'mes' => 'Mes 1-12 (obligatorio)', 'tipo' => 'Tipo de indicador (por defecto Oferta Inmobiliaria)', 'tipo_valor' => 'cantidad o valor', 'id_empleado' => 'Solo ese funcionario', 'area' => 'Área de operación'],
    'respuesta' => 'success, year, mes, tipo, id_empleado, area, meta, ejecutado, cumplimiento',
  ],

  // ===== Llamadas =====
  'llamadas/estadisticas' => [
    'descripcion' => 'Estadísticas de llamadas recibidas: totales, tickets creados y merecidos, distribución por motivo, medio, tipo de inmueble, destinación y funcionario, y series mensuales e históricas. Respuesta en caché 15 minutos.',
    'parametros' => ['year' => 'Año (por defecto el actual)', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial del rango', 'month_to' => 'Mes final del rango', 'ligero' => '1 para devolver solo lo de Gestión comercial (sin filtros ni series históricas)', 'include_advanced' => 'Incluir secciones avanzadas', 'sin_cache' => '1 para recalcular sin usar la caché'],
    'respuesta' => 'success, year, data{total_llamadas, tickets_creados, tickets_merecian, tickets_entregados, tickets_perdidas, serie_mensual, serie_acumulado, por_motivo, por_medio, por_tipo_inmueble, por_destinacion, por_funcionario, dropdown_*, serie_anual_*, …, control_descartes (null si el motivo no es arriendo ni venta, o con tipo_inmueble, destinacion_inmueble, merece_ticket o presupuesto){version, version_catalogo, corte, cobertura{registro_desde, ultima_actualizacion, con_registro, sin_registro, estado}, total, por_mes[], por_funcionario[], por_medio[], por_causa[]} — sus conteos están en reportes/llamadas/descartes. Con control_descartes se aceptan además estado_descarte, causa y version_catalogo, que solo lo filtran a él}',
  ],

  // ===== Informes =====
  'reportes/precaptaciones/proceso' => [
    'descripcion' => 'Esfuerzo y estado del proceso de llamadas de precaptaciones (tablas de control-servicios-comerciales): estados, llamadas hechas y horas hasta la primera llamada, por año, mes y funcionario.',
    'respuesta' => 'hay_proceso, hay_gestiones, generado, estados[], llamadas[], primera[] (sin clave success)',
  ],
  'reportes/precaptaciones/conversion' => [
    'descripcion' => 'Conversión de precaptaciones a tarea, contacto y publicación, por año, mes y funcionario (responsable del proceso y quien la registró).',
    'respuesta' => 'regla, regla_contacto, regla_publicada, generado, validacion_contacto, filas[] (por responsable), filas_registro[] (por quien la registró) (sin clave success)',
  ],
  'reportes/precaptaciones' => [
    'descripcion' => 'Informe de precaptaciones: total, series mensual y anual y distribución por funcionario, tipo, categoría, sucursal, barrio, contacto, ticket, razones de no captación, procedencia y destinación.',
    'parametros' => ['year' => 'Año (por defecto el actual)', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final', 'day_to' => 'Corta el último mes en ese día (comparar con el mismo corte del año anterior)'],
    'respuesta' => 'success, year, total_year, serie_mensual, serie_anual, por_funcionario, por_tipo_por_mes, por_categoria, por_sucursal, por_contactado, por_tiene_ticket, por_merece_ticket, efectividad_precaptacion, por_razones_no, por_procedencia, por_destinacion …',
  ],
  'reportes/colocaciones/indicadores' => [
    'descripcion' => 'Datos para Eficiencia y Efectividad de Colocaciones (arriendo): contratos entregados por año, mes y funcionario con canon, días en vitrina, canon pedido frente a logrado y días de aprobación a entrega; inmuebles publicados y colocados; embudo tarea, estudio, aprobación y colocación por medio. Sin filtros: trae todo el histórico (embudo desde 2024, publicados desde 2022).',
    'respuesta' => 'success=true, dias_estandar (60), dias_aprobado (15), generado, colocaciones[] (year, month, funcionario_id, funcionario, total, canon, admin, vitrina_sum, vitrina_n, en_plazo, pedido_sum, logrado_sum, precio_n, aprob_sum, aprob_n, aprob_plazo, medio, fuente, tarea_ym, medio_igual, ingreso, tarea_sum, tarea_n, maduro6, caido6, maduro12, caido12), publicados[] (year, month, publicados, colocados, en_plazo), embudo_medio[] (year, month, medio, funcionario_id, funcionario, tareas, con_estudio, estudios, aprobados, rechazados, aplazados, desistidos, con_aprobado, colocadas, colocadas_aprobado, canon, ingreso, tarea_sum, tarea_n). Sin clave success; error: error=true, message, detail (500)',
  ],
  'reportes/captaciones/indicadores' => [
    'descripcion' => 'Datos para Eficacia, Eficiencia, Efectividad y Productividad de Captación: captaciones nuevas por año, mes, funcionario y negocio con canon y venta, colocación y venta de lo captado, y tareas de captación que terminaron en inmueble. Sin filtros: todo el histórico.',
    'respuesta' => 'dias_estandar (30), dias_colocacion (60), generado, captaciones[], tareas[], vinculos_fuentes[] (sin clave success)',
  ],
  'reportes/captaciones' => [
    'descripcion' => 'Informe de captaciones: inmuebles captados (jet_cct_inmuebles, por fecha_publicacion), por defecto solo tipo_captacion = Nueva, con series y distribución por funcionario, tipo, negocio, barrio, procedencia, estrato, destinación y rangos de valor.',
    'parametros' => [
      'year' => 'Año (por defecto el actual)',
      'month' => 'Un solo mes 1-12 (equivale a month_from = month_to)',
      'month_from' => 'Mes inicial del rango',
      'month_to' => 'Mes final del rango (en el mes en curso corta en el día de hoy)',
      'day_to' => 'Corta el último mes del rango en ese día',
      'id_empleado' => 'Funcionario que captó (columna id_funcionario)',
      'tipo_inmueble' => 'Tipo de inmueble',
      'tipo_negocio' => 'Arriendo, Venta o Arriendo/Venta (también categoria)',
      'tipo_captacion' => 'Por defecto Nueva; enviar otro valor para cambiarlo',
      'estado' => 'Estado del inmueble (opcional)',
    ],
    'respuesta' => 'success, year, month, total_year, serie_mensual[] (month, total), serie_anual[] (year, total), por_funcionario[] (func_key, funcionario, func_id, total), por_tipo, por_tipo_por_mes, por_categoria, por_categoria_por_mes, por_extra, por_barrio, por_procedencia, por_estrato, por_destinacion (y sus _por_mes), por_valor_arriendo, por_valor_venta (y _por_mes), valor_por_mes[] (month, canon, canon_n, venta, venta_n), extra_label',
  ],
  'reportes/actualizaciones' => [
    'descripcion' => 'Informe de actualizaciones de inmuebles: total, series y distribución por funcionario, estado, tipo, categoría, destinación y observación. Con tipo=despublicaciones da el informe de despublicaciones.',
    'parametros' => ['tipo' => 'actualizaciones (por defecto) o despublicaciones', 'year' => 'Año (por defecto el actual)', 'month' => 'Mes (0 = todo el año)'],
    'respuesta' => 'success, total_year, serie_mensual, serie_anual, por_funcionario, por_estado, por_tipo, por_categoria, por_destinacion, por_observacion, por_inmueble, por_funcionario_mes, por_funcionario_inmueble',
  ],
  'reportes/despublicaciones' => [
    'descripcion' => 'Informe de despublicaciones de inmuebles (el mismo de reportes/actualizaciones con tipo=despublicaciones), con agrupación por inmueble y por dueño.',
    'parametros' => ['year' => 'Año (por defecto el actual)', 'month' => 'Mes (0 = todo el año)'],
    'respuesta' => 'success, total_year, serie_mensual, serie_anual, por_funcionario, por_estado, por_tipo, por_categoria, por_destinacion, por_inmueble, por_funcionario_inmueble …',
  ],
  'reportes/oferta' => [
    'descripcion' => 'Informe de oferta inmobiliaria (inventario publicado): series, acumulado, composición por tipo, negocio, destinación, barrio, procedencia, estrato y valor, inventario y antigüedad actual. Cuenta los inmuebles que HOY están en estado Público y cuya fecha_publicacion (la última: el panel la sobrescribe al republicar) es anterior al corte. No reconstruye el pasado: un inmueble retirado después del corte no aparece y uno republicado después tampoco, así que el resultado cambia con la fecha de extracción. Para el inventario publicado en una fecha use reportes/oferta/cobertura. tipo_negocio filtra el valor exacto (Arriendo no incluye Arriendo/Venta). Con year=all, por_barrio suma total_year. inventario_actual se desglosa por funcionario: no sirve como saldo de un barrio.',
    'parametros' => ['year' => 'Año o all para todo el histórico', 'cutoff_year' => 'Año de corte del inventario', 'cutoff_month' => 'Mes de corte del inventario', 'tipo_negocio' => 'Valor exacto: Arriendo, Venta o Arriendo/Venta (o categoria)', 'tipo_inmueble' => 'Tipo de inmueble (opcional)', 'barrio' => 'Barrio exacto', 'solo_activos' => '1 para contar solo inmuebles a cargo de funcionarios activos (cuadra con la foto diaria)'],
    'respuesta' => 'success, total_year, serie_mensual, serie_anual, serie_acumulado, por_funcionario, por_tipo_inmueble, por_tipo_negocio, por_destinacion, por_barrio, por_procedencia, por_estrato, por_valor_*, *_historico, por_estado, antiguedad_actual, inventario_actual',
  ],
  'reportes/oferta/promocion' => [
    'descripcion' => 'Renovación de la promoción: de los inmuebles cuya actualización vencía en cada mes, cuántos se actualizaron a tiempo, cuántos tarde, cuántos siguen vencidos, cuántos se arrendaron o vendieron y cuántos se retiraron por otra razón. Por mes y por consultor/a, con los motivos de retiro y el resultado de los avisos a propietarios (sin los de prueba). Solo agregados. Pide token o sesión; un consultor ve solo lo suyo.',
    'parametros' => [
      'year' => 'Año del vencimiento (desde 2024; por defecto el actual)', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final', 'tipo_negocio' => 'Arriendo, Venta o Arriendo/Venta (opcional)',
      'id_empleado' => 'Consultor/a o lista (el que tiene hoy el inmueble)', 'rol' => 'gerencia, equipo o consultor (con token)',
    ],
    'respuesta' => 'success, version, generado, filters, plazos_dias{arriendo, venta, mixta: {alerta, vencido}}, total{vencimientos, a_tiempo, tarde, sin_renovar, arrendado_o_vendido, retirado (suman vencimientos)}, por_mes[] {mes, y las mismas}, por_consultor[] {id_empleado, nombre, y las mismas}, motivos_retiro[] {motivo, inmuebles}, avisos{mensajes, inmuebles, respondieron, desde_el_enlace, renovados, retirados, abiertos, respuestas{respuesta: total}, calificaciones{nota de 1 a 5: total}|null (solo gerencia)}, aprobaciones{preparados, por_aprobar, aprobados, devueltos, anulados}, revisiones{programadas, pendientes, atrasadas, hechas, canceladas, sustituidas, resultados{bien, anuncio, visibilidad, precio, otro}}, meta',
  ],
  'reportes/oferta/cobertura' => [
    'descripcion' => 'Cobertura histórica de la oferta al corte: qué inmuebles estaban publicados (y cuáles arrendados) en esa fecha, por barrio, tipo y modalidad, aunque después se hayan retirado o republicado. Reconstruye los intervalos de publicación con fecha_publicacion, el historial del inmueble (Publicado, Despublicado, Cambio de estado, Vendido) y las despublicaciones; la ocupación, con los contratos (fecha de contrato y de entrega por separado). Lo que no se puede saber sale como incierto, nunca como cero, y la respuesta dice desde cuándo hay historial. Un inmueble mixto (Arriendo/Venta) cuenta una sola vez. De cada publicado dice además cuándo se validó, qué día vence y si hoy se puede cotizar, con los plazos de Configuración del panel comercial, y las cifras del informe al propietario (interesados, contactos, cotizaciones, visitas) con su calidad. Identificadores seudonimizados; el código comercial solo sale para gerencia (token de servidor o administrador); sin direcciones, propietarios ni arrendatarios.',
    'parametros' => [
      'cutoff_year' => 'Año del corte (con cutoff_month: fin de ese mes)', 'cutoff_month' => 'Mes del corte', 'fecha_corte' => 'Corte AAAA-MM-DD (fin del día; reemplaza los dos anteriores). Sin corte: ahora',
      'desde' => 'Inicio de la ventana de días publicados y consultas (AAAA-MM-DD; por defecto el primer día del mes del corte)',
      'tipo_negocio' => 'Arriendo, Venta o Arriendo/Venta (lista separada por comas; filtra la modalidad)', 'tipo_inmueble' => 'Tipo de inmueble (opcional)',
      'barrio' => 'Barrio o lista (se compara por clave: castillo grande = castillogrande)', 'incluir_inmuebles' => '1 para añadir el detalle por inmueble (seudonimizado)',
      'rol' => 'gerencia (por defecto con token), equipo o consultor: solo gerencia recibe promocion.codigo',
    ],
    'respuesta' => 'success, version, generado, corte{id (cambia solo si cambió algún dato; con incluir_inmuebles=1), fecha, generado_en, zona_horaria, extraccion, ventana_desde, nota}, filters, cobertura_historica{despublicaciones_desde, historial_del_inmueble_desde, contratos_entregados_desde, completa, sin_datos_antes_de, nota}, totales{publicados{arriendo, mixta, venta, total}, inciertos, arrendados, retirados_despues_del_corte, republicados_despues_del_corte, consultas_unicas, dias_inciertos, por_tipo{}, ocupacion_pct, canon{mediana, con_dato}, administracion, area_m2, dias_publicado}, conciliacion_oferta{reportes_oferta (lo que devuelve reportes/oferta con year=all y este corte), cobertura, retirados_despues_del_corte, republicados_despues_del_corte, nota}, actualizacion{al, publicos, al_dia, alerta, vencido, fichas_del_panel, codigos_con_varias_fichas[], por_modalidad{}, plazos_dias{}, nota} (públicos al momento de la extracción, para cuadrar con Inmuebles › Actualizaciones del panel), terrenos{todos, lotes{total, con_superficie_en_la_ficha, validados, con_area_construida_o_privada, por_estado{}, arriendo{}, venta{}}} (con incluir_inmuebles=1), por_barrio[] {barrio, clave, barrio_ids[] (catálogo), en_catalogo + las claves de totales}, inmuebles[] {ref (seudónimo), codigo_inmueble (solo gerencia), barrio, clave_barrio, tipo, modalidad, situacion_al_corte (disponible, incierto, no), estado_actual, intervalos[] {inicio, fin, origen_inicio, origen_fin, motivo_fin, vigente, fin_desconocido}, contrato_al_corte{fecha_contrato, fecha_entrega, inicio, fin}|null, canon, precio_venta, administracion, area_m2, area_privada_m2, estrato, ruta, ficha_actualizada (última modificación de la ficha), fecha_validacion (última actualización registrada en el panel, con cualquier motivo), origen_validacion (actualizacion, publicacion), banos, parqueaderos, amoblado (Si, No), destinacion, area_terreno_ofrecida_m2, terreno_validado, area_terreno_total_m2, alcance_oferta (total, fraccion, conjunto, por_confirmar), base_precio (total_ofrecido, por_m2, por_confirmar), fuente_terreno (escritura, certificado_tradicion, catastro, plano), fecha_validacion_terreno, terreno{estado (validado, por_validar, cambio, sin_declarar, sin_superficie, en_conjunto, distinto_por_operacion), superficie_ficha_m2, conjunto_de (ref), moneda, por_operacion{arriendo, venta: {estado, validado, area_ofrecida_m2, alcance, base_precio, fuente, fecha_validacion, version, vinculados[] (ref)}}}|null, piso, frente_m, altura_m, acceso_carga, ascensor, administracion_incluida (true, false o null), no_aplica{campo: motivo}, promocion{codigo (solo gerencia), consultor_asignado{id, nombre, vigente}|null (el de hoy; solo gerencia), vence_revision (AAAA-MM-DD), estado (al_dia, alerta, vencido, no_publico), dias_desde_validacion, cotizable, motivo_bloqueo (actualizacion_vencida, no_publico)|null, ciclo_id (= id_ciclo de reportes/captaciones/eventos), inicio_ciclo, desde, hasta (el ciclo dentro de la ventana), leads (personas distintas que preguntaron), toques (conversaciones en que el interesado respondió), cotizaciones (propuestas que salieron, una por tarea), visitas (hechas), llamadas (registros), casos, postergados, contratos, destacados (activos hoy), calidad{<cifra>: {estado (completo, parcial), fiable_desde, sin_resolver, motivo y observadas (si es parcial)}}, estudios, estudios_fechas[], ofertas, ofertas_fechas[], retoques, cierres_arriendo, cierres_venta (null = no se puede comprobar, nunca cero), portales[] (nombres de los portales donde se vio en el ciclo, o null si no se pudo comprobar), portales_detalle[] {portal, alta (null = ya estaba en la primera lectura), visto_desde, baja}, aviso_al_propietario{enviado, canales[], vencia, respondido, respuesta (igual, cambios, precio, arrendado, suspender, retirar, llamar), respondio (propietario, equipo), cierre (renovado, retirado), cerrado}|null, informe_aprobacion{estado (pendiente, aprobado, devuelto, enviado, anulado), version, preparado, decidido, enviado, vencia}|null, informe_revision{estado (pendiente, hecha, cancelada, sustituida), informe_enviado, vence, resultado (bien, anuncio, visibilidad, precio, otro), motivo, cerrada}|null}, habitaciones, dias_publicado{dias, incierto}, consultas{unicas, tareas, por_canal{}}}|null (con incluir_inmuebles=1), meta{situacion, modalidad, arrendados, ocupacion (fórmula del mapa), consultas, pendiente[], privacidad}',
  ],
  'reportes/captaciones/eventos' => [
    'descripcion' => 'Historia de cada inmueble en eventos: captada, publicada, reactivada, retirada, colocada y anulada, con la misma ref seudónima de reportes/oferta/cobertura. Separa la captación (fecha_captacion) de cada publicación, y los valores del evento de los actuales. Trae la tarea de captación, su precaptación y su canal; la atribución a Mercadeo sale siempre pendiente porque el panel aún no guarda la solicitud, la campaña ni el gestor. Una corrección conserva id_evento y cambia version y updated_at. Pide token o sesión. Solo lectura, sin código comercial, dirección ni personas.',
    'parametros' => [
      'desde' => 'Fecha del evento desde (AAAA-MM-DD o ISO 8601; sin zona, Bogotá)', 'hasta' => 'Fecha del evento hasta', 'actualizado_desde' => 'Solo lo creado o corregido desde esa fecha (sincronización incremental)',
      'tipo' => 'captada, publicada, reactivada, retirada, colocada, anulada (lista)', 'ref' => 'Una o varias ref', 'tipo_negocio' => 'Arriendo, Venta o Arriendo/Venta (modalidad actual)',
      'id_empleado' => 'Consultor responsable o lista', 'rol' => 'Con token: gerencia (por defecto), equipo o consultor', 'limit' => 'Eventos por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor',
      'ejemplos' => '1 para recibir solo tres casos reales seudonimizados: uno completo, una reactivación y una anulación',
    ],
    'respuesta' => 'success, version, generado, filters, control{eventos, inmuebles, por_tipo{}, captadas_sin_publicacion_en_el_filtro, sin_fecha, por_mes{}, por_semana{} (lunes de Bogotá), huella (igual = nada cambió)}, paginacion{total, limit, cursor, siguiente_cursor}, eventos[] {id_evento, version, tipo, condicion (nuevo, recaptado, republicado, reactivado), fecha, precision (dia, segundo), updated_at, ref, id_ciclo, id_captacion, id_publicacion, fuente, motivo, operacion, responsable{id_empleado}|null, origen{id_ticket_captacion, evidencia_ticket, id_precaptacion, canal, canal_fuente, fecha_asignacion, solicitud_mercadeo, id_campana, gestor_mercadeo (null: el panel no los guarda), atribucion (pendiente)}, al_evento{canon, precio_venta (solo si el hecho los registró), moneda, publicado, ocupado, ficha_modificada_despues, calidad_inicial (solo en captada) {aplica, motivo, id_entrada, operaciones{arriendo, venta} {registro (completo, sin_registro), puntos, pendientes[], aprobada, criterios{} {estado (si, no, pendiente), puntos, puntos_maximos, area, evaluador, fecha, id_evidencia, con_soporte, version_criterios}}}}, actual{modalidad, barrio, clave_barrio, barrio_ids[], tipo, estrato, canon, precio_venta, administracion, moneda, estado, publicado, ocupado, ficha_actualizada}}, meta. Con ejemplos=1: ejemplos{caso_completo[], reactivacion[], anulacion[]}',
  ],
  'reportes/ventas/historia' => [
    'descripcion' => 'Qué se hizo con cada inmueble de venta antes de que lo vendiera otro o se retirara (SKC 3.2.2B): una ficha por caso con la publicación completa aunque haya empezado años antes, las cifras desde ese inicio y desde el 1 de enero, qué tan seguras son, quién lo tuvo, dónde se vio, su precio y, si se pide, cada gestión de la cotización a la visita. Los casos son los de ventas_por_conciliar de reportes/negocios/cerrados. Lo que no se registraba sale sin_registro, nunca en cero. Solo gerencia: token con rol gerencia o sesión de administrador. Sin nombres, teléfonos, direcciones ni textos.',
    'parametros' => [
      'year' => 'Año del retiro (el actual por defecto)', 'month_from' => 'Mes inicial (1 por defecto)', 'month_to' => 'Mes final (12 por defecto)', 'clase' => 'externa (por defecto), pendiente, no_vendido, anulada (lista)', 'ref' => 'Una o varias ref',
      'incluir_eventos' => '1 para añadir el embudo y cada evento de las tareas de ese inmueble', 'rol' => 'gerencia (por defecto); los demás reciben 403', 'limit' => 'Casos por página (200 máximo)', 'cursor' => 'paginacion.siguiente_cursor',
    ],
    'respuesta' => 'success, version, generado, filters, resumen{casos, solo_venta{}, todos{}} {casos, anual{sin_actividad, solo_interes, cotizacion_sin_visita, con_visita}, ciclo{}, de_anual_a_ciclo{}, por_vendedor{}, inicio_conocido, mas_de_180_dias{}}, paginacion, casos[] {id_caso, ref, codigo_inmueble (solo gerencia), operacion, modalidad, clase, vendedor, fecha_retiro, fecha_rige, publicacion (como en reportes/negocios/cerrados), perfil{tipo, barrio, clave_barrio, estrato, segun}, ciclo{desde, hasta, inicio_comprobado, grupo, metricas{leads, cotizaciones, visitas, toques: {estado (completo, parcial, sin_registro), valor|null, observado, fiable_desde, razon}}}, anual{} (igual, desde el 1 de enero), despues_del_retiro{hasta, leads, cotizaciones, visitas}, responsables[] {id_empleado|null, rol, desde, hasta, origen (traslado, registro_del_retiro, sin_registro), vigente_hoy|null, nota}, captador, retirado_por, promocion{pagina_web{desde, hasta, dias}, portales{estado, fiable_desde, detalle[] {portal, alta, visto_desde, baja}|null, dias_visibles, razon}, destacados{fechas[], nota}, aviso_en_fachada{colocaciones_y_retoques[]}, contenido{actualizaciones, ultima, de_fotos, de_precio}}, precio{moneda, oferta_al_retirarlo|null, razon, cambios[] {fecha, anterior, nuevo}, precio_en_que_se_vendio (siempre null)}, perdida{como_termino, segun, fecha, causa|null, causa_estado (sin_determinar)}, con incluir_eventos=1: embudo{busquedas_que_lo_pidieron, busquedas_cotizadas, cotizadas_que_lo_pidieron, cotizadas_como_alternativa, cotizadas_sin_inmueble_pedido, envios, envios_sin_prueba, citas, citas_canceladas, citas_sin_marcar, visitas, visitas_sin_saber_cual, visitas_a_otro_inmueble, ofertas} y eventos[] {id_evento, tipo, fecha, precision, id_tarea, id_busqueda, gestor, automatico, canal, relacion (pidio_este, alternativa, sin_inmueble_pedido), refs[], incluye_este|null, envio_confirmado|null, cita, inmueble_segun}}, meta{}. Error: 400 si la clase no es válida, 403 sin rol gerencia',
  ],
  'reportes/captaciones/calidad' => [
    'descripcion' => 'Calidad con la que entran las captaciones nuevas (KPI de Captación y Mercadeo): cinco criterios evaluados con lo que había al publicarlas por primera vez, por operación y en conjunto, y cómo pasaron las validaciones antes de publicarse. Indicador = 100 × aprobadas ÷ captaciones nuevas válidas del mes; los pendientes siguen en la base. Si de alguna no se guardó cómo entró, el mes sale sin resultado, nunca en cero. Las metas las guarda Gestión Financiera. Pide token o sesión. Solo lectura, sin código comercial, textos de evidencia ni personas.',
    'parametros' => [
      'desde' => 'Fecha de captación desde, AAAA-MM-DD (por defecto, cuando empieza el indicador)', 'hasta' => 'Fecha de captación hasta, AAAA-MM-DD', 'id_empleado' => 'Consultor que la captó o lista', 'rol' => 'Con token: gerencia (por defecto), equipo o consultor',
      'limit' => 'Captaciones por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor',
    ],
    'respuesta' => 'success, version, generado, filters, criterios{version, desde, minimo, criterios{} {nombre, puntos, area, comprobar}}, registro_desde (null si aún no hay), calidad{por_mes{AAAA-MM}, total} {arriendo, venta, conjunto} {validas, sin_registro, evaluadas, aprobadas, evaluadas_captacion, evaluadas_mercadeo, cumplimiento, cobertura, cobertura_captacion, cobertura_mercadeo (% o null), motivo_sin_resultado (sin_base, sin_registro_de_entrada)} + excluidas{recaptacion, sin_publicar, anulada, sin_fecha}, validacion_publicacion{revisadas, primer_intento_correcto, porcentaje|null, con_reincidencia, mediana_horas_hasta_publicar, captaciones_por_regla{}}, paginacion, captaciones[] {ref, id_ciclo, id_captacion, id_evento, id_entrada, captador, editor, fecha, fecha_publicacion, operaciones{} (como al_evento.calidad_inicial de reportes/captaciones/eventos), validacion_publicacion{primer_intento_correcto, intentos_frenados, horas_hasta_publicar, reincidencias[], intentos[] {id, momento, fecha, editor, version_reglas, frenado, incidencias[] {regla, nivel, campos[], confirmada}}, precio[] {id_revision, estado, intentos, revisor, area_m2, base_area, limite, por_operacion[] {operacion, precio, valor_m2, variacion, fuera, referencia_m2, muestra, por_ruta}, excepcion{id_evidencia, estado, decidio, vigente_hasta}|null, fecha}, correcciones[] {campo, anterior, corregido, editor, fecha}}|null}, meta{}. Error: 400 si una fecha no es válida, 401 sin token ni sesión',
  ],
  'reportes/portales/conciliacion' => [
    'descripcion' => 'Auditoría de anuncios en Finca Raíz, Ciencuadras, Proppit y Mercado Libre: inventario elegible (público, con precio y, en arriendo, sin contrato vigente) frente al registro del panel de portales, por operación. Cada fila tiene una sola clase: coincide, precio_distinto, ausente, en_proceso, rechazado, contrato_vigente, retiro_pendiente, operacion_no_elegible o por_homologar. Usa el registro del panel, no el catálogo del portal: no prueba visibilidad pública ni detecta copias repetidas (para eso, reportes/portales/lectura). Un portal sin registros sale sin_registros con null, nunca cero. Pide token (rol gerencia) o sesión de administrador. Solo lectura: no publica ni retira.',
    'parametros' => ['incluir_detalle' => '1 para añadir las filas por inmueble y operación', 'clase' => 'Solo esa clase en el detalle', 'portal' => 'fincaraiz, ciencuadras, proppit o mercadolibre (sin él, todos)', 'ambiente' => 'Ambiente del portal (production por defecto)', 'incluir_codigo' => '1 para añadir código comercial, identificador externo y URL (personal autorizado)', 'rol' => 'Con token: solo gerencia', 'limit' => 'Filas por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor'],
    'respuesta' => 'success, version, generado, filters, inventario{publicos, operaciones_elegibles{arriendo, venta}, mixtos, publicos_sin_operacion_elegible, publicos_sin_tipo_de_negocio, codigos_repetidos_en_la_ficha}, portales[] {portal, nombre, publicacion_mixta (una, juntas, separadas), estado (segun_registro, sin_registros), registros{total, por_estado}, clases{}, por_operacion{arriendo, venta}, causas_rechazo{}, precio_verificado{publicados, con_precio_del_portal}, cambios_sin_enviar, ultima_confirmacion}, paginacion, detalle[] {portal, ref (la misma de reportes/oferta/cobertura), operacion, clase, motivo, precio_ficha, precio_portal, origen_operacion (portal, variante, regla), barrio, tipo, modalidad, estado_ficha, estado_registrado, fecha_confirmacion, cambio_sin_enviar + codigo, id_externo, url con incluir_codigo=1}|null, meta{alcance, elegible, publicacion_mixta, clases{}, pendiente[], uso}. 403 si no es gerencia; 503 si faltan las tablas del panel de portales',
  ],
  'reportes/portales/anuncios' => [
    'descripcion' => 'Un registro por anuncio del panel de portales (inmueble, portal y variante) con el estado deseado según la ficha, el registrado y el observado en la última respuesta guardada del portal, su precio, administración, fotos y destacado cuando los trae, la causa del rechazo resumida y las fechas de envío y confirmación. Mercado Libre usa un anuncio por operación. Pide token (rol gerencia) o sesión de administrador.',
    'parametros' => ['operacion' => 'arriendo, venta o sin_identificar; se aplica antes de paginar (sin él, todos)', 'estado' => 'Estado registrado: synced, pending, syncing, error, paused, closed o not_synced', 'portal' => 'fincaraiz, ciencuadras, proppit o mercadolibre (sin él, todos)', 'ambiente' => 'Ambiente del portal (production por defecto)', 'incluir_codigo' => '1 para añadir código comercial, identificador externo y URL (personal autorizado)', 'rol' => 'Con token: solo gerencia', 'limit' => 'Filas por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor'],
    'respuesta' => 'success, version, generado, filters, paginacion{total (del filtro), limit, cursor, siguiente_cursor}, totales{empresa, arriendo, venta, sin_identificar} (uno con las dos operaciones está en ambas), anuncios[] {portal, ref, homologado, variante, operaciones[] {operacion, precio_portal, precio_ficha}, origen_operacion, estado_deseado (publicado, retirado), estado_registrado, estado_observado (activo, inactivo)|null, causa_rechazo, intentos, fecha_envio, fecha_confirmacion, cambio_sin_enviar, administracion_portal, administracion_ficha, fotos_portal, destacado_portal, visible_en_lectura, primera_vista, ultima_vista, fecha_retiro, copias (de la lectura diaria; null si aún no se ha visto) + codigo, id_externo, url, error (texto del portal, solo en estado error) con incluir_codigo=1}, meta',
  ],
  'reportes/portales/lectura' => [
    'descripcion' => 'Lo que cada portal mostró en su última lectura diaria (tarea portals:read-catalog del panel de portales, 2:30 a. m.) frente al inventario elegible: coincide, precio_distinto, duplicado, no_visible, retirado_visible, contrato_vigente, operacion_no_elegible o por_homologar. Incluye cobertura de la lectura, copias repetidas, cupo que informa el proveedor e historial de cambios. Si una lectura falla se conserva la anterior. Con cobertura parcial no_visible sale null, y sin lecturas todo sale null, nunca cero. Pide token (rol gerencia) o sesión de administrador. No publica ni retira.',
    'parametros' => ['incluir_detalle' => '1 para añadir las filas por inmueble y operación', 'clase' => 'Solo esa clase en el detalle', 'incluir_cambios' => '1 para añadir los cambios de los últimos días', 'dias' => 'Días de cambios (7 por defecto, 90 máximo)', 'portal' => 'fincaraiz, ciencuadras, proppit o mercadolibre (sin él, todos)', 'ambiente' => 'Ambiente del portal (production por defecto)', 'incluir_codigo' => '1 para añadir código comercial, identificador externo y URL (personal autorizado)', 'rol' => 'Con token: solo gerencia', 'limit' => 'Filas por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor'],
    'respuesta' => 'success, version, generado, filters, inventario, portales[] {portal, nombre, estado (vigente, desactualizada, sin_lectura_valida, sin_lecturas), lectura_valida{fecha, cobertura (completa, parcial, referencias_conocidas), anuncios, referencias, sin_comprobar}|null, ultimo_intento{fecha, resultado (correcta, parcial, fallida), error}|null, clases{}|null, duplicados{inmuebles, copias_adicionales}|null, precio_verificado{visibles, con_precio_del_portal}|null, cupo{fecha, fuente, paquetes[]}|null}, paginacion, detalle[] (mismas claves que reportes/portales/conciliacion)|null, cambios[] {portal, ref, fecha, campo (visible, operacion, copias, precio_venta, canon, administracion, fotos, destacado), antes, despues}|null, meta',
  ],
  'reportes/portales/resultados' => [
    'descripcion' => 'Resultados por portal en un rango de meses: impresiones, visitas, contactos, personas distintas, personas que también escribieron por otro portal, primer origen y costo por contacto. Sale de las cifras y los archivos que cada portal permite descargar, cargados en el panel de portales (Resultados). Lo que no se ha cargado sale null, nunca cero. No devuelve datos personales. Pide token (rol gerencia) o sesión de administrador.',
    'parametros' => ['desde' => 'Mes inicial AAAA-MM (por defecto el actual)', 'hasta' => 'Mes final AAAA-MM (por defecto el inicial)', 'tema' => 'Arriendo o Venta: solo los contactos identificables de esa operación (sin él, toda la empresa)', 'rol' => 'Con token: solo gerencia'],
    'respuesta' => 'success, version, generado, filters, estado (disponible, sin_tablas), portales[] {portal, nombre, impresiones, visitas, contactos, contactos_cargados, sin_inmueble, personas, personas_en_otro_portal, primer_origen, costo, costo_por_contacto, costo_distribuido (false: el gasto es de la empresa), por_operacion{arriendo, venta, sin_identificar}|null, empresa{impresiones, visitas, contactos, costo}, alcance{cifra: empresa u operacion}, carga{estado (completo, parcial, sin_carga), solicitados[], recibidos[], pendientes[], con_cifras[], con_contactos[], mes_en_curso, ultima_carga}}, por_operacion, personas, personas_en_varios_portales, meta',
  ],
  'reportes/llamadas/descartes' => [
    'descripcion' => 'Qué pasó con cada llamada de arriendo o venta: con tarea, pendiente, descarte validado o histórico sin causa (cuatro estados excluyentes que suman las recibidas). Con corte lee cómo estaba ese día y con comparar_corte dice qué cambió entre los dos, por ID. A los descartes de antes no se les pone causa. Sin base una tasa es null, nunca cero. Sin nombres de clientes, teléfonos ni textos. Pide token o sesión; el detalle, solo gerencia.',
    'parametros' => ['desde' => 'Llamadas desde, AAAA-MM-DD (por defecto, enero del año)', 'hasta' => 'Hasta, AAAA-MM-DD', 'corte' => 'Cómo estaban ese día, AAAA-MM-DD (por defecto, ahora)', 'comparar_corte' => 'Otro corte, para ver qué cambió', 'operacion' => 'arriendo o venta (sin ella, las dos y las mixtas)', 'incluir_mixtas' => '1 para sumar «Arriendo o venta» a la operación pedida', 'medio' => 'Portal o medio, como está en la llamada',
      'estado_descarte' => 'con_tarea, pendiente, validado o historico', 'causa' => 'C01-C08, A01-A05 o V01-V05', 'version_catalogo' => 'Versión de los motivos', 'id_empleado' => 'Consultor o lista; sin_asignar', 'rol' => 'Con token: gerencia (por defecto), equipo o consultor', 'incluir_detalle' => '1 para añadir las llamadas por ID (gerencia)', 'limit' => 'Llamadas por página (500 máximo)', 'cursor' => 'paginacion.siguiente_cursor'],
    'respuesta' => 'success, version, generado, corte, filters, catalogo, cobertura, total, por_mes[], por_funcionario[] (con sin_asignar), por_medio[] {recibidas, con_tarea, tareas_creadas, tareas_vinculadas, pendientes, por_aprobar, descartes_validados, historicos_sin_causa, descartes_nuevos, descartes_sin_soporte, pendientes_sin_responsable, visitas_solicitadas, visitas_sin_gestion, correcciones_exigibles, correcciones_a_tiempo, correcciones_vencidas, duplicados, pruebas, tasas{descarte_bruto, descarte_historico_observado, causa_documentada, correcciones_a_tiempo, base}}, por_causa[] {causa, nombre, cierra, validados, pendientes, con_tarea, por_responsable{}}, discrepancias{conteos{tarea_sin_merecer, merece_sin_tarea, tarea_eliminada, misma_tarea, tarea_de_otro_mes, otra_operacion, otro_medio}, ids}, comparacion{corte_anterior, cambios, por_motivo{}, filas[]}, paginacion, detalle[], meta',
  ],
  'reportes/portales/visitas' => [
    'descripcion' => 'Citas con el cliente por canal y mes de la búsqueda: realizadas, canceladas, sin cerrar y programadas por separado, búsquedas con al menos una realizada y cuántas cerraron. Solo totales, sin descargar el detalle de tareas. null = el calendario no cubre ese mes; 0 = lo cubre y no hay. Pide token (rol gerencia) o sesión de administrador.',
    'parametros' => ['tema' => 'Arriendo (por defecto) o Venta', 'desde' => 'Mes inicial de la búsqueda AAAA-MM (por defecto enero)', 'hasta' => 'Mes final AAAA-MM (por defecto el actual)', 'rol' => 'Con token: solo gerencia'],
    'respuesta' => 'success, version, generado, filters, estado (disponible, sin_tablas), calendario_desde, total, canales[] {canal, portal|null, busquedas, canal_confirmado, con_cita, realizadas, canceladas, sin_cerrar, programadas, busquedas_con_realizada, cerraron, cerraron_sin_visita_registrada, ausencias (null: no se registra), cobertura (completa, parcial, sin_informacion, sin_base), busquedas_con_realizada_pct, cierre_con_visita_pct}, por_mes[] {mes, canales[]}, meta',
  ],
  'reportes/portales/origen' => [
    'descripcion' => 'Por qué canal llegó primero cada búsqueda de arriendo o venta, con sus estudios, aprobaciones y entregas, frente al medio que quedó en la tarea. Marca aparte las que no se pueden confirmar. Con los contratos registrados da el costo por búsqueda y por entrega de cada portal. No devuelve datos personales ni códigos de tareas. Pide token (rol gerencia) o sesión de administrador.',
    'parametros' => ['tema' => 'Arriendo (por defecto) o Venta: nunca se mezclan', 'desde' => 'Mes inicial de creación de la tarea AAAA-MM (por defecto enero)', 'hasta' => 'Mes final AAAA-MM (por defecto el actual)', 'rol' => 'Con token: solo gerencia'],
    'respuesta' => 'success, version, generado, filters, estado (disponible, sin_calcular, sin_tablas), total{busquedas, estudios, aprobadas, entregas, confirmadas, sin_confirmar, sin_contacto, sin_calcular, otro_canal_primero, con_contactos_cargados}, canales[] {canal, portal|null, por_tarea, entregas_por_tarea, primero, estudios, aprobadas, entregas, asiste, sin_confirmar, sin_contacto, costo, costo_por_busqueda, costo_por_entrega}, meta',
  ],
  'reportes/portales/cupos' => [
    'descripcion' => 'Cupos internos de destacados por producto (Finca Raíz Silver, Gold y Black; Ciencuadras Ascendidos y Destacados; Proppit; Mercado Libre): límite configurado, asignados a funcionarios, inmuebles marcados y solicitudes pendientes. Incluye el saldo de destacados que informa Finca Raíz, el resultado de los que el panel activó solo y los contratos registrados en el panel de portales: lo pagado, la vigencia, el comprobante y lo usado de cada producto. Sin contrato registrado, contratados, consumidos y uso_pct salen null. Trae las alertas que piden una decisión y, con desde y hasta, lo usado día por día y la ocupación (cupos-día usados ÷ contratados). Pide token (rol gerencia) o sesión de administrador.',
    'parametros' => ['desde' => 'Día inicial del historial AAAA-MM-DD (sin él, historial sale null)', 'hasta' => 'Día final AAAA-MM-DD (por defecto hoy; máximo un año)', 'rol' => 'Con token: solo gerencia'],
    'respuesta' => 'success, version, generado, filters, alertas[] {nivel (rojo, ambar, gris), tipo (exceso, libres, por_perder, por_vencer, vencido, sin_contrato, sin_valor, lectura_atrasada), portal, nombre, producto, cantidad, fecha, texto}, historial{desde, hasta, registra_desde, ocupacion[] {portal, nombre, clave, producto, ciclo, dias_con_dato, dias_sin_dato, dias_con_exceso, cupos_dia_contratados, cupos_dia_usados, ocupacion_pct, gastados}, dias[] {dia, portal, id_contrato, clave, producto, ciclo, contratados, usados, libres, uso_pct, rechazados, pendientes, fuente, fecha}}|null, productos[] {clave, portal, producto, unidad (cupo_simultaneo, ascenso_por_uso), limite_interno, asignados, sin_asignar, marcados{publicos, no_publicos}, solicitudes_pendientes, contratados, consumidos, saldo (solo Finca Raíz), uso_pct, estado (pendiente_contrato, saldo_del_proveedor, contrato_registrado)}, contratos[] {portal, nombre, plan, cuenta, inicio, fin, dias_restantes, estado (vigente, por_vencer, vencido, por_empezar, sin_fecha), costo, cobro (total, mensual), costo_mensual, comprobante, productos[] {clave, producto, ciclo (mes, contrato, a_la_vez), contratados, usados, libres, exceso, uso_pct, fuente (portal, visto, registrado), fecha, renueva, sin_usar_proyectado}}|null, activacion_automatica[] {clave, enviados, confirmados, rechazados, en_revision, ultima}|null, proveedores[] {portal, cupo{fecha, fuente, paquetes[] {paquete, producto, unidad, inicio, fin, contratados, consumidos, saldo, uso_pct, revisar_exceso}}|null}, meta',
  ],
  'reportes/avisos' => [
    'descripcion' => 'Informe de avisos (retoques y nuevos): total, series mensual, anual y acumulada y distribución por funcionario y otros grupos.',
    'parametros' => ['year' => 'Año (por defecto el actual)', 'month' => 'Mes (0 = todo el año)', 'tipo_aviso' => 'Nuevo o Retoque'],
    'respuesta' => 'success, total_year, serie_mensual, serie_anual, serie_acumulado, por_funcionario, filters, por_<grupo>',
  ],
  'reportes/tickets' => [
    'descripcion' => 'Informe de tickets (tareas): totales, series, distribución por estado, tema, departamento, medio y funcionario, atrasos y, si se pide, cumplimiento de SLA.',
    'parametros' => ['temas' => 'Lista de temas separada por comas (o tema)', 'estados' => 'Lista de estados (o estado)', 'departamentos' => 'Lista de departamentos (o departamento)', 'creadores_por' => 'Lista de creadores (o creador_por)', 'exclude_temas' => 'Temas a excluir, separados por comas', 'include_cumplimiento' => '1 para calcular el cumplimiento de SLA', 'cumplimiento_all_years' => '1 para cumplimiento de todos los años', 'cumplimiento_limit' => 'Máximo de filas de detalle de cumplimiento (200)'],
    'respuesta' => 'success, total_year, serie_mensual, serie_anual, por_funcionario[] (funcionario, total, id_empleado: el del grupo si es uno solo, si no null), por_funcionario_estado, filters, atrasos_*, abiertas_stock_total, postergadas_stock_total, sla_config, cumplimiento* (si se pide), por_motivo_desistimiento, por_<grupo>. Solo con tema=Venta: recuperacion_mensual[] {mes (AAAA-MM de la primera intervención), funcionario (null = consolidado; si no, el nombre tal como sale en por_funcionario), id_empleado, intervenidas (búsquedas únicas de compradores sin respuesta con una intervención verificada), vendidas (venta registrada después de la intervención y antes del corte)}: una fila consolidada y una por responsable en cada mes, solo meses cerrados; no sumar el consolidado con las personas; se omite si no hay intervenciones verificables. recuperacion_estado{estado (sin_registro, pendiente, con_datos), corte, cuadra, excluidas{estado_excluido, venta_anterior}, nota}',
  ],
  'reportes/tickets/cerrar' => [
    'descripcion' => 'Cierra un ticket: pone estado = Cerrado y, si se envían, sus estados comercial y administrativo.',
    'parametros' => ['_ID' => '_ID del ticket (también id_ticket, ticket_id o id)', 'estado_comercial' => 'Nuevo estado comercial', 'estado_administrativo' => 'Nuevo estado administrativo'],
    'respuesta' => 'success, message, ticket{_ID, id_ticket, estado, estado_comercial, estado_administrativo}',
  ],
  'reportes/tickets/conversion' => [
    'descripcion' => 'Conversión de tareas de Arriendo (tema ARRIENDO) en estudio, aprobación, colocación y cierre: embudo por cohorte de tareas creadas en el periodo, producción del periodo (cierres y entregas) y desgloses. Respuesta en caché (15 min si el periodo incluye el mes en curso, 6 h si está cerrado).',
    'parametros' => [
      'year' => 'Año (por defecto el actual)',
      'month' => 'Un solo mes (se ignora si llegan month_from y month_to)',
      'month_from' => 'Mes inicial del rango',
      'month_to' => 'Mes final del rango',
      'id_empleado' => 'Solo las tareas de ese funcionario (todo el informe)',
      'sin_cache' => '1 para recalcular sin usar la caché',
    ],
    'respuesta' => 'success, year, tipo (arriendo), totales{total_tickets, tickets_con_estudio, tickets_con_estudio_aprobado, aprobados_colocados, aprobados_abiertos, negocios_cerrados, entregados, en_proceso, tickets_cerrados, postergados, cierres_registrados, cierres_aprobados, cierres_realizados, produccion_resultados, produccion_entregas, tasa_estudio, tasa_conversion, tasa_conversion_real, tasa_entrega …}, serie_mensual[] (month + mismas claves), por_funcionario[] (funcionario, id_empleado + mismas claves), por_estado_comercial, por_funcionario_estado_comercial, motivos_embudo, detalle[] (siempre vacío: el detalle por tarea está en reportes/tickets/conversion/detalle), meta{tipo_label, outcome_label, production_label, cohort_definition, provisional_months}, filters',
  ],
  'reportes/tickets/conversion/detalle' => [
    'descripcion' => 'Recorrido de cada búsqueda de arriendo (o de venta con tema=Venta: nunca se mezclan), una fila por tarea (en Arriendo, mismo universo y vínculos tarea → estudio → contrato que reportes/tickets/conversion), paginado con cursor. Solo lectura. Pide siempre token de servidor o sesión: una sesión que no es de administrador solo ve sus tareas. Sin teléfonos, correos, documentos, nombre del cliente ni textos de respuestas o notas: el contacto va seudonimizado. Lo que el panel no registra sale en null.',
    'parametros' => [
      'year' => 'Año de creación de la tarea (por defecto el actual)',
      'month' => 'Un solo mes (se ignora si llegan month_from y month_to)',
      'month_from' => 'Mes inicial del rango',
      'month_to' => 'Mes final del rango',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD; reemplaza year y meses)',
      'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)',
      'tema' => 'Arriendo (por defecto) o Venta. Otro valor: 400',
      'compradores' => '1 para quitar captaciones, recaptaciones y duplicados (solo búsquedas de compradores o arrendatarios)',
      'id_empleado' => 'Asesor o lista separada por comas; sin_asignar = tareas sin asesor',
      'rol' => 'Con token: gerencia (por defecto, todo), equipo (exige la lista de id_empleado) o consultor (exige un id_empleado)',
      'estado_comercial' => 'Lista de estados comerciales (incluye cerrados y trasladados si se piden)',
      'estado' => 'Lista de estados de la tarea (Nuevo, En proceso, Postergado, Cerrado…)',
      'estado_administrativo' => 'Lista de estados administrativos',
      'medio' => 'Canal (medio de la tarea), lista separada por comas',
      'grupo' => 'Grupo del embudo: en_gestion, por_aclarar, entregada, vendida (Venta), postergada, perdida, excluida',
      'conciliacion' => 'coincide, entregado_sin_vinculo, vinculado_otro_estado o sin_entrega',
      'id_ticket' => 'Una o varias tareas (_ID), separadas por comas',
      'cursor' => 'Último _ID recibido (paginacion.siguiente_cursor)',
      'limit' => 'Filas por página (100 por defecto, máximo 500)',
      'incluir_calidad' => '1 para añadir calidad_demanda: en qué campo está el barrio y el canon en todo el filtro y por mes, y cuánto se extrae del texto',
      'incluir_ubicacion' => '1 para saber en qué territorio está cada búsqueda',
      'ficha_al' => 'AAAA-MM-DD: la ficha del cliente como estaba al final de ese día (sin él, la de hoy)',
      'recurrentes' => '1 para recibir solo las tareas de contactos con dos o más búsquedas en el filtro (el resumen queda sobre ellas)',
      'incluir_llamadas' => '1 para añadir llamadas_vinculadas, intermediacion e inmuebles_busqueda a cada fila. Solo gerencia: con rol equipo o consultor responde 403',
      'incluir_oferta' => '1 para calcular demanda.oferta_compatible_al_solicitar con la cobertura histórica de la oferta (lee todo el inventario: pídalo solo si lo usa)',
    ],
    'respuesta' => 'success, version, tipo (arriendo o venta), tema (Arriendo o Venta), generado (ISO 8601 con zona), corte{fecha_corte, periodo_abierto, meses_cerrados_hasta (inicio del mes en curso), actualizacion, nota}, filters, paginacion{limit, cursor, siguiente_cursor, total (tareas únicas del filtro), en_pagina, orden}, resumen{recurrentes{contactos, busquedas, tareas, por_base{tel, cli, mail}, nota; con incluir_llamadas=1 además intermediacion{comisionistas_comprobados, comisionistas_declarados, no_comisionistas, por_confirmar}, contactos_con_entrega, contratos_entregados, contactos_con_la_misma_llamada}, tareas, tareas_sin_excluidas, busquedas_unicas, sin_asesor, por_grupo{en_gestion, por_aclarar, entregada, vendida, postergada, perdida, excluida}, conciliacion{coincide, entregado_sin_vinculo, vinculado_otro_estado, sin_entrega}, por_estado_comercial[], por_asesor{asesores[] (id_empleado, nombre, tareas, busquedas_unicas, por_grupo, conciliacion, causas{declarada, inferida, desconocida}), empresa, cuadra, nota}, universos{embudo{universo, tareas, con_estudio, con_aprobado, colocadas, motivos_embudo{sin_estudio|sin_aprobado|sin_colocar: {total, esperado, cuadra, por_tipo, categorias[]}}}, cierres{universo, tareas_cerradas, por_tipo, por_causa[]}, regla, comparar}, demanda_por_barrio{busquedas, con_barrio, sin_preferencia, desde_anuncio, sin_dato, barrios[] {barrio, clave, busquedas}, nota} (cada búsqueda suma una vez en cada barrio pedido y una vez en con_barrio)}, calidad_demanda{totales, por_mes[], origen, rango_canon}|null (con incluir_calidad=1), diccionario{estado_tarea[], estado_comercial[], estado_administrativo[] (valor, total), catalogo_comercial, grupos_embudo}, filas[] {id (_ID estable), id_busqueda, id_necesidad (opaco; el mismo en las búsquedas de arriendo y de compra que el equipo marcó como una sola necesidad), necesidad_en_otra_operacion, y con incluir_ubicacion=1: ubicacion{clase (zona_unica, alternativas, sin_zona), fuente (declarada, notas, anuncio), preferencia, tipo, nombres, lugares[] {texto_original, clave, estado, motivo, municipio, tipo_territorial, barrio_ids[], id_poligono, barrio_oficial, observados[]}, version_capa, cerrada}, operacion{solicitada, vigente, al_corte (con ficha_al, la de ese día), cambios[]{fecha, de, a}}, calificacion{estado (calificada, calificada_con_excepcion, pendiente), completa, version_reglas, reglas_desde, campos_pendientes[], pendiente_desde, calificada_desde, excepcion{fecha, id_empleado}|null}|null (captaciones y duplicados), ticket_anterior, ticket_destino, creada, tema, canal (= medio de la tarea, tal como está guardado), medio (el mismo, con su nombre de la lista), medio_primer_contacto (medio del primer contacto confirmado de la búsqueda, igual en todas sus tareas; null si no se sabe el orden), primer_contacto{estado (confirmado, sin_confirmar, sin_contacto, sin_calcular), asistencias[]}, origen{codigo, nombre, familia, fuente (correccion, primer_contacto, medio_de_la_tarea)} (dónde nos conoció; codigo null = por confirmar), canal_contacto{codigo, nombre, fuente} (por dónde escribió), id_cliente_anonimo (= contacto.ref: la misma persona en todas sus tareas), y con incluir_llamadas=1: llamadas_vinculadas[] {id, fecha|null, estado_fecha (real, inferida, desconocida), motivo, medio, relacion (origen, previa, anterior, posterior, sin_fecha), vinculo (coincide, solo_llamada, solo_tarea), id_tarea_en_llamada, es_comisionista (true, false; null = sin confirmar), origen_marca (automatico, declaracion, verificacion, sin_respuesta, sin_registro), valor_registrado, fecha_marca, fecha_validacion (solo si se comprobó), inmueble{ref, codigo_inmueble, tipo, barrio, ficha}}, intermediacion{es_comisionista, origen_marca, fecha_validacion, id_llamada, contradictoria}, inmuebles_busqueda{consultado{ref, codigo_inmueble, tipo, barrio, ficha{tipo, barrio, comprobada}|null}, cotizados[], entregados[] {id_contrato (opaco), fecha, ref, codigo_inmueble, ficha, es_el_consultado}, discrepancias[] {campo, contra (llamada, ficha), en_tarea, en_llamada o en_ficha, id_llamada}}, oferta_al_solicitar{fecha, verificada, compatibles (null si no se puede comprobar), corte, version, faltantes[], motivos_descarte{motivo: inmuebles}, publicados_en_barrio_y_tipo, por_comprobar, requisitos{fuentes{dato: llamada, ficha_del_cliente o tarea}, confirmado_en}}, sucursal, contacto{ref (seudónimo), base}, responsable{id_empleado, nombre}|null, asignaciones[] {evento, fecha, de, a, inicial, con_motivo}, estado{tarea, comercial, administrativo, comercial_anterior, grupo, conciliacion}, cierre{fecha, origen_fecha, motivo, causa, subcausa, respaldo, tipo_causa (declarada, inferida, desconocida), causa_declarada, causa_inferida{causa, subcausa, motivo, etapa, fuente, evidencia, confianza, requiere_revision, codigo_principal}, evidencia, id_cierre, codigo_principal (inventario, precio, ubicacion, caracteristicas, desactualizado, demora, seguimiento, competencia, directa, requisitos, desistimiento, pendiente; null si es un silencio, un negocio o solo hay causa inferida), motivo_codigo (M00-M26 del panel), causas_secundarias[], causa_dicha_por (cliente, consultor, aseguradora), causa_confirmada_cliente (código, solo si respondió la encuesta de ese cierre), fecha_confirmacion, respuesta_cliente{motivo, coincide, fecha}|null, sin_respuesta (true, false; null = solo indicio)}|null, resultado_busqueda{estado (negocio, perdida, sin_respuesta, postergada, abierta, por_aclarar, excluida), fecha_corte, fecha_resultado, id_cierre, id_tarea, negocio_vinculado, id_negocio, fecha_ejecucion, reabierta, recuperable (false si pidió no ser contactado; null = no se sabe), proxima_gestion} (de la búsqueda completa hoy, igual en todas sus tareas), motivo_embudo{etapa, categoria, submotivo, tipo (declarada, inferida, desconocida, abierta), evidencia{evento, campo}}|null, postergacion{motivo, fecha_retomar, reactivaciones, ultima_reactivacion}, demanda (solo requisitos del cliente){atributos{dato: aplica (true, false; null = aún no se sabe), necesario, estado (confirmado, sin_preferencia, por_confirmar, no_aplica, sin_dato), prioridad (indispensable, negociable, sin_preferencia), fuente (ficha_del_cliente, tarea_o_llamada, anuncio, texto, reglas), fecha}, flexibilidad_presupuesto (fijo, ampliable, por_confirmar; null = sin dato), tope_flexible_cop (máximo total, con la misma administración, moneda y periodo del presupuesto), finalidad_compra (vivienda_propia, inversion, uso_propio_comercial, otra, por_confirmar; no_aplica en arriendo; null = sin dato), finalidad_compra_detalle, sector_economico{codigo (división CIIU Rev. 4 A.C.), nombre, detalle}|null, area_clase (privada, construida)|null, canon_incluye_administracion_estado (si, no, no_sabe)|null, origen_busqueda (anuncio o independiente), tipo_inmueble (null si nace de un anuncio), tipo_inmueble_consultado, destinacion, uso, barrios[] (= barrios_pedidos), barrios_pedidos[], barrios_pedidos_claves[], preferencia_barrio (expresada, sin_preferencia, no_registrada), barrio_principal (null si nace de un anuncio), barrios_alternativos[], barrios_aceptados[] {barrio, clave, barrio_ids[], principal} (una búsqueda con varios sigue siendo una), canon_minimo, moneda, anuncios_relacionados[] {ref, relacion (consultado, cotizado)}, estratos_aceptados[], habitaciones, banos, parqueaderos (mínimos), area_m2, area_m2_minima, area_m2_maxima, amoblado (true, false, indiferente), caracteristicas_especiales[], urgencia_dias (desde la creación), plazo_compra, forma_pago, financiacion_preaprobada, confirmacion{fuente, actualizada_en, campos{<campo>: {estado (obligatorio, deseable, sin_preferencia, no_aplica, por_confirmar), fecha}}, por_confirmar[]} (salen de la ficha del cliente del panel; null si nadie la llenó, nunca cero por falta de dato), inmueble_consultado, barrio_inmueble_consultado, barrios_ofrecidos[], canon_tope (tickets.presupuesto o llamadas.presupuesto; nunca el precio de un anuncio), canon_tope_fuente, canon_tope_descartado, canon_incluye_administracion, canon_cotizado{minimo, maximo, inmuebles_con_precio, administracion_minima, administracion_maxima}, precio_compra_minimo, precio_compra_maximo (solo con tema=Venta, pesos totales; canon_minimo y canon_tope se conservan ahí por compatibilidad), requisitos, fecha_mudanza, mudanza_inmediata (null si el Si venía puesto por el formulario), mudanza_inmediata_origen (declarada, por_confirmar, valor_por_defecto_del_formulario), inventario_compatible_al_buscar, precio_minimo_disponible, alternativas_presentadas[], extraidos_de_texto[] {campo, valor, confianza, fuente, fecha, evento, requiere_revision} (indicios hasta validarlos; nombrar el barrio del anuncio no es barrio_pedido), oferta_compatible_al_solicitar{estado (calculado, pendiente), motivo, disponibles, inciertos, dentro_del_tope, precio_minimo, criterio}|null (con incluir_oferta=1; con él también inventario_compatible_al_buscar y precio_minimo_disponible)}, ultimo_contacto_efectivo{fecha, canal, evento}|null, proxima_accion{tipo, fecha_compromiso, responsable, evento}|null, hitos{solicitud, tarea_creada, asignacion, primer_intento_humano, primera_respuesta_efectiva (sin visitas), primer_contacto_efectivo (respuesta o visita), primera_respuesta_automatica, primera_cotizacion, primera_cita, primera_visita, primer_estudio, primera_decision, aprobacion, contrato, entrega, ultima_reactivacion, ultimo_contacto_efectivo, primera_intervencion; con tema=Venta además primera_propuesta, primer_seguimiento, oferta, financiacion, pausa_acordada, primera_reactivacion, desistimiento, venta_confirmada}, hitos_evidencia{<hito>: {fecha, evento, tipo_evento, fuente, tipo_hora (real, inferida, desconocida), estado (con_fecha, sin_fecha, sin_evento, sin_fuente: el panel no lo registra), evidencia (directa, indirecta, solo_estado)}}, conteos{estudios, inmuebles_cotizados, cotizaciones, citas, citas_canceladas, citas_incumplidas, visitas, llamadas_salientes, respuestas_automaticas, intervenciones}, controles{cotizacion_antes_de_visita, visitas_sin_cotizacion_previa[], entrega_por_estado, entrega_vinculada, venta_por_estado, venta_registrada}, actualizacion{fecha, origen, dias_habiles_sin_actualizar, sla}, enlace_historial, revision_sugerida[] {motivo, evidencia[]}}, meta. Sin acceso: 401; rol mal formado: 400',
  ],
  'reportes/demanda/oferta' => [
    'descripcion' => 'De cada búsqueda de arriendo o de compra: si había inmuebles nuestros que le servían el día que pidió, si se cotizó y se volvió a contactar a tiempo, y si se cerró. Por mes y por responsable, con lo que pidieron y no había. Lo que no se puede comprobar va como por_verificar con el dato que falta, nunca como sin oferta. Mismo universo que reportes/demanda/caracterizacion. Solo agregados. Pide token o sesión; un consultor ve solo lo suyo.',
    'parametros' => [
      'tema' => 'Arriendo (por defecto) o Venta', 'year' => 'Año de creación de la tarea', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD)', 'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)', 'medio' => 'Canal (medio de la tarea), lista', 'id_empleado' => 'Asesor o lista; sin_asignar = sin asesor',
      'rol' => 'gerencia, equipo o consultor (con token)',
    ],
    'respuesta' => 'success, version, tema, generado, corte, filters, plazos{cotizar_horas, seguir_horas} (horas de la jornada comercial), total{busquedas, con_oferta, sin_oferta, por_verificar (suman busquedas), cotizadas, cotizadas_con_hora, cotizadas_a_tiempo, por_seguir, con_seguimiento, seguidas_a_tiempo, cerradas}, por_oferta{con_oferta, sin_oferta, por_verificar: {busquedas, cerradas}}, por_mes[] {mes, y las mismas}, por_asesor[] {id_empleado, nombre, y las mismas}, faltantes[] {dato, busquedas}, motivos_sin_oferta[] {motivo, busquedas}, pedido_sin_oferta[] {tipo, barrio, busquedas} (hasta 60), visitas{visitas, con_inmueble (del reporte de la visita), agendadas_con_inmueble}, ofertas_compra{presentadas, aceptadas, busquedas}, gestiones{canal: total}, historial_precios_desde, meta',
  ],
  'reportes/demanda/territorio' => [
    'descripcion' => 'Mapa de demanda (SKC 2.2.2): búsquedas únicas de arriendo o de compra por territorio de MIDAS, con su participación y su rango, y las que no se pueden ubicar con su estado y su motivo. Es la única cuenta de demanda por barrio: la usan el Mapa de cobertura del panel comercial y Gestión Financiera. Mismo universo que reportes/tickets/conversion/detalle con compradores=1. Solo agregados. Pide token o sesión; un consultor ve solo lo suyo.',
    'parametros' => [
      'tema' => 'Arriendo (por defecto) o Venta', 'year' => 'Año de creación de la tarea', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD)', 'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)', 'medio' => 'Canal (medio de la tarea), lista', 'id_empleado' => 'Asesor o lista; sin_asignar = sin asesor',
      'rol' => 'gerencia, equipo o consultor (con token)', 'tipo' => 'Tipo de inmueble que busca; la base pasa a ser la de ese tipo',
    ],
    'respuesta' => 'success, version, tema, generado, corte{…, meses_cerrados_hasta}, filters, capa{version, nombre, municipio{codigo_dane, nombre}, territorios, geometria (la ruta con los polígonos)}, tareas, base{busquedas, zona_unica, ubicadas, pendientes, con_alternativas, sin_zona, sin_preferencia}, antes_de_homologar{zona_unica, con_alternativas}, ubicadas_por{coincidencia_exacta, alias_aprobado, aproximada, observada}, bandas{unmatched, lt1, 1to3, gte3: {nombre, zonas, busquedas}}, territorios[] {id_poligono, nombre, tipo, localidad, busquedas, participacion_pct, banda|null, fuentes{declarada, notas, anuncio}, en_alternativas, tipos[] {tipo, busquedas}, nombres[] {texto_original, estado}, cierres_vinculados, oferta_hoy}, sin_demanda_identificada, pendientes[] {nombre, clave, estado (sector_pendiente, zona_amplia, otro_municipio, ambiguo, sin_geometria), motivo, municipio, barrio_ids[], busquedas, fuentes{}, observados[] {id_poligono, nombre}}, alternativas[] {lugares[], busquedas} (hasta 60), alternativas_total, oferta_corte, tipos[] {tipo, busquedas}, meta',
  ],
  'reportes/demanda/caracterizacion' => [
    'descripcion' => 'Qué piden las búsquedas de arriendo o de compra y cuánto se conoce de cada característica (tipo, barrio, presupuesto, destinación, cuándo lo necesita, habitaciones, baños, parqueaderos, área, estrato, amoblado, características y, en Venta, forma de pago), por mes. Separa lo que dijo el cliente (declarado) de lo que sale del texto (indicio), del inmueble por el que preguntó (anuncio) y de lo que no se sabe. Mismo universo que reportes/tickets/conversion/detalle con compradores=1; cada búsqueda cuenta una vez, con su tarea más reciente del período. Solo agregados: sin filas ni datos de contacto. Pide token o sesión; un consultor ve solo lo suyo.',
    'parametros' => [
      'tema' => 'Arriendo (por defecto) o Venta', 'year' => 'Año de creación de la tarea', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD)', 'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)', 'medio' => 'Canal (medio de la tarea), lista', 'id_empleado' => 'Asesor o lista; sin_asignar = sin asesor',
      'rol' => 'gerencia, equipo o consultor (con token)', 'ficha_al' => 'AAAA-MM-DD: la ficha del cliente como estaba ese día',
      'incluir_necesidades' => '1 para contar una sola vez las necesidades que admiten arriendo y compra',
    ],
    'respuesta' => 'success, version, tema, generado, corte, filters, tareas, busquedas, busquedas_con_ficha, presupuesto{con_dato, percentil_25, mediana, percentil_75, moneda}, caracteristicas[] {clave, nombre, declarado, indicio, anuncio, sin_dato (suman busquedas), cobertura_pct (declarado), por_mes[] {mes, busquedas, declarado, cobertura_pct}, valores[] {valor, busquedas, declarado, indicio, anuncio} (hasta 40; una búsqueda puede sumar en varios), valores_total, no_aplican, sin_definir, aplicables, cobertura_aplicables_pct}, calificacion{busquedas, calificadas, con_excepcion, pendientes (las tres suman busquedas), completas, por_mes[] {mes, y las mismas}, faltantes[] {campo, nombre, busquedas}, version_reglas, reglas_desde}, necesidades{arriendo, venta, en_ambas, unicas}|null (con incluir_necesidades=1), fiable_desde{dato: fecha}, meta',
  ],
  'reportes/tickets/conversion/eventos' => [
    'descripcion' => 'Cronología de las búsquedas de arriendo: eventos con ID único, ID de búsqueda, fecha y hora ISO 8601 con zona (null si no hay dato histórico), actor y canal. Llamada o solicitud digital, creación, asignaciones, intentos humanos, respuestas efectivas y automáticas (separadas), cambios de estado, reactivaciones, cotizaciones por inmueble (con detalle.envio{correo, whatsapp}{estado (enviado, en_cola, fallido, no_enviado, null sin registro), fecha} y detalle.envio_confirmado: crear la cotización no prueba que salió), citas (creada, reprogramada, cancelada, incumplida), visitas realizadas, estudios y decisiones, contrato, entrega, hoja de cierre, seguimientos del supervisor, intervenciones de recuperación verificadas (intervencion_sin_respuesta: hora real, precisión minuto o segundo) y, en Venta, venta confirmada. Cada tarea sale una vez con su historial completo (también lo ocurrido después del período, aunque cambie el mes) y su búsqueda original (id_busqueda). Mismos filtros, acceso y paginación (por tarea) que reportes/tickets/conversion/detalle.',
    'parametros' => [
      'year' => 'Año de creación de la tarea', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD)', 'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)', 'tema' => 'Arriendo (por defecto) o Venta', 'compradores' => '1 para quitar captaciones, recaptaciones y duplicados',
      'id_empleado' => 'Asesor o lista; sin_asignar = sin asesor', 'rol' => 'gerencia, equipo o consultor (con token)',
      'estado_comercial' => 'Lista de estados comerciales', 'estado' => 'Lista de estados de la tarea', 'estado_administrativo' => 'Lista de estados administrativos',
      'medio' => 'Canal', 'grupo' => 'Grupo del embudo', 'conciliacion' => 'Conciliación de entregas', 'id_ticket' => 'Tareas (_ID)',
      'cursor' => 'Último _ID de tarea recibido', 'limit' => 'Tareas por página (100, máximo 500)',
      'incluir_llamadas_sin_tarea' => '1 para añadir las llamadas del tema que no dieron tarea, con su motivo',
      'limite_llamadas' => 'Máximo de llamadas sin tarea (500, máximo 2000)',
    ],
    'respuesta' => 'success, version, tipo (arriendo o venta), tema, generado, corte{…, meses_cerrados_hasta}, filters, paginacion, eventos[] {id (único: tk:, ll:, h:, n:, cot:, cal:, est:, con:, cie:, log:, seg:, int:, ven:), id_tarea, id_busqueda, tipo, ts (unix o null), fecha (ISO 8601 o null), tipo_hora (real, inferida, desconocida), precision (hora, dia; minuto o segundo en una intervención), actor{tipo (funcionario, cliente, sistema, aseguradora, ia), id_empleado, nombre, rol (supervisor en una intervención), agente (ia)}, canal, automatico, fuente, detalle (accion, actor_tipo, id_busqueda, responsable y evidencia{tipo, id} en una intervención; inmueble y fecha_venta en una venta confirmada; relacion en llamadas: origen, previa, anterior, posterior, sin_fecha; de/a en asignaciones y cambios de estado, inmuebles[] y evidencia en cotizaciones, programada_para e inmueble en citas, evidencia en visitas, resultado en decisiones, contestada en llamadas)}, llamadas_sin_tarea{total, limite, filas[] {id, tipo, fecha, canal, actor, motivo, contacto}}|null, tipos_evento{}, meta',
  ],
  'reportes/tickets/conversion/tiempos' => [
    'descripcion' => 'Tiempos de atención de las búsquedas de arriendo por tramo (asignación desde la llamada de origen, primer intento, primera respuesta efectiva, contacto efectivo (respuesta o visita), cotización, cita, visita, estudio, decisión, entrega) en horas hábiles (lunes a sábado, sin festivos, sin el tiempo en Postergado). Mediana y percentil 90 de la selección, del equipo del mismo período y canal, y del mismo período del año anterior; cobertura, casos sin respuesta, vencidos y casos para revisión del supervisor (solo sugerencia: no cierra, reasigna ni sanciona). Los faltantes no se completan con cero.',
    'parametros' => [
      'year' => 'Año de creación de la tarea', 'month' => 'Un solo mes', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final',
      'desde' => 'Fecha de creación desde (AAAA-MM-DD)', 'hasta' => 'Fecha de creación hasta (AAAA-MM-DD)', 'tema' => 'Arriendo (por defecto) o Venta (los tramos son los de arriendo)', 'compradores' => '1 para quitar captaciones, recaptaciones y duplicados',
      'id_empleado' => 'Asesor o lista (el equipo se calcula sin este filtro)', 'rol' => 'gerencia, equipo o consultor (con token)',
      'estado_comercial' => 'Lista de estados comerciales', 'estado' => 'Lista de estados de la tarea', 'estado_administrativo' => 'Lista de estados administrativos',
      'medio' => 'Canal (también se aplica al equipo)', 'grupo' => 'Grupo del embudo', 'conciliacion' => 'Conciliación de entregas', 'id_ticket' => 'Tareas (_ID)',
    ],
    'respuesta' => 'success, version, tipo, generado, corte, filters, anio_anterior (filtros usados), tickets_unicos{seleccion, equipo, anio_anterior}, medicion{unidad, calendario, horario_habil, festivos, pausas, limites{tramo: {dias, origen}}, faltantes, origen_dias_actualizacion, comparaciones}, tramos{<tramo>: {desde, hasta, limite, seleccion, equipo, anio_anterior (cada uno: aplican, con_dato, cobertura, sin_respuesta_abiertas, sin_dato_cerradas, fechas_inconsistentes, ocurrio_sin_fecha, con_hora_inferida, vencidos, mediana_horas, p90_horas, mediana_dias, p90_dias), equipo_por_canal[] (canal + mismas claves)}}, por_asesor{asesores[] (id_empleado, nombre, tickets, tramos, hitos), empresa_tickets, cuadra, nota}, hitos_cobertura{seleccion, equipo (<hito>: con_fecha, sin_fecha, sin_evento, hora_inferida, evidencia{directa, indirecta, solo_estado})}, revision{nota, casos[] {id, tramo, horas, limite_horas, pendiente}}, meta',
  ],
  'reportes/tickets/calidad' => [
    'descripcion' => 'Cada cierre y postergación de una tarea comercial del tema pedido (Arriendo incluye «Arriendo o venta») guardado con el formulario «¿Qué pasó con el cliente?» del panel comercial (wp_scm_task_closures, desde el 21-dic-2026), con su encuesta de atención (wp_scm_surveys): lo que respondió el cliente frente a lo que se registró. Es el contrato de cartera (ServiceQuality): completo, meses_con_datos y total cuadran con filas. No entran las tareas repetidas o que siguen en otra (A01, A02). Pide token o sesión; con rol consultor solo lo propio y sin comentario.',
    'parametros' => [
      'tema' => 'Tema de la tarea (Arriendo por defecto); se devuelve igual', 'year' => 'Año del evento', 'month_from' => 'Mes inicial (1 por defecto)', 'month_to' => 'Mes final (12 por defecto)',
      'id_empleado' => 'Responsable o lista', 'rol' => 'gerencia (por defecto), equipo o consultor (con token)',
    ],
    'respuesta' => 'success, version, generado, tema, year, month_from, month_to, rol, id_empleado, completo (false si el panel aún no guarda cierres), total, meses_con_datos[] (desde el primer cierre guardado y hasta el mes actual; antes no es cero, no existía), datos_desde, configuracion{modo (apagada, prueba, activa), prueba_con, desde, minimo, momentos{}}, filas[] {mes, id_empleado (int, 0 = sin responsable), funcionario, evento (cierre:<id> o postergacion:<id>, único), accion, id_tarea, fecha, estado (pendiente, procesando, omitida, encolada, respondida, vencida, revisar_envio), acuse, sin_encuesta, motivo_sin_encuesta (no_contactar, no_creada), interno{resultado, motivo, pausa, alertas} (lo registrado en el vocabulario de la encuesta), registro{resultado_codigo (R01-R08), resultado, motivo, motivo_codigo (M00-M24, P01-P15), categoria, motivo_fuente, soporte, por_confirmar, pausa_acordada}, revisar, revisada, conclusion (corroborada, descartada, inconclusa), nota (1-5), cliente{respuesta, resultado, motivo, pausa, opciones, seguimiento, influencia, x0, x1}, contraste{resultado, motivo, pausa: coincide, difiere o sin_base}, enviada_en, respondida_en + comentario solo con rol gerencia}, meta',
  ],
  'reportes/negocios/cerrados' => [
    'descripcion' => 'Valor contratado por m² (SKC 2.4B.1): una fila por contrato de arrendamiento entregado o venta registrada, con los datos del cierre: barrio y polígono, tipo, destinación, estrato, amoblado, área construida, canon pactado sin administración, administración y precio de venta. De cada venta dice si está confirmada con su soporte y de dónde llegó el cliente, y trae aparte las que vendieron otros y las que están por conciliar. El canon y el área salen de la hoja de cierre y del mandato firmado, no del contrato de hoy (que cambia con cada incremento) ni de la ficha actual; lo que no se sabe al cierre es null. Con medianas y cobertura por mes, tipo, estrato, amoblado y barrio. Pide token o sesión; con rol consultor solo lo propio. Sin nombres, teléfonos ni direcciones.',
    'parametros' => ['linea' => 'arriendo o venta; sin él, las dos', 'tipo' => 'Tipo de inmueble (Apartamento, Casa, Local…)', 'year' => 'Año de la entrega o la venta', 'month_from' => 'Mes inicial (1 por defecto)', 'month_to' => 'Mes final (12 por defecto)', 'id_empleado' => 'Funcionario o lista', 'rol' => 'gerencia (por defecto), equipo o consultor (con token)',
      'incluir_negocios' => '0 para recibir solo los resúmenes', 'incluir_publicacion' => '1 para añadir a cada venta la publicación que terminó con ella (pesa más)', 'ejemplos' => '1 para recibir solo un negocio anónimo por línea'],
    'respuesta' => 'success, version, generado, filters, lineas[] {linea, nombre, total, por_mes[] {mes}, por_tipo[] {tipo}, por_tipo_estrato_amoblado[] {tipo, estrato, amoblado}, por_barrio[] {barrio, clave_barrio, id_poligono} (los escritos de dos formas van juntos); tipos[] (los del período, sin el filtro); cada uno con negocios, observaciones, mediana_m2, cuartil_1_m2, cuartil_3_m2, muestra_suficiente, mediana_canon, mediana_precio_venta, mediana_dias_desde_solicitud, con_dias; total y por_mes además cobertura{negocios, con_valor, con_area, con_valor_m2, con_estrato, con_amoblado, amoblamiento{amoblado, sin_amoblar, parcial, sin_confirmar}, con_barrio, con_busqueda, area_por_fuente}}; por_barrio trae también amoblamiento{}; en venta además conciliacion{propias, propias_confirmadas, propias_por_confirmar, valor_propias, con_origen, sin_origen, valor_con_origen, externas, pendientes, no_vendidas, anuladas}; negocios[] {id_negocio (contrato:, venta:; el mismo de ejecucion/mensual y de resultado_busqueda), id_ejecucion (_ID), id_cierre, codigo_inmueble (solo gerencia), datos_faltantes[] (sin_valor, sin_area, area_del_cierre_sin_comprobar, sin_tarea, sin_barrio, barrio_fuera_del_mapa, amoblado_sin_confirmar, sin_soporte, sin_origen), atribucion{origen, canal_contacto, primer_contacto, campana}|null, en venta intermediacion (propia), confirmada y pendiente (sin_soporte|null), linea, fecha_ejecucion, estado, id_tarea, id_busqueda, ref, id_empleado, barrio, clave_barrio, id_poligono, tipo, destinacion, estrato, amoblado (true, false, parcial o null), amoblamiento_estado (confirmado, por_confirmar), amoblamiento_fuente (inventario_de_entrega, ficha_al_cierre)|null, amoblamiento_fecha, amoblamiento_evidencia (inventario:id)|null, motivo_pendiente (sin_inventario_de_entrega, inventario_de_otro_contrato, inventario_sin_categoria, inventario_contradictorio, venta_sin_comprobar)|null, amoblado_ficha_hoy, area_m2, area_definicion, area_fuente (mandato_firmado, ficha_al_cierre), area_ficha_hoy, canon_mensual, administracion, canon_fuente (hoja_de_cierre, mandato, contrato), cobra_iva, precio_ofertado (venta; el publicado justo antes, o null), precio_venta, valor_m2, dias_desde_solicitud, dias_desde_publicacion, publicacion (venta, con incluir_publicacion=1) {estado (vinculada, por_confirmar), motivo (sin_publicacion, inicio_desconocido, se_retiro_por_otro_motivo, varias_ventas_en_la_misma_publicacion)|null, id_ciclo, id_publicacion, inicio, fin, motivo_fin, dias_publicado}}, ventas_por_conciliar[] {id_caso, clase (pendiente, externa, no_vendido, anulada), vendedor (propietario, otra, desconocido)|null, razon, fecha, fecha_rige (cierre_de_la_tarea, ultima_actualizacion_de_la_tarea, despublicacion), motivo_pendiente|null, conflictos[] (la_ficha_es_solo_de_arriendo, el_motivo_habla_de_arriendo), publicacion (con incluir_publicacion=1), id_tarea, ref, id_empleado, codigo_inmueble (solo gerencia)} (no suman en ningún total), meta. Con ejemplos=1: ejemplos{linea: negocio}',
  ],
  'reportes/negocios/recaudos' => [
    'descripcion' => 'Negocios que Mercadeo recuperó y qué falta para saber cuánto ingresaron (SKC 2.3B). Por línea: cada contrato o venta con su cadena comprobada (cómo se perdió, la intervención con su soporte, cuándo se reactivó y el negocio), desde qué día hay que conciliar sus cobros y hasta dónde los entregó Gestión Financiera, y cuántas intervenciones siguen en curso, no cuentan o están por aclarar, con la razón. Solo gerencia: token con rol gerencia o sesión de administrador. Sin nombres ni teléfonos.',
    'parametros' => ['linea' => 'arriendo o venta; sin él, las dos', 'rol' => 'gerencia (por defecto); los demás reciben 403'],
    'respuesta' => 'success, version, generado, registro_de_mercadeo_desde|null (null = en prueba o apagado en el panel comercial), moneda, lineas[] {linea, concepto (honorarios_administracion o comision_venta), intervenciones, negocios[] {id_negocio (contrato: o venta:, el de reportes/negocios/cerrados), fecha_negocio, id_tarea, id_tarea_perdida, id_empleado, perdida{id_evento, tipo, fecha}, intervencion{id, fecha, id_empleado, accion, evidencia{tipo, id}}, reactivacion{fecha, id_tarea}, conciliar_desde, conciliado_hasta|null, movimientos, ingreso_cop|null, codigo_inmueble (solo gerencia)}, sin_negocio{en_curso, descartado, por_aclarar: {razon: total}}, por_aclarar[] {id_intervencion, id_tarea, razon}, cortes[] {id_corte, desde, hasta, negocios}}, meta',
  ],
  'reportes/negocios/recaudos/registrar' => [
    'descripcion' => 'Gestión Financiera entrega los cobros ya conciliados de los negocios que Mercadeo recuperó, por identificador de negocio. Solo con el token de la API: ni sesión ni anónimo. Cuerpo JSON. Se guarda todo o nada. Repetir el mismo envío no duplica; el mismo movimiento con otros datos, 409. Nada se borra: un error se corrige con una anulación en su fecha. Aunque no haya negocios ni cobros se envía el período con las listas vacías: así se sabe que el cero está conciliado.',
    'parametros' => [
      'id_corte' => 'ID único del envío (6 a 80 letras, números o : _ . -)', 'linea' => 'arriendo o venta', 'desde' => 'Primer día conciliado (AAAA-MM-DD)', 'hasta' => 'Último día conciliado; no puede ser futuro',
      'negocios' => 'Lista de id_negocio conciliados en ese período, tengan o no cobros (contrato:<n> en arriendo, venta:<n> en venta)',
      'movimientos' => 'Lista (máximo 2000) de {id_movimiento, linea_concepto, id_negocio, concepto (honorarios_administracion en arriendo, comision_venta en venta), tipo (cobro, devolucion, anulacion), fecha (ISO 8601 con hora y zona), ingreso_propio_cop (lo que le queda a SKC, sin impuestos ni terceros; negativo en un ajuste), impuestos_cop, terceros_cop, ajusta (id_movimiento del cobro que se devuelve) y motivo (en los ajustes)}',
    ],
    'respuesta' => '201: success, id_corte, ya_existia, movimientos_nuevos, movimientos_repetidos. 200 si el envío ya existía. 401 sin token, 409 si el id_corte o un movimiento ya existe con otros datos, 422 con errores{campo: mensaje} (el negocio no existe, el concepto no es de la línea, la fecha está fuera del período, una devolución pasa de lo cobrado).',
  ],
  'reportes/tickets/control-cierres' => [
    'descripcion' => 'Control mensual de cierres y retomas (SKC 2.3A), por línea (arriendo y venta) y mes en Bogotá. Cuenta eventos únicos vigentes: cierres con motivo válido registrado por el equipo (meta 100 %), postergaciones con fecha de retoma válida (meta 100 %) y pérdidas únicas por búsqueda sin causa sustentada (máximo 5 %), con éxitos, silencios, pendientes y reaperturas aparte. Una corrección conserva id_evento y sube su revisión; una postergación nueva es otro evento. Dice desde cuándo es fiable cada dato y nunca cambia lo que falta por cero. Pide token o sesión; con rol consultor solo lo propio. Sin nombres ni teléfonos.',
    'parametros' => [
      'linea' => 'arriendo (incluye «Arriendo o venta») o venta; sin él, las dos', 'year' => 'Año del evento', 'month_from' => 'Mes inicial (1 por defecto)', 'month_to' => 'Mes final (12 por defecto)',
      'id_empleado' => 'Responsable o lista', 'rol' => 'gerencia (por defecto), equipo o consultor (con token)', 'incluir_eventos' => '0 para recibir solo el resumen', 'ejemplos' => '1 para recibir solo un caso anónimo de cada tipo por línea',
    ],
    'respuesta' => 'success, version, generado, filters, metas{cierres_con_motivo, postergaciones_con_fecha, maximo_perdidas_sin_causa}, lineas[] {linea, nombre, fiable_desde{motivo_de_cierre, eventos, fuente_del_motivo, acuerdo_de_la_pausa}, total y por_mes[] {mes, cierres_desde, postergaciones_desde}: cierres{total, cumplen, no_cumplen, por_comprobar, porcentaje|null, estado (con_datos, sin_base, pendiente), aparte}, postergaciones{mismas claves sin aparte, por_clase{acordada{medida}, interna{medida}, reintento{total}, sin_clase{total}}}, perdidas{perdidas, sin_causa_sustentada, por_comprobar, porcentaje_sin_causa|null, estado, razones{razon: total}, exitos, silencios, por_aclarar}; solo en total, recuperacion_mercadeo{estado (conciliado, parcial, pendiente), moneda, negocios|null, ingreso_cop|null, razon|null, cobertura{corte, comercial_desde, financiera_hasta}} (SKC 2.3B; solo gerencia, a los demás les llega pendiente con razon sin_permiso); hoy{pendientes, postergadas, reabiertas}|null}, eventos[] {id_evento, linea, id_busqueda, id_tarea, tipo (cierre, postergacion), fecha, fecha_inferida, id_empleado, anulado, revision_vigente, replicas, aparte, fuente (formulario, cierre_simple, acta_entrega, venta_registrada, tarea), resultado_codigo, motivo, motivo_codigo, motivo_valido, fecha_retoma, clase_retoma (acordada, interna, reintento), soporte, registrado_por, motivo_secundario, pausa_acordada, fecha_retoma_valida, razon}, desenlaces[] {fecha_desenlace, id_busqueda, id_tarea, id_evento, linea, id_empleado, resultado_busqueda (exito, perdida, silencio, por_aclarar), codigo_principal, motivo, categoria, causa_sustentada, razon, evidencia{tipo, id}|null}, meta. Con ejemplos=1: ejemplos{linea: {cierre, postergacion, perdida}}',
  ],
  'reportes/tickets/motivos' => [
    'descripcion' => 'Por qué se cierran, se desisten y se postergan las tareas comerciales y cómo se validó (el reporte Motivos de cierre del panel comercial, por mes y funcionario): tareas cerradas en el año con su motivo, código fijo y categoría (las ocho del documento «Cierre, postergación y calidad de atención»; la elegida en el panel manda y reclasifica lo anterior), postergadas hoy por motivo, estudios rechazados y desistidos, y en arriendo cada cierre y postergación del formulario con su soporte, si quedó por confirmar y el contraste con la encuesta del cliente (sin número de tarea). Abierta como los demás reportes: sin comentarios ni datos del cliente.',
    'parametros' => ['year' => 'Año del cierre (fecha_cierre; las cerradas antes de que existiera, por su última actividad: pa = 1)'],
    'respuesta' => 'success, version, generado, year, catalogo{categorias, resultados{R01..A02: nombre, estado, perdida, aparte}, motivos{M00..M24: nombre, categoria}, pausas{P01..P15}, pausa_acordada, negocios}, motivo_desde (primera tarea con fecha_cierre), cierres[] {m, emp, neg (arriendo, venta, arriendo_venta, otros), tema, est, mot, cod, cat, pa, n}, postergadas[] {emp, neg, mot, cod, cat, n} (foto de hoy), estudios[] {m, emp, tipo (rechazo, desistimiento), mot, cod, cat, n}, arriendo{existe, desde, eventos[] {m, emp, neg, acc (cierre, postergacion), res, mot, cod, cat, fuente (cliente, consultor, aseguradora), canal, soporte (estudio, mensaje, gestion, adjunto, ninguno), confirmar, ofrecido, inmobiliaria, intentos, pausa, no_contactar, encuesta{est, nota, resultado, c{resultado, motivo, pausa}, rev, con}|null}, por_confirmar[] {tarea, m, fecha, emp, res, mot, detalle}, entregadas_solas[] {m, emp, n} (Entregado por el acta sin el formulario, desde que existe)}, funcionarios{id: nombre}, diagnostico',
  ],
  'reportes/encuestas' => [
    'descripcion' => 'Encuestas de atención del año de los dos paneles (comercial: cierre y postergación de tareas de arriendo; inmobiliario: cierre de casos, entregas y recibos), una fila por encuesta para sumar por mes, panel, momento, audiencia y funcionario: estado, nota de 1 a 5, respuestas de opción fija, contraste con lo registrado, si quedó por revisar y la conclusión de quien revisó. Sin número de tarea o caso, sin comentario ni datos del cliente. Trae la configuración de cada panel (apagada, en prueba o activa, y el mínimo de respuestas para mostrar la nota de una persona). No responder es «sin respuesta», nunca satisfacción.',
    'parametros' => ['year' => 'Año del evento que originó la encuesta'],
    'respuesta' => 'success, version, generado, year, configuracion{comercial, inmobiliario: {modo, prueba_con, desde, minimo, momentos{}}}, catalogo{paneles, momentos, audiencias, notas, resultados, motivos, influencia, conclusiones, preguntas, estados}, existe, datos_desde, encuestas[] {m, panel, mom, aud, emp, est, nota, r{respuesta, resuelto, claridad, resultado, pausa, motivo, opciones, seguimiento, influencia, x0, x1}|null, c{resultado, motivo, pausa}|null, rev, con, dr (días de envío a respuesta), com (1 si dejó comentario)}, funcionarios{id: nombre}',
  ],
  'reportes/mercadeo/medios' => [
    'descripcion' => 'Catálogo de medios: cada uno con el origen (dónde nos conoció la persona) y el canal (por dónde escribió o llamó) que dice, sus alias, su valor UTM y si está activo. Incluye los inactivos, para leer lo histórico, y los nombres que escriben otras aplicaciones. El medio guardado en llamadas, tareas y contratos nunca cambia: esto solo dice cómo leerlo, y se corrige en Configuración › Promoción › Medios del panel comercial. Solo lectura. Pide token o sesión.',
    'parametros' => [],
    'respuesta' => 'success, version, generado, version_equivalencias, huella (cambia si cambia el catálogo), medios[] {id (null si no está en la lista), nombre, codigo, utm, alias[], en_la_lista, activo, origen{codigo, nombre, familia}|null, canal{codigo, nombre}|null, decision (conservar, homologar, historico, por_validar, corregido), nota, corregido_en}, origenes[] {codigo, nombre, familia}, canales[] {codigo, nombre}, familias{codigo: nombre}, meta{medio, equivalencia, pendiente[]}',
  ],
  'reportes/mercadeo/origenes' => [
    'descripcion' => 'De dónde llegan las búsquedas de arriendo o de compra y los propietarios que ofrecen su inmueble: por origen, por canal y por mes, con su resultado. Lo que no se sabe va como «Por confirmar» con los medios que lo dejaron así; nunca se supone. No dice qué trajo Mercadeo (campaña, estrategia y área no se registran). Solo agregados. Solo gerencia: token con rol gerencia o sesión de administrador.',
    'parametros' => ['tema' => 'Arriendo (por defecto), Venta o Captacion (propietarios; incluye recaptación)', 'desde' => 'Creación desde (AAAA-MM-DD; por defecto el 1 de enero)', 'hasta' => 'Creación hasta (por defecto hoy)',
      'detalle' => 'referidos para agregar referidos_detalle, un caso por fila', 'pagina' => 'Página del detalle', 'limite' => 'Filas por página (200; máximo 500)'],
    'respuesta' => 'referidos_verificados[] {caso, aliado, actor (1 a 18), inmueble|null, resultado, estado} (ausente si nadie ha revisado los del período), referidos_conciliacion{total, por_estado{verificado, por_verificar, en_conflicto, sin_evidencia}, por_mes[], aliados, aliados_que_repiten, verificados_pct|null}, referidos_detalle{total, pagina, limite, filas[]} (solo con detalle=referidos; identificadores, sin nombres ni teléfonos). success, version, generado, filters, unidad, total{casos, con_origen, con_canal, corregidos, por_primer_contacto, y los resultados}, origenes[] {codigo, nombre, familia, casos, y los resultados}, canales[] {codigo, nombre, casos}, por_mes[] {mes, casos, con_origen, con_canal}, por_confirmar[] {medio, casos}, meta. Resultados: Arriendo con_estudio y entregadas; Venta vendidas; Captacion en_gestion, perdidas, captadas (incluye publicadas) y publicadas. codigo null = por confirmar',
  ],
  'reportes/mercadeo/campanas' => [
    'descripcion' => 'Campañas y origen de negocios (decisiones de gerencia, punto 1): oportunidades únicas de clientes y propietarios por campaña y por medio, según su primer contacto comprobable, con asistencias, calificadas, negocios, gasto con soporte e indicadores. Solo gerencia (403 para los demás). Solo agregados, sin datos personales. Las campañas, el gasto y los contactos se registran en el panel comercial (Promoción › Campañas y resultados). Guarda la respuesta 15 minutos.',
    'parametros' => [
      'year' => 'Año en que llegó el cliente', 'month_from' => 'Mes inicial', 'month_to' => 'Mes final', 'linea' => 'arriendo o venta; vacío = las dos',
      'publico' => 'propietario, arrendatario o comprador; vacío = todos', 'medio' => 'Primer medio, por su nombre o su código', 'campana' => 'Identificador de la campaña (CMP-0001)', 'rol' => 'gerencia (con token)', 'sin_cache' => '1 para volver a calcular',
    ],
    'respuesta' => 'success, version, reglas{version, desde}, generado, corte, filters, totales{oportunidades, calificadas, con_excepcion, incompletas, cierres, asistencias, efectividad, indicadores}, por_publico[] (aportes por rol: no se suman), campanas[] {campana, nombre, tipo, linea, version_catalogo, inversion_aprobada, oportunidades, calificadas, con_excepcion, cierres, efectividad, asistencias, gasto{total, ejecutado, ajustes, asignado, ocioso, pendiente, compartido}|null, indicadores{eficacia, costo_por_calificada, costo_por_cierre, efectividad, productividad, rentabilidad} con {valor, motivo}}, publicaciones[] {pieza, campana, red, formato, oportunidades, calificadas, con_excepcion, cierres} (la publicación exacta del primer contacto; sin ella no salen), grupos[] (pagada, organica, sin_campana, desconocido, revision: suman las oportunidades), medios[], por_mes_origen[], por_mes_cierre[] {mes, cierres, con_campana}|null, cohortes[] {linea, dias, maduras, cierres, sin_completar, efectividad}, gasto{…, documentos}, cobertura, avisos[], fiable_desde, meta',
  ],
  'reportes/mercadeo/red-referidos/resumen' => [
    'descripcion' => 'Red de referidos (SKC Red 01 y 02): cuántas personas distintas conoce la empresa, en qué papel (propietario, arrendatario, codeudor, interesado, aliado, voluntario), en qué barrio, con qué canal y a cuántas se les puede escribir para cada finalidad, con los 17 segmentos. Solo totales y solo gerencia: nunca nombres, teléfonos, correos ni documentos. Dos registros son la misma persona por su documento, o si un vínculo por ID y el mismo celular o correo lo confirman; nunca por el celular solo. Sin efectos: no crea tareas ni mensajes.',
    'parametros' => [
      'corte' => 'AAAA-MM-DD, Bogotá (por defecto, hoy)', 'desde' => 'Período de las altas nuevas y de la actividad (por defecto, 1 de enero del año del corte)', 'hasta' => 'Fin del período (por defecto, el corte)',
      'barrios' => 'Lista de id de barrios/listar separados por comas; el total de la selección no repite personas', 'universo' => 'inmuebles, llamadas, aliados, voluntarios o union (por defecto)',
      'papel' => 'propietario, arrendatario, codeudor, interesado, propietario_potencial, sin_clasificar, aliado o voluntario', 'vigencia' => 'vigente, anterior o sin_confirmar',
      'relacion' => 'Con barrios: inmueble (su inmueble o contrato), anuncio (por el que preguntó) o copropiedad (donde trabaja)', 'linea' => 'arriendo, venta, mixta o captacion',
      'canal' => 'celular o correo', 'finalidad' => 'De los habilitados: referidos (por defecto), ofertas o esencia', 'rol' => 'Con token: gerencia',
    ],
    'respuesta' => 'success, version, empresa, generado_en, corte, parcial, filtros, inventario {inmuebles_unicos, inmuebles_con_vinculo, inmuebles_sin_vinculo, por_estado}, red_inmobiliaria y union {identidades, personas_resueltas, organizaciones, por_verificar, con_celular, con_correo, con_ambos, con_algun_canal, sin_canal, posibles_repetidos, destinos, habilitados_por_canal, habilitados_unicos, permisos_desconocidos, excluidos, motivos}, universos[], intersecciones[], por_rol[], segmentos[] (17; estado calculado, parcial o pendiente), por_barrio[], sin_ubicar, llamadas, control, cobertura_por_fuente[], notas[]. null = menos de 5 (sin sesión) o no se puede saber',
  ],
  'reportes/mercadeo/red-referidos/segmentos/catalogo' => [
    'descripcion' => 'Qué se puede pedir en la regla de un segmento (SKC Red 03, punto 2): los 17 grupos con su definición y estado, y las opciones de cada condición, con la versión del catálogo.',
    'parametros' => ['rol' => 'Con token: gerencia'],
    'respuesta' => 'success, version_catalogo, segmentos[] {numero, nombre, regla, estado, falta}, opciones {barrios, rutas, relacion, linea, tipos, destinaciones, estratos, valor_de, recencia, historial, periodo, finalidad, canal}: listas de {valor, nombre}',
  ],
  'reportes/mercadeo/red-referidos/segmentos/consulta' => [
    'descripcion' => 'Cuántas personas cumplen la regla de un segmento, calculado en el momento y sin guardar nada. Los grupos se unen; las demás condiciones se cumplen todas, y las del inmueble, el barrio, el negocio y el valor en un mismo vínculo. A quien le falta un dato no entra y sale en sin_dato. Solo totales y solo gerencia (el panel comercial, con su token). No es una lista de envío.',
    'parametros' => [
      'segmentos' => 'Obligatorio: números del 1 al 17 separados por comas', 'barrios' => 'id de barrios/listar, separados por comas', 'rutas' => 'id de ruta, por el barrio', 'edificio' => 'Texto del conjunto o edificio (4 letras o más)',
      'relacion' => 'inmueble, anuncio o copropiedad', 'linea' => 'arriendo, venta o mixta', 'tipos' => 'Tipos de inmueble separados por comas', 'destinaciones' => 'vivienda, comercio, mixto', 'estratos' => '1 a 6, comercial, rural, suburbano',
      'area_min' => 'm², incluido', 'area_max' => 'm², sin incluir', 'valor_de' => 'canon, venta o presupuesto: son valores distintos', 'valor_min' => 'COP, incluido', 'valor_max' => 'COP, sin incluir',
      'recencia' => 'Con una llamada o tarea en los últimos 30, 90, 180 o 365 días', 'historial' => 'refirio, con_negocio o sin_negocio', 'periodo' => 'Para los grupos nuevos: anio (por defecto), dias_30, dias_90 o dias_365',
      'finalidad' => 'De los habilitados: referidos (por defecto), ofertas o esencia', 'canal' => 'Que tenga ese medio: whatsapp, email, sms o llamada', 'version_catalogo' => 'La que tenía la regla al guardarse: si cambió, responde 409', 'rol' => 'Con token: gerencia',
    ],
    'respuesta' => 'success, version_catalogo, corte, generado_en, nuevos_desde, regla, estado (calculado, parcial o pendiente), seleccion (lo mismo que union en reportes/mercadeo/red-referidos/resumen; null si está pendiente), por_segmento[], sin_dato[], cobertura_por_fuente[], notas[]. null = menos de 5 o no se puede saber',
  ],
  'reportes/mercadeo/oportunidades' => [
    'descripcion' => 'Oportunidades de propietarios para la propuesta «Oportunidades de Mercadeo y resultados comerciales» (fase 1.1): cada tarea de Captación o Recaptación es una oportunidad, llegue o no a captación, con su origen (canal de la tarea; Mercadeo sin atribuir porque el panel no guarda campaña ni solicitud), su necesidad, su gestión (estado, motivo de pérdida con código y categoría, próxima acción), la calificación propuesta (pendiente de aprobación comercial) y su resultado con la misma ref, id_ciclo e id_captacion de reportes/captaciones/eventos. La meta cuenta solo las captaciones nuevas: cada una dice si es nueva o recaptación, y lo que no cuadra entre la tarea y el inmueble sale en conciliacion. Trae el cuadro por mes y canal (cohorte y ejecución aparte, conversión a 30 y 60 días solo con plazo cumplido), la cobertura fiable de cada campo y el catálogo de canales. Pide token o sesión. Solo lectura, seudonimizada.',
    'parametros' => [
      'linea' => 'arriendo, venta o todas (por defecto); la mixta entra en las dos', 'desde' => 'Fecha base desde (AAAA-MM-DD o ISO 8601, Bogotá)', 'hasta' => 'Fecha base hasta',
      'fecha_base' => 'creada_en (por defecto), calificada_en o updated_at', 'corte' => 'Fecha de corte de los resultados (si es futura se usa hoy: corte_efectivo)',
      'actualizado_desde' => 'Solo lo creado o cambiado desde esa fecha (sincronización incremental)', 'estado' => 'en_gestion, pausada, perdida, descartada, captada, publicada (lista)',
      'canal' => 'id_canal_origen o lista (sin_canal = sin medio)', 'id_empleado' => 'Responsable o lista', 'rol' => 'gerencia (por defecto), equipo o consultor (con token)',
      'limite' => 'Oportunidades por página (200 por defecto, 500 máximo; también limit)', 'cursor' => 'siguiente_cursor de la página anterior',
      'revisar' => '1 para recibir solo las que tienen algo por conciliar o siguen abiertas sin próxima acción',
      'incluir_resumen' => '0 para no calcular resumen, cobertura y canales', 'ejemplos' => '1 para recibir solo cinco casos seudonimizados: perdida, captada sin publicar, publicada, en gestión y pausada o descartada',
    ],
    'respuesta' => 'success, version, generado, corte_efectivo, filters, total, siguiente_cursor, control{total, fuera_de_la_linea, sin_fecha_base, huella}, resumen{fecha_base, cohorte[] {mes, canal, oportunidades, calificadas, incompletas, desconocidas, descartadas, propietarios_distintos, sin_propietario, en_gestion, pausadas, perdidas, captadas (= captadas_nuevas + recaptaciones + captadas_sin_comprobar), publicadas, captadas_sin_publicar, por_conciliar, sin_proxima_accion, conversion_30{captadas, observables}, conversion_60{captadas, observables}, dias_a_publicacion{suma, n, promedio}}, total{mismas claves}, ejecucion[] {mes, canal, captaciones, nuevas, recaptaciones, publicaciones}}, cobertura{campo: {con_dato, aplica, porcentaje, fiable_desde}}, canales[] {id_canal, nombres[], oportunidades, desde, hasta}, oportunidades[] {id_oportunidad, version, id_propietario (seudónimo), linea, modalidad, modalidad_fuente, id_inmueble_provisional, ref, id_precaptacion, id_ticket_captacion, tema, unidades_en_la_tarea, procedencia{id_canal_origen, canal, origen{codigo, nombre, familia, fuente}, canal_contacto{codigo, nombre, fuente}, medio_contacto (= nombre de canal_contacto), id_campana, area_generadora (sin_atribuir), id_responsable, evidencia_origen, fecha_atribucion}, necesidad{id_solicitud_mercadeo, barrio, clave_barrio, barrio_ids[], tipo, destinacion, estrato, canon, precio_venta, moneda, fuente}, gestion{creada_en, calificada_en, estado, estado_comercial, motivo_perdida{texto, codigo, categoria}|null, cerrada_en, ultima_gestion, proxima_accion{tipo (retomar, cita, recordatorio), fecha, vencida, texto}|null, traslado_por_aceptar_desde, alertas[] {regla, desde, limite, en_supervision}}, calificacion{estado (calificada, incompleta, desconocida, descartada), faltan[], criterio, fecha_fuente}, resultado{tipo_captacion (nueva, recaptacion o null), cuenta_para_la_meta (true, false o null), ref, id_captacion, id_ciclo, fecha_captacion, fecha_publicacion, id_publicacion, fecha_colocacion, id_colocacion, operacion_colocacion, dias_a_captacion, dias_a_publicacion, captada_sin_ficha}, conciliacion{pendiente, motivos[] (captada_sin_inmueble, fecha_de_captacion_no_coincide, publicada_y_la_tarea_dice_otra_cosa, estados_que_no_coinciden, repetida_sin_la_otra_tarea), ref_sugerida}, control{updated_at, anulada_en, id_canonico (la tarea original de una repetida o donde sigue), origen_evidencia}}, meta{universo, estado, meta, conciliacion, proxima_accion, calificacion, fechas, conversion, cohorte_y_ejecucion, mixta, identificadores, incremental, pendiente[], privacidad}. Con ejemplos=1: ejemplos{perdida, captada_sin_publicar, publicada, en_gestion, pausada_o_descartada}',
  ],
  'reportes/tickets/intervenciones' => [
    'descripcion' => 'Intervenciones de recuperación registradas (Arriendo y Venta), verificadas o no, para auditoría. Una intervención es una acción que el supervisor o una IA autorizada efectuó sobre una búsqueda sin respuesta; un aviso preventivo o una simulación no cuentan. Solo las verificadas (evidencia de la misma tarea, cerca de su fecha y del mismo funcionario) entran en eventos y en recuperacion_mensual. Pide token o sesión, como el detalle de búsquedas. Sin datos de contacto ni textos.',
    'parametros' => [
      'tema' => 'Arriendo o Venta (sin él, los dos)', 'year' => 'Año de la intervención', 'month' => 'Mes de la intervención',
      'id_tarea' => 'Tareas, separadas por comas', 'id_busqueda' => 'Búsquedas (tarea original), separadas por comas', 'verificada' => '1 o 0',
      'id_empleado' => 'Responsable o lista; sin_asignar = sin responsable', 'rol' => 'gerencia, equipo o consultor (con token)',
    ],
    'respuesta' => 'success, version, generado, estado (sin_registro, pendiente, con_datos), filters, resumen{total, verificadas, no_verificadas, por_motivo{evidencia_no_encontrada, evidencia_de_otra_tarea, evidencia_sin_fecha, evidencia_en_otra_fecha, evidencia_de_otro_funcionario}}, intervenciones[] {id_evento, tema, id_tarea, id_busqueda, fecha (ISO 8601, Bogotá), fecha_recibida, precision (minuto, segundo), actor{tipo: supervisor (id_empleado) o ia (agente)}, responsable{id_empleado}|null, accion, evidencia{tipo, id, fecha}, verificada, motivo_no_verificada, sistema, registrada_en}, meta. Máximo 5000 filas.',
  ],
  'reportes/tickets/intervenciones/registrar' => [
    'descripcion' => 'Registra una intervención efectiva de recuperación de una búsqueda sin respuesta (Arriendo o Venta). Solo con el token de la API (el sistema donde se efectuó la acción, como el panel comercial): ni sesión ni anónimo. Cuerpo JSON. Idempotente por id_evento: repetir el mismo registro devuelve el existente; otro con el mismo id_evento, 409. Se guarda aunque su evidencia no se verifique (verificada=false, con el motivo), pero entonces no cuenta. La búsqueda original (traslados) y el responsable de la tarea los fija Reportes. No guarda datos de contacto ni textos.',
    'parametros' => [
      'id_evento' => 'ID único de la intervención en el sistema que la registra (6 a 80 caracteres: letras, números, : _ . -)',
      'id_tarea' => '_ID de la tarea (Arriendo o Venta) donde se efectuó la acción',
      'fecha' => 'Cuándo se efectuó: ISO 8601 con hora y zona (2027-02-03T10:15:00-05:00); con segundos la precisión es segundo, si no minuto',
      'actor' => '{tipo: supervisor, id_empleado} o {tipo: ia, agente} (agente en REPORTES_AGENTES_IA de config.php)',
      'accion' => 'llamada, mensaje, reasignacion, cita, propuesta o seguimiento',
      'evidencia' => '{tipo, id}: el registro de la acción en la tarea. tipo: historial, nota, llamada (registro de llamadas), seguimiento, cotizacion o cita',
      'simulacion' => 'Si llega en true (o tipo = aviso, preventivo o simulacion), se rechaza: no es una intervención efectiva',
    ],
    'respuesta' => '201: success, registrada, verificada, intervencion{…} (como en reportes/tickets/intervenciones). 200 si ya existía (ya_existia). 401 sin token, 404 si la tarea no existe, 409 si el id_evento es de otra intervención, 422 con errores{campo: mensaje} si el pedido no es válido o la tarea no admite intervención (no es Arriendo ni Venta, está captada, recaptada o duplicada, o ya terminó en Entregado o Vendido).',
  ],
  'reportes/seguimiento-tickets' => [
    'descripcion' => 'Informe de seguimientos registrados a tickets: series, por coordinador, por empleado, por ticket y los más recientes.',
    'parametros' => ['all_years' => '1 para todos los años', 'id_coordinador' => 'Coordinador que hizo el seguimiento', 'id_ticket' => 'Un ticket', 'temas' => 'Temas del ticket seguido, separados por coma (p. ej. Arriendo,Venta: solo tareas, sin casos)'],
    'respuesta' => 'success, year, month, month_from, month_to, total_year, total_tickets_seguidos, serie_mensual, serie_anual, serie_anual_base, por_coordinador, por_empleado, seguimientos_registrados, por_ticket, recientes',
  ],
  'reportes/log-llamadas' => [
    'descripcion' => 'Registro de llamadas (jet_cct_log_llamadas) de un año o mes, con totales por motivo.',
    'parametros' => ['id_funcionario' => 'Funcionario (también id_empleado)', 'month' => 'Mes (0 = todo el año)'],
    'respuesta' => 'success, year, month, id_funcionario, data[], total_llamadas, por_motivo',
  ],
  'reportes/estudios-aseguradoras' => [
    'descripcion' => 'Informe de estudios a la aseguradora (jet_cct_estudios_aseguradoras, por fecha del estudio): totales por resultado, tasa de aprobación, valores, tiempos de respuesta, aprobados que llegaron a contrato, motivos y desgloses por funcionario, estado, aseguradora, sucursal, creador, medio y estado del contrato.',
    'parametros' => [
      'year' => 'Año (por defecto el actual)',
      'month' => 'Un solo mes (se ignora si llegan month_from y month_to)',
      'month_from' => 'Mes inicial del rango',
      'month_to' => 'Mes final del rango',
      'id_empleado' => 'Funcionario responsable',
      'estado' => 'Estado del estudio (Aprobado, Rechazado, Aplazado…)',
      'aseguradora' => 'Aseguradora',
      'sucursal' => 'Sucursal',
      'creador' => 'Quien creó el estudio',
      'estado_contrato' => 'Estado del contrato ligado',
      'medio' => 'Medio de llegada',
      'filtro_tickets' => 'con_tickets o sin_tickets (lista de tickets)',
      'include_acumulado' => '1 para añadir pendientes acumulados de todos los años',
    ],
    'respuesta' => 'success, year, total_year, serie_mensual[] (month, total …), serie_anual, por_funcionario[] (funcionario, id_empleado, total, aprobados, rechazados, aplazados, desistidos, esperando, entregados, aprobados_caidos, valor_total, horas_suma, horas_n), serie_estado_mes, filters, por_estado / por_aseguradora / por_sucursal / por_creador / por_medio / por_estado_contrato[] (categoria, total, valor_total), totales{total, aprobados, aplazados, desaprobados, desistidos, pendientes, respondidos, tasa_aprobacion, tasa_aprobacion_sobre_total, aprobados_entregados, aprobados_desistidos, porcentaje_aprobados_entregados, porcentaje_aprobados_desistidos}, aprobados_contrato_por_funcionario[], valores{valor_total, valor_promedio}, totales_estado[], tiempos{horas_promedio, horas_min, horas_max, horas_mediana, horas_suma, respondidos_con_fecha}, por_aseguradora_resultado, motivos_rechazo, motivos, tickets[], pendientes_acumulado y pendientes_entrega_acumulado (solo con include_acumulado=1)',
  ],
  'reportes/contratos' => [
    'descripcion' => 'Informe de contratos de arrendamiento: series, estado calculado (vigente, expirado, pendiente, desistido), duración, tipología, destinación, estrato, barrio, medio, afianzamiento, copropiedades y valores nuevos y expirados.',
    'parametros' => ['fecha_base' => 'Fecha de referencia del contrato: general (entrega o inicio) u otra', 'gestion_inmueble' => 'Tipo de gestión del inmueble', 'day_to' => 'Corta el último mes en ese día'],
    'respuesta' => 'success, year, total_year, serie_mensual, serie_anual, serie_estado_mes, estado_calculado, *_porcentaje, copropiedades_*, valores_nuevos_por_mes, valores_expirados_por_mes, totales_valores, promedios, filtros_aplicados, contratos, totales',
  ],
  'reportes/contratos/ocupaciones' => [
    'descripcion' => 'Ocupaciones: contratos de arrendamiento entregados (fecha de entrega o de inicio), con totales, series, tabla anual de nuevos frente a expirados, desgloses, listado y registros con datos pendientes.',
    'parametros' => ['year' => 'Año (vacío = todos los años)', 'destinacion_inmueble' => 'Destinación'],
    'respuesta' => 'success, modo, year, totales{total_eventos, total_valor, promedio_valor}, serie_mensual_eventos, serie_anual_eventos, tabla_anual, por_tipo_inmueble, por_destinacion, por_sucursal, catalogos, listado[], resumen_pendientes, listado_pendientes[]',
  ],
  'reportes/contratos/desocupaciones' => [
    'descripcion' => 'Desocupaciones: contratos de arrendamiento recibidos o desistidos (fecha de recibo o, si no hay, fin de contrato), con totales y canon, series, tabla anual de nuevos frente a expirados, desgloses, listado (hasta 250) y registros con datos pendientes.',
    'parametros' => [
      'year' => 'Año del evento (vacío = todos los años)',
      'id_empleado' => 'Funcionario del contrato',
      'tipo_inmueble' => 'Tipo de inmueble',
      'destinacion_inmueble' => 'Destinación del inmueble',
      'sucursal' => 'Sucursal',
    ],
    'respuesta' => 'success, modo (desocupaciones), year, totales{total_eventos, total_valor (canon), promedio_valor}, serie_mensual_eventos[] (month, total, total_valor), serie_anual_eventos[] (year, total, total_valor), tabla_anual[] (year, contratos_nuevos, valor_nuevos, contratos_expirados, valor_expirados …), por_tipo_inmueble / por_destinacion / por_sucursal (con porcentaje), catalogos{tipo_inmueble, destinacion_inmueble, sucursal}, listado[] (_ID, contrato, arrendatario, direccion, id_empleado, sucursal, tipo_inmueble, destinacion_inmueble, estado, valor_canon, fecha_evento unix), resumen_pendientes, listado_pendientes[] (mismas claves + errores[])',
  ],
  'reportes/contratos/consolidacion' => [
    'descripcion' => 'Consolidación del estado actual de los contratos: arrendados, por desocupar y desocupados, con resumen y registros.',
    'respuesta' => 'success, fuente_db, resumen, arrendados_actuales, arrendados_por_desocupar, desocupados, registros[]',
  ],
  'reportes/contratos/consolidacion/actualizar-pendientes' => [
    'descripcion' => 'Corrige en lote campos faltantes o inválidos de contratos de arrendamiento (fechas, canon, contrato, arrendatario, tipo, destinación, sucursal).',
    'parametros' => ['items' => 'Lista de {_ID, campos: {campo: valor}} (JSON o texto JSON)', 'solo_faltantes' => 'true (por defecto): solo llena campos vacíos o inválidos'],
    'respuesta' => 'success, resumen{total_items, actualizados, sin_cambios, errores}, detalle[]',
  ],
  'reportes/cotizaciones' => [
    'descripcion' => 'Informe de cotizaciones enviadas a clientes: totales, tickets únicos, series, por funcionario, sucursal, destinatario y ticket, e inmuebles y estudios por consultor. Los destinatarios (por_destinatario y recientes) solo salen con sesión de Reportes.',
    'parametros' => ['all_years' => '1 para todos los años', 'tipo' => 'Tipo de cotización', 'id_ticket' => 'Un ticket'],
    'respuesta' => 'success, year, total_year, tickets_unicos_year, total_cotizaciones, serie_mensual, serie_anual, por_funcionario, por_sucursal, por_destinatario, por_ticket, recientes, personas_nota, inmuebles_stats, inmuebles_por_consultor, estudios_por_consultor, estudios_stats',
  ],
  'reportes/mantenimiento' => [
    'descripcion' => 'Informe de revisiones de mantenimiento preventivas o correctivas: totales, serie mensual, estados, cotizaciones, envío, casos y calidad.',
    'parametros' => ['mode' => 'preventiva (por defecto) o correctiva'],
    'respuesta' => 'success, mode, year, totales, mensual, estados, tipos_cotizacion, envio, casos, calidad, filters',
  ],
  'reportes/mantenimiento/gastos' => [
    'descripcion' => 'Gasto del mantenimiento por mes y tipo (preventiva o correctiva): reportes administrativos del técnico de mantenimiento, pagados o no, como el costo-beneficio del panel inmobiliario. Se compara con la administración de las cotizaciones aprobadas.',
    'parametros' => [],
    'respuesta' => 'success, year, tecnico, tecnico_encontrado, mensual (month, tipo, registros, servicio, transporte, total, pagado, en_cobro, sin_cobrar), sin_fecha',
  ],
  'reportes/casos' => [
    'descripcion' => 'Casos de Gestión contractual (todo lo que no es tarea comercial) creados en el año, cada uno con su origen (app o Guardian/portal), magnitud, estado y tiempos en días hábiles: a la primera gestión de un funcionario, a la solución (cierre), abierto hasta hoy y el tramo más largo sin gestión, frente al tiempo máximo sin gestión de su tema (a tiempo, tarde, vencido o en plazo). Además, la foto de los casos abiertos hoy.',
    'parametros' => [],
    'respuesta' => 'success, year, version, calendario, casos (id, y, m, tema, g, o, q, mag, e, emp, p, dr, ds, da, sg, ug, at), abiertos_hoy (total, abiertos, espera, vencidos, sin_respuesta, mas_30, por_grupo, por_funcionario, mas_antiguos), funcionarios (id, nombre), plazos',
  ],
  'reportes/reparacion' => [
    'descripcion' => 'Ciclo de reparación de Gestión contractual del año: órdenes de mantenimiento (estado, categoría, proveedor, valor y días calendario a su respuesta frente al plazo del panel), cotizaciones aprobadas con su primera orden, lo ejecutado frente a su costo y su acta de satisfacción, y las actas emitidas, firmadas o anuladas.',
    'parametros' => [],
    'respuesta' => 'success, year, version, plazo_orden, ordenes (id, y, m, cat, est, valor, prov, cot, tk, emp, p, dr, de, at), cotizaciones (id, m, tk, emp, costo, ordenado, nord, d1, acta, dacta), actas (id, m, st, tk, df, de, legado), actas_modulo, proveedores, funcionarios',
  ],
  'reportes/retencion' => [
    'descripcion' => 'Retención y término contractual del año: solicitudes de terminación y de no prórroga y casos de retención, con su respuesta (días calendario frente al plazo del panel), su término legal (3 meses antes del fin del contrato) y qué pasó con el contrato (retenido, salió o por definir), con su canon y comisión.',
    'parametros' => [],
    'respuesta' => 'success, year, version, plazos, solicitudes (id, y, m, tipo, o, emp, resp, p, dr, de, at, termino, resultado, canon, comision, motivo, fin), funcionarios',
  ],
  'reportes/cobro' => [
    'descripcion' => 'Gestión de cobro del año (Cartera del panel inmobiliario): gestiones de cobro por funcionario, mes, contrato y tipo (canon, administración, servicios públicos; los recordatorios de fecha de pago aparte), deudas detectadas por el auxiliar 1380 con su desenlace (pagada, recuperado, escalada a prejurídico o siniestro, días a la primera gestión y al pago) y la foto de los deudores de hoy.',
    'parametros' => [],
    'respuesta' => 'success, year, version, cartera, importaciones (total, primera, ultima, corte_ultima, del_anio), gestiones ([mes, funcionario, contrato, tipo, recordatorio]), deudas (id, m, emp, saldo, max, rec, hoy, pagada, esc, ng, dg, dp, de, h), hoy (total, saldo, normal, prejuridico, siniestro: la mayor entre la etapa del auxiliar y la escalada de la deuda abierta; sin_gestion, sin_gestion_30, mas_90, heredadas, sin_cruce, por_funcionario, mayores con h = ya debía en la primera importación), funcionarios (id, nombre; «u:N» = usuario de WordPress sin ficha de funcionario), diagnostico',
  ],
  'reportes/citas' => [
    'descripcion' => 'Citas con cliente (tareas comerciales) y citas de caso (casos del panel inmobiliario) del año, por la fecha de la cita, del calendario compartido (calendario_actividades): solo eventos ligados a un caso o tarea que quedaron en su historial o que el panel comercial marcó como cita. Estado realizada, pendiente o cancelada; atrasada = pendiente con el fin hace más de 2 días (la regla que bloquea al funcionario); trasladada; días de agendar a la cita y de crear el caso o la tarea a la cita (calendario).',
    'parametros' => [],
    'respuesta' => 'success, year, version, calendario (false si no existe la tabla), citas (m, emp = asignado, cre = quien la agendó, tipo cliente|caso, grupo = tema de la tarea o grupo de Casos, cat, est, tras, atr, fut, ant, dc, min), atrasadas_hoy (id, tipo, total, dias_max; de cualquier año), categorias (id → nombre), funcionarios (id, nombre), diagnostico',
  ],
  'reportes/competencias' => [
    'descripcion' => 'Competidores (otras inmobiliarias) registrados en precaptaciones o avisos: por competidor, barrio, categoría y destinación.',
    'parametros' => ['tipo' => 'precaptaciones (por defecto) o avisos'],
    'respuesta' => 'success, tipo, year, total_competencias, competidores, por_barrio, por_categoria, por_destinacion, matriz_barrio',
  ],
  'reportes/tickets/actualizaciones' => [
    'descripcion' => 'Estado de actualización de los tickets activos: al día frente a vencidos (5 o más días hábiles sin gestión), por estado, funcionario, seguimiento y departamento.',
    'parametros' => ['seguimiento_state' => 'Estado de seguimiento', 'encargado_seg' => 'Encargado del seguimiento', 'antiguedad' => 'Días mínimos de antigüedad o all (por defecto)'],
    'respuesta' => 'success, year, month, total_year, total_activos, al_dia, porcentaje_al_dia, porcentaje_vencido, serie_mensual, serie_anual, por_estado_com, por_estado_adm, por_funcionario, por_seguimiento, por_encargado, resumen_empleados, resumen_departamentos, dropdown_departamento',
  ],
  'reportes/club-pph' => [
    'descripcion' => 'Informe de afiliados del Club PPH. Del período (por fecha de alta): series, membresía, activos, funcionario, barrio donde viven, copropiedad y captaciones con procedencia Club PPH. Hoy, con todas las altas: padron (por cargo, barrio oficial de trabajo y de residencia, conjunto e identidad) y calidad (qué dato falta en las fichas, con la versión de la regla). piloto: la lista fija de fichas por revisar, sus cuatro indicadores y las decisiones sobre la revista Esencia. Los miembros con nombre solo salen con sesión de Reportes; a los demás sistemas, totales.',
    'parametros' => ['search' => 'Nombre, teléfono o correo (también q). Pide sesión de Reportes', 'tiene_tarjeta' => 'Si o No', 'texto' => 'Padrón: texto del conjunto o de su barrio, como en el listado del panel', 'barrio_id' => 'Padrón: id de barrios/listar',
      'territorio' => 'Con barrio_id: trabajo (por defecto) o residencia', 'cargo' => 'Padrón: cargo del aliado', 'padron_activo' => 'Padrón: Si o No', 'alta_hasta' => 'Padrón: AAAA-MM-DD, deja fuera a quienes entraron después'],
    'respuesta' => 'success, year, filters, totales, serie_mensual, serie_anual, por_membresia, por_activo, por_funcionario, por_barrio, por_copropiedad, recientes, recientes_nota, captaciones_pph, padron, calidad, notas_del_padron, piloto',
  ],
  'reportes/fondo-club-pph' => [
    'descripcion' => 'Informe del fondo del Club PPH: miembros, puntos, movimientos del fondo, aportes de la empresa e historial. Las listas con datos de los aliados solo salen con sesión de Reportes; a los demás, totales.',
    'parametros' => ['search' => 'Nombre, documento, teléfono o correo (también q). Pide sesión de Reportes', 'tipo_punto' => 'Tipo de punto o movimiento'],
    'respuesta' => 'year, filters, totales, totales_resumen, totales_fondo, totales_historial, serie_mensual_miembros, serie_anual_miembros, serie_mensual_fondo, por_membresia, por_tipo_punto, por_actor_fondo, puntos_pasados_por_aliado, aporte_empresa_por_historial, miembros_recientes, movimientos_fondo_recientes, historial_reciente, personas_nota …',
  ],
  'reportes/servicios-publicos' => [
    'descripcion' => 'Informe de revisiones de servicios públicos (luz, agua, gas) de los inmuebles: totales, series y resultados por tipo de servicio.',
    'parametros' => ['resultado' => 'Resultado de la revisión', 'search' => 'Texto a buscar (también q)'],
    'respuesta' => 'success, year, totales, serie_mensual, serie_anual, por_funcionario, serie_gestion y por_funcionario_gestion (total, durante, al_dia, mora, critico, sin_resultado; cada revisión cuenta por su peor servicio), por_sucursal, por_tipo_inmueble, por_tipo_negocio, por_destinacion, por_barrio, por_estrato, por_resultado_luz, por_resultado_agua, por_resultado_gas, resultados, recientes',
  ],
  'reportes/avisos-en-fachada' => [
    'descripcion' => 'Avisos en fachada de inmuebles públicos: estado de retoque (ok, alerta, vencido) y de instalación de avisos nuevos (a tiempo, atrasado), por funcionario y tipo.',
    'parametros' => ['ruta' => 'Ruta de recorrido'],
    'respuesta' => 'success, retoque{estadisticas, resumen_empleados, resumen_tipos}, nuevo{estadisticas, resumen_empleados, resumen_tipos}',
  ],
  'reportes/avisos-en-fachada/filtros' => [
    'descripcion' => 'Opciones de filtro del informe de avisos en fachada.',
    'respuesta' => 'success, tipo_inmueble[], destinacion[], ruta[]',
  ],
  'reportes/avisos-en-fachada/listar' => [
    'descripcion' => 'Listado de inmuebles del informe de avisos en fachada con su estado y días. Con detalle=1, cada aviso al corte con sus identificadores, su ruta operativa y la maestra de su barrio, quién responde, sus fechas y qué le falta; pide token o sesión (un consultor solo ve los suyos) y no trae direcciones.',
    'parametros' => ['tipo_aviso' => 'retoque o nuevo (vacío = ambos)', 'ruta' => 'Ruta de recorrido', 'detalle' => '1 para la versión con identificadores; los demás parámetros son de esa versión', 'linea' => 'arriendo o venta; un inmueble de arriendo o venta entra en las dos',
      'ruta_id' => 'Ruta operativa (id de barrios/listar?detalle=1)', 'barrio_id' => 'Barrio del catálogo', 'estado' => 'al_dia, retoque_por_vencer, retoque_vencido, sin_fecha, por_instalar, instalacion_atrasada o sin_definir',
      'sin_definir' => '1 para incluir los inmuebles que no dicen si el propietario quiere aviso', 'limit' => 'Tamaño de página (500, máximo 1000)', 'offset' => 'Desplazamiento', 'rol' => 'Con token: gerencia, equipo o consultor', 'id_empleado' => 'Con rol equipo o consultor: de quién'],
    'respuesta' => 'success, data[] (codigo, tipo_inmueble, tipo_negocio, funcionario, barrio, direccion, ruta, destinacion, es_retoque, es_nuevo, estado, dias, max). Con detalle=1: corte, version_catalogo, total, codigos_unicos, siguiente, por_estado, excluidos, data[] {aviso_id, tramo_id, codigo, modalidad, barrio_id, id_poligono, ruta_operativa_id, ruta_maestra_id, responsable_id, consultor_id, estado, dias, plazo, vence, fechas, pendientes[], motivo_excepcion}, meta',
  ],
  'reportes/avisos-en-fachada/rendimiento' => [
    'descripcion' => 'Qué dieron los avisos en fachada: llamadas, búsquedas, negocios, días puestos y cumplimiento de instalaciones y retoques, por mes, línea, ruta, barrio y origen. Los totales se cuentan otra vez, no se suman las filas. Lo que falta es null con su motivo. Solo gerencia. Ver docs/avisos-en-fachada.md.',
    'parametros' => ['desde' => 'AAAA-MM-DD (1 de enero de este año)', 'hasta' => 'AAAA-MM-DD (hoy)', 'operacion' => 'arriendo o venta (vacío = las dos)', 'ruta_id' => 'Ruta que tenía el aviso', 'barrio_id' => 'Barrio del aviso',
      'incluir_ceros' => '1 para traer también las rutas y los barrios sin actividad', 'detalle' => '1 para el cruce de mes, línea, ruta y barrio', 'rol' => 'Con token: gerencia'],
    'respuesta' => 'success, generado, zona, fecha_corte, version_catalogo, filters, meses_completos[], total{}, por_mes[], por_linea[], por_ruta[], por_barrio[], por_origen[], cruce[], por_mes_cierre[], ventas_sin_vinculo, cobertura{}, fiable_desde{}, avisos[], meta{}',
  ],
  'reportes/pendientes-actualizacion' => [
    'descripcion' => 'Inmuebles pendientes de actualizar (en alerta o vencidos según días desde la última actualización y el tipo de negocio), con resumen por funcionario y tipo.',
    'parametros' => ['estado' => 'Alerta o Vencido', 'tipo_negocio' => 'Tipo de negocio'],
    'respuesta' => 'success, estadisticas, resumen_pendientes_totales{alerta, vencido, total_pendientes}, detalles, resumen_empleados, resumen_tipos',
  ],
  'reportes/pendientes-actualizacion/listar' => [
    'descripcion' => 'Listado paginado de inmuebles pendientes de actualizar.',
    'parametros' => ['estado' => 'Vencido (por defecto) o Alerta', 'limit' => 'Tamaño de página (50)', 'offset' => 'Desplazamiento'],
    'respuesta' => 'success, estado, total, limit, offset, data[]',
  ],

  // ===== Reporte semanal =====
  'reporte-semanal/tickets-por-funcionario' => [
    'descripcion' => 'Tickets de la semana por funcionario, con catálogos de filtro y atrasos.',
    'parametros' => ['start_date' => 'Fecha inicial Y-m-d (por defecto hace 7 días)', 'end_date' => 'Fecha final Y-m-d (por defecto hoy)', 'tema_ayuda' => 'Tema del ticket'],
    'respuesta' => 'data, rango, start_date, end_date, catalogos, resumen, atrasos_total',
  ],
  'reporte-semanal/precaptaciones-arriendo' => [
    'descripcion' => 'Precaptaciones de arriendo de la semana por funcionario.',
    'parametros' => ['start_date' => 'Fecha inicial Y-m-d (por defecto hace 7 días)', 'end_date' => 'Fecha final Y-m-d (por defecto hoy)'],
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/precaptaciones' => [
    'descripcion' => 'Alias de reporte-semanal/precaptaciones-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/actualizaciones-arriendo' => [
    'descripcion' => 'Actualizaciones y recaptaciones de inmuebles en arriendo de la semana, con pendientes por funcionario.',
    'parametros' => ['start_date' => 'Fecha inicial Y-m-d', 'end_date' => 'Fecha final Y-m-d'],
    'respuesta' => 'data, rango, start_date, end_date, resumen, pendientes_funcionarios',
  ],
  'reporte-semanal/actualizaciones' => [
    'descripcion' => 'Alias de reporte-semanal/actualizaciones-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date, resumen, pendientes_funcionarios',
  ],
  'reporte-semanal/retoques-avisos' => [
    'descripcion' => 'Retoques de avisos de la semana por funcionario.',
    'parametros' => ['start_date' => 'Fecha inicial Y-m-d', 'end_date' => 'Fecha final Y-m-d'],
    'respuesta' => 'data, rango, start_date, end_date, resumen, resumen_funcionarios',
  ],
  'reporte-semanal/retoques-detalle' => [
    'descripcion' => 'Detalle de los inmuebles retocados en la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/avisos-nuevos' => [
    'descripcion' => 'Avisos nuevos (tipo_aviso = Nuevo) de la semana por funcionario.',
    'respuesta' => 'data, rango, start_date, end_date, resumen, resumen_funcionarios',
  ],
  'reporte-semanal/avisos-nuevos-detalle' => [
    'descripcion' => 'Detalle de los avisos nuevos de la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/captaciones-arriendo' => [
    'descripcion' => 'Captaciones en arriendo de la semana por funcionario.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/captaciones' => [
    'descripcion' => 'Alias de reporte-semanal/captaciones-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/captaciones-detalle' => [
    'descripcion' => 'Detalle de los inmuebles captados en la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/llamadas-totales-arriendo' => [
    'descripcion' => 'Llamadas totales de arriendo de la semana por funcionario.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/llamadas-totales' => [
    'descripcion' => 'Alias de reporte-semanal/llamadas-totales-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/llamadas-captacion-arriendo' => [
    'descripcion' => 'Llamadas de captación en arriendo de la semana por funcionario.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/llamadas-captacion' => [
    'descripcion' => 'Alias de reporte-semanal/llamadas-captacion-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/tickets-captacion-arriendo' => [
    'descripcion' => 'Revisión de tickets de captación en arriendo de la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/tickets-captacion' => [
    'descripcion' => 'Alias de reporte-semanal/tickets-captacion-arriendo.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/auditoria-avisos-nuevos' => [
    'descripcion' => 'Auditoría de avisos nuevos de captación en arriendo: inmuebles publicados en la semana con su información.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/seguimiento-tickets' => [
    'descripcion' => 'Seguimientos de tickets registrados en la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/corregir-seguimiento-empleado' => [
    'descripcion' => 'Mantenimiento: llena el id_empleado vacío de los seguimientos de tickets con el funcionario del ticket.',
    'respuesta' => 'updated, remaining',
  ],
  'reporte-semanal/cotizaciones-inmuebles' => [
    'descripcion' => 'Cotizaciones de la semana y cuántos inmuebles se enviaron en cada una (meta: 3 o más).',
    'respuesta' => 'data, inmuebles_stats, total_inmuebles_refs, avg_inmuebles_por_cotizacion, cotizaciones_3_plus, pct_cumplimiento, rango, start_date, end_date',
  ],
  'reporte-semanal/club-pph' => [
    'descripcion' => 'Afiliaciones al Club PPH de la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/contratos-arrendamiento' => [
    'descripcion' => 'Contratos de arrendamiento de la semana, con detalle.',
    'respuesta' => 'data, detalle, rango, start_date, end_date',
  ],
  'reporte-semanal/estudios-aseguradoras' => [
    'descripcion' => 'Estudios a la aseguradora de la semana.',
    'respuesta' => 'data, rango, start_date, end_date',
  ],
  'reporte-semanal/debug' => [
    'descripcion' => 'Mantenimiento: depuración del reporte semanal; muestra los parámetros recibidos y lo que se busca en las tablas.',
    'respuesta' => 'debug',
  ],
  'reporte-semanal/diagnostico' => [
    'descripcion' => 'Mantenimiento: diagnóstico de qué datos existen en las tablas para la semana de start_date.',
    'parametros' => ['start_date' => 'Cualquier fecha de la semana (Y-m-d); se toma de lunes a domingo'],
    'respuesta' => 'diagnostico',
  ],

  // ===== Funcionarios y acceso =====
  'funcionarios/list' => [
    'descripcion' => 'Lista los funcionarios (tabla jet_cct_funcionarios) con el nombre de su cargo. Por defecto solo los activos. Devuelve todas las columnas de la tabla, menos la clave de acceso de otras apps (pass_others_apss).',
    'parametros' => [
      'include_inactive' => '1 para incluir los inactivos',
      'roles' => 'Roles separados por comas, p. ej. Comercial,Servicio al cliente (solo por GET)',
      'compensacion' => '1 (antiguo): solo roles Servicio al cliente, Comercial y Gerencia (solo por GET; se ignora si llega roles)',
      'id_cargo' => 'Uno o varios ids de cargo separados por comas',
    ],
    'respuesta' => 'success, funcionarios[] (_ID, id_empleado, nombre, activo Si/No, rol, id_cargo, nombre_cargo y demás columnas), ordenados por nombre',
  ],
  'funcionarios/reporte-config' => [
    'descripcion' => 'Configuración del selector de funcionarios del reporte: todos o una selección de ids.',
    'respuesta' => 'mode (all o selected), ids[]',
  ],
  'funcionarios/reporte-config/save' => [
    'descripcion' => 'Guarda la configuración del selector de funcionarios del reporte. Cuerpo JSON {mode: all|selected, ids: [..]}.',
    'respuesta' => 'success, mode, ids[]',
  ],
  'funcionarios/cargos' => [
    'descripcion' => 'Cargos de los funcionarios (nombres e ids), para filtros y configuración de acceso.',
    'respuesta' => 'success, cargos[], cargos_items[]',
  ],
  'acceso/enlace' => [
    'descripcion' => 'Valida el enlace firmado que llega desde el panel y entrega una sesión para Reportes gerenciales.',
    'parametros' => ['token' => 'Token firmado del enlace'],
    'respuesta' => 'success, activo, sesion y los datos del perfil si es válido; activo=false si el control de acceso está apagado; 401/403 con message si no',
  ],
  'acceso/estado' => [
    'descripcion' => 'Si el control de acceso está activo y, con una sesión válida, el perfil del usuario y las secciones que puede ver.',
    'parametros' => ['sesion' => 'Sesión (también por cabecera Authorization: Bearer)'],
    'respuesta' => 'success, activo, perfil',
  ],
  'acceso/config' => [
    'descripcion' => 'Solo administradores: cargos, cuántos funcionarios tiene cada uno y la visibilidad guardada.',
    'parametros' => ['sesion' => 'Sesión de administrador (también Authorization: Bearer)'],
    'respuesta' => 'success, cargos[] (id_cargo, nombre, funcionarios, claves, admin, updated_at), admins_config',
  ],
  'acceso/config/save' => [
    'descripcion' => 'Solo administradores: guarda qué secciones ve un cargo y si es administrador.',
    'parametros' => ['id_cargo' => 'Cargo', 'claves' => 'Lista de claves de sección visibles', 'admin' => '1 si el cargo es administrador', 'sesion' => 'Sesión de administrador'],
    'respuesta' => 'success, id_cargo, claves, admin',
  ],
  'funcionarios/others-apps/login' => [
    'descripcion' => 'Inicio de sesión de otras aplicaciones (p. ej. cartera) con el usuario y clave guardados en el funcionario. Si el servidor define OTHERS_APPS_SHARED_KEY exige la cabecera X-Others-Apps-Key.',
    'parametros' => ['user' => 'Usuario (columna user_others_apss)', 'pass' => 'Clave'],
    'respuesta' => 'success, auth, ok, funcionario_row_id, id_empleado, nombre, cargo, user (si falla: success=false, message)',
  ],
  'funcionarios/globales' => [
    'descripcion' => 'Grupos de funcionarios globales: un id que agrupa varios funcionarios.',
    'parametros' => ['all' => '1 para incluir los inactivos'],
    'respuesta' => 'success, groups[], mapa',
  ],
  'funcionarios/globales/save' => [
    'descripcion' => 'Crea o actualiza un grupo de funcionarios globales.',
    'parametros' => ['id_empleado_global' => 'Id del grupo', 'ids_funcionarios' => 'Ids de los funcionarios (lista, JSON o separados por comas; también ids o funcionarios)', 'activo' => 'Si o No'],
    'respuesta' => 'success, group, id_empleado_global, nombre_global, activo, ids_funcionarios',
  ],
  'funcionarios/globales/delete' => [
    'descripcion' => 'Desactiva un grupo de funcionarios globales o, con hard=1, lo borra.',
    'parametros' => ['id_empleado_global' => 'Id del grupo', 'hard' => '1 para borrar en lugar de desactivar'],
    'respuesta' => 'success, id_empleado_global, mode (soft o hard)',
  ],

  // ===== Historial =====
  'historial' => [
    'descripcion' => 'Historial diario guardado (fotos del día) de cumplimiento por funcionario: avisos, actualizaciones, tickets o revisiones pendientes.',
    'parametros' => ['tipo' => 'avisos (por defecto), actualizaciones, tickets o pendientes_revisiones', 'fecha_inicio' => 'Y-m-d (por defecto el día 1 del mes)', 'fecha_fin' => 'Y-m-d (por defecto hoy)', 'fecha_ref' => 'Solo la foto de esa fecha', 'fallback_forward' => '1 para usar la foto siguiente si no hay de esa fecha', 'casos_al_dia' => '1 (tickets) para contar los casos al día'],
    'respuesta' => 'success, tipo, fecha_inicio, fecha_fin, fecha_ref, fecha_snapshot_ref, total_registros, data[]',
  ],
  'historial/live' => [
    'descripcion' => 'Cumplimiento calculado en vivo (hoy) de un funcionario, con el mismo formato del historial.',
    'parametros' => ['tipo' => 'avisos (por defecto) o actualizaciones', 'id_empleado' => 'Funcionario (obligatorio)'],
    'respuesta' => 'success, tipo, live, fecha_ref, total_registros, data[]',
  ],

  // ===== Compensación =====
  'compensacion/calcular' => [
    'descripcion' => 'Calcula una compensación con el motor SKC (carpeta ../skc del servidor). Recibe los datos del cálculo por GET, formulario o JSON y devuelve lo que responda el motor.',
    'respuesta' => 'Respuesta del motor SKC; error: ok=false, error',
  ],
  'compensacion/datos-consultor' => [
    'descripcion' => 'Metas (presupuestos) y resultados del mes de un consultor para la compensación, con sus fuentes.',
    'parametros' => ['id_empleado' => '_ID del funcionario (se resuelve a su id_empleado)', 'mes' => 'Mes abreviado: ene, feb, mar … (por defecto ene)', 'nombre_funcionario' => 'Nombre de respaldo'],
    'respuesta' => 'success, id_empleado, nombre_consultor, mes, mes_num, year, presupuestos, resultados, fuentes, debug',
  ],
  'compensacion/variables' => [
    'descripcion' => 'GET: variables de compensación de un perfil. POST: las guarda (cuerpo JSON {perfil, variables}).',
    'parametros' => ['perfil' => 'Perfil de compensación (por defecto consultor)', 'variables' => 'POST: lista de variables a guardar'],
    'respuesta' => 'success, perfil, variables',
  ],
  'compensacion/resultado' => [
    'descripcion' => 'Guarda el resultado de la compensación de un funcionario en un mes (valores, variables, desgloses y PDF en base64). Reemplaza el del mismo funcionario, perfil, año y mes.',
    'parametros' => ['mes_num' => 'Mes 1-12', 'pdf_base64' => 'PDF del resultado en base64'],
    'respuesta' => 'success, id_empleado, perfil, year, mes_num',
  ],
  'compensacion/historial' => [
    'descripcion' => 'Compensaciones guardadas de un funcionario (sin el PDF).',
    'parametros' => ['perfil' => 'Perfil (por defecto consultor)', 'year' => 'Año (0 = todos)'],
    'respuesta' => 'success, historial[]',
  ],
  'compensacion/informe-anual' => [
    'descripcion' => 'Compensaciones guardadas de todos los funcionarios de un año (sin PDF), con su nombre; el consolidado se arma en el frontend.',
    'parametros' => ['mes_num' => 'Solo ese mes', 'perfil' => 'Solo ese perfil'],
    'respuesta' => 'success, year, mes_num, resultados[]',
  ],
  'compensacion/resumen' => [
    'descripcion' => 'Alias de compensacion/informe-anual (normalmente con mes_num para un solo mes).',
    'parametros' => ['mes_num' => 'Mes 1-12', 'perfil' => 'Solo ese perfil'],
    'respuesta' => 'success, year, mes_num, resultados[]',
  ],
  'compensacion/resultado-pdf' => [
    'descripcion' => 'Descarga el PDF guardado de una compensación (por id o por funcionario, perfil, año y mes).',
    'parametros' => ['id' => 'Id del resultado', 'mes_num' => 'Mes 1-12'],
    'respuesta' => 'PDF (application/pdf); error en JSON: success=false, message',
  ],
  'compensacion/base-real' => [
    'descripcion' => 'Base real de compensación de un consultor (o de todos si no se envía id_empleado) en un mes: administración y derechos de los contratos entregados, desocupaciones y comparación con el modelo ideal.',
    'parametros' => ['mes' => 'Mes 1-12', 'id_empleado' => 'Consultor (vacío = global)'],
    'respuesta' => 'base_real, admin_mensual, derechos_mes, canon_total, produccion, colocacion_total_mes, afectacion, vr_a_valorar, num_contratos, contratos[], num_desocupaciones, desocupaciones[], detalle_real, detalle_ideal, mes, year, scope, rango …',
  ],
  'compensacion/servicios-arrendatario-indicadores' => [
    'descripcion' => 'Presupuesto y resultado del mes de los indicadores de cartera para el perfil servicios al arrendatario: facturación, recaudo total, saldo de cartera, recaudo a primera fecha e incumplimiento de contratos, con sus razones. Lee finanzas_otros_indicadores_mensual primero en la API de cartera (compensacion/indicadores, si CARTERA_API_CLAVE está configurada), luego en la base de datos de cartera y, si no hay datos, en la local.',
    'parametros' => [
      'year' => 'Año (por defecto el actual; mínimo 2000)',
      'mes_num' => 'Mes 1-12 (por defecto el actual)',
      'area_id' => 'Área de finanzas a leer (vacío = se elige sola o se suman todas)',
    ],
    'respuesta' => 'success, area_id (aplicada), area_id_solicitada, year, mes_num, source_table, indicadores{facturacion_total, recaudo_total, saldo_cartera_fin_mes, recaudo_primera_fecha, incumplimiento_contratos: {presupuesto, resultado}}, ratios{efectividad_recaudo_total_pct, saldo_cartera_facturacion_pct, efectividad_recaudo_primera_fecha_pct}, origen_datos (cartera_api_area, cartera_api_area_auto, cartera_api_all_areas, area_solicitada, area_auto, all_areas o <fuente>_area…), coverage_score, resultado_fallback_desde_presupuesto (si aplica), warning. Error 400: success=false, message',
  ],
  'compensacion/parametros' => [
    'descripcion' => 'GET: parámetros globales del modelo de compensación (prestaciones, techos, fuentes y visibilidad de tipos). POST: guarda los que lleguen en el cuerpo JSON (cada clave por separado).',
    'parametros' => ['prestaciones' => 'POST: lista {key, label, pct, cuando}', 'techos' => 'POST: {default_por_perfil, por_cargo}', 'fuentes' => 'POST: lista de fuentes de ejecución por variable'],
    'respuesta' => 'success, prestaciones, techos, fuentes, visibilidad_tipos',
  ],
  'compensacion/revisiones-stats' => [
    'descripcion' => 'Cumplimiento de revisiones preventivas y de servicios públicos del mes (realizadas a tiempo, tarde y pendientes) para la compensación del auxiliar contractual.',
    'parametros' => ['mes_num' => 'Mes 1-12'],
    'respuesta' => 'success, mes_num, year, version, fecha_corte, pendientes_preventiva, pendientes_servicios, por_mes_preventiva, por_mes_servicios …',
  ],
  'compensacion/administracion-mantenimiento' => [
    'descripcion' => 'Administración ganada en el mes por cotizaciones de mantenimiento aceptadas (aprobadas o finalizadas).',
    'parametros' => ['mes_num' => 'Mes 1-12 (por defecto el actual)'],
    'respuesta' => 'success, mes_num, year y el resumen de administración',
  ],
  'compensacion/aux-servicios-configuracion' => [
    'descripcion' => 'Configuración vigente de la liquidación de auxiliares de servicios inmobiliarios (factores, valor de transporte y umbrales de wp_jet_cct_confi_sistema).',
    'respuesta' => 'success, configuracion',
  ],
  'compensacion/aux-servicios-escalas' => [
    'descripcion' => 'Escalas de ajuste por cumplimiento de avisos y precaptaciones, con el valor unitario resultante en cada rango.',
    'respuesta' => 'success, configuracion, escalas{avisos, precaptaciones}',
  ],
  'compensacion/aux-servicios-liquidacion' => [
    'descripcion' => 'GET: calcula la liquidación mensual de un auxiliar de servicios por avisos y precaptaciones. POST: guarda la liquidación (cuerpo JSON con los valores calculados y el PDF).',
    'parametros' => ['funcionario_id' => 'GET: funcionario (obligatorio)', 'mes_num' => 'Mes 1-12 (obligatorio)', 'id_empleado' => 'POST: funcionario'],
    'respuesta' => 'GET: success, funcionario_id, mes{mes_num, mes_abrev, year}, cantidad_avisos_funcionario, tasa_global_avisos_empresa, cumplimiento_avisos, valor_unitario_aviso, total_avisos, cantidad_precaptaciones_funcionario, tasa_global_precaptaciones_empresa, cumplimiento_precaptaciones, valor_unitario_precaptacion, total_precaptaciones, total_pagar …',
  ],
  'compensacion/aux-servicios-historial' => [
    'descripcion' => 'Liquidaciones guardadas de un auxiliar de servicios.',
    'parametros' => ['funcionario_id' => 'Funcionario', 'year' => 'Año (0 = todos)'],
    'respuesta' => 'success, historial[]',
  ],
  'compensacion/aux-servicios-pdf' => [
    'descripcion' => 'Descarga el PDF guardado de una liquidación de auxiliar de servicios.',
    'parametros' => ['id' => 'Id de la liquidación', 'funcionario_id' => 'Funcionario (si no se envía id)'],
    'respuesta' => 'PDF (application/pdf); error en JSON: success=false, message',
  ],
  'compensacion/regenerar-snapshot-tickets' => [
    'descripcion' => 'Mantenimiento: regenera la foto del historial de tickets de una fecha (todos o un funcionario). Si el servidor define una clave compartida, la exige.',
    'parametros' => ['fecha' => 'Fecha Y-m-d (obligatoria)', 'force' => '1 para sobrescribir aunque ya exista', 'id_empleado' => 'Solo ese funcionario', 'shared_key' => 'Clave compartida (o cabecera X-Reportes-Shared-Key / X-Others-Apps-Key)'],
    'respuesta' => 'success, fecha, id_empleado, total_encontrados, actualizados, omitidos, errores, detalles',
  ],
  'compensacion/regenerar-snapshot-operativo' => [
    'descripcion' => 'Mantenimiento: ejecuta CapturaHistorial.php para regenerar la foto de una fecha sin tickets (avisos, retoques, actualizaciones y revisiones).',
    'parametros' => ['fecha' => 'Fecha Y-m-d (obligatoria)', 'shared_key' => 'Clave compartida (o cabecera)'],
    'respuesta' => 'success, fecha, modo, exit_code, command, output[], message',
  ],
  'compensacion/regenerar-snapshot-avisos' => [
    'descripcion' => 'Mantenimiento: regenera solo la foto de avisos de una fecha (CapturaHistorial.php --only-avisos).',
    'parametros' => ['fecha' => 'Fecha Y-m-d (obligatoria)', 'shared_key' => 'Clave compartida (o cabecera)'],
    'respuesta' => 'success, fecha, modo, exit_code, command, output[]',
  ],
  'compensacion/regenerar-snapshot-actualizaciones' => [
    'descripcion' => 'Mantenimiento: regenera solo la foto de actualizaciones de una fecha (CapturaHistorial.php --only-actualizaciones).',
    'parametros' => ['fecha' => 'Fecha Y-m-d (obligatoria)', 'shared_key' => 'Clave compartida (o cabecera)'],
    'respuesta' => 'success, fecha, modo, exit_code, command, output[]',
  ],
  'compensacion/regenerar-snapshot-revisiones' => [
    'descripcion' => 'Mantenimiento: regenera solo la foto de revisiones de una fecha (CapturaHistorial.php --only-revisiones).',
    'parametros' => ['fecha' => 'Fecha Y-m-d (obligatoria)', 'shared_key' => 'Clave compartida (o cabecera)'],
    'respuesta' => 'success, fecha, modo, exit_code, command, output[]',
  ],

  // ===== Barrios =====
  'barrios/poligonos' => [
    'descripcion' => 'Mapa oficial de Cartagena (SKC 2.4A.1): un GeoJSON con los territorios 2025 de MIDAS (barrios, centros poblados y desarrollos urbanísticos) en WGS84, con su identificador, municipio, vigencia, fuente, versión, población del Censo 2018 y los barrios del directorio que les corresponden. Dice qué barrios del directorio no tienen polígono y cuáles se corresponden solo de forma aproximada. Sin clientes ni direcciones; no inventa puntos.',
    'parametros' => ['geometria' => '0 para recibir solo la correspondencia, sin coordenadas', 'id' => 'id_poligono o lista'],
    'respuesta' => 'type=FeatureCollection, success, version, generado, fuente{nombre, url, vigencia, poblacion, atribucion}, sistema{codigo (EPSG:4326), nombre, orden, simplificacion_m}, municipio{codigo_dane, nombre}, resumen{poligonos, poligonos_sin_barrio_en_el_directorio, barrios_del_directorio, con_poligono, correspondencia_aproximada, sin_poligono}, sin_poligono[] {id, barrio, clave, ciudad, motivo (sin_correspondencia, fuera_de_cartagena, zona_amplia, sin_geometria)}, aproximados[] {id, barrio, clave, ciudad, id_poligono}, features[] {type, id, properties{id_poligono, nombre, tipo, municipio, localidad, ucg, viviendas, hogares, personas, barrio_ids[], claves[], correspondencias[] {id, barrio, correspondencia (nombre, equivalente, aprobada, aproximada)}}, geometry (Polygon o MultiPolygon; null con geometria=0)}, meta',
  ],
  'barrios/listar' => [
    'descripcion' => 'Lista de barrios distintos (tabla jet_cct_barrios) para filtros. Con detalle=1, una fila por registro con su identificador y la clave normalizada con que se cruzan tickets y oferta (castillo grande = castillogrande).',
    'parametros' => ['detalle' => '1 para id, clave, ciudad, departamento, ruta y ubicación de cada registro, y las rutas'],
    'respuesta' => 'success, items[] (barrio), total. Con detalle=1: items[] {id (_ID del catálogo), barrio, clave, ciudad, departamento, repetido (otra fila con la misma clave), sector (null: no se registra), municipio_id, id_poligono, correspondencia_poligono, coordenadas{lat, lng, fuente}, ruta_maestra_id, ruta_maestra, ruta_desde, fuera_de_cobertura}, total, claves_distintas, con_ruta, rutas[] {ruta_id, nombre, estado, barrios, responsable_id, responsable, responsable_desde, responsable_activo}, version_catalogo{id, fecha}, historial_de_rutas_desde, pendiente{tipo, poligono}, nota',
  ],
];
