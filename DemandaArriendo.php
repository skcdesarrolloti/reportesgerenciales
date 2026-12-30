<?php
// DemandaArriendo.php - Recorrido de cada búsqueda de arriendo, en modo lectura (no escribe nada).
//
//   GET reportes/tickets/conversion/detalle   una fila por tarea (paginada con cursor) con estados, asignaciones,
//                                             demanda, hitos, conciliación y próxima acción
//   GET reportes/tickets/conversion/eventos   cronología: eventos con ID único, fecha ISO 8601 con zona, actor y canal
//                                             (y, si se pide, las llamadas de arriendo que no dieron tarea)
//   GET reportes/demanda/caracterizacion      qué piden las búsquedas y cuánto se conoce de cada una, por mes (agregado, sin filas)
//   GET reportes/demanda/territorio           búsquedas únicas por barrio y las que no se pueden ubicar (DemandaTerritorio)
//   GET reportes/tickets/conversion/tiempos   mediana y percentil 90 de cada tramo, con el equipo del mismo canal y el
//                                             mismo período del año anterior; cobertura, sin dato y vencidos
//
// Mismo universo que reportes/tickets/conversion: tareas del tema ARRIENDO por fecha de creación (t.fecha), y los
// mismos vínculos tarea -> estudio -> contrato (ReporteTickets::vinculosArriendo). Por eso el detalle cuadra con el
// embudo: una tarea es una fila aunque tenga varios estudios, inmuebles o cotizaciones.
//
// Privacidad: siempre pide token de servidor o sesión (aunque la API esté en modo «registrar»). Nunca devuelve
// teléfonos, correos, documentos, nombres del cliente ni el texto de respuestas o notas: el contacto va seudonimizado
// (HMAC con una clave del servidor) y solo se exponen campos de demanda y fechas.
//
// Lo que el panel no registra hoy (incluye administración, inventario compatible al buscar, precio mínimo disponible,
// evidencia de visita, fecha de cancelación de una cita) sale en null: nunca se completa con cero.

require_once __DIR__ . '/ColombiaBusinessCalendar.php';
require_once __DIR__ . '/ReporteCitas.php';
require_once __DIR__ . '/TicketsSla.php';
require_once __DIR__ . '/MotivosEstudio.php';
require_once __DIR__ . '/IntervencionesRecuperacion.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/DemandaRequisitos.php';
require_once __DIR__ . '/Calificacion.php';
require_once __DIR__ . '/NecesidadesDemanda.php';
require_once __DIR__ . '/BarriosMapa.php';
require_once __DIR__ . '/DemandaTerritorio.php';
require_once __DIR__ . '/MediosOrigen.php';
require_once __DIR__ . '/ResultadoBusqueda.php';
require_once __DIR__ . '/LlamadasVinculadas.php';
require_once __DIR__ . '/OfertaCompatible.php';

class DemandaArriendo
{
  const VERSION = 1;
  const LIMITE_POR_DEFECTO = 100;
  const LIMITE_MAXIMO = 500;
  const ZONA = 'America/Bogota';

  // Grupos del embudo por estado comercial (los mismos de cartera, RentalDemand::funnel). Son excluyentes.
  const EXCLUIDOS = ['captado', 'recaptado', 'duplicado', 'vendido'];
  const PERDIDOS = ['desistido', 'rechazado'];
  const POR_ACLARAR = ['cerrado', 'finalizado', 'trasladado', ''];

  // Diccionario del panel comercial (CommercialStatusCatalog): abiertos, postergados y cerrados.
  const CATALOGO_COMERCIAL = [
    'abiertos' => ['Nuevo', 'Contactado', 'Prospectación', 'Prospectado', 'En busqueda', 'Mostrando', 'En estudio', 'En cierre',
      'Aprobado', 'Por publicar', 'Pendiente colocar aviso', 'En actividad comercial', 'En ruta', 'Retocando', 'Aplazado'],
    'postergados' => ['Postergado'],
    'cerrados' => ['Cerrado', 'Desistido', 'Rechazado', 'Trasladado', 'Finalizado', 'Duplicado', 'Entregado', 'Captado', 'Recaptado', 'Vendido'],
  ];

  // Tipos de evento que cuentan como intento humano hacia el cliente, respuesta efectiva y contacto efectivo.
  // Respuesta efectiva: el cliente respondió (mensaje por el enlace de la tarea o llamada contestada). Contacto efectivo:
  // respuesta efectiva o visita realizada. Una visita NO es respuesta (la versión 1.8.0 la contaba: ver meta.definiciones).
  const INTENTOS = ['intento_humano', 'llamada_saliente', 'cotizacion_enviada', 'cita_creada'];
  const RESPUESTAS = ['respuesta_efectiva'];
  const CONTACTOS_EFECTIVOS = ['respuesta_efectiva', 'visita_realizada'];

  // Una llamada es la solicitud de la tarea si es la de id_llamada o la última antes de crearla, y como mucho
  // VENTANA_SOLICITUD_DIAS antes. Una llamada más vieja es de una búsqueda anterior del cliente (o una fecha migrada).
  const VENTANA_SOLICITUD_DIAS = 30;

  // Hasta esta fecha el llenado con IA de la llamada marcaba «cliente inmediato = Si» aunque el cliente no lo dijera (4.485 de
  // 4.514 llamadas): un Si anterior no prueba urgencia. Desde entonces el panel guarda «Por confirmar» cuando no se sabe.
  const URGENCIA_CONFIABLE_DESDE = '2027-01-01';

  // Valores de canon razonables (pesos) para tomar un presupuesto como tope del cliente.
  const CANON_MINIMO = 200000;
  const CANON_MAXIMO = 60000000;

  // Tramos que mide la ruta tiempos: [desde, hasta] entre hitos.
  const TRAMOS = [
    'asignacion' => ['solicitud', 'asignacion'],
    'primer_intento' => ['tarea_creada', 'primer_intento_humano'],
    'primera_respuesta' => ['tarea_creada', 'primera_respuesta_efectiva'],
    'contacto_efectivo' => ['tarea_creada', 'primer_contacto_efectivo'],
    'cotizacion' => ['tarea_creada', 'primera_cotizacion'],
    'cita' => ['tarea_creada', 'primera_cita'],
    'visita' => ['tarea_creada', 'primera_visita'],
    'estudio' => ['tarea_creada', 'primer_estudio'],
    'decision' => ['primer_estudio', 'primera_decision'],
    'entrega' => ['primera_decision', 'entrega'],
  ];

  // Días de una tarea con trasladado para buscar la tarea que la reemplaza (mismo contacto, después de crearla).
  const DIAS_TRASLADO = 120;

  // Presupuesto razonable (pesos) de un comprador, para tomarlo como tope en Venta.
  const PRECIO_VENTA_MINIMO = 20000000;
  const PRECIO_VENTA_MAXIMO = 50000000000;

  // Hito que el panel no registra en ninguna tabla (oferta y financiación de una venta): nunca se completa.
  const SIN_FUENTE = ['ts' => null, 'evento' => null, 'tipo_evento' => null, 'fuente' => null, 'tipo_hora' => null, 'estado' => 'sin_fuente', 'evidencia' => null];

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET reportes/tickets/conversion/detalle */
  public static function detalle()
  {
    $db = db();
    $alcance = self::alcance();
    $f = self::filtros($db, $alcance);
    $conLlamadas = self::siNo(param('incluir_llamadas', '0'));
    if ($conLlamadas && !LlamadasVinculadas::permitido((string) $f['rol'])) json(['success' => false, 'error' => true, 'message' => 'Las llamadas de cada tarea solo las consulta gerencia.'], 403);
    $corte = self::corteFicha();
    $especiales = self::filasEspeciales($db);
    $cambios = NecesidadesDemanda::cambios($especiales);
    if ($corte !== null) $f['movidas'] = NecesidadesDemanda::movidas($cambios, $f['tema'], $corte);
    $universo = self::universo($db, $f, true);
    $raices = self::raicesNecesidad($db, $especiales, $corte);
    $repetidos = LlamadasVinculadas::repetidos($universo['filas'], $universo['busquedas']);
    // recurrentes=1: solo las tareas de contactos con dos o más búsquedas en el filtro.
    if (self::siNo(param('recurrentes', '0'))) {
      $suyas = [];
      foreach ($repetidos as $b) foreach ($b as $ids) foreach ($ids as $id) $suyas[$id] = true;
      $universo['filas'] = array_values(array_filter($universo['filas'], fn($t) => isset($suyas[(int) $t['_ID']])));
    }
    $pagina = self::paginar($universo['filas'], $f['cursor'], $f['limit']);
    $ahora = time();
    $fuentes = self::fuentes($db, array_column($pagina['filas'], '_ID'));
    // incluir_oferta=1: oferta compatible al crear cada tarea (OfertaCobertura). Lee todo el inventario: pídalo solo si se usa.
    $indiceOferta = self::siNo(param('incluir_oferta', '0')) ? self::indiceOferta($db, $ahora) : null;
    $idsBarrios = OfertaCobertura::idsCatalogo($db);
    $fichas = self::fichas($db, array_column($pagina['filas'], '_ID'), $universo['busquedas'], $corte);
    $inventario = OfertaCompatible::cargar($db, $ahora);
    $iniciales = self::fichas($db, array_column($pagina['filas'], '_ID'), $universo['busquedas'], null, true);
    $origenes = MediosOrigen::deTareas($db, MediosOrigen::cargar($db), $pagina['filas'], $universo['busquedas']);
    $filas = [];
    foreach ($pagina['filas'] as $t) {
      $id = (int) $t['_ID'];
      $eventos = self::cronologia($t, self::fuentesDe($fuentes, $id), $ahora);
      $filas[] = self::fila($t, $eventos, ['ficha' => $fichas[$id] ?? []] + self::fuentesDe($fuentes, $id), $universo['busquedas'][$id] ?? null, $fuentes['funcionarios'], $ahora, $fuentes['inmuebles'] ?? [], $fuentes['barrios'] ?? [], $f['tema'], $indiceOferta) + ($origenes[$id] ?? []);
      // Persona estable entre tareas: el mismo seudónimo de contacto.ref.
      $filas[count($filas) - 1]['id_cliente_anonimo'] = $filas[count($filas) - 1]['contacto']['ref'];
      $x = self::fuentesDe($fuentes, $id);
      $tarea = $x['ticket'] ?? $t;
      $filas[count($filas) - 1]['oferta_al_solicitar'] = OfertaCompatible::evaluar(OfertaCompatible::requisitos($tarea, $x['llamadas'][(int) ($tarea['id_llamada'] ?? 0)] ?? null, $iniciales[$id] ?? [], $f['tema']),
        self::cuando($tarea['fecha'] ?? null, $tarea['cct_created'] ?? null)[0], $f['tema'], $inventario);
      $u = &$filas[count($filas) - 1];
      $u['demanda']['barrios_aceptados'] = self::barriosAceptados($u['demanda'], $idsBarrios);
      // Captaciones y duplicados no son una búsqueda: no se califican.
      $cal = Calificacion::de($u['demanda'], $fichas[$id] ?? [], $f['tema'], self::cuando($tarea['fecha'] ?? null, $tarea['cct_created'] ?? null)[0], $corte ?? $ahora,
        ['contacto' => $u['contacto']['ref'] !== null, 'responsable' => $u['responsable'] !== null, 'proxima_accion' => $u['proxima_accion'] !== null, 'abierta' => $u['cierre'] === null]);
      $u['demanda']['atributos'] = $cal['atributos'];
      foreach (['habitaciones' => 'habitaciones', 'estratos' => 'estratos_aceptados', 'sector_economico' => 'sector_economico'] as $regla => $campo) if ($cal['atributos'][$regla]['aplica'] === false) $u['demanda'][$campo] = null;
      $u['calificacion'] = $t['grupo'] === 'excluida' ? null : $cal['calificacion'];
      $u['id_necesidad'] = NecesidadesDemanda::idNecesidad($raices[(int) $u['id_busqueda']] ?? (int) $u['id_busqueda']);
      $u['necesidad_en_otra_operacion'] = isset($raices[(int) $u['id_busqueda']]);
      $u['operacion'] = NecesidadesDemanda::operacion(trim((string) ($tarea['tema_ayuda'] ?? '')) ?: $f['tema'], $cambios[$id] ?? [], $corte);
      unset($u);
    }
    $filas = ResultadoBusqueda::aplicar($db, $filas, $universo['busquedas'], $f['tema'], $ahora);
    if ($conLlamadas) $filas = LlamadasVinculadas::aplicar($db, $filas);
    // incluir_ubicacion=1: en qué territorio está la búsqueda de cada fila, con la misma cuenta de reportes/demanda/territorio.
    if (self::siNo(param('incluir_ubicacion', '0'))) {
      $lugares = self::ubicaciones($db, $universo, $f, $corte);
      foreach ($filas as &$u) $u['ubicacion'] = $lugares[(int) $u['id_busqueda']] ?? null;
      unset($u);
    }
    $resumen = self::resumen($universo['filas'], $universo['busquedas']);
    $resumen['recurrentes'] = LlamadasVinculadas::resumen($repetidos, ...($conLlamadas ? LlamadasVinculadas::deRepetidos($db, $repetidos) : []));
    $resumen['por_asesor'] = self::conciliarPorAsesor($universo['filas'], $universo['busquedas'], self::nombres($db, array_column($universo['filas'], 'id_empleado')));
    $resumen['universos'] = self::universos($universo['filas']);
    $resumen['demanda_por_barrio'] = self::demandaPorBarrio(self::barriosDelUniverso($db, $universo['filas']), $universo['busquedas']);
    json([
      'success' => true,
      'version' => self::VERSION,
      'tipo' => strtolower($f['tema']),
      'tema' => $f['tema'],
      'generado' => self::iso($ahora),
      'corte' => self::corte($f, $ahora),
      'filters' => self::filtrosPublicos($f),
      'paginacion' => $pagina['paginacion'],
      'resumen' => $resumen,
      'calidad_demanda' => self::siNo(param('incluir_calidad', '0')) ? self::calidadDemanda($db, $f) : null,
      'diccionario' => self::diccionario($universo['filas']),
      'filas' => $filas,
      'fiable_desde' => ResultadoBusqueda::fiabilidad($db, $f['tema']) + ['demanda' => Calificacion::FIABLE_DESDE],
      'meta' => self::meta() + ($conLlamadas ? LlamadasVinculadas::meta() : []),
    ]);
  }

  /**
   * GET reportes/demanda/caracterizacion: qué piden las búsquedas del período y cuánto se conoce de cada característica, por
   * mes. Mismo universo que el detalle con compradores=1; cada búsqueda (con sus traslados) cuenta una vez, con su tarea más
   * reciente del período. Solo agregados.
   */
  public static function caracterizacion()
  {
    $db = db();
    $f = ['compradores' => true] + self::filtros($db, self::alcance());
    $ahora = time();
    $corte = self::corteFicha();
    $especiales = self::filasEspeciales($db);
    $cambios = $corte !== null ? NecesidadesDemanda::cambios($especiales) : [];
    if ($corte !== null) $f['movidas'] = NecesidadesDemanda::movidas($cambios, $f['tema'], $corte);
    $universo = self::universo($db, $f);
    $busquedas = [];
    $conFicha = 0;
    $topes = [];
    $zona = new DateTimeZone(self::ZONA);
    foreach (self::calificadas($db, $universo, $f['tema'], $corte, $ahora) as $x) {
      if (array_diff_key($x['ficha'], array_flip(DemandaRequisitos::ESPECIALES))) $conFicha++;
      if ($x['demanda']['canon_tope'] !== null) $topes[] = $x['demanda']['canon_tope'];
      $busquedas[] = ['mes' => (new DateTimeImmutable('@' . $x['creada']))->setTimezone($zona)->format('Y-m')] + $x;
    }
    $consolidado = null;
    // incluir_necesidades=1: también la otra operación, para contar una sola vez las necesidades que admiten las dos.
    if (self::siNo(param('incluir_necesidades', '0'))) {
      $otra = ['tema' => $f['tema'] === 'Venta' ? 'Arriendo' : 'Venta'] + $f;
      if ($corte !== null) $otra['movidas'] = NecesidadesDemanda::movidas($cambios, $otra['tema'], $corte);
      $lineas = [];
      foreach ([[$f['tema'], $universo], [$otra['tema'], self::universo($db, $otra)]] as [$linea, $u]) $lineas[$linea] = array_values(array_unique(array_map(fn($t) => (int) ($u['busquedas'][(int) $t['_ID']]['origen'] ?? $t['_ID']), $u['filas'])));
      $consolidado = NecesidadesDemanda::consolidar($lineas, self::raicesNecesidad($db, $especiales, $corte));
    }
    json([
      'success' => true,
      'version' => self::VERSION,
      'tema' => $f['tema'],
      'generado' => self::iso($ahora),
      'corte' => self::corte($f, $ahora),
      'filters' => self::filtrosPublicos($f),
      'tareas' => count($universo['filas']),
      'busquedas' => count($busquedas),
      'busquedas_con_ficha' => $conFicha,
      'presupuesto' => ['con_dato' => count($topes), 'percentil_25' => self::percentil($topes, 0.25), 'mediana' => self::percentil($topes, 0.5), 'percentil_75' => self::percentil($topes, 0.75), 'moneda' => 'COP'],
      'caracteristicas' => DemandaRequisitos::caracterizar($busquedas, $f['tema']),
      'calificacion' => Calificacion::resumen($busquedas) + ['version_reglas' => Calificacion::version($corte ?? $ahora)['version'], 'reglas_desde' => Calificacion::version($corte ?? $ahora)['desde']],
      'necesidades' => $consolidado,
      'fiable_desde' => Calificacion::FIABLE_DESDE,
      'meta' => [
        'universo' => 'Búsquedas de ' . ($f['tema'] === 'Venta' ? 'compradores' : 'arrendatarios') . ' por fecha de creación de la tarea, sin captaciones, recaptaciones ni duplicados. Una tarea trasladada y su reemplazo son una búsqueda.',
        'fuentes' => 'declarado: lo dijo el cliente (ficha del cliente, tarea o llamada), también si dijo que le da igual. indicio: sale del texto de la solicitud y hay que confirmarlo. anuncio: es del inmueble por el que preguntó, no lo que pide. '
          . 'sin_dato: no se sabe. Las cuatro suman las búsquedas.',
        'valores' => 'Una búsqueda que acepta varios barrios, estratos o características suma en cada uno: los valores no se suman entre sí.',
        'aplicables' => 'Por característica: aplicables = búsquedas - no_aplican - sin_definir. no_aplican: por el tipo o la destinación no se pregunta (una bodega no tiene habitaciones). sin_definir: todavía no se sabe si se pregunta. Use cobertura_aplicables_pct para el sector económico, la finalidad y lo que depende del tipo.',
        'calificacion' => 'Calificada: se sabe lo necesario según la operación, el tipo y la destinación. Completa: además se sabe todo lo que se pregunta en ese caso. calificadas + con_excepcion + pendientes = busquedas. Las reglas empezaron el ' . Calificacion::reglas()['versiones'][0]['desde'] . ': lo anterior se mide igual, pero esos datos no se preguntaban, así que pendiente no significa mala atención.',
        'necesidades' => 'Solo con incluir_necesidades=1. en_ambas: necesidades que el equipo marcó en arriendo y en compra; unicas las cuenta una sola vez.',
        'ficha' => 'La ficha del cliente existe en el panel comercial desde el 22 de diciembre de 2026 (en prueba). Lo anterior no se completa: habitaciones, baños, parqueaderos, área, estrato, amoblado y características solo salen de ella.',
      ],
    ]);
  }

  /** GET reportes/demanda/territorio: búsquedas únicas por territorio, para el mapa de demanda (2.2.2). Solo agregados. */
  public static function territorio()
  {
    $db = db();
    $f = ['compradores' => true] + self::filtros($db, self::alcance());
    $ahora = time();
    $universo = self::universo($db, $f);
    $busquedas = self::ubicaciones($db, $universo, $f, null);
    $tipos = array_count_values(array_filter(array_column($busquedas, 'tipo')));
    arsort($tipos);
    $tipo = self::clave((string) param('tipo', ''));
    if ($tipo !== '') $busquedas = array_filter($busquedas, fn($b) => self::clave((string) $b['tipo']) === $tipo);
    json(['success' => true, 'version' => self::VERSION, 'tema' => $f['tema'], 'generado' => self::iso($ahora), 'corte' => self::corte($f, $ahora), 'filters' => self::filtrosPublicos($f) + ['tipo' => $tipo ?: null],
      'capa' => ['version' => BarriosMapa::VERSION_MAPA, 'nombre' => 'MIDAS 2025', 'municipio' => BarriosMapa::MUNICIPIO, 'territorios' => count(DemandaTerritorio::territorios()), 'geometria' => 'barrios/poligonos'],
      'tareas' => count($universo['filas'])] + DemandaTerritorio::agregar($busquedas, DemandaTerritorio::ofertaHoy($db, $f['tema'], DemandaTerritorio::leerDecisiones($db)))
      + ['oferta_corte' => self::iso($ahora), 'tipos' => array_map(fn($t, $n) => ['tipo' => (string) $t, 'busquedas' => $n], array_keys($tipos), $tipos), 'meta' => DemandaTerritorio::meta()]);
  }

  /** La búsqueda de cada tarea del filtro, ubicada: [id_busqueda => DemandaTerritorio::clasificar() + cerrada]. */
  private static function ubicaciones(mysqli $db, array $universo, array $f, ?int $corte): array
  {
    $filas = array_values(array_filter($universo['filas'], fn($t) => $t['grupo'] !== 'excluida'));
    $ids = array_map(fn($t) => (int) $t['_ID'], $filas);
    $fichas = self::fichas($db, $ids, $universo['busquedas'], $corte);
    $solicitudes = self::solicitudes($db, $ids);
    $inmuebles = DemandaTerritorio::inmuebles($db, array_map(fn($x) => trim((string) $x[0]['id_inmueble']), $solicitudes));
    $catalogo = self::catalogoBarrios($db);
    $cadenas = [];
    foreach ($filas as $t) {
      $id = (int) $t['_ID'];
      $creada = self::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
      if ($creada === null) continue;
      [$ticket, $llamada] = $solicitudes[$id] ?? [$t, null];
      $i = $inmuebles[trim((string) ($ticket['id_inmueble'] ?? ''))] ?? null;
      $cadenas[$universo['busquedas'][$id]['origen'] ?? $id][] = ['orden' => [$creada, $id], 'cerrada' => (int) $t['vinculado'] === 1, 'punto' => $i['punto'] ?? null,
        'demanda' => DemandaRequisitos::aplicar(self::demanda($ticket, $llamada, [], $inmuebles, $catalogo, $creada, $f['tema']), $fichas[$id] ?? [], $creada, $f['tema'])];
    }
    $decisiones = DemandaTerritorio::leerDecisiones($db);
    $idsBarrios = OfertaCobertura::idsCatalogo($db);
    $hasta = $f['hasta'] ?: sprintf('%04d-%02d-31', $f['year'], $f['month_to'] ?? $f['month'] ?? 12);
    $out = [];
    foreach ($cadenas as $k => $c) {
      usort($c, fn($a, $b) => $a['orden'] <=> $b['orden']);
      $out[$k] = DemandaTerritorio::clasificar(DemandaTerritorio::lugares($c, $hasta), $decisiones, $idsBarrios) + ['cerrada' => (bool) array_filter(array_column($c, 'cerrada'))];
    }
    return $out;
  }

  /**
   * GET reportes/demanda/oferta: de cada búsqueda del período, si había inmuebles nuestros que le servían al pedir
   * (OfertaCompatible), si se cotizó y se volvió a contactar a tiempo, y si se cerró. Mismo universo que la caracterización;
   * cada búsqueda cuenta una vez, por su primera tarea del período. Solo agregados.
   */
  public static function ofertaYSeguimiento()
  {
    $db = db();
    $f = ['compradores' => true] + self::filtros($db, self::alcance());
    $ahora = time();
    $universo = self::universo($db, $f);
    $cadenas = [];
    foreach ($universo['filas'] as $t) $cadenas[$universo['busquedas'][(int) $t['_ID']]['origen'] ?? (int) $t['_ID']][] = $t;
    $inventario = OfertaCompatible::cargar($db, $ahora);
    $iniciales = self::fichas($db, array_column($universo['filas'], '_ID'), $universo['busquedas'], null, true);
    $nombres = self::nombres($db, array_column($universo['filas'], 'id_empleado'));
    $zona = new DateTimeZone(self::ZONA);
    $casos = $barrios = [];
    $visitas = ['visitas' => 0, 'con_inmueble' => 0, 'agendadas_con_inmueble' => 0];
    $ofertas = ['presentadas' => 0, 'aceptadas' => 0, 'busquedas' => 0];
    $gestiones = [];
    foreach ($inventario['por_barrio'] as $k => $lista) if ($lista[0]['barrio'] !== null) $barrios[$k] = $lista[0]['barrio'];
    foreach (array_chunk($cadenas, 400) as $lote) {
      $fuentes = self::fuentes($db, array_column(array_merge([], ...$lote), '_ID'));
      foreach ($lote as $tareas) {
        $partes = [];
        $cerrada = $conOferta = false;
        foreach ($tareas as $t) {
          $ev = self::cronologia($t, self::fuentesDe($fuentes, (int) $t['_ID']), $ahora);
          $con = fn(array $e) => $e['ts'] !== null && $e['tipo_hora'] === 'real' && $e['precision'] !== 'dia' ? $e['ts'] : null;
          $parte = ['creada' => null, 'cotizaciones' => [], 'intentos' => [], 'estudios' => []];
          foreach ($ev as $e) {
            $e['detalle'] = (array) $e['detalle'];
            if ($e['tipo'] === 'tarea_creada') $parte['creada'] = $con($e);
            elseif ($e['tipo'] === 'cotizacion_enviada') { if ($e['detalle']['envio_confirmado'] !== false) $parte['cotizaciones'][] = $con($e); }
            elseif ($e['tipo'] === 'estudio') $parte['estudios'][] = $con($e);
            elseif (in_array($e['tipo'], ['intento_humano', 'llamada_saliente'], true)) {
              if (!$e['automatico'] && ($h = $con($e)) !== null) $parte['intentos'][] = $h;
              $canal = isset($e['detalle']['gestion']) ? ($e['canal'] ?? 'sin_oferta_informada') : ($e['tipo'] === 'llamada_saliente' ? 'llamada' : 'panel');
              $gestiones[$canal] = ($gestiones[$canal] ?? 0) + 1;
            } elseif ($e['tipo'] === 'visita_realizada') {
              $visitas['visitas']++;
              if ($e['detalle']['inmuebles_fuente'] === 'reporte_de_la_visita') $visitas['con_inmueble']++;
              elseif ($e['detalle']['inmuebles']) $visitas['agendadas_con_inmueble']++;
            } elseif ($e['tipo'] === 'oferta_compra') {
              if ($e['detalle']['paso'] === 'presentada') { $ofertas['presentadas']++; $conOferta = true; }
              if ($e['detalle']['paso'] === 'aceptada') $ofertas['aceptadas']++;
            }
          }
          $partes[] = $parte;
          $cerrada = $cerrada || (int) $t['vinculado'] === 1;
        }
        if ($conOferta) $ofertas['busquedas']++;
        $x = self::fuentesDe($fuentes, (int) $tareas[0]['_ID']);
        $tarea = $x['ticket'] ?? $tareas[0];
        $creada = self::cuando($tarea['fecha'] ?? null, $tarea['cct_created'] ?? null)[0];
        if ($creada === null) continue;
        $r = OfertaCompatible::requisitos($tarea, $x['llamadas'][(int) ($tarea['id_llamada'] ?? 0)] ?? null, $iniciales[(int) $tareas[0]['_ID']] ?? [], $f['tema']);
        // El responsable de hoy: el de la última tarea de la búsqueda.
        $emp = trim((string) ($tareas[count($tareas) - 1]['id_empleado'] ?? ''));
        $emp = $emp !== '' && $emp !== '0' ? $emp : 'sin_asignar';
        $casos[] = ['mes' => (new DateTimeImmutable('@' . $creada))->setTimezone($zona)->format('Y-m'), 'oferta' => OfertaCompatible::evaluar($r, $creada, $f['tema'], $inventario),
          'atencion' => OfertaCompatible::atencion($partes, $ahora), 'cerrada' => $cerrada, 'id_empleado' => $emp, 'nombre' => $nombres[$emp] ?? ($emp === 'sin_asignar' ? 'Sin asignar' : null),
          'pedido' => ['tipo' => $r['tipo'] === '*' ? 'Cualquiera' : $r['tipo'], 'barrios' => is_array($r['barrios']) ? array_map(fn($b) => $barrios[$b] ?? mb_convert_case($b, MB_CASE_TITLE, 'UTF-8'), $r['barrios']) : ['Cualquiera']]];
      }
    }
    arsort($gestiones);
    json([
      'success' => true, 'version' => self::VERSION, 'tema' => $f['tema'], 'generado' => self::iso($ahora), 'corte' => self::corte($f, $ahora), 'filters' => self::filtrosPublicos($f),
      'plazos' => ['cotizar_horas' => OfertaCompatible::PLAZO_COTIZAR, 'seguir_horas' => OfertaCompatible::PLAZO_SEGUIR],
    ] + OfertaCompatible::resumen($casos) + [
      'visitas' => $visitas, 'ofertas_compra' => $ofertas, 'gestiones' => $gestiones ?: new stdClass(),
      'historial_precios_desde' => $inventario['historial_desde'] !== null ? self::iso($inventario['historial_desde']) : null,
      'meta' => [
        'busqueda' => 'Cada búsqueda cuenta una vez, por la fecha de su primera tarea del período. Sin captaciones ni duplicados.',
        'oferta' => 'Con oferta: había al menos un inmueble publicado que cumplía lo que pidió. Sin oferta: se revisó todo y ninguno. Por verificar: falta un dato (faltantes); nunca se cuenta como sin oferta.',
        'atencion' => 'Horas de la jornada comercial: lunes a viernes de 8 a 12 y de 2 a 6, sábados de 8 a 12. El seguimiento es el primer contacto humano después de cotizar y antes del estudio.',
        'gestiones' => 'Lo que no se registra en el panel no aparece: que falte un contacto no prueba que no se hizo.',
      ],
    ]);
  }

  /** Ficha acumulada de cada tarea, con lo heredado de los traslados: [_ID => DemandaRequisitos::acumulada] (o iniciales). */
  private static function fichas(mysqli $db, array $ids, array $busquedas, ?int $corte, bool $iniciales = false): array
  {
    $tabla = DB_PREFIX . DemandaRequisitos::TABLA;
    if (!$ids || !self::existe($db, $tabla)) return [];
    $cadenas = $todas = [];
    foreach ($ids as $id) foreach ($cadenas[(int) $id] = DemandaRequisitos::cadena((int) $id, $busquedas) as $x) $todas[$x] = true;
    $filas = [];
    foreach (array_chunk(array_keys($todas), 1000) as $lote) {
      foreach (self::q($db, "SELECT id_ticket, campo, estado, valor, id_empleado, fecha FROM {$tabla} WHERE id_ticket IN (" . implode(',', $lote) . ') ORDER BY id') as $r) $filas[] = $r;
    }
    if (!$filas) return [];
    if ($iniciales) {
      $de = [];
      foreach ($filas as $r) $de[(int) $r['id_ticket']][] = $r;
      return array_filter(array_map(fn($c) => DemandaRequisitos::iniciales($c, array_merge([], ...array_values(array_intersect_key($de, array_flip($c))))), $cadenas));
    }
    $vigentes = DemandaRequisitos::vigentes($filas, $corte);
    return array_filter(array_map(fn($c) => DemandaRequisitos::acumulada($c, $vigentes), $cadenas));
  }

  /** Tareas con algo por hacer con fecha de hoy en adelante, como proxima_accion del detalle: [_ID => true]. */
  private static function conProximoPaso(mysqli $db, array $ids, int $ahora): array
  {
    $p = DB_PREFIX;
    $hoy = strtotime('today', $ahora);
    $cols = self::columnas($db, "{$p}jet_cct_tickets");
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      $n = implode(',', $lote);
      $sel = implode(', ', array_filter(['_ID', isset($cols['fecha_retomar']) ? 'fecha_retomar' : null, isset($cols['fecha_recordatorio']) ? 'fecha_recordatorio' : null]));
      foreach (self::q($db, "SELECT {$sel} FROM {$p}jet_cct_tickets WHERE _ID IN ({$n})") as $r) foreach (['fecha_retomar', 'fecha_recordatorio'] as $c) if ((self::ts($r[$c] ?? null) ?? 0) >= $hoy) $out[(int) $r['_ID']] = true;
      if (self::existe($db, 'calendario_actividades')) foreach (self::q($db, "SELECT id_ticket, fecha_inicio, estado FROM calendario_actividades WHERE id_ticket IN ({$n}) AND fecha_inicio >= '" . date('Y-m-d H:i:s', $ahora) . "'") as $r) if (ReporteCitas::estado($r['estado']) === 'pendiente') $out[(int) $r['id_ticket']] = true;
      if (self::existe($db, "{$p}jet_cct_log_llamadas")) foreach (self::q($db, "SELECT id_ticket, siguiente_contacto FROM {$p}jet_cct_log_llamadas WHERE TRIM(COALESCE(siguiente_contacto, '')) <> '' AND TRIM(id_ticket) IN ('" . implode("','", $lote) . "')") as $r) if ((self::ts($r['siguiente_contacto']) ?? 0) >= $hoy) $out[(int) $r['id_ticket']] = true;
    }
    return $out;
  }

  /**
   * Cada búsqueda del universo por su última tarea, con lo que pide, su ficha y su calificación: [id_busqueda => ['creada' =>
   * de esa tarea, 'demanda', 'ficha'] + Calificacion::de()].
   */
  private static function calificadas(mysqli $db, array $universo, string $tema, ?int $corte, int $ahora): array
  {
    $fichas = self::fichas($db, array_column($universo['filas'], '_ID'), $universo['busquedas'], $corte);
    $ultimas = [];
    foreach ($universo['filas'] as $t) {
      $t['_creada'] = self::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
      if ($t['_creada'] === null) continue;
      $k = $universo['busquedas'][(int) $t['_ID']]['origen'] ?? (int) $t['_ID'];
      if (!isset($ultimas[$k]) || [$t['_creada'], (int) $t['_ID']] > [$ultimas[$k]['_creada'], (int) $ultimas[$k]['_ID']]) $ultimas[$k] = $t;
    }
    $ids = array_map(fn($t) => (int) $t['_ID'], array_values($ultimas));
    $solicitudes = self::solicitudes($db, $ids);
    $siguen = self::conProximoPaso($db, $ids, $ahora);
    $catalogo = self::catalogoBarrios($db);
    $out = [];
    foreach ($ultimas as $k => $t) {
      $id = (int) $t['_ID'];
      [$ticket, $llamada] = $solicitudes[$id] ?? [$t, null];
      $ficha = $fichas[$id] ?? [];
      $d = DemandaRequisitos::aplicar(self::demanda($ticket, $llamada, [], [], $catalogo, $t['_creada'], $tema), $ficha, $t['_creada'], $tema);
      $out[$k] = ['creada' => $t['_creada'], 'demanda' => $d, 'ficha' => $ficha] + Calificacion::de($d, $ficha, $tema, $t['_creada'], $corte ?? $ahora,
        ['contacto' => self::claveContacto($t) !== null, 'responsable' => !in_array(trim((string) $t['id_empleado']), ['', '0'], true), 'proxima_accion' => isset($siguen[$id]), 'abierta' => !self::estaCerrada((string) $t['estado'], (string) $t['estado_comercial'])]);
    }
    return $out;
  }

  /**
   * Las necesidades que empezaron en el período, para los resultados de campañas: [raíz => ['lineas', 'busquedas', 'tareas' => la
   * primera primero, 'creada', 'calificada', 'excepcion', 'calificada_ts']]. Una necesidad en arriendo y en compra es una. Una
   * búsqueda que venía de antes del período no entra: ya se contó en el suyo.
   */
  public static function necesidadesDelPeriodo(mysqli $db, array $temas, string $desde, string $hasta, int $ahora): array
  {
    $raices = self::raicesNecesidad($db, self::filasEspeciales($db), null);
    $ini = (new DateTimeImmutable($desde, new DateTimeZone(self::ZONA)))->getTimestamp();
    $out = [];
    foreach ($temas as $tema) {
      $u = self::tareasDelPeriodo($db, $tema, $desde, $hasta);
      $tareas = $creadas = [];
      foreach ($u['filas'] as $t) {
        $k = $u['busquedas'][(int) $t['_ID']]['origen'] ?? (int) $t['_ID'];
        $ts = self::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
        if ($ts !== null) $creadas[$k][(int) $t['_ID']] = $ts;
      }
      // La primera tarea puede ser de antes, o un duplicado que no está en el universo.
      $faltan = array_values(array_filter(array_keys($creadas), fn($k) => !isset($creadas[$k][$k])));
      foreach (array_chunk($faltan, 1000) as $lote) foreach (self::q($db, 'SELECT _ID, fecha, cct_created FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', $lote) . ')') as $t) {
        $ts = self::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
        if ($ts !== null) $creadas[(int) $t['_ID']][(int) $t['_ID']] = $ts;
      }
      foreach (self::calificadas($db, $u, $tema, null, $ahora) as $k => $x) {
        $suyas = $creadas[$k] ?? [];
        if (!$suyas || min($suyas) < $ini) continue;
        asort($suyas);
        $c = $x['calificacion'];
        $primera = $x['ficha']['calificacion'] ?? null;
        $si = $c['estado'] === 'calificada' || ($primera['valor']['estado'] ?? null) === 'calificada';
        $raiz = $raices[$k] ?? $k;
        $ts = $primera['ts'] ?? ($c['calificada_desde'] !== null ? strtotime($c['calificada_desde']) : min($suyas));
        $o = $out[$raiz] ?? ['lineas' => [], 'busquedas' => [], '_tareas' => [], 'creada' => PHP_INT_MAX, 'calificada' => false, 'excepcion' => false, 'calificada_ts' => null];
        $o['lineas'][] = $tema === 'Venta' ? 'venta' : 'arriendo';
        $o['busquedas'][] = (int) $k;
        $o['_tareas'] += $suyas;
        $o['creada'] = min($o['creada'], min($suyas));
        $o['excepcion'] = $o['excepcion'] || $c['estado'] === 'excepcion';
        if ($si) $o['calificada_ts'] = min($ts, $o['calificada_ts'] ?? $ts);
        $o['calificada'] = $o['calificada'] || $si;
        $out[$raiz] = $o;
      }
    }
    foreach ($out as &$o) {
      asort($o['_tareas']);
      $o = ['tareas' => array_keys($o['_tareas']), 'lineas' => array_values(array_unique($o['lineas']))] + array_diff_key($o, ['_tareas' => 1]);
    }
    unset($o);
    return $out;
  }

  /** Las filas de la ficha que no son un dato de lo que busca: cambios de operación y necesidades unidas. */
  private static function filasEspeciales(mysqli $db): array
  {
    $tabla = DB_PREFIX . DemandaRequisitos::TABLA;
    return self::existe($db, $tabla) ? self::q($db, "SELECT id_ticket, campo, estado, valor, fecha FROM {$tabla} WHERE campo IN ('operacion', 'necesidad') ORDER BY id") : [];
  }

  /** [id_busqueda => raíz] de las búsquedas unidas con otra de la otra operación. */
  private static function raicesNecesidad(mysqli $db, array $especiales, ?int $corte): array
  {
    $vinculos = NecesidadesDemanda::vinculos($especiales, $corte);
    if (!$vinculos) return [];
    $ids = implode(',', array_unique(array_merge(...$vinculos)));
    $porTema = $origen = [];
    foreach (self::q($db, 'SELECT _ID, fecha, cct_created, cct_modified, estado, estado_comercial, celular_solicitante, celular_wsp, id_cliente, correo_solicitante, tema_ayuda FROM ' . DB_PREFIX . "jet_cct_tickets WHERE _ID IN ({$ids})") as $t) $porTema[self::clave((string) $t['tema_ayuda'])][] = $t;
    foreach ($porTema as $tema => $tareas) $origen += self::origenes($db, ucfirst($tema), $tareas);
    return NecesidadesDemanda::raices($vinculos, $origen);
  }

  /** ficha_al=AAAA-MM-DD: la ficha como estaba al final de ese día. Sin él, la de hoy. */
  private static function corteFicha(): ?int
  {
    $f = self::fechaParam(param('ficha_al', ''));
    return $f !== null ? (new DateTimeImmutable($f . ' 23:59:59', new DateTimeZone(self::ZONA)))->getTimestamp() : null;
  }

  /** Solo lo que dice la solicitud (tarea y su llamada de origen), sin historial: [_ID => [tarea, llamada|null]]. */
  private static function solicitudes(mysqli $db, array $ids): array
  {
    $p = DB_PREFIX;
    $tc = self::columnas($db, "{$p}jet_cct_tickets");
    $to = fn(string $c) => isset($tc[$c]) ? "t.`{$c}`" : "NULL AS `{$c}`";
    $out = $de = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (self::q($db, "SELECT t._ID, t.fecha, t.cct_created, t.tipo_inmueble, t.destinacion, t.uso, t.factores, t.presupuesto, t.precio, t.barrio, t.id_inmueble, t.id_llamada,
          {$to('barrios_pedidos')}, {$to('presupuesto_minimo')}, {$to('incluye_administracion')}, {$to('proposito')}, {$to('tiene_presupuesto')}, {$to('busca_como_anuncio')},
          LEFT(COALESCE(t.descripcion, ''), 3000) AS _texto_descripcion, LEFT(COALESCE(t.asunto, ''), 500) AS _texto_asunto
        FROM {$p}jet_cct_tickets t WHERE t._ID IN (" . implode(',', $lote) . ')') as $r) {
        $out[(int) $r['_ID']] = [$r, null];
        $l = trim((string) $r['id_llamada']);
        if (ctype_digit($l) && (int) $l > 0) $de[(int) $l] = (int) $r['_ID'];
      }
    }
    $ll = "{$p}jet_cct_cct_llamadas";
    if (!$out || !self::existe($db, $ll)) return $out;
    $lc = self::columnas($db, $ll);
    $lo = fn(string $c) => isset($lc[$c]) ? "l.`{$c}`" : "NULL AS `{$c}`";
    // Las que apuntan a la tarea y la que ella dice que la originó, como en el detalle.
    $porTarea = [];
    foreach (array_chunk(array_keys($out), 1000) as $lote) {
      $suyas = array_keys(array_intersect($de, $lote));
      foreach (self::q($db, "SELECT l._ID, l.id_ticket, l.fecha, l.cct_created, {$lo('mes_inmueble')}, {$lo('cliente_inmediato')}, {$lo('presupuesto')}, {$lo('barrio')},
          {$lo('barrios_pedidos')}, {$lo('presupuesto_minimo')}, {$lo('incluye_administracion')}, {$lo('proposito')}, {$lo('tiene_presupuesto')}, {$lo('busca_como_anuncio')}, {$lo('cct_author_id')},
          LEFT(COALESCE(l.descripcion, ''), 3000) AS _texto_descripcion, LEFT(COALESCE(l.observacion, ''), 1000) AS _texto_observacion
        FROM {$ll} l WHERE TRIM(COALESCE(l.id_ticket, '')) IN ('" . implode("','", $lote) . "')" . ($suyas ? ' OR l._ID IN (' . implode(',', $suyas) . ')' : '')) as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        if (!isset($out[$tid])) $tid = $de[(int) $r['_ID']] ?? 0;
        if (isset($out[$tid])) $porTarea[$tid][(int) $r['_ID']] = $r;
      }
    }
    // Solo la llamada de la solicitud: una más vieja es de otra búsqueda y lo que dijo entonces no describe esta.
    foreach ($porTarea as $id => $llamadas) {
      $t = $out[$id][0];
      $origen = array_search('origen', self::relacionLlamadas($llamadas, trim((string) $t['id_llamada']), self::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0]), true);
      if ($origen !== false) $out[$id][1] = $llamadas[$origen];
    }
    return $out;
  }

  /** GET reportes/tickets/conversion/eventos */
  public static function eventos()
  {
    $db = db();
    $alcance = self::alcance();
    $f = self::filtros($db, $alcance);
    $universo = self::universo($db, $f);
    $pagina = self::paginar($universo['filas'], $f['cursor'], $f['limit']);
    $ahora = time();
    $fuentes = self::fuentes($db, array_column($pagina['filas'], '_ID'));
    $eventos = [];
    foreach ($pagina['filas'] as $t) {
      $id = (int) $t['_ID'];
      $busqueda = $universo['busquedas'][$id] ?? null;
      foreach (self::cronologia($t, self::fuentesDe($fuentes, $id), $ahora) as $e) {
        $e['id_busqueda'] = $busqueda['origen'] ?? $id;
        $e['actor'] = self::actor($e['actor'], $fuentes['funcionarios']);
        $eventos[] = $e;
      }
    }
    $sinTarea = null;
    if (self::siNo(param('incluir_llamadas_sin_tarea', '0'))) {
      $sinTarea = self::llamadasSinTarea($db, $f, $fuentes['funcionarios']);
    }
    json([
      'success' => true,
      'version' => self::VERSION,
      'tipo' => strtolower($f['tema']),
      'tema' => $f['tema'],
      'generado' => self::iso($ahora),
      'corte' => self::corte($f, $ahora),
      'filters' => self::filtrosPublicos($f),
      'paginacion' => $pagina['paginacion'],
      'eventos' => $eventos,
      'llamadas_sin_tarea' => $sinTarea,
      'tipos_evento' => self::tiposEvento(),
      'meta' => self::meta(),
    ]);
  }

  /** GET reportes/tickets/conversion/tiempos */
  public static function tiempos()
  {
    $db = db();
    $alcance = self::alcance();
    $f = self::filtros($db, $alcance);
    $ahora = time();
    $limites = self::limitesTramos($db);

    $actual = self::duracionesDe($db, $f, $ahora);
    // Equipo: mismo período y mismo canal (medio), todos los asesores.
    $fEquipo = $f;
    $fEquipo['ids'] = [];
    $fEquipo['sin_asesor'] = false;
    $equipo = ($f['ids'] || $f['sin_asesor']) ? self::duracionesDe($db, $fEquipo, $ahora) : $actual;
    // Mismo período del año anterior, mismos filtros.
    $fAnterior = self::filtrosAnioAnterior($f);
    $anterior = self::duracionesDe($db, $fAnterior, $ahora);

    $tramos = [];
    foreach (array_keys(self::TRAMOS) as $tramo) {
      $limite = $limites[$tramo]['dias'] ?? null;
      $tramos[$tramo] = [
        'desde' => self::TRAMOS[$tramo][0],
        'hasta' => self::TRAMOS[$tramo][1],
        'limite' => $limites[$tramo],
        'seleccion' => self::estadisticaTramo($actual, $tramo, $limite),
        'equipo' => self::estadisticaTramo($equipo, $tramo, $limite),
        'anio_anterior' => self::estadisticaTramo($anterior, $tramo, $limite),
        'equipo_por_canal' => self::porCanal($equipo, $tramo, $limite),
      ];
    }
    json([
      'success' => true,
      'version' => self::VERSION,
      'tipo' => strtolower($f['tema']),
      'tema' => $f['tema'],
      'generado' => self::iso($ahora),
      'corte' => self::corte($f, $ahora),
      'filters' => self::filtrosPublicos($f),
      'anio_anterior' => self::filtrosPublicos($fAnterior),
      'tickets_unicos' => ['seleccion' => count($actual), 'equipo' => count($equipo), 'anio_anterior' => count($anterior)],
      'medicion' => self::medicion($limites),
      'tramos' => $tramos,
      // Por asesor y empresa con la misma regla: los tickets de los asesores suman los de la empresa.
      'por_asesor' => self::tiemposPorAsesor($equipo, $limites, self::nombres($db, array_column($equipo, 'id_empleado'))),
      'hitos_cobertura' => ['seleccion' => self::coberturaHitos($actual), 'equipo' => self::coberturaHitos($equipo)],
      'revision' => [
        'nota' => 'Solo sugiere revisar: el supervisor ve la evidencia. Nada aquí cierra, reasigna ni sanciona.',
        'casos' => self::casosParaRevisar($actual, $limites),
      ],
      'meta' => self::meta(),
    ]);
  }

  // ======================================================================
  //  Acceso y filtros
  // ======================================================================

  /**
   * Quién pide y qué puede ver. Siempre exige token o sesión (el detalle trae datos por persona).
   * Token de servidor: el sistema que llama ya aplicó sus permisos y declara el rol (gerencia por defecto).
   * Sesión de navegador: un funcionario que no es administrador solo ve sus tareas.
   */
  public static function alcance(): array
  {
    $quien = class_exists('ApiClaves') ? ApiClaves::identificar($_SERVER) : ['tipo' => 'anonimo'];
    $perfil = null;
    if ($quien['tipo'] === 'sesion' && class_exists('AccesoReportes')) $perfil = AccesoReportes::perfilDelPedido();
    $ids = self::lista(param('id_empleado', ''));
    $r = self::validarAlcance($quien['tipo'], (string) param('rol', ''), $ids, $perfil);
    if (!$r['ok']) json(['success' => false, 'error' => true, 'message' => $r['mensaje']], $r['http']);
    return $r;
  }

  /**
   * Regla de acceso (sin base de datos, para las pruebas).
   * @return array{ok:bool, http?:int, mensaje?:string, rol?:string, ids?:array, forzado?:bool}
   */
  public static function validarAlcance(string $tipo, string $rol, array $ids, ?array $perfil): array
  {
    $rol = strtolower(trim($rol));
    if ($tipo === 'anonimo') {
      return ['ok' => false, 'http' => 401, 'mensaje' => 'Esta consulta pide el token de la API (X-Reportes-Token) o una sesión de Reportes gerenciales.'];
    }
    if ($tipo === 'sesion') {
      if (!$perfil) return ['ok' => false, 'http' => 401, 'mensaje' => 'La sesión no es válida o venció.'];
      if (!empty($perfil['permisos']['admin'])) return ['ok' => true, 'rol' => 'gerencia', 'ids' => $ids, 'forzado' => false];
      $propio = (string) ($perfil['perfil']['id_empleado'] ?? '');
      return ['ok' => true, 'rol' => 'consultor', 'ids' => [$propio], 'forzado' => true];
    }
    if ($rol === '') $rol = 'gerencia';
    if (!in_array($rol, ['gerencia', 'equipo', 'consultor'], true)) {
      return ['ok' => false, 'http' => 400, 'mensaje' => 'rol debe ser gerencia, equipo o consultor.'];
    }
    $reales = array_values(array_filter($ids, fn($i) => $i !== 'sin_asignar'));
    if ($rol === 'consultor' && count($reales) !== 1) {
      return ['ok' => false, 'http' => 400, 'mensaje' => 'Con rol consultor envíe exactamente un id_empleado.'];
    }
    if ($rol === 'equipo' && !$reales) {
      return ['ok' => false, 'http' => 400, 'mensaje' => 'Con rol equipo envíe los id_empleado del equipo, separados por coma.'];
    }
    return ['ok' => true, 'rol' => $rol, 'ids' => $rol === 'consultor' ? $reales : $ids, 'forzado' => false];
  }

  /** Filtros de las tres rutas. */
  private static function filtros(mysqli $db, array $alcance): array
  {
    $mes = function ($v) {
      if ($v === null || $v === '' || (int) $v <= 0) return null;
      return max(1, min(12, (int) $v));
    };
    $year = (int) param('year', date('Y'));
    $month = $mes(param('month', null));
    $from = $mes(param('month_from', null));
    $to = $mes(param('month_to', null));
    if ($from !== null && $to !== null && $from > $to) [$from, $to] = [$to, $from];
    // Con un solo extremo, el otro es el del año: antes se ignoraba y el total sumaba meses que el corte decía no incluir.
    if ($month === null && ($from === null) !== ($to === null)) { $from = $from ?? 1; $to = $to ?? 12; }
    if ($from !== null && $to !== null) $month = null;
    $desde = self::fechaParam(param('desde', ''));
    $hasta = self::fechaParam(param('hasta', ''));

    $ids = $alcance['ids'] ?? [];
    $sinAsesor = in_array('sin_asignar', $ids, true);
    $ids = array_values(array_filter($ids, fn($i) => $i !== 'sin_asignar' && $i !== ''));

    $limit = (int) param('limit', self::LIMITE_POR_DEFECTO);
    $limit = max(1, min(self::LIMITE_MAXIMO, $limit ?: self::LIMITE_POR_DEFECTO));
    $cursor = trim((string) param('cursor', ''));

    return [
      'year' => $year, 'month' => $month, 'month_from' => $from, 'month_to' => $to,
      'desde' => $desde, 'hasta' => $hasta,
      'tema' => self::temaParam(param('tema', 'Arriendo')),
      'compradores' => self::siNo(param('compradores', '0')),
      'ids' => $ids, 'sin_asesor' => $sinAsesor,
      'estado_comercial' => self::lista(param('estado_comercial', '')),
      'estado' => self::lista(param('estado', '')),
      'estado_administrativo' => self::lista(param('estado_administrativo', '')),
      'medio' => self::lista(param('medio', '')),
      'grupo' => self::lista(param('grupo', '')),
      'conciliacion' => self::lista(param('conciliacion', '')),
      'id_ticket' => array_values(array_filter(array_map('intval', self::lista(param('id_ticket', ''))))),
      'cursor' => ctype_digit($cursor) ? (int) $cursor : 0,
      'limit' => $limit,
      'rol' => $alcance['rol'] ?? 'gerencia',
      'forzado' => !empty($alcance['forzado']),
    ];
  }

  /** Tema del pedido: Arriendo (por defecto) o Venta. Otro valor corta con 400: los dos se miden por separado. */
  private static function temaParam($v): string
  {
    $k = self::clave((string) $v);
    if ($k === '' || $k === 'arriendo') return 'Arriendo';
    if ($k === 'venta') return 'Venta';
    json(['success' => false, 'error' => true, 'message' => 'tema debe ser Arriendo o Venta.'], 400);
  }

  private static function filtrosPublicos(array $f): array
  {
    $out = $f;
    $out['id_empleado'] = $f['ids'] ? implode(',', $f['ids']) : null;
    unset($out['ids'], $out['movidas']);
    return $out;
  }

  private static function filtrosAnioAnterior(array $f): array
  {
    $f['year'] = $f['year'] - 1;
    foreach (['desde', 'hasta'] as $k) {
      if ($f[$k]) $f[$k] = (new DateTimeImmutable($f[$k], new DateTimeZone(self::ZONA)))->modify('-1 year')->format('Y-m-d');
    }
    return $f;
  }

  /** Condición SQL del universo (alias t). */
  private static function condicion(mysqli $db, array $f): string
  {
    $fecha = ReporteTickets::fechaSql('t.fecha');
    $c = [];
    $c[] = "UPPER(TRIM(COALESCE(t.tema_ayuda, ''))) COLLATE utf8mb4_unicode_520_ci = '" .
      $db->real_escape_string(mb_strtoupper($f['tema'], 'UTF-8')) . "' COLLATE utf8mb4_unicode_520_ci";
    // A un corte anterior, cada tarea en la operación que buscaba entonces (NecesidadesDemanda::movidas).
    if (!empty($f['movidas']['salen'])) $c[0] = '(' . $c[0] . ' AND t._ID NOT IN (' . implode(',', $f['movidas']['salen']) . '))';
    if (!empty($f['movidas']['entran'])) $c[0] = '(' . $c[0] . ' OR t._ID IN (' . implode(',', $f['movidas']['entran']) . '))';
    $c[] = $fecha . ' IS NOT NULL';
    if ($f['desde'] || $f['hasta']) {
      if ($f['desde']) $c[] = $fecha . " >= '" . $f['desde'] . " 00:00:00'";
      if ($f['hasta']) $c[] = $fecha . " <= '" . $f['hasta'] . " 23:59:59'";
    } else {
      $c[] = 'YEAR(' . $fecha . ') = ' . (int) $f['year'];
      if ($f['month_from'] !== null && $f['month_to'] !== null) $c[] = 'MONTH(' . $fecha . ') BETWEEN ' . (int) $f['month_from'] . ' AND ' . (int) $f['month_to'];
      elseif ($f['month'] !== null) $c[] = 'MONTH(' . $fecha . ') = ' . (int) $f['month'];
    }
    $en = function (string $col, array $vals) use ($db) {
      $v = array_map(fn($x) => "'" . $db->real_escape_string($x) . "' COLLATE utf8mb4_unicode_520_ci", $vals);
      return "TRIM(COALESCE({$col}, '')) COLLATE utf8mb4_unicode_520_ci IN (" . implode(',', $v) . ')';
    };
    $asesor = [];
    if ($f['ids']) $asesor[] = $en('t.id_empleado', $f['ids']);
    if ($f['sin_asesor']) $asesor[] = "TRIM(COALESCE(t.id_empleado, '')) IN ('', '0')";
    if ($asesor) $c[] = '(' . implode(' OR ', $asesor) . ')';
    if ($f['estado_comercial']) $c[] = $en('t.estado_comercial', $f['estado_comercial']);
    if ($f['estado']) $c[] = $en('t.estado', $f['estado']);
    if ($f['estado_administrativo']) $c[] = $en('t.estado_administrativo', $f['estado_administrativo']);
    if ($f['medio']) $c[] = $en('t.medio', $f['medio']);
    if ($f['id_ticket']) $c[] = 't._ID IN (' . implode(',', array_map('intval', $f['id_ticket'])) . ')';
    return implode(' AND ', $c);
  }

  // ======================================================================
  //  Universo (todas las tareas del filtro, columnas livianas)
  // ======================================================================

  /**
   * Tareas del filtro (columnas livianas) con grupo, conciliación y búsqueda. Con $motivos, además el motivo del
   * embudo de cada tarea (la regla de reportes/tickets/conversion, ReporteTickets::motivosPorTarea) y su causa.
   */
  private static function universo(mysqli $db, array $f, bool $motivos = false): array
  {
    $tickets = DB_PREFIX . 'jet_cct_tickets';
    $v = ReporteTickets::vinculosArriendo($db);
    $donde = self::condicion($db, $f);
    $cols = self::columnas($db, $tickets);
    $motivoCol = isset($cols['motivo_cierre']) ? 't.motivo_cierre' : 'NULL AS motivo_cierre';
    $filas = self::q($db, "
      SELECT t._ID, t.fecha, t.cct_created, t.cct_modified, t.estado, t.estado_comercial, t.estado_administrativo,
        t.id_empleado, t.medio, t.celular_solicitante, t.celular_wsp, t.id_cliente, t.correo_solicitante, {$motivoCol},
        COALESCE(vv.vinculado, 0) AS vinculado, COALESCE(vv.aprobado, 0) AS aprobado, COALESCE(vv.colocada, 0) AS colocada,
        COALESCE(vv.estudios, 0) AS estudios
      FROM {$tickets} t
      LEFT JOIN (
        SELECT t._ID AS tid,
          MAX(CASE WHEN {$v['entregado']} THEN 1 ELSE 0 END) AS vinculado,
          MAX(CASE WHEN {$v['aprobado']} THEN 1 ELSE 0 END) AS aprobado,
          MAX(CASE WHEN {$v['aprobado']} AND {$v['entregado']} THEN 1 ELSE 0 END) AS colocada,
          COUNT(DISTINCT e._ID) AS estudios
        FROM {$tickets} t {$v['join_estudio']} {$v['join_contrato']}
        WHERE {$donde}
        GROUP BY t._ID
      ) vv ON vv.tid = t._ID
      WHERE {$donde}
      ORDER BY t._ID ASC");

    $venta = $f['tema'] === 'Venta';
    $porTarea = [];
    // El motivo del embudo (etapas de estudio y entrega) es de arriendo; en venta la causa sale solo de motivo_cierre.
    if ($motivos && $filas && !$venta) {
      $porTarea = ReporteTickets::motivosPorTarea($db, fn($sql) => self::q($db, $sql), $tickets, $v['join_estudio'] . $v['join_contrato'],
        $donde, $v['aprobado'], $v['entregado']);
    }
    // En venta, «vinculado» es la venta registrada (inmuebles vendidos) ligada a la tarea.
    $vendidas = $venta ? self::tareasConVenta($db, array_column($filas, '_ID')) : [];
    foreach ($filas as &$t) {
      if ($venta) {
        $t['vinculado'] = isset($vendidas[(int) $t['_ID']]) ? 1 : 0;
        $t['aprobado'] = $t['colocada'] = 0;
      }
      $t['grupo'] = self::grupoEmbudo((string) $t['estado_comercial'], $f['tema']);
      $t['conciliacion'] = self::conciliacion($t['grupo'] === ($venta ? 'vendida' : 'entregada'), (int) $t['vinculado'] === 1);
      $t['contacto_clave'] = self::claveContacto($t);
      if ($motivos) {
        $t['motivo_embudo'] = $porTarea[(int) $t['_ID']] ?? null;
        $t['cerrada'] = self::estaCerrada((string) $t['estado'], (string) $t['estado_comercial']);
        $t['causa'] = $t['cerrada'] ? self::causaTarea($t['motivo_cierre'] ?? null, $t['motivo_embudo']) : null;
      }
    }
    unset($t);
    if ($f['grupo']) $filas = array_values(array_filter($filas, fn($t) => in_array($t['grupo'], $f['grupo'], true)));
    if ($f['conciliacion']) $filas = array_values(array_filter($filas, fn($t) => in_array($t['conciliacion'], $f['conciliacion'], true)));
    // Compradores (o arrendatarios): sin captaciones, recaptaciones ni duplicados.
    if ($f['compradores']) $filas = array_values(array_filter($filas, fn($t) => $t['grupo'] !== 'excluida'));

    // Traslados: la tarea siguiente del mismo contacto (aunque sea de otro período) es la misma búsqueda.
    $vecinos = self::vecinosTraslado($db, $f, $filas);
    $busquedas = self::busquedas(array_merge($filas, $vecinos));
    return ['filas' => $filas, 'busquedas' => $busquedas];
  }

  /**
   * El mismo universo de tareas para otros informes: tema (Arriendo o Venta) y creación entre dos fechas (AAAA-MM-DD), sin captaciones
   * ni duplicados. ['filas' => tareas con estudios, aprobado, colocada, vinculado y grupo, 'busquedas' => [_ID => [origen…]]].
   */
  public static function tareasDelPeriodo(mysqli $db, string $tema, string $desde, string $hasta): array
  {
    return self::universo($db, ['year' => 0, 'month' => null, 'month_from' => null, 'month_to' => null, 'desde' => $desde, 'hasta' => $hasta, 'tema' => $tema, 'compradores' => true,
      'ids' => [], 'sin_asesor' => false, 'estado_comercial' => [], 'estado' => [], 'estado_administrativo' => [], 'medio' => [], 'grupo' => [], 'conciliacion' => [], 'id_ticket' => []]);
  }

  /** Tareas de arriendo cercanas (antes y después) de los mismos contactos, para encadenar traslados. */
  private static function vecinosTraslado(mysqli $db, array $f, array $filas): array
  {
    if (!$filas) return [];
    $claves = [];
    foreach ($filas as $t) if ($t['contacto_clave'] !== null) $claves[$t['contacto_clave']] = true;
    if (!$claves) return [];
    $min = PHP_INT_MAX;
    $max = 0;
    foreach ($filas as $t) {
      $ts = self::ts($t['fecha']) ?? self::ts($t['cct_created']);
      if ($ts === null) continue;
      $min = min($min, $ts);
      $max = max($max, $ts);
    }
    if ($max === 0) return [];
    $margen = self::DIAS_TRASLADO * 86400;
    $tickets = DB_PREFIX . 'jet_cct_tickets';
    $fecha = ReporteTickets::fechaSql('t.fecha');
    $tema = $db->real_escape_string(mb_strtoupper($f['tema'], 'UTF-8'));
    $ya = [];
    foreach ($filas as $t) $ya[(int) $t['_ID']] = true;
    $out = [];
    foreach (self::q($db, "
      SELECT t._ID, t.fecha, t.cct_created, t.cct_modified, t.estado, t.estado_comercial, t.celular_solicitante, t.celular_wsp,
        t.id_cliente, t.correo_solicitante
      FROM {$tickets} t
      WHERE UPPER(TRIM(COALESCE(t.tema_ayuda, ''))) COLLATE utf8mb4_unicode_520_ci = '{$tema}' COLLATE utf8mb4_unicode_520_ci
        AND {$fecha} BETWEEN '" . date('Y-m-d H:i:s', $min - $margen) . "' AND '" . date('Y-m-d H:i:s', $max + $margen) . "'") as $t) {
      if (isset($ya[(int) $t['_ID']])) continue;
      $t['contacto_clave'] = self::claveContacto($t);
      if ($t['contacto_clave'] !== null && isset($claves[$t['contacto_clave']])) $out[] = $t;
    }
    return $out;
  }

  /**
   * Búsqueda (primera tarea de la cadena de traslados) de unas tareas del tema: [_ID => origen], también de las vecinas.
   * Cada tarea necesita _ID, fecha, cct_created, estado_comercial y los campos de contacto (para encadenar).
   */
  public static function origenes(mysqli $db, string $tema, array $tareas): array
  {
    foreach ($tareas as &$t) $t['contacto_clave'] = self::claveContacto($t);
    unset($t);
    $vecinos = self::vecinosTraslado($db, ['tema' => $tema], $tareas);
    return array_map(fn($b) => $b['origen'], self::busquedas(array_merge($tareas, $vecinos)));
  }

  /** Búsqueda original de una tarea (ella misma si no viene de un traslado). */
  public static function busquedaOriginal(mysqli $db, string $tema, array $tarea): int
  {
    return (int) (self::origenes($db, $tema, [$tarea])[(int) $tarea['_ID']] ?? $tarea['_ID']);
  }

  /** Tareas con una venta registrada (inmuebles vendidos): [_ID => true]. */
  private static function tareasConVenta(mysqli $db, array $ids): array
  {
    $tabla = DB_PREFIX . 'jet_cct_inmuebles_vendidos';
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids || !self::existe($db, $tabla)) return [];
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (self::q($db, "SELECT DISTINCT TRIM(v.id__ticket) AS tid FROM {$tabla} v WHERE TRIM(v.id__ticket) IN ('" . implode("','", $lote) . "')") as $r) {
        $out[(int) $r['tid']] = true;
      }
    }
    return $out;
  }

  private static function paginar(array $filas, int $cursor, int $limit): array
  {
    $total = count($filas);
    $resto = $cursor > 0 ? array_values(array_filter($filas, fn($t) => (int) $t['_ID'] > $cursor)) : $filas;
    $pagina = array_slice($resto, 0, $limit);
    $mas = count($resto) > $limit;
    return [
      'filas' => $pagina,
      'paginacion' => [
        'limit' => $limit,
        'cursor' => $cursor ?: null,
        'siguiente_cursor' => $mas && $pagina ? (string) end($pagina)['_ID'] : null,
        'total' => $total,
        'en_pagina' => count($pagina),
        'orden' => '_ID ascendente (estable: el cursor es el último _ID recibido)',
      ],
    ];
  }

  // ======================================================================
  //  Fuentes de una página de tareas (consultas por lote)
  // ======================================================================

  private static function fuentes(mysqli $db, array $ids): array
  {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $vacio = ['tareas' => [], 'funcionarios' => [], 'inmuebles' => [], 'barrios' => []];
    if (!$ids) return $vacio;
    $out = $vacio;
    foreach (array_chunk($ids, 400) as $lote) {
      $parcial = self::fuentesLote($db, $lote);
      $out['tareas'] += $parcial['tareas'];
      $out['funcionarios'] += $parcial['funcionarios'];
      $out['inmuebles'] += $parcial['inmuebles'];
    }
    $out['barrios'] = self::catalogoBarrios($db);
    return $out;
  }

  private static function fuentesLote(mysqli $db, array $ids): array
  {
    $p = DB_PREFIX;
    $num = implode(',', $ids);
    $txt = "'" . implode("','", $ids) . "'";
    $tickets = "{$p}jet_cct_tickets";
    $cols = self::columnas($db, $tickets);
    $opc = function (string $c) use ($cols) { return isset($cols[$c]) ? "t.`{$c}`" : "NULL AS `{$c}`"; };

    $por = [];
    foreach ($ids as $id) $por[$id] = ['ticket' => null, 'llamadas' => [], 'historial' => [], 'notas' => [], 'cotizaciones' => [],
      'citas' => [], 'estudios' => [], 'cierres' => [], 'log' => [], 'seguimientos' => [], 'intervenciones' => [], 'ventas' => []];

    foreach (self::q($db, "SELECT t._ID, t.fecha, t.cct_created, t.cct_modified, t.fecha_actualizacion, t.tema_ayuda, t.medio, t.sucursal,
        t.estado, t.estado_comercial, t.estado_administrativo, t.id_empleado, t.nombre_empleado, t.id_creador, t.creador_por, t.id_llamada,
        t.tipo_inmueble, t.destinacion, t.uso, t.factores, t.presupuesto, t.precio, t.barrio, t.fecha_cita, t.fecha_recordatorio,
        {$opc('barrios_pedidos')}, {$opc('presupuesto_minimo')}, {$opc('incluye_administracion')}, {$opc('proposito')}, {$opc('tiene_presupuesto')}, {$opc('busca_como_anuncio')},
        t.celular_solicitante, t.celular_wsp, t.id_cliente, t.correo_solicitante, t.id_inmueble,
        LEFT(COALESCE(t.descripcion, ''), 3000) AS _texto_descripcion, LEFT(COALESCE(t.asunto, ''), 500) AS _texto_asunto,
        {$opc('fecha_retomar')}, {$opc('motivo_cierre')}, {$opc('fecha_cierre')}, {$opc('motivo_postergacion')}
      FROM {$tickets} t WHERE t._ID IN ({$num})") as $r) {
      $por[(int) $r['_ID']]['ticket'] = $r;
    }

    // Llamada que originó la tarea (id_llamada) y llamadas que apuntan a la tarea.
    $llamadas = "{$p}jet_cct_cct_llamadas";
    if (self::existe($db, $llamadas)) {
      $origen = [];
      foreach ($por as $id => $x) {
        $l = trim((string) ($x['ticket']['id_llamada'] ?? ''));
        if (ctype_digit($l) && (int) $l > 0) $origen[(int) $l] = $id;
      }
      $donde = "TRIM(COALESCE(l.id_ticket, '')) IN ({$txt})" . ($origen ? ' OR l._ID IN (' . implode(',', array_keys($origen)) . ')' : '');
      $lc = self::columnas($db, $llamadas);
      $lo = function (string $c) use ($lc) { return isset($lc[$c]) ? "l.`{$c}`" : "NULL AS `{$c}`"; };
      foreach (self::q($db, "SELECT l._ID, l.id_ticket, l.fecha, l.cct_created, l.medio, l.id_empleado, l.merece_ticket,
          {$lo('mes_inmueble')}, {$lo('cliente_inmediato')}, {$lo('presupuesto')}, {$lo('barrio')},
          {$lo('barrios_pedidos')}, {$lo('presupuesto_minimo')}, {$lo('incluye_administracion')}, {$lo('proposito')}, {$lo('tiene_presupuesto')}, {$lo('busca_como_anuncio')}, {$lo('cct_author_id')},
          LEFT(COALESCE(l.descripcion, ''), 3000) AS _texto_descripcion, LEFT(COALESCE(l.observacion, ''), 1000) AS _texto_observacion
        FROM {$llamadas} l WHERE {$donde}") as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        if (!isset($por[$tid])) $tid = $origen[(int) $r['_ID']] ?? 0;
        if (isset($por[$tid])) $por[$tid]['llamadas'][(int) $r['_ID']] = $r;
      }
    }

    $hist = "{$p}jet_cct_historial_del_ticket";
    $hc = self::columnas($db, $hist);
    $ho = function (string $c) use ($hc) { return isset($hc[$c]) ? "h.`{$c}`" : "NULL AS `{$c}`"; };
    foreach (self::q($db, "SELECT h._ID, h.id_ticket, h.fecha, h.cct_created, h.id_empleado, h.nombre, LEFT(COALESCE(h.respuesta, ''), 300) AS texto,
        {$ho('id_cotizacion_comercial')}, {$ho('id_estudio_aseguradora')}, {$ho('id_evento')}, {$ho('id_hoja_cierre')}
      FROM {$hist} h WHERE h.id_ticket IN ({$num}) ORDER BY h._ID") as $r) {
      $por[(int) $r['id_ticket']]['historial'][] = $r;
    }

    $notas = "{$p}jet_cct_notas_ticket";
    if (self::existe($db, $notas)) {
      foreach (self::q($db, "SELECT n._ID, n.id_ticket, n.fecha, n.cct_created, n.id_empleado, n.nombre, LEFT(n.observacion, 300) AS texto
        FROM {$notas} n WHERE TRIM(n.id_ticket) IN ({$txt})
          AND (n.observacion LIKE 'Estado comercial actualizado%' OR n.observacion LIKE 'La tarea volvió a%'
            OR n.observacion LIKE 'Responsable comercial actualizado%' OR n.observacion LIKE 'Gestión registrada: %' OR n.observacion LIKE 'Sin oferta compatible: %')
        ORDER BY n._ID") as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        $r['_nota'] = true;
        if (isset($por[$tid])) $por[$tid]['notas'][] = $r;
      }
    }

    $cot = "{$p}jet_cct_cotizacion_inmuebles";
    if (self::existe($db, $cot)) {
      $cc0 = self::columnas($db, $cot);
      $url = isset($cc0['url_pdf']) || isset($cc0['url_cotizacion'])
        ? "CASE WHEN TRIM(COALESCE(" . (isset($cc0['url_pdf']) ? 'c.url_pdf' : "''") . ", '')) <> '' OR TRIM(COALESCE(" . (isset($cc0['url_cotizacion']) ? 'c.url_cotizacion' : "''") . ", '')) <> '' THEN 1 ELSE 0 END"
        : '0';
      $co0 = function (string $c) use ($cc0) { return isset($cc0[$c]) ? "c.`{$c}`" : "NULL AS `{$c}`"; };
      $deCotizacion = [];
      foreach (self::q($db, "SELECT c._ID, c.id_ticket, c.fecha, c.cct_created, c.inmuebles, c.id_empleado, c.tipo, {$url} AS con_documento, {$co0('envio_correo')}, {$co0('envio_whatsapp')}
        FROM {$cot} c WHERE TRIM(c.id_ticket) IN ({$txt}) ORDER BY c._ID") as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        if (isset($por[$tid])) { $por[$tid]['cotizaciones'][] = $r; $deCotizacion[(int) $r['_ID']] = [$tid, count($por[$tid]['cotizaciones']) - 1]; }
      }
      // Lo que pasó con el aviso al cliente en la cola compartida (CommercialQuotesNotifier::quoteCreated del panel).
      if ($deCotizacion && self::existe($db, 'skc_notification_queue')) {
        foreach (array_chunk(array_keys($deCotizacion), 500) as $lote) {
          $claves = [];
          foreach ($lote as $cid) array_push($claves, "'cotizaciones:{$cid}:cliente'", "'cotizaciones:{$cid}:whatsapp'");
          foreach (self::q($db, 'SELECT dedupe_key, status, sent_at FROM skc_notification_queue WHERE dedupe_key IN (' . implode(',', $claves) . ') ORDER BY id') as $r) {
            if (!preg_match('/^cotizaciones:(\d+):(cliente|whatsapp)$/', (string) $r['dedupe_key'], $m) || !isset($deCotizacion[(int) $m[1]])) continue;
            [$tid, $n] = $deCotizacion[(int) $m[1]];
            $por[$tid]['cotizaciones'][$n]['_cola'][$m[2] === 'cliente' ? 'correo' : 'whatsapp'] = ['status' => (string) $r['status'], 'sent_at' => $r['sent_at']];
          }
        }
      }
    }

    // Citas del calendario compartido: evento ligado a la tarea que quedó en su historial o que el panel marcó como cita.
    if (self::existe($db, 'calendario_actividades')) {
      $enHistorial = [];
      foreach ($por as $x) foreach ($x['historial'] as $h) {
        $ev = trim((string) ($h['id_evento'] ?? ''));
        if ($ev !== '' && $ev !== '0') $enHistorial[$ev] = true;
      }
      $cc = self::columnas($db, 'calendario_actividades');
      $deCita = [];
      $co = function (string $c) use ($cc) { return isset($cc[$c]) ? "a.`{$c}`" : "NULL AS `{$c}`"; };
      foreach (self::q($db, "SELECT a.id, a.id_ticket, a.fecha_inicio, a.fecha_fin, a.estado, a.id_empleado,
          {$co('creado_en')}, {$co('fue_trasladado')}, {$co('meta_json')}, {$co('creado_por')}, {$co('titulo')},
          CASE WHEN TRIM(COALESCE(a.observacion, '')) <> '' THEN 1 ELSE 0 END AS con_observacion
        FROM calendario_actividades a WHERE a.id_ticket IN ({$num}) ORDER BY a.id") as $r) {
        $r['es_cita'] = isset($enHistorial[(string) $r['id']]) || ReporteCitas::metaEsCita($r['meta_json'] ?? null);
        if ($r['es_cita'] && isset($por[(int) $r['id_ticket']])) { $por[(int) $r['id_ticket']]['citas'][] = $r; $deCita[(int) $r['id']] = [(int) $r['id_ticket'], count($por[(int) $r['id_ticket']]['citas']) - 1]; }
      }
      // Inmuebles que se mostraron: los del reporte con que se cerró la visita (CalendarCommercialReport del panel).
      if ($deCita && self::existe($db, "{$p}jet_cct_reportes_comerciales")) {
        foreach (array_chunk(array_keys($deCita), 1000) as $lote) {
          foreach (self::q($db, "SELECT id_evento, id_inmueble, observacion FROM {$p}jet_cct_reportes_comerciales WHERE TRIM(COALESCE(id_evento, '')) IN ('" . implode("','", $lote) . "')") as $r) {
            [$tid, $n] = $deCita[(int) $r['id_evento']];
            $por[$tid]['citas'][$n]['_mostrados'] = self::inmueblesMostrados((string) $r['id_inmueble'], (string) $r['observacion']);
          }
        }
      }
    }

    // Estudios y contratos con los mismos vínculos del embudo.
    $v = ReporteTickets::vinculosArriendo($db);
    $ec = self::columnas($db, "{$p}jet_cct_estudios_aseguradoras");
    $eo = function (string $c) use ($ec) { return isset($ec[$c]) ? "e.`{$c}`" : "NULL"; };
    foreach (self::q($db, "SELECT DISTINCT t._ID AS tid, e._ID AS eid, e.fecha AS e_fecha, e.fecha_respuesta AS e_respuesta, e.estado AS e_estado,
        e.estado_contrato AS e_contrato, e.id_empleado AS e_emp, e.id_inmueble AS e_inmueble, {$eo('razon_desistido')} AS e_razon, {$eo('motivo_rechazo')} AS e_motivo,
        c._ID AS cid, c.fecha AS c_fecha, c.id_empleado AS c_emp, c.fecha_entrega AS c_entrega, c.estado AS c_estado,
        CASE WHEN {$v['entregado']} THEN 1 ELSE 0 END AS entregado
      FROM {$tickets} t {$v['join_estudio']} {$v['join_contrato']}
      WHERE t._ID IN ({$num}) AND e._ID IS NOT NULL") as $r) {
      $por[(int) $r['tid']]['estudios'][] = $r;
    }

    $cierres = "{$p}jet_cct_cierres";
    foreach (self::q($db, "SELECT z._ID, z.id_ticket, z.fecha, z.estado, z.fecha_desistido FROM {$cierres} z
      WHERE TRIM(z.id_ticket) IN ({$txt}) ORDER BY z._ID") as $r) {
      $tid = (int) trim((string) $r['id_ticket']);
      if (isset($por[$tid])) $por[$tid]['cierres'][] = $r;
    }

    $log = "{$p}jet_cct_log_llamadas";
    if (self::existe($db, $log)) {
      foreach (self::q($db, "SELECT g._ID, g.id_ticket, g.fecha, g.resultado, g.motivo, g.siguiente_contacto, g.id_funcionario
        FROM {$log} g WHERE TRIM(g.id_ticket) IN ({$txt}) ORDER BY g._ID") as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        if (isset($por[$tid])) $por[$tid]['log'][] = $r;
      }
    }

    $seg = "{$p}jet_cct_seguimiento_ticket";
    if (self::existe($db, $seg)) {
      foreach (self::q($db, "SELECT s._ID, s.id_ticket, s.fecha, s.cct_created, s.id_coordinador, s.id_empleado,
          CASE WHEN TRIM(COALESCE(s.evidencia, '')) <> '' THEN 1 ELSE 0 END AS con_evidencia
        FROM {$seg} s WHERE TRIM(s.id_ticket) IN ({$txt}) ORDER BY s._ID") as $r) {
        $tid = (int) trim((string) $r['id_ticket']);
        if (isset($por[$tid])) $por[$tid]['seguimientos'][] = $r;
      }
    }

    // Intervenciones de recuperación verificadas (IntervencionesRecuperacion) y ventas registradas (sin cliente ni valor).
    if (class_exists('IntervencionesRecuperacion')) {
      foreach (IntervencionesRecuperacion::deTareas($db, $ids) as $tid => $lista) if (isset($por[$tid])) $por[$tid]['intervenciones'] = $lista;
    }
    $vend = "{$p}jet_cct_inmuebles_vendidos";
    if (self::existe($db, $vend)) {
      foreach (self::q($db, "SELECT v._ID, TRIM(v.id__ticket) AS tid, v.fecha, v.cct_created, v.id_empleado, v.id_inmueble
        FROM {$vend} v WHERE TRIM(v.id__ticket) IN ({$txt}) ORDER BY v._ID") as $r) {
        if (isset($por[(int) $r['tid']])) $por[(int) $r['tid']]['ventas'][] = $r;
      }
    }

    // Ofertas de compra registradas en la tarea (CommercialPurchaseOffers del panel).
    $ofe = "{$p}scm_purchase_offers";
    if (self::existe($db, $ofe)) {
      foreach ($por as $tid => $x) $por[$tid]['ofertas'] = [];
      foreach (self::q($db, "SELECT id, id_oferta, id_ticket, codigo, paso, valor, id_empleado, fecha FROM {$ofe} WHERE id_ticket IN ({$num}) ORDER BY id") as $r) {
        if (isset($por[(int) $r['id_ticket']])) $por[(int) $r['id_ticket']]['ofertas'][] = $r;
      }
    }

    // Nombres de funcionarios que aparecen como actores.
    $emp = [];
    foreach ($por as $x) {
      foreach ($x['intervenciones'] as $h) if ($h['actor_tipo'] === 'supervisor') $emp[trim((string) $h['actor_id'])] = true;
      foreach ($x['ventas'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['ofertas'] ?? [] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      $emp[trim((string) ($x['ticket']['id_empleado'] ?? ''))] = true;
      foreach ($x['historial'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['notas'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['cotizaciones'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['citas'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['log'] as $h) $emp[trim((string) $h['id_funcionario'])] = true;
      foreach ($x['estudios'] as $h) { $emp[trim((string) ($h['e_emp'] ?? ''))] = true; $emp[trim((string) ($h['c_emp'] ?? ''))] = true; }
      foreach ($x['llamadas'] as $h) $emp[trim((string) $h['id_empleado'])] = true;
      foreach ($x['seguimientos'] as $h) $emp[trim((string) $h['id_coordinador'])] = true;
    }
    $emp = array_values(array_filter(array_map('strval', array_keys($emp)), fn($i) => $i !== '' && ctype_digit($i)));
    $funcionarios = [];
    if ($emp) {
      foreach (self::q($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM {$p}jet_cct_funcionarios
        WHERE TRIM(id_empleado) IN ('" . implode("','", $emp) . "') GROUP BY TRIM(id_empleado)") as $r) {
        $funcionarios[(string) $r['id']] = trim((string) $r['nombre']);
      }
    }
    return ['tareas' => $por, 'funcionarios' => $funcionarios, 'inmuebles' => self::inmueblesCotizados($db, $por)];
  }

  /** Cronología de unas tareas de cualquier tema: [_ID => {ticket, historial, eventos, trayectos (citas que son el camino, no la visita)}]. La usa CifrasPropietario. */
  public static function cronologiasDe(mysqli $db, array $ids): array
  {
    $fuentes = self::fuentes($db, $ids);
    $ahora = time();
    $out = [];
    foreach ($fuentes['tareas'] as $id => $x) {
      if ($x['ticket'] !== null) $out[$id] = ['ticket' => $x['ticket'], 'historial' => $x['historial'], 'eventos' => self::cronologia(['_ID' => $id], $x, $ahora),
        'trayectos' => array_fill_keys(array_column(array_filter($x['citas'], fn($c) => preg_match('/\btra\w*porte/iu', (string) ($c['titulo'] ?? '')) === 1), 'id'), true)];
    }
    return $out;
  }

  private static function fuentesDe(array $fuentes, int $id): array
  {
    return $fuentes['tareas'][$id] ?? ['ticket' => null, 'llamadas' => [], 'historial' => [], 'notas' => [], 'cotizaciones' => [],
      'citas' => [], 'estudios' => [], 'cierres' => [], 'log' => [], 'seguimientos' => [], 'intervenciones' => [], 'ventas' => []];
  }

  // ======================================================================
  //  Reglas (sin base de datos; tests/DemandaArriendoTest.php)
  // ======================================================================

  /**
   * Grupo excluyente del embudo según el estado comercial. En Venta, Vendido es el logro de la búsqueda del comprador
   * (grupo vendida); Captado, Recaptado y Duplicado siguen excluidos.
   */
  public static function grupoEmbudo(string $estadoComercial, string $tema = 'Arriendo'): string
  {
    $k = self::clave($estadoComercial);
    if ($k === 'vendido' && $tema === 'Venta') return 'vendida';
    if (in_array($k, self::EXCLUIDOS, true)) return 'excluida';
    if ($k === 'entregado') return 'entregada';
    if ($k === 'postergado') return 'postergada';
    if (in_array($k, self::PERDIDOS, true)) return 'perdida';
    if (in_array($k, self::POR_ACLARAR, true)) return 'por_aclarar';
    return 'en_gestion';
  }

  /** Entrega por estado (estado comercial Entregado) frente a entrega vinculada (estudio -> contrato entregado). */
  public static function conciliacion(bool $porEstado, bool $vinculado): string
  {
    if ($porEstado && $vinculado) return 'coincide';
    if ($porEstado) return 'entregado_sin_vinculo';
    if ($vinculado) return 'vinculado_otro_estado';
    return 'sin_entrega';
  }

  /** Clave del contacto para reconocer la misma persona: celular (10 dígitos), si no el cliente, si no el correo. */
  public static function claveContacto(array $t): ?string
  {
    foreach (['celular_solicitante', 'celular_wsp'] as $c) {
      $d = preg_replace('/\D+/', '', (string) ($t[$c] ?? ''));
      if (strlen($d) >= 7) return 'tel:' . substr($d, -10);
    }
    $cli = trim((string) ($t['id_cliente'] ?? ''));
    if (ctype_digit($cli) && (int) $cli > 0) return 'cli:' . (int) $cli;
    $correo = strtolower(trim((string) ($t['correo_solicitante'] ?? '')));
    if (filter_var($correo, FILTER_VALIDATE_EMAIL)) return 'mail:' . $correo;
    return null;
  }

  /** Seudónimo estable y no reversible del contacto (HMAC con una clave que no sale del servidor). */
  public static function seudonimo(?string $clave, string $secreto): ?string
  {
    if ($clave === null || $clave === '' || $secreto === '') return null;
    return 'c_' . substr(hash_hmac('sha256', $clave, $secreto), 0, 16);
  }

  public static function secretoSeudonimo(): string
  {
    if (defined('REPORTES_SEUDONIMO_CLAVE') && strlen((string) REPORTES_SEUDONIMO_CLAVE) >= 16) return (string) REPORTES_SEUDONIMO_CLAVE;
    // Sin clave propia: una derivada de la configuración del servidor (no viaja nunca).
    return hash('sha256', 'seudonimo|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : ''));
  }

  /**
   * Búsquedas: una tarea Trasladada y la siguiente tarea del mismo contacto, creada dentro de DIAS_TRASLADO, son la misma
   * búsqueda (el traslado no duplica la oportunidad). Devuelve [_ID => [origen, anterior, destino]].
   */
  public static function busquedas(array $tareas): array
  {
    $porContacto = [];
    foreach ($tareas as $t) {
      $ts = self::ts($t['fecha'] ?? null) ?? self::ts($t['cct_created'] ?? null) ?? 0;
      $t['_ts'] = $ts;
      $clave = $t['contacto_clave'] ?? self::claveContacto($t);
      $porContacto[$clave ?? ('sin:' . $t['_ID'])][] = $t;
    }
    $out = [];
    foreach ($porContacto as $lista) {
      usort($lista, fn($a, $b) => [$a['_ts'], (int) $a['_ID']] <=> [$b['_ts'], (int) $b['_ID']]);
      $n = count($lista);
      $anterior = [];
      $destino = [];
      for ($i = 0; $i < $n; $i++) {
        if (self::clave((string) ($lista[$i]['estado_comercial'] ?? '')) !== 'trasladado') continue;
        for ($j = $i + 1; $j < $n; $j++) {
          $dif = $lista[$j]['_ts'] - $lista[$i]['_ts'];
          if ($dif < 0 || isset($anterior[(int) $lista[$j]['_ID']])) continue;
          if ($dif > self::DIAS_TRASLADO * 86400) break;
          $destino[(int) $lista[$i]['_ID']] = (int) $lista[$j]['_ID'];
          $anterior[(int) $lista[$j]['_ID']] = (int) $lista[$i]['_ID'];
          break;
        }
      }
      foreach ($lista as $t) {
        $id = (int) $t['_ID'];
        $origen = $id;
        $vistos = [];
        while (isset($anterior[$origen]) && !isset($vistos[$origen])) {
          $vistos[$origen] = true;
          $origen = $anterior[$origen];
        }
        $out[$id] = ['origen' => $origen, 'anterior' => $anterior[$id] ?? null, 'destino' => $destino[$id] ?? null];
      }
    }
    return $out;
  }

  /** Resumen del universo: tareas, búsquedas únicas, grupos, conciliación y estados. */
  public static function resumen(array $filas, array $busquedas): array
  {
    $grupos = array_fill_keys(['en_gestion', 'por_aclarar', 'entregada', 'vendida', 'postergada', 'perdida', 'excluida'], 0);
    $conc = array_fill_keys(['coincide', 'entregado_sin_vinculo', 'vinculado_otro_estado', 'sin_entrega'], 0);
    $estados = [];
    $unicas = [];
    $sinAsesor = 0;
    foreach ($filas as $t) {
      $grupos[$t['grupo']]++;
      $conc[$t['conciliacion']]++;
      $e = trim((string) $t['estado_comercial']);
      $k = $e === '' ? '' : self::clave($e);
      if (!isset($estados[$k])) $estados[$k] = ['estado' => $e === '' ? null : $e, 'total' => 0];
      $estados[$k]['total']++;
      $unicas[$busquedas[(int) $t['_ID']]['origen'] ?? (int) $t['_ID']] = true;
      $emp = trim((string) ($t['id_empleado'] ?? ''));
      if ($emp === '' || $emp === '0') $sinAsesor++;
    }
    usort($estados, fn($a, $b) => $b['total'] <=> $a['total']);
    return [
      'tareas' => count($filas),
      'tareas_sin_excluidas' => count($filas) - $grupos['excluida'],
      'busquedas_unicas' => count($unicas),
      'sin_asesor' => $sinAsesor,
      'por_grupo' => $grupos,
      'conciliacion' => $conc,
      'por_estado_comercial' => array_values($estados),
      'nota' => 'Los grupos son excluyentes: súmelos una sola vez. Los motivos no se suman al embudo. busquedas_unicas une una tarea trasladada con la que la reemplaza.',
    ];
  }

  /** Diccionario real: valores vistos de cada estado, sin mezclar tarea, comercial y administrativo. */
  private static function diccionario(array $filas): array
  {
    $vistos = ['estado_tarea' => [], 'estado_comercial' => [], 'estado_administrativo' => []];
    foreach ($filas as $t) {
      foreach (['estado_tarea' => 'estado', 'estado_comercial' => 'estado_comercial', 'estado_administrativo' => 'estado_administrativo'] as $k => $col) {
        $v = trim((string) ($t[$col] ?? ''));
        $vistos[$k][$v] = ($vistos[$k][$v] ?? 0) + 1;
      }
    }
    $out = [];
    foreach ($vistos as $k => $vals) {
      arsort($vals);
      $out[$k] = [];
      foreach ($vals as $v => $n) $out[$k][] = ['valor' => $v === '' ? null : (string) $v, 'total' => $n];
    }
    $out['catalogo_comercial'] = self::CATALOGO_COMERCIAL;
    $out['grupos_embudo'] = [
      'excluida' => 'Captado, Recaptado, Duplicado; en Arriendo también Vendido (no son búsquedas)',
      'entregada' => 'Entregado (Arriendo)', 'vendida' => 'Vendido (solo Venta: la búsqueda del comprador terminó en venta)', 'postergada' => 'Postergado', 'perdida' => 'Desistido, Rechazado',
      'por_aclarar' => 'Cerrado, Finalizado, Trasladado o sin estado comercial',
      'en_gestion' => 'Cualquier otro estado comercial (abiertos del panel)',
    ];
    return $out;
  }

  /**
   * Tipo de evento de una fila del historial de la tarea, o null si el evento sale de otra tabla (cotización, estudio,
   * cita) o no es del recorrido. Nunca se devuelve el texto.
   */
  public static function tipoHistorial(array $h, ?int $creadaTs = null): ?array
  {
    $texto = trim((string) ($h['texto'] ?? $h['respuesta'] ?? ''));
    $emp = strtolower(trim((string) ($h['id_empleado'] ?? '')));
    // «Registrar gestión» del panel (ContactLog): lo que el consultor/a hizo por fuera. La hora es la del registro.
    if (strpos($texto, 'Sin oferta compatible: ') === 0) return ['tipo' => 'intento_humano', 'canal' => null, 'gestion' => 'sin_oferta_informada'];
    if (preg_match('/^Gestión registrada: ([^·]+) · ([^.]+)\./u', $texto, $m)) {
      $canal = self::clave($m[1]);
      $respondio = self::clave($m[2]) === 'el cliente respondio';
      return ['tipo' => $canal === 'llamada' ? 'llamada_saliente' : 'intento_humano', 'canal' => $canal, 'gestion' => 'registrada', 'contestada' => $respondio];
    }
    $nombre = self::clave((string) ($h['nombre'] ?? ''));
    if (preg_match('/^Responsable comercial actualizado de "([^"]*)" a "([^"]*)"\.?(\s*Motivo:)?/u', $texto, $m)) {
      return ['tipo' => 'asignacion', 'de' => $m[1], 'a' => $m[2], 'con_motivo' => !empty($m[3])];
    }
    if (preg_match('/^Estado comercial actualizado de "([^"]*)" a "([^"]*)"/u', $texto, $m)) {
      return ['tipo' => 'cambio_estado', 'de' => $m[1], 'a' => $m[2]];
    }
    if (preg_match('/^La tarea volvió a "([^"]*)" \(antes "([^"]*)"\)/u', $texto, $m)) {
      return ['tipo' => 'reactivacion', 'de' => $m[2], 'a' => $m[1], 'automatico' => true];
    }
    foreach (['id_cotizacion_comercial', 'id_estudio_aseguradora', 'id_evento', 'id_hoja_cierre'] as $c) {
      $v = trim((string) ($h[$c] ?? ''));
      if ($v !== '' && $v !== '0') return null;
    }
    if ($emp === 'cliente') return ['tipo' => 'respuesta_efectiva', 'canal' => 'enlace_publico'];
    if (stripos($texto, 'PQR creado desde portal') === 0) return ['tipo' => 'solicitud_digital', 'canal' => 'portal', 'automatico' => true];
    if ($nombre === 'sistema' || $emp === '' || $emp === '0') return ['tipo' => 'respuesta_automatica', 'automatico' => true];
    // Un mensaje en el primer minuto de la tarea es la plantilla de bienvenida al registrarla, no un intento.
    $ts = self::ts($h['fecha'] ?? null) ?? self::ts($h['cct_created'] ?? null);
    if ($creadaTs !== null && $ts !== null && $ts - $creadaTs >= 0 && $ts - $creadaTs <= 60) {
      return ['tipo' => 'respuesta_automatica', 'automatico' => true, 'regla' => 'plantilla_al_crear'];
    }
    return ['tipo' => 'intento_humano', 'canal' => 'panel'];
  }

  /** ¿El resultado del registro de llamadas es una llamada contestada? null si no se sabe. */
  public static function llamadaEfectiva(?string $resultado): ?bool
  {
    $k = self::clave((string) $resultado);
    if ($k === '') return null;
    if (preg_match('/^(no |sin |ocupad|buzon|apagad|equivoc|fuera|numero|invalid|colg)/', $k)) return false;
    if (preg_match('/(contest|efectiv|exitos|atendi|^si$|^contactad)/', $k)) return true;
    return null;
  }

  /** Motivo de una llamada de arriendo que no terminó en tarea. */
  public static function motivoLlamadaSinTarea(?string $mereceTicket): string
  {
    $k = self::clave((string) $mereceTicket);
    if ($k === 'no') return 'No merecía tarea';
    if ($k === 'si') return 'Merecía tarea y no se creó';
    return 'Sin dato';
  }

  /** Eventos de una cita del calendario. Cancelada o incumplida nunca es visita. */
  public static function eventosCita(array $c, int $ahora): array
  {
    $id = (int) $c['id'];
    $estado = ReporteCitas::estado($c['estado'] ?? null);
    $inicio = self::ts($c['fecha_inicio'] ?? null);
    $fin = self::ts($c['fecha_fin'] ?? null) ?? $inicio;
    $meta = json_decode((string) ($c['meta_json'] ?? ''), true);
    $inmueble = null;
    if (is_array($meta)) {
      foreach (['codigo_inmueble', 'id_inmueble', 'inmueble', 'codigo'] as $k) {
        if (isset($meta[$k]) && is_scalar($meta[$k]) && trim((string) $meta[$k]) !== '') { $inmueble = trim((string) $meta[$k]); break; }
      }
    }
    // Los elegidos al agendar (meta.inmuebles) y, si la visita se cerró con reporte, los que se mostraron.
    $agendados = is_array($meta['inmuebles'] ?? null) ? array_values(array_unique(array_filter(array_map(fn($v) => is_scalar($v) ? trim((string) $v) : '', $meta['inmuebles']), fn($v) => ctype_digit($v) && (int) $v > 0))) : [];
    if (!$agendados && $inmueble !== null) $agendados = [$inmueble];
    $mostrados = $c['_mostrados'] ?? [];
    $inmueble = $mostrados[0] ?? $inmueble ?? ($agendados[0] ?? null);
    $actor = ['tipo' => 'funcionario', 'id_empleado' => trim((string) ($c['id_empleado'] ?? '')) ?: null];
    $base = ['canal' => 'calendario', 'fuente' => 'calendario_actividades', 'automatico' => false];
    $det = ['cita' => $id, 'programada_para' => $inicio !== null ? self::iso($inicio) : null, 'inmueble' => $inmueble, 'inmuebles' => $mostrados ?: $agendados,
      'inmuebles_fuente' => $mostrados ? 'reporte_de_la_visita' : ($agendados ? 'agendados' : null)];
    $out = [];
    $out[] = $base + ['id' => "cal:{$id}:creada", 'tipo' => 'cita_creada', 'ts' => self::ts($c['creado_en'] ?? null), 'actor' => $actor, 'detalle' => $det];
    if (($c['fue_trasladado'] ?? '') === 'Si') {
      // El panel no guarda cuándo se reprogramó: fecha null.
      $out[] = $base + ['id' => "cal:{$id}:reprogramada", 'tipo' => 'cita_reprogramada', 'ts' => null, 'actor' => $actor, 'detalle' => $det];
    }
    if ($estado === 'cancelada') {
      $out[] = $base + ['id' => "cal:{$id}:cancelada", 'tipo' => 'cita_cancelada', 'ts' => null, 'actor' => $actor, 'detalle' => $det];
    } elseif ($estado === 'realizada') {
      $out[] = $base + ['id' => "cal:{$id}:visita", 'tipo' => 'visita_realizada', 'ts' => $inicio, 'tipo_hora' => 'inferida', 'actor' => $actor,
        'detalle' => $det + ['evidencia' => !empty($c['con_observacion']) ? 'observacion_en_calendario' : null]];
    } elseif ($fin !== null && $ahora - $fin > ReporteCitas::GRACIA_DIAS * 86400) {
      $out[] = $base + ['id' => "cal:{$id}:incumplida", 'tipo' => 'cita_incumplida', 'ts' => $fin, 'tipo_hora' => 'inferida', 'actor' => $actor, 'detalle' => $det];
    }
    return $out;
  }

  /** Inmuebles del reporte de una visita: «Inmuebles mostrados: #123, #456» si fueron varios o el del reporte. */
  public static function inmueblesMostrados(string $codigo, string $observacion): array
  {
    if (preg_match('/Inmuebles mostrados: ((?:#\d+(?:, )?)+)/u', $observacion, $m) && preg_match_all('/\d+/', $m[1], $n)) return array_values(array_unique($n[0]));
    $codigo = trim($codigo);
    return ctype_digit($codigo) && (int) $codigo > 0 ? [$codigo] : [];
  }

  /** Códigos de inmueble de una cotización (serializado PHP, JSON o lista separada por comas). */
  public static function inmueblesCotizacion($raw): array
  {
    $raw = trim((string) $raw);
    if ($raw === '') return [];
    $items = @unserialize($raw);
    if (!is_array($items)) $items = json_decode($raw, true);
    if (!is_array($items)) $items = preg_split('/[,;\s]+/', $raw);
    $out = [];
    foreach ($items as $v) {
      if (is_array($v)) $v = $v['codigo'] ?? $v['id'] ?? reset($v);
      $v = trim((string) $v);
      if ($v !== '') $out[$v] = true;
    }
    return array_map('strval', array_keys($out));
  }

  /**
   * Cronología de una tarea a partir de sus fuentes. Cada evento: id único, tipo, ts (unix o null), actor, canal,
   * automatico y un detalle sin datos personales. Ordenada por fecha (sin fecha al final).
   */
  public static function cronologia(array $t, array $x, int $ahora): array
  {
    $tk = $x['ticket'] ?? $t;
    $id = (int) ($tk['_ID'] ?? $t['_ID']);
    [$creada, $horaCreada] = self::cuando($tk['fecha'] ?? null, $tk['cct_created'] ?? null);
    $ev = [];
    // tipo_hora: real (fecha propia del registro), inferida (fecha de respaldo o programada) o desconocida (sin fecha).
    $add = function (array $e) use (&$ev) {
      $e += ['canal' => null, 'automatico' => false, 'detalle' => new stdClass(), 'actor' => ['tipo' => null]];
      $e['tipo_hora'] = $e['ts'] === null ? 'desconocida' : ($e['tipo_hora'] ?? 'real');
      $ev[$e['id']] = $e;
    };
    $func = fn($i) => ['tipo' => 'funcionario', 'id_empleado' => (($i = trim((string) $i)) !== '' && $i !== '0') ? $i : null];

    // Solicitud: la llamada que originó la tarea (o la solicitud digital) y la creación de la tarea. Las demás llamadas
    // ligadas quedan como eventos, pero no son la solicitud (relacion: previa, anterior, posterior, sin_fecha).
    $relacion = self::relacionLlamadas($x['llamadas'] ?? [], trim((string) ($tk['id_llamada'] ?? '')), $creada);
    foreach ($x['llamadas'] ?? [] as $l) {
      $medio = trim((string) ($l['medio'] ?? ''));
      $digital = $medio !== '' && !preg_match('/llamad|telef|celular|fijo/i', $medio);
      [$ts, $hora] = self::cuando($l['fecha'] ?? null, $l['cct_created'] ?? null);
      $add(['id' => 'll:' . $l['_ID'], 'tipo' => $digital ? 'solicitud_digital' : 'llamada_recibida', 'ts' => $ts, 'tipo_hora' => $hora,
        'actor' => $func($l['id_empleado'] ?? ''), 'canal' => $medio !== '' ? $medio : null, 'fuente' => 'jet_cct_cct_llamadas',
        'detalle' => ['relacion' => $relacion[(int) $l['_ID']] ?? 'sin_fecha']]);
    }
    $add(['id' => "tk:{$id}:creada", 'tipo' => 'tarea_creada', 'ts' => $creada, 'tipo_hora' => $horaCreada, 'actor' => $func($tk['id_creador'] ?? ''),
      'canal' => trim((string) ($tk['medio'] ?? '')) ?: null, 'fuente' => 'jet_cct_tickets']);

    // Asignaciones: la inicial (a quien quedó al crear) y las reasignaciones del historial.
    $reasig = [];
    $filasHist = array_merge($x['historial'] ?? [], $x['notas'] ?? []);
    foreach ($filasHist as $h) {
      $tipo = self::tipoHistorial($h, $creada);
      if ($tipo === null) continue;
      $esNota = !empty($h['_nota']);
      // De las notas internas solo cuentan asignaciones, cambios de estado y gestiones registradas (nunca su texto).
      if ($esNota && !isset($tipo['gestion']) && !in_array($tipo['tipo'], ['asignacion', 'cambio_estado', 'reactivacion'], true)) continue;
      [$tsH, $horaH] = self::cuando($h['fecha'] ?? null, $h['cct_created'] ?? null);
      $e = ['id' => ($esNota ? 'n:' : 'h:') . $h['_ID'], 'tipo' => $tipo['tipo'], 'ts' => $tsH, 'tipo_hora' => $horaH,
        'actor' => $tipo['tipo'] === 'respuesta_efectiva' ? ['tipo' => 'cliente'] : (!empty($tipo['automatico']) ? ['tipo' => 'sistema'] : $func($h['id_empleado'] ?? '')),
        'canal' => isset($tipo['gestion']) ? $tipo['canal'] : ($tipo['canal'] ?? 'panel'), 'automatico' => !empty($tipo['automatico']),
        'fuente' => $esNota ? 'jet_cct_notas_ticket' : 'jet_cct_historial_del_ticket'];
      $det = array_intersect_key($tipo, array_flip(['de', 'a', 'con_motivo', 'regla', 'gestion', 'contestada']));
      if ($det) $e['detalle'] = $det;
      if ($tipo['tipo'] === 'asignacion') $reasig[] = $e;
      $add($e);
      if (!empty($tipo['contestada'])) $add(['id' => $e['id'] . ':efectiva', 'tipo' => 'respuesta_efectiva', 'actor' => ['tipo' => 'cliente'], 'detalle' => ['gestion' => 'registrada']] + $e);
    }
    usort($reasig, fn($a, $b) => [$a['ts'] ?? PHP_INT_MAX, $a['id']] <=> [$b['ts'] ?? PHP_INT_MAX, $b['id']]);
    $inicial = $reasig ? ($reasig[0]['detalle']['de'] ?? null) : null;
    $emp = trim((string) ($tk['id_empleado'] ?? ''));
    if ($reasig || ($emp !== '' && $emp !== '0')) {
      // El panel asigna al crear la tarea (el responsable se elige en la llamada): misma hora que la creación.
      $add(['id' => "tk:{$id}:asignada", 'tipo' => 'asignacion', 'ts' => $creada, 'tipo_hora' => $horaCreada, 'actor' => ['tipo' => 'sistema'], 'automatico' => true,
        'canal' => 'panel', 'fuente' => 'jet_cct_tickets',
        'detalle' => ['de' => null, 'a' => $reasig ? $inicial : (trim((string) ($tk['nombre_empleado'] ?? '')) ?: $emp), 'inicial' => true, 'hora' => 'la de creación de la tarea']]);
    }

    foreach ($x['cotizaciones'] ?? [] as $c) {
      [$tsC, $horaC] = self::cuando($c['fecha'] ?? null, $c['cct_created'] ?? null);
      $add(['id' => 'cot:' . $c['_ID'], 'tipo' => 'cotizacion_enviada', 'ts' => $tsC, 'tipo_hora' => $horaC,
        'actor' => $func($c['id_empleado'] ?? ''), 'canal' => 'cotizacion', 'fuente' => 'jet_cct_cotizacion_inmuebles',
        'detalle' => ['inmuebles' => self::inmueblesCotizacion($c['inmuebles'] ?? ''), 'evidencia' => !empty($c['con_documento']) ? 'documento_de_cotizacion' : 'registro'] + self::envioCotizacion($c)]);
    }
    foreach ($x['citas'] ?? [] as $c) foreach (self::eventosCita($c, $ahora) as $e) $add($e);

    $vistos = [];
    foreach ($x['estudios'] ?? [] as $e) {
      $eid = (int) $e['eid'];
      if (!isset($vistos["e{$eid}"])) {
        $vistos["e{$eid}"] = true;
        $add(['id' => "est:{$eid}:creado", 'tipo' => 'estudio', 'ts' => self::ts($e['e_fecha'] ?? null), 'actor' => $func($e['e_emp'] ?? ''),
          'canal' => 'aseguradora', 'fuente' => 'jet_cct_estudios_aseguradoras', 'detalle' => ['estudio' => $eid, 'inmueble' => trim((string) ($e['e_inmueble'] ?? '')) ?: null]]);
        $res = self::clave((string) ($e['e_estado'] ?? ''));
        $resultado = null;
        if (strpos($res, 'aprob') === 0) $resultado = 'aprobado';
        elseif (preg_match('/^(desaprob|rechaz)/', $res)) $resultado = 'rechazado';
        elseif (strpos($res, 'aplaz') === 0) $resultado = 'aplazado';
        elseif (strpos($res, 'desist') === 0) $resultado = 'desistido';
        if ($resultado !== null) {
          $add(['id' => "est:{$eid}:decision", 'tipo' => 'decision_estudio', 'ts' => self::ts($e['e_respuesta'] ?? null), 'actor' => ['tipo' => 'aseguradora'],
            'canal' => 'aseguradora', 'fuente' => 'jet_cct_estudios_aseguradoras', 'detalle' => ['estudio' => $eid, 'resultado' => $resultado]]);
        }
      }
      $cid = (int) ($e['cid'] ?? 0);
      if ($cid > 0 && !isset($vistos["c{$cid}"])) {
        $vistos["c{$cid}"] = true;
        $add(['id' => "con:{$cid}:contrato", 'tipo' => 'contrato', 'ts' => self::ts($e['c_fecha'] ?? null), 'actor' => $func($e['c_emp'] ?? ''),
          'canal' => 'contrato', 'fuente' => 'jet_cct_contratos_arrendamiento', 'detalle' => ['contrato' => $cid]]);
        if ((int) ($e['entregado'] ?? 0) === 1) {
          $add(['id' => "con:{$cid}:entrega", 'tipo' => 'entrega', 'ts' => self::ts($e['c_entrega'] ?? null), 'actor' => $func($e['c_emp'] ?? ''),
            'canal' => 'contrato', 'fuente' => 'jet_cct_contratos_arrendamiento', 'detalle' => ['contrato' => $cid]]);
        }
      }
    }
    foreach ($x['cierres'] ?? [] as $z) {
      $add(['id' => 'cie:' . $z['_ID'], 'tipo' => 'cierre_registrado', 'ts' => self::ts($z['fecha'] ?? null), 'actor' => ['tipo' => 'funcionario'],
        'canal' => 'hoja_de_cierre', 'fuente' => 'jet_cct_cierres', 'detalle' => ['estado' => trim((string) ($z['estado'] ?? '')) ?: null]]);
    }
    foreach ($x['log'] ?? [] as $g) {
      $ts = self::ts($g['fecha'] ?? null);
      $efectiva = self::llamadaEfectiva($g['resultado'] ?? null);
      $add(['id' => 'log:' . $g['_ID'], 'tipo' => 'llamada_saliente', 'ts' => $ts, 'actor' => $func($g['id_funcionario'] ?? ''), 'canal' => 'llamada',
        'fuente' => 'jet_cct_log_llamadas', 'detalle' => ['contestada' => $efectiva]]);
      if ($efectiva === true) {
        $add(['id' => 'log:' . $g['_ID'] . ':efectiva', 'tipo' => 'respuesta_efectiva', 'ts' => $ts, 'actor' => ['tipo' => 'cliente'], 'canal' => 'llamada',
          'fuente' => 'jet_cct_log_llamadas']);
      }
    }
    foreach ($x['seguimientos'] ?? [] as $s) {
      [$tsS, $horaS] = self::cuando($s['fecha'] ?? null, $s['cct_created'] ?? null);
      $add(['id' => 'seg:' . $s['_ID'], 'tipo' => 'seguimiento_supervisor', 'ts' => $tsS, 'tipo_hora' => $horaS,
        'actor' => $func($s['id_coordinador'] ?? ''), 'canal' => 'panel', 'fuente' => 'jet_cct_seguimiento_ticket',
        'detalle' => ['con_evidencia' => (int) ($s['con_evidencia'] ?? 0) === 1]]);
    }
    // Intervención efectiva de recuperación (solo verificadas): hora real, con la precisión con que se registró.
    foreach ($x['intervenciones'] ?? [] as $i) {
      $sup = $i['actor_tipo'] === 'supervisor';
      $add(['id' => 'int:' . $i['id_evento'], 'tipo' => 'intervencion_sin_respuesta', 'ts' => (int) $i['fecha_ts'], 'tipo_hora' => 'real',
        '_precision' => $i['precision_fecha'], 'actor' => $sup ? $func($i['actor_id']) + ['rol' => 'supervisor'] : ['tipo' => 'ia', 'agente' => (string) $i['actor_id']],
        'canal' => 'panel', 'fuente' => 'rg_intervenciones_recuperacion',
        'detalle' => ['accion' => $i['accion'], 'actor_tipo' => $i['actor_tipo'], 'id_busqueda' => (int) $i['id_busqueda'],
          'responsable' => $i['responsable_id'] !== null && $i['responsable_id'] !== '' ? (string) $i['responsable_id'] : null,
          'evidencia' => ['tipo' => $i['evidencia_tipo'], 'id' => (string) $i['evidencia_id']]]]);
    }
    // Venta confirmada (Venta): cuándo se registró en inmuebles vendidos; la fecha de la venta va en el detalle.
    foreach ($x['ventas'] ?? [] as $v) {
      [$tsV, $horaV] = self::cuando($v['cct_created'] ?? null, $v['fecha'] ?? null);
      $fv = self::ts($v['fecha'] ?? null);
      $add(['id' => 'ven:' . $v['_ID'], 'tipo' => 'venta_confirmada', 'ts' => $tsV, 'tipo_hora' => $horaV, 'actor' => $func($v['id_empleado'] ?? ''),
        'canal' => 'panel', 'fuente' => 'jet_cct_inmuebles_vendidos',
        'detalle' => ['inmueble' => trim((string) ($v['id_inmueble'] ?? '')) ?: null, 'fecha_venta' => $fv !== null ? self::iso($fv) : null]]);
    }

    foreach ($x['ofertas'] ?? [] as $o) {
      $add(['id' => 'ofe:' . $o['id'], 'tipo' => 'oferta_compra', 'ts' => (int) $o['fecha'], 'tipo_hora' => 'real', 'actor' => $func($o['id_empleado'] ?? ''), 'canal' => 'panel', 'fuente' => 'scm_purchase_offers',
        'detalle' => ['oferta' => (int) $o['id_oferta'], 'paso' => (string) $o['paso'], 'inmueble' => (string) $o['codigo'], 'valor' => (int) $o['valor'] > 0 ? (int) $o['valor'] : null]]);
    }

    $ev = array_values($ev);
    // Misma hora: primero la solicitud, luego la creación y la asignación inicial.
    $orden = ['llamada_recibida' => 0, 'solicitud_digital' => 0, 'tarea_creada' => 1, 'asignacion' => 2];
    usort($ev, fn($a, $b) => [$a['ts'] === null ? 1 : 0, $a['ts'] ?? 0, $orden[$a['tipo']] ?? 3, $a['id']] <=> [$b['ts'] === null ? 1 : 0, $b['ts'] ?? 0, $orden[$b['tipo']] ?? 3, $b['id']]);
    foreach ($ev as &$e) {
      $e['id_tarea'] = $id;
      $e['fecha'] = $e['ts'] !== null ? self::iso($e['ts']) : null;
      // Precisión: «dia» si la hora es 00:00:00 (el registro solo guardó la fecha); una intervención trae la suya
      // (minuto o segundo).
      $e['precision'] = $e['ts'] === null ? null : ($e['_precision'] ?? (self::soloFecha($e['ts']) ? 'dia' : 'hora'));
      unset($e['_precision']);
    }
    unset($e);
    return $ev;
  }


  /** Primer evento de cada hito (ts unix o null). Igual que hitosDetalle, solo las fechas. */
  public static function hitos(array $eventos): array
  {
    return array_map(fn($h) => $h['ts'], self::hitosDetalle($eventos));
  }

  /**
   * Cada hito con su evidencia: ts, evento (ID), tipo_evento, fuente, tipo_hora (real, inferida, desconocida),
   * estado (con_fecha, sin_fecha: el evento existe pero sin fecha; sin_evento) y evidencia (directa, indirecta,
   * solo_estado o null). Los nulos históricos se conservan: nada se completa con otra fecha, salvo «solicitud», que
   * sin llamada de origen toma la creación de la tarea y lo marca como inferida.
   */
  public static function hitosDetalle(array $eventos, string $tema = 'Arriendo'): array
  {
    $buscar = function (array $tipos, ?callable $filtro = null, bool $ultimo = false) use ($eventos): array {
      $elegido = null;
      $sinFecha = null;
      foreach ($eventos as $e) {
        if (!in_array($e['tipo'], $tipos, true) || ($filtro && !$filtro($e))) continue;
        if ($e['ts'] === null) { $sinFecha = $sinFecha ?? $e; continue; }
        if ($elegido === null || ($ultimo ? $e['ts'] > $elegido['ts'] : $e['ts'] < $elegido['ts'])) $elegido = $e;
      }
      $e = $elegido ?? $sinFecha;
      if ($e === null) return ['ts' => null, 'evento' => null, 'tipo_evento' => null, 'fuente' => null, 'tipo_hora' => null, 'estado' => 'sin_evento', 'evidencia' => null];
      return ['ts' => $e['ts'], 'evento' => $e['id'], 'tipo_evento' => $e['tipo'], 'fuente' => $e['fuente'] ?? null,
        'tipo_hora' => $e['tipo_hora'] ?? ($e['ts'] === null ? 'desconocida' : 'real'), 'estado' => $e['ts'] === null ? 'sin_fecha' : 'con_fecha',
        'evidencia' => self::evidenciaEvento($e)];
    };
    $origen = fn($e) => ($e['detalle']['relacion'] ?? 'origen') === 'origen';
    // Una cotización que se sabe que no le salió al cliente no es un hito ni un intento.
    $enviada = fn($e) => $e['tipo'] !== 'cotizacion_enviada' || ($e['detalle']['envio_confirmado'] ?? null) !== false;
    $out = [
      'solicitud' => $buscar(['llamada_recibida', 'solicitud_digital'], $origen),
      'tarea_creada' => $buscar(['tarea_creada']),
      'asignacion' => $buscar(['asignacion']),
      'primer_intento_humano' => $buscar(self::INTENTOS, $enviada),
      'primera_respuesta_efectiva' => $buscar(self::RESPUESTAS),
      'primer_contacto_efectivo' => $buscar(self::CONTACTOS_EFECTIVOS),
      'primera_respuesta_automatica' => $buscar(['respuesta_automatica']),
      'primera_cotizacion' => $buscar(['cotizacion_enviada'], $enviada),
      'primera_cita' => $buscar(['cita_creada']),
      'primera_visita' => $buscar(['visita_realizada']),
      'primer_estudio' => $buscar(['estudio']),
      'primera_decision' => $buscar(['decision_estudio']),
      'aprobacion' => $buscar(['decision_estudio'], fn($e) => ($e['detalle']['resultado'] ?? '') === 'aprobado'),
      'contrato' => $buscar(['contrato']),
      'entrega' => $buscar(['entrega']),
      'ultima_reactivacion' => $buscar(['reactivacion'], null, true),
      'ultimo_contacto_efectivo' => $buscar(self::CONTACTOS_EFECTIVOS, null, true),
      'primera_intervencion' => $buscar(['intervencion_sin_respuesta']),
    ];
    if ($tema === 'Venta') {
      $a = fn(string $estado) => fn($e) => self::clave((string) ($e['detalle']['a'] ?? '')) === $estado;
      $propuesta = $out['primera_cotizacion'];
      $out += [
        'primera_propuesta' => $propuesta,
        // Seguimiento: el primer intento humano después de la primera propuesta.
        'primer_seguimiento' => $propuesta['ts'] !== null
          ? $buscar(self::INTENTOS, fn($e) => $e['ts'] > $propuesta['ts'] && $e['tipo'] !== 'cotizacion_enviada')
          : ['ts' => null, 'evento' => null, 'tipo_evento' => null, 'fuente' => null, 'tipo_hora' => null, 'estado' => 'sin_evento', 'evidencia' => null],
        // Sin registro no se sabe si hubo oferta: el panel la guarda desde diciembre de 2026 y está en prueba.
        'oferta' => ($ofe = $buscar(['oferta_compra']))['estado'] === 'sin_evento' ? self::SIN_FUENTE : $ofe,
        'financiacion' => self::SIN_FUENTE,
        'pausa_acordada' => $buscar(['cambio_estado'], $a('postergado')),
        'primera_reactivacion' => $buscar(['reactivacion']),
        'desistimiento' => $buscar(['cambio_estado'], $a('desistido')),
        'venta_confirmada' => $buscar(['venta_confirmada']),
      ];
    }
    // Sin llamada de origen, la solicitud es la creación de la tarea (hora inferida): no sirve para medir la asignación.
    if ($out['solicitud']['ts'] === null && $out['tarea_creada']['ts'] !== null) {
      $out['solicitud'] = ['tipo_hora' => 'inferida', 'estado' => 'con_fecha', 'evidencia' => 'indirecta',
        'nota' => 'Sin llamada de origen: se toma la creación de la tarea'] + $out['tarea_creada'];
    }
    return $out;
  }

  /** directa: el registro prueba el hecho; indirecta: lo sugiere; solo_estado: solo un estado marcado sin soporte. */
  public static function evidenciaEvento(array $e): ?string
  {
    switch ($e['tipo']) {
      case 'respuesta_efectiva':
        return 'directa'; // mensaje del cliente o llamada con resultado contestada
      case 'visita_realizada':
        return ($e['detalle']['evidencia'] ?? null) !== null ? 'directa' : 'solo_estado';
      case 'cotizacion_enviada':
        return ($e['detalle']['evidencia'] ?? '') === 'documento_de_cotizacion' ? 'directa' : 'indirecta';
      case 'cita_creada':
        return 'indirecta'; // agendar supone un contacto previo, no lo prueba
      case 'cambio_estado':
        return 'solo_estado'; // pausa o desistimiento: el panel solo marca el estado
      case 'entrega':
      case 'contrato':
      case 'estudio':
      case 'decision_estudio':
      case 'tarea_creada':
      case 'asignacion':
      case 'llamada_recibida':
      case 'solicitud_digital':
      case 'intento_humano':
      case 'llamada_saliente':
      case 'intervencion_sin_respuesta': // verificada contra su evidencia
      case 'venta_confirmada':
      case 'oferta_compra':
        return 'directa';
      default:
        return null;
    }
  }

  /**
   * ¿Cada visita tuvo antes una cotización? true / false, o null si no hubo visitas con fecha.
   * Con el código del inmueble en la cita se compara por inmueble; sin él, basta una cotización anterior.
   */
  public static function cotizacionAntesDeVisita(array $eventos): array
  {
    $visitas = array_values(array_filter($eventos, fn($e) => $e['tipo'] === 'visita_realizada' && $e['ts'] !== null));
    if (!$visitas) return ['resultado' => null, 'visitas_sin_cotizacion_previa' => []];
    $cot = array_values(array_filter($eventos, fn($e) => $e['tipo'] === 'cotizacion_enviada' && $e['ts'] !== null));
    $sin = [];
    foreach ($visitas as $v) {
      $vistos = $v['detalle']['inmuebles'] ?? array_filter([$v['detalle']['inmueble'] ?? null], fn($c) => $c !== null);
      $antes = array_filter($cot, fn($c) => $c['ts'] <= $v['ts']);
      if (!$vistos && !$antes) $sin[] = ['evento' => $v['id'], 'inmueble' => null];
      foreach ($vistos as $inm) if (!array_filter($antes, fn($c) => in_array($inm, $c['detalle']['inmuebles'] ?? [], true))) $sin[] = ['evento' => $v['id'], 'inmueble' => $inm];
    }
    return ['resultado' => !$sin, 'visitas_sin_cotizacion_previa' => $sin];
  }

  /** Intervalos en Postergado según los cambios de estado (pausas del reloj). */
  public static function pausas(array $eventos, int $ahora): array
  {
    $out = [];
    $desde = null;
    foreach ($eventos as $e) {
      if (!in_array($e['tipo'], ['cambio_estado', 'reactivacion'], true) || $e['ts'] === null) continue;
      $a = self::clave((string) ($e['detalle']['a'] ?? ''));
      $de = self::clave((string) ($e['detalle']['de'] ?? ''));
      if ($a === 'postergado' && $desde === null) $desde = $e['ts'];
      elseif ($de === 'postergado' && $a !== 'postergado' && $desde !== null) {
        $out[] = [$desde, $e['ts']];
        $desde = null;
      }
    }
    if ($desde !== null) $out[] = [$desde, $ahora];
    return $out;
  }

  /** Causa de cierre normalizada a partir del motivo elegido en el panel. Sin motivo: sin_determinar. */
  public static function causaCierre(?string $motivo): array
  {
    $k = self::clave((string) $motivo);
    if ($k === '') return ['causa' => 'sin_determinar', 'subcausa' => null];
    $mapa = [
      'negocio realizado' => ['negocio_realizado', null],
      'el cliente ya encontro inmueble por su cuenta' => ['competencia', null],
      'no hubo acuerdo economico' => ['rechazo_oferta', 'precio'],
      'presupuesto del cliente insuficiente' => ['falta_oferta', 'precio'],
      'no hay inmuebles que cumplan lo que busca' => ['falta_oferta', 'caracteristicas'],
      'el inmueble ya no esta disponible' => ['falta_oferta', 'disponibilidad'],
      'el propietario desistio' => ['falta_oferta', 'disponibilidad'],
      'no cumple los requisitos' => ['requisitos', null],
      'estudio rechazado por la aseguradora' => ['requisitos', 'estudio'],
      'sin respuesta del cliente' => ['sin_respuesta', null],
      'datos de contacto errados' => ['sin_respuesta', 'contacto_errado'],
      'tarea duplicada' => ['duplicada', null],
      'trasladada a otro consultor/a o area' => ['traslado', null],
      'fuera de la zona o del servicio' => ['falta_oferta', 'zona'],
      'inmueble vendido' => ['otro_negocio', 'venta'],
    ];
    if (isset($mapa[$k])) return ['causa' => $mapa[$k][0], 'subcausa' => $mapa[$k][1]];
    $reglas = [
      ['/(precio|presupuest|costos|caro|canon)/', 'falta_oferta', 'precio'],
      ['/(zona|sector|barrio|ubicaci)/', 'falta_oferta', 'zona'],
      ['/(tipo de inmueble|tipolog)/', 'falta_oferta', 'tipo'],
      ['/(caracteristic|tamano|habitacion|parqueadero|mascota)/', 'falta_oferta', 'caracteristicas'],
      ['/(disponib|ya no esta|arrendad)/', 'falta_oferta', 'disponibilidad'],
      ['/(otra inmobiliaria|por su cuenta|competencia|encontro)/', 'competencia', null],
      ['/(no le gusto|rechaz.*(oferta|inmueble)|no acepto)/', 'rechazo_oferta', null],
      ['/(requisit|codeudor|document|estudio|aseguradora)/', 'requisitos', null],
      ['/(demora|tard|lento|espera)/', 'demora', null],
      ['/(no contesta|sin respuesta|no respond|no volvio)/', 'sin_respuesta', null],
    ];
    foreach ($reglas as [$re, $causa, $sub]) if (preg_match($re, $k)) return ['causa' => $causa, 'subcausa' => $sub];
    return ['causa' => 'sin_determinar', 'subcausa' => null];
  }

  /** Horas hábiles entre dos instantes (lunes a sábado, sin festivos, 24 h), descontando pausas. null si falta un extremo. */
  public static function horasHabiles(?int $desde, ?int $hasta, array $pausas = []): ?float
  {
    if ($desde === null || $hasta === null) return null;
    if ($hasta <= $desde) return 0.0;
    $seg = self::segundosHabiles($desde, $hasta);
    foreach ($pausas as [$a, $b]) {
      $a = max($a, $desde);
      $b = min($b, $hasta);
      if ($b > $a) $seg -= self::segundosHabiles($a, $b);
    }
    return round(max(0, $seg) / 3600, 2);
  }

  private static function segundosHabiles(int $desde, int $hasta): int
  {
    $off = -5 * 3600; // Bogotá, sin horario de verano
    $total = 0;
    $dia = intdiv($desde + $off, 86400);
    $fin = intdiv($hasta + $off, 86400);
    for ($d = $dia; $d <= $fin; $d++) {
      $ini = $d * 86400 - $off;
      $a = max($desde, $ini);
      $b = min($hasta, $ini + 86400);
      if ($b <= $a || !self::diaHabil($d)) continue;
      $total += $b - $a;
    }
    return $total;
  }

  private static function diaHabil(int $dia): bool
  {
    static $cache = [];
    if (isset($cache[$dia])) return $cache[$dia];
    $n = (($dia % 7) + 7 + 3) % 7 + 1; // 1970-01-01 fue jueves (N = 4)
    if ($n === 7) return $cache[$dia] = false;
    $fecha = gmdate('Y-m-d', $dia * 86400);
    return $cache[$dia] = !isset(SkcColombiaBusinessCalendar::holidays((int) substr($fecha, 0, 4))[$fecha]);
  }

  /** Percentil con interpolación lineal (como PERCENTIL.INC). null si no hay datos. */
  public static function percentil(array $valores, float $p): ?float
  {
    $v = array_values(array_filter($valores, fn($x) => $x !== null));
    $n = count($v);
    if ($n === 0) return null;
    sort($v);
    $pos = ($n - 1) * $p;
    $i = (int) floor($pos);
    $frac = $pos - $i;
    $r = $v[$i] + (($v[min($i + 1, $n - 1)] - $v[$i]) * $frac);
    return round($r, 2);
  }

  /**
   * Duración de cada tramo de una tarea (horas hábiles, sin pausas). Valor null = el tramo aplica pero no hay dato;
   * la clave no está = el tramo no aplica (no empezó). Con $detalle (hitosDetalle):
   *   - un hito final que existe sin fecha va a sin_fecha (no a pendiente);
   *   - si un extremo tiene hora inferida, el tramo se marca hora_inferida; el de asignación no se mide si la
   *     solicitud es la misma creación de la tarea (daría cero).
   */
  public static function duracionesTarea(array $hitos, array $pausas, bool $abierta, int $ahora, array $detalle = []): array
  {
    $out = [];
    foreach (self::TRAMOS as $tramo => [$desde, $hasta]) {
      $a = $hitos[$desde] ?? null;
      if ($a === null) continue;
      if ($tramo === 'asignacion' && (($detalle[$desde]['tipo_hora'] ?? null) === 'inferida')) continue;
      $b = $hitos[$hasta] ?? null;
      $sinFecha = $b === null && (($detalle[$hasta]['estado'] ?? null) === 'sin_fecha');
      // Un hito final anterior al inicial (p. ej. cotización registrada antes de crear la tarea) no es un tiempo de cero.
      $inconsistente = $b !== null && $b < $a;
      $out[$tramo] = [
        'horas' => $b !== null && !$inconsistente ? self::horasHabiles($a, $b, $pausas) : null,
        'pendiente' => $b === null && !$sinFecha && $abierta,
        'sin_fecha' => $sinFecha,
        'inconsistente' => $inconsistente,
        'hora_inferida' => in_array('inferida', [$detalle[$desde]['tipo_hora'] ?? null, $detalle[$hasta]['tipo_hora'] ?? null], true),
        'horas_transcurridas' => $b === null && !$sinFecha && $abierta ? self::horasHabiles($a, $ahora, $pausas) : null,
      ];
    }
    return $out;
  }

  /** Estadística de un tramo sobre varias tareas. No completa los faltantes con cero. */
  public static function estadisticaTramo(array $tareas, string $tramo, ?float $limiteDias): array
  {
    $vals = [];
    $aplican = 0;
    $sinDato = 0;
    $pendientes = 0;
    $vencidos = 0;
    $inconsistentes = 0;
    $sinFecha = 0;
    $inferidas = 0;
    $limiteH = $limiteDias !== null ? $limiteDias * 24 : null;
    foreach ($tareas as $t) {
      if (!isset($t['tramos'][$tramo])) continue;
      $aplican++;
      $d = $t['tramos'][$tramo];
      if (!empty($d['inconsistente'])) {
        $inconsistentes++;
      } elseif (!empty($d['sin_fecha'])) {
        $sinFecha++;
      } elseif ($d['horas'] !== null) {
        $vals[] = $d['horas'];
        if (!empty($d['hora_inferida'])) $inferidas++;
        if ($limiteH !== null && $d['horas'] > $limiteH) $vencidos++;
      } elseif ($d['pendiente']) {
        $pendientes++;
        if ($limiteH !== null && $d['horas_transcurridas'] !== null && $d['horas_transcurridas'] > $limiteH) $vencidos++;
      } else {
        $sinDato++;
      }
    }
    $med = self::percentil($vals, 0.5);
    $p90 = self::percentil($vals, 0.9);
    return [
      'aplican' => $aplican,
      'con_dato' => count($vals),
      'cobertura' => $aplican > 0 ? round(count($vals) / $aplican * 100, 1) : null,
      'sin_respuesta_abiertas' => $pendientes,
      'sin_dato_cerradas' => $sinDato,
      'fechas_inconsistentes' => $inconsistentes,
      'ocurrio_sin_fecha' => $sinFecha,
      'con_hora_inferida' => $inferidas,
      'vencidos' => $limiteH !== null ? $vencidos : null,
      'mediana_horas' => $med,
      'p90_horas' => $p90,
      'mediana_dias' => $med !== null ? round($med / 24, 2) : null,
      'p90_dias' => $p90 !== null ? round($p90 / 24, 2) : null,
    ];
  }

  // ======================================================================
  //  Fila del detalle
  // ======================================================================

  private static function fila(array $u, array $eventos, array $x, ?array $busqueda, array $funcionarios, int $ahora,
    array $inmuebles = [], array $catalogoBarrios = [], string $tema = 'Arriendo', ?array $indiceOferta = null): array
  {
    $t = $x['ticket'] ?? $u;
    $id = (int) $t['_ID'];
    $hitosDet = self::hitosDetalle($eventos, $tema);
    $hitos = array_map(fn($h) => $h['ts'], $hitosDet);
    $emp = trim((string) ($t['id_empleado'] ?? ''));
    $sinAsesor = $emp === '' || $emp === '0';

    $asignaciones = [];
    $estadoAnterior = null;
    $fechaCierreHist = null;
    $reactivaciones = 0;
    foreach ($eventos as $e) {
      if ($e['tipo'] === 'asignacion') {
        $asignaciones[] = ['evento' => $e['id'], 'fecha' => $e['fecha'], 'de' => $e['detalle']['de'] ?? null, 'a' => $e['detalle']['a'] ?? null,
          'inicial' => !empty($e['detalle']['inicial']), 'con_motivo' => $e['detalle']['con_motivo'] ?? null];
      }
      if (in_array($e['tipo'], ['cambio_estado', 'reactivacion'], true)) {
        $estadoAnterior = $e['detalle']['de'] ?? $estadoAnterior;
        $grupoA = self::grupoEmbudo((string) ($e['detalle']['a'] ?? ''));
        if (in_array(self::clave((string) ($e['detalle']['a'] ?? '')), array_map([self::class, 'clave'], self::CATALOGO_COMERCIAL['cerrados']), true) && $grupoA !== 'en_gestion') {
          $fechaCierreHist = $e['ts'];
        }
      }
      if ($e['tipo'] === 'reactivacion' || ($e['tipo'] === 'cambio_estado' && self::clave((string) ($e['detalle']['de'] ?? '')) === 'postergado'
          && self::grupoEmbudo((string) ($e['detalle']['a'] ?? '')) === 'en_gestion')) {
        $reactivaciones++;
      }
    }

    $estadoTarea = trim((string) ($t['estado'] ?? ''));
    $comercial = trim((string) ($t['estado_comercial'] ?? ''));
    $cerrada = self::estaCerrada($estadoTarea, $comercial);
    $fechaCierreCol = self::ts($t['fecha_cierre'] ?? null);
    $motivoCierre = trim((string) ($t['motivo_cierre'] ?? ''));
    $motivoEmbudo = $u['motivo_embudo'] ?? null;
    $causa = self::causaTarea($motivoCierre, $motivoEmbudo);

    // Próxima acción: lo más cercano en el futuro (cita pendiente, siguiente llamada, fecha para retomar, recordatorio).
    $proxima = null;
    $cand = [];
    foreach ($x['citas'] ?? [] as $c) {
      $ini = self::ts($c['fecha_inicio'] ?? null);
      if ($ini !== null && $ini >= $ahora && ReporteCitas::estado($c['estado'] ?? null) === 'pendiente') {
        $cand[] = ['tipo' => 'cita', 'ts' => $ini, 'responsable' => trim((string) $c['id_empleado']) ?: null, 'evento' => 'cal:' . $c['id'] . ':creada'];
      }
    }
    foreach ($x['log'] ?? [] as $g) {
      $sig = self::ts($g['siguiente_contacto'] ?? null);
      if ($sig !== null && $sig >= strtotime('today', $ahora)) $cand[] = ['tipo' => 'llamada', 'ts' => $sig, 'responsable' => trim((string) $g['id_funcionario']) ?: null, 'evento' => 'log:' . $g['_ID']];
    }
    foreach (['fecha_retomar' => 'retomar', 'fecha_recordatorio' => 'recordatorio'] as $col => $tipo) {
      $v = self::ts($t[$col] ?? null);
      if ($v !== null && $v >= strtotime('today', $ahora)) $cand[] = ['tipo' => $tipo, 'ts' => $v, 'responsable' => $sinAsesor ? null : $emp, 'evento' => null];
    }
    if ($cand && !$cerrada) {
      usort($cand, fn($a, $b) => $a['ts'] <=> $b['ts']);
      $p = $cand[0];
      $proxima = ['tipo' => $p['tipo'], 'fecha_compromiso' => self::iso($p['ts']), 'responsable' => self::persona($p['responsable'], $funcionarios), 'evento' => $p['evento']];
    }

    $ultimoEfectivo = null;
    foreach (array_reverse($eventos) as $e) {
      if (in_array($e['tipo'], self::CONTACTOS_EFECTIVOS, true) && $e['ts'] !== null) {
        $ultimoEfectivo = ['fecha' => $e['fecha'], 'canal' => $e['canal'], 'evento' => $e['id']];
        break;
      }
    }

    // La llamada de la solicitud (la de origen); si no hay, ninguna (una llamada vieja no describe esta búsqueda).
    $llamada = null;
    $origenId = $hitosDet['solicitud']['tipo_evento'] !== 'tarea_creada' ? ($hitosDet['solicitud']['evento'] ?? null) : null;
    foreach ($x['llamadas'] ?? [] as $l) if ('ll:' . $l['_ID'] === $origenId) $llamada = $l;
    $inmueblesCot = [];
    foreach ($eventos as $e) if ($e['tipo'] === 'cotizacion_enviada') foreach ($e['detalle']['inmuebles'] ?? [] as $c) $inmueblesCot[$c] = true;
    $cuenta = fn(string $tipo) => count(array_filter($eventos, fn($e) => $e['tipo'] === $tipo));
    $sinSalir = count(array_filter($eventos, fn($e) => $e['tipo'] === 'cotizacion_enviada' && ($e['detalle']['envio_confirmado'] ?? null) === false));
    $estudios = [];
    foreach ($x['estudios'] ?? [] as $e) $estudios[(int) $e['eid']] = true;

    $act = self::ts($t['cct_modified'] ?? null);
    $origenAct = 'cct_modified';
    if ($act === null) { $act = self::ts($t['fecha_actualizacion'] ?? null); $origenAct = 'fecha_actualizacion'; }
    $diasSinAct = $act !== null ? SkcColombiaBusinessCalendar::elapsedDays($act, $ahora) : null;

    $control = self::cotizacionAntesDeVisita($eventos);
    $fila = [
      'id' => $id,
      'id_busqueda' => $busqueda['origen'] ?? $id,
      'ticket_anterior' => $busqueda['anterior'] ?? null,
      'ticket_destino' => $busqueda['destino'] ?? null,
      'creada' => $hitos['tarea_creada'] !== null ? self::iso($hitos['tarea_creada']) : null,
      'tema' => trim((string) ($t['tema_ayuda'] ?? '')) ?: null,
      'canal' => trim((string) ($t['medio'] ?? '')) ?: null,
      'sucursal' => trim((string) ($t['sucursal'] ?? '')) ?: null,
      'contacto' => ['ref' => self::seudonimo(self::claveContacto($t), self::secretoSeudonimo()),
        'base' => ($k = self::claveContacto($t)) !== null ? strstr($k, ':', true) : null],
      'responsable' => $sinAsesor ? null : self::persona($emp, $funcionarios, trim((string) ($t['nombre_empleado'] ?? ''))),
      'asignaciones' => $asignaciones,
      'estado' => [
        'tarea' => $estadoTarea !== '' ? $estadoTarea : null,
        'comercial' => $comercial !== '' ? $comercial : null,
        'administrativo' => ($a = trim((string) ($t['estado_administrativo'] ?? ''))) !== '' ? $a : null,
        'comercial_anterior' => $estadoAnterior,
        'grupo' => $u['grupo'] ?? self::grupoEmbudo($comercial),
        'conciliacion' => $u['conciliacion'] ?? null,
      ],
      'cierre' => $cerrada ? [
        'fecha' => ($fc = $fechaCierreCol ?? $fechaCierreHist) !== null ? self::iso($fc) : null,
        'origen_fecha' => $fechaCierreCol !== null ? 'fecha_cierre' : ($fechaCierreHist !== null ? 'cambio_de_estado' : null),
        'motivo' => $motivoCierre !== '' ? $motivoCierre : null,
        'causa' => $causa['causa'],
        'subcausa' => $causa['subcausa'],
        'respaldo' => $causa['fuente'],
        'tipo_causa' => $causa['tipo'],
        'causa_declarada' => $causa['declarada'],
        'causa_inferida' => $causa['inferida'],
        'evidencia' => $causa['evidencia'],
      ] : null,
      'motivo_embudo' => $motivoEmbudo,
      'postergacion' => [
        'motivo' => ($m = trim((string) ($t['motivo_postergacion'] ?? ''))) !== '' ? $m : null,
        'fecha_retomar' => ($r = self::ts($t['fecha_retomar'] ?? null)) !== null ? self::iso($r) : null,
        'reactivaciones' => $reactivaciones,
        'ultima_reactivacion' => $hitos['ultima_reactivacion'] !== null ? self::iso($hitos['ultima_reactivacion']) : null,
      ],
      'demanda' => self::conOferta(DemandaRequisitos::aplicar(self::demanda($t, $llamada, $eventos, $inmuebles, $catalogoBarrios, $hitosDet['tarea_creada']['ts'], $tema), $x['ficha'] ?? [], $hitosDet['tarea_creada']['ts'], $tema), $hitosDet['tarea_creada']['ts'], $tema, $indiceOferta),
      'ultimo_contacto_efectivo' => $ultimoEfectivo,
      'proxima_accion' => $proxima,
      'hitos' => array_map(fn($v) => $v !== null ? self::iso($v) : null, $hitos),
      'hitos_evidencia' => array_map(function ($h) {
        $h['fecha'] = $h['ts'] !== null ? self::iso($h['ts']) : null;
        unset($h['ts']);
        return $h;
      }, $hitosDet),
      'conteos' => [
        'estudios' => count($estudios),
        'inmuebles_cotizados' => count($inmueblesCot),
        'cotizaciones' => $cuenta('cotizacion_enviada') - $sinSalir,
        'cotizaciones_no_enviadas' => $sinSalir,
        'ofertas_compra' => $cuenta('oferta_compra'),
        'citas' => $cuenta('cita_creada'),
        'citas_canceladas' => $cuenta('cita_cancelada'),
        'citas_incumplidas' => $cuenta('cita_incumplida'),
        'visitas' => $cuenta('visita_realizada'),
        'llamadas_salientes' => $cuenta('llamada_saliente'),
        'respuestas_automaticas' => $cuenta('respuesta_automatica'),
        'intervenciones' => $cuenta('intervencion_sin_respuesta'),
      ],
      'controles' => [
        'cotizacion_antes_de_visita' => $control['resultado'],
        'visitas_sin_cotizacion_previa' => $control['visitas_sin_cotizacion_previa'],
        'entrega_por_estado' => ($u['grupo'] ?? '') === 'entregada',
        'entrega_vinculada' => $tema !== 'Venta' && (int) ($u['vinculado'] ?? 0) === 1,
        'venta_por_estado' => ($u['grupo'] ?? '') === 'vendida',
        'venta_registrada' => $cuenta('venta_confirmada') > 0,
      ],
      'actualizacion' => [
        'fecha' => $act !== null ? self::iso($act) : null,
        'origen' => $act !== null ? $origenAct : null,
        'dias_habiles_sin_actualizar' => $diasSinAct,
        'sla' => !$cerrada && $diasSinAct !== null ? TicketsSla::calculateState((string) ($t['tema_ayuda'] ?? 'Arriendo'), $diasSinAct) : null,
      ],
      'enlace_historial' => self::enlaceHistorial($id),
    ];
    $fila['revision_sugerida'] = self::revisionSugerida($fila, $eventos);
    return $fila;
  }

  /** Motivos para que el supervisor revise la tarea, con la evidencia. No cierra, reasigna ni sanciona. */
  public static function revisionSugerida(array $fila, array $eventos): array
  {
    $out = [];
    $grupo = $fila['estado']['grupo'] ?? '';
    $conc = $fila['estado']['conciliacion'] ?? '';
    $venta = !empty($fila['controles']['venta_por_estado']) || !empty($fila['controles']['venta_registrada']);
    $logro = $venta ? 'venta_confirmada' : 'entrega';
    if ($conc === 'entregado_sin_vinculo') $out[] = ['motivo' => $venta ? 'Estado Vendido sin venta registrada en inmuebles vendidos'
      : 'Estado Entregado sin estudio ligado a un contrato entregado', 'evidencia' => []];
    if ($conc === 'vinculado_otro_estado') $out[] = ['motivo' => ($venta ? 'Venta registrada' : 'Contrato entregado ligado') . ', pero el estado comercial es ' . ($fila['estado']['comercial'] ?? 'vacío'),
      'evidencia' => array_values(array_map(fn($e) => $e['id'], array_filter($eventos, fn($e) => $e['tipo'] === $logro)))];
    if ($fila['controles']['cotizacion_antes_de_visita'] === false) $out[] = ['motivo' => 'Visita sin cotización previa del inmueble',
      'evidencia' => array_column($fila['controles']['visitas_sin_cotizacion_previa'], 'evento')];
    if ($fila['cierre'] !== null && $fila['cierre']['causa'] === 'sin_determinar' && in_array($grupo, ['perdida', 'por_aclarar'], true)) {
      $out[] = ['motivo' => 'Cerrada sin causa determinada', 'evidencia' => []];
    }
    if ($grupo === 'postergada' && $fila['postergacion']['fecha_retomar'] === null) $out[] = ['motivo' => 'Postergada sin fecha para retomar', 'evidencia' => []];
    if ($grupo === 'en_gestion' && $fila['hitos']['primer_intento_humano'] === null && !empty($fila['actualizacion']['sla']['is_overdue'])) {
      $out[] = ['motivo' => 'Abierta, sin intento humano registrado y vencida', 'evidencia' => []];
    }
    foreach ($eventos as $e) {
      if ($e['tipo'] === 'cita_incumplida') $out[] = ['motivo' => 'Cita sin cerrar después de su fecha', 'evidencia' => [$e['id']]];
    }
    if ($fila['responsable'] === null && in_array($grupo, ['en_gestion', 'postergada'], true)) $out[] = ['motivo' => 'Tarea abierta sin asesor', 'evidencia' => []];
    return $out;
  }

  // ======================================================================
  //  Tiempos
  // ======================================================================

  /** Duraciones por tramo de todas las tareas del filtro: [{id, canal, tramos}]. */
  private static function duracionesDe(mysqli $db, array $f, int $ahora): array
  {
    $universo = self::universo($db, $f);
    $filas = array_values(array_filter($universo['filas'], fn($t) => $t['grupo'] !== 'excluida'));
    $out = [];
    foreach (array_chunk($filas, 400) as $lote) {
      $fuentes = self::fuentes($db, array_column($lote, '_ID'));
      foreach ($lote as $t) {
        $id = (int) $t['_ID'];
        $ev = self::cronologia($t, self::fuentesDe($fuentes, $id), $ahora);
        $det = self::hitosDetalle($ev);
        $hitos = array_map(fn($h) => $h['ts'], $det);
        $abierta = in_array($t['grupo'], ['en_gestion', 'postergada'], true);
        $out[] = [
          'id' => $id,
          'id_empleado' => ($e = trim((string) ($t['id_empleado'] ?? ''))) !== '' && $e !== '0' ? $e : 'sin_asignar',
          'canal' => trim((string) ($t['medio'] ?? '')) ?: 'Sin canal',
          'grupo' => $t['grupo'],
          'tramos' => self::duracionesTarea($hitos, self::pausas($ev, $ahora), $abierta, $ahora, $det),
          'hitos' => array_map(fn($h) => ['estado' => $h['estado'], 'tipo_hora' => $h['tipo_hora'], 'evidencia' => $h['evidencia']], $det),
        ];
      }
    }
    return $out;
  }

  private static function porCanal(array $tareas, string $tramo, ?float $limite): array
  {
    $grupos = [];
    foreach ($tareas as $t) $grupos[$t['canal']][] = $t;
    ksort($grupos);
    $out = [];
    foreach ($grupos as $canal => $lista) $out[] = ['canal' => $canal] + self::estadisticaTramo($lista, $tramo, $limite);
    return $out;
  }

  /** Tareas de la selección con un tramo vencido (pendiente o ya cumplido), para revisión del supervisor. */
  private static function casosParaRevisar(array $tareas, array $limites): array
  {
    $out = [];
    foreach ($tareas as $t) {
      foreach ($t['tramos'] as $tramo => $d) {
        $lim = $limites[$tramo]['dias'] ?? null;
        if ($lim === null) continue;
        $h = $d['horas'] ?? $d['horas_transcurridas'];
        if ($h !== null && $h > $lim * 24) $out[] = ['id' => $t['id'], 'tramo' => $tramo, 'horas' => $h, 'limite_horas' => $lim * 24, 'pendiente' => $d['pendiente']];
      }
    }
    usort($out, fn($a, $b) => $b['horas'] <=> $a['horas']);
    return array_slice($out, 0, 200);
  }

  /** Límite por tramo en días hábiles y su origen. Solo hay regla configurada para el primer intento. */
  private static function limitesTramos(mysqli $db): array
  {
    $out = [];
    foreach (array_keys(self::TRAMOS) as $tramo) $out[$tramo] = ['dias' => null, 'origen' => 'sin límite configurado'];
    try {
      $cfg = TicketsSla::getConfig($db);
      $estado = TicketsSla::calculateState('Arriendo', 0, $cfg);
      $out['primer_intento'] = ['dias' => (float) $estado['due_days'], 'origen' => 'Vencimientos de tareas, tema Arriendo (control_tickets_sla_config)'];
    } catch (Throwable $e) {
      $out['primer_intento'] = ['dias' => 2.0, 'origen' => 'Vencimientos de tareas, valor por defecto de Arriendo'];
    }
    $out['cita'] = $out['cita'] + ['nota' => 'Una cita pendiente pasa a incumplida ' . ReporteCitas::GRACIA_DIAS . ' días después de su fin (regla del calendario).'];
    if (defined('REPORTES_LIMITES_TRAMOS')) {
      $extra = json_decode((string) REPORTES_LIMITES_TRAMOS, true);
      if (is_array($extra)) foreach ($extra as $tramo => $dias) {
        if (isset($out[$tramo]) && is_numeric($dias) && $dias > 0) $out[$tramo] = ['dias' => (float) $dias, 'origen' => 'config.php (REPORTES_LIMITES_TRAMOS)'];
      }
    }
    return $out;
  }

  private static function medicion(array $limites): array
  {
    return [
      'unidad' => 'horas hábiles (también en días = horas / 24)',
      'calendario' => SkcColombiaBusinessCalendar::metadata(),
      'horario_habil' => 'Lunes a sábado, 24 horas. Reportes no tiene horario de oficina configurado: el reloj no avanza domingos ni festivos.',
      'festivos' => 'Festivos nacionales de Colombia (Ley 51 de 1983), calculados para cada año.',
      'pausas' => 'Se descuenta el tiempo en estado comercial Postergado, según las notas de cambio de estado del panel.',
      'limites' => $limites,
      'faltantes' => 'Un tramo sin su hito final no cuenta como cero: va a sin_respuesta_abiertas (tarea abierta) o sin_dato_cerradas (cerrada).',
      'origen_dias_actualizacion' => 'Días sin actualizar = días hábiles desde cct_modified de la tarea (si no hay, fecha_actualizacion), la misma regla de Vencimientos.',
      'comparaciones' => 'seleccion = filtros pedidos; equipo = mismo período y canal, todos los asesores; anio_anterior = mismos filtros un año antes.',
    ];
  }

  // ======================================================================
  //  Llamadas sin tarea
  // ======================================================================

  private static function llamadasSinTarea(mysqli $db, array $f, array $funcionarios): ?array
  {
    $p = DB_PREFIX;
    $l = "{$p}jet_cct_cct_llamadas";
    if (!self::existe($db, $l)) return null;
    $t = "{$p}jet_cct_tickets";
    $fecha = ReporteTickets::fechaSql('l.fecha');
    $c = ["LOWER(TRIM(COALESCE(l.tema_ayuda, ''))) LIKE '" . $db->real_escape_string(mb_strtolower($f['tema'], 'UTF-8')) . "%'", "{$fecha} IS NOT NULL"];
    if ($f['desde'] || $f['hasta']) {
      if ($f['desde']) $c[] = "{$fecha} >= '{$f['desde']} 00:00:00'";
      if ($f['hasta']) $c[] = "{$fecha} <= '{$f['hasta']} 23:59:59'";
    } else {
      $c[] = "YEAR({$fecha}) = " . (int) $f['year'];
      if ($f['month_from'] !== null && $f['month_to'] !== null) $c[] = "MONTH({$fecha}) BETWEEN " . (int) $f['month_from'] . ' AND ' . (int) $f['month_to'];
      elseif ($f['month'] !== null) $c[] = "MONTH({$fecha}) = " . (int) $f['month'];
    }
    if ($f['ids']) $c[] = "TRIM(COALESCE(l.id_empleado, '')) IN ('" . implode("','", array_map([$db, 'real_escape_string'], $f['ids'])) . "')";
    $c[] = "tk._ID IS NULL";
    $donde = implode(' AND ', $c);
    $limite = max(1, min(2000, (int) param('limite_llamadas', 500)));
    $join = "LEFT JOIN {$t} tk ON NULLIF(TRIM(COALESCE(l.id_ticket, '')), '') IS NOT NULL AND TRIM(l.id_ticket) <> '0'
      AND BINARY TRIM(l.id_ticket) = BINARY CAST(tk._ID AS CHAR)";
    $total = (int) (self::q($db, "SELECT COUNT(*) AS n FROM {$l} l {$join} WHERE {$donde}")[0]['n'] ?? 0);
    $secreto = self::secretoSeudonimo();
    $filas = [];
    foreach (self::q($db, "SELECT l._ID, l.fecha, l.cct_created, l.medio, l.id_empleado, l.merece_ticket, l.celular, l.celular_wsp, l.id_cliente, l.email
        FROM {$l} l {$join} WHERE {$donde} ORDER BY l._ID LIMIT {$limite}") as $r) {
      $ts = self::ts($r['fecha']) ?? self::ts($r['cct_created']);
      $clave = self::claveContacto(['celular_solicitante' => $r['celular'], 'celular_wsp' => $r['celular_wsp'], 'id_cliente' => $r['id_cliente'], 'correo_solicitante' => $r['email']]);
      $filas[] = [
        'id' => 'll:' . $r['_ID'],
        'tipo' => 'llamada_sin_tarea',
        'fecha' => $ts !== null ? self::iso($ts) : null,
        'canal' => trim((string) $r['medio']) ?: null,
        'actor' => self::actor(['tipo' => 'funcionario', 'id_empleado' => trim((string) $r['id_empleado']) ?: null], $funcionarios),
        'motivo' => self::motivoLlamadaSinTarea($r['merece_ticket']),
        'contacto' => self::seudonimo($clave, $secreto),
      ];
    }
    return ['total' => $total, 'limite' => $limite, 'filas' => $filas];
  }

  // ======================================================================
  //  Calidad: horas, causas, universos, conciliación y demanda
  // ======================================================================

  /** Fecha de un registro: [ts, real] con su columna propia, [ts, inferida] con la de respaldo, [null, desconocida]. */
  public static function cuando($primaria, $respaldo = null): array
  {
    $a = self::ts($primaria);
    if ($a !== null) return [$a, 'real'];
    $b = self::ts($respaldo);
    return $b !== null ? [$b, 'inferida'] : [null, 'desconocida'];
  }

  /** ¿La hora es 00:00:00 en Bogotá? (el registro solo guardó el día). */
  public static function soloFecha(int $ts): bool
  {
    return ((($ts - 18000) % 86400) + 86400) % 86400 === 0;
  }

  /**
   * Relación de cada llamada ligada con la tarea: origen (la solicitud), previa (otra llamada de la misma búsqueda),
   * anterior (más de VENTANA_SOLICITUD_DIAS antes de crear la tarea: búsqueda anterior del cliente o fecha migrada),
   * posterior (después de crear la tarea) o sin_fecha. El origen es id_llamada si está en la ventana; si no, la última
   * llamada de la ventana.
   */
  public static function relacionLlamadas(array $llamadas, string $idLlamada, ?int $creada): array
  {
    $out = [];
    $cand = [];
    foreach ($llamadas as $l) {
      $id = (int) $l['_ID'];
      [$ts] = self::cuando($l['fecha'] ?? null, $l['cct_created'] ?? null);
      if ($ts === null || $creada === null) { $out[$id] = 'sin_fecha'; continue; }
      if ($ts > $creada + 3600) $out[$id] = 'posterior';
      elseif ($ts < $creada - self::VENTANA_SOLICITUD_DIAS * 86400) $out[$id] = 'anterior';
      else { $out[$id] = 'previa'; $cand[$id] = $ts; }
    }
    if ($cand) {
      $origen = ctype_digit($idLlamada) && isset($cand[(int) $idLlamada]) ? (int) $idLlamada : array_search(max($cand), $cand, true);
      $out[$origen] = 'origen';
    }
    return $out;
  }

  /** ¿La tarea está cerrada? Estado de tarea Cerrado o un estado comercial de cierre. */
  public static function estaCerrada(string $estado, string $comercial): bool
  {
    $comercial = trim($comercial);
    return self::clave($estado) === 'cerrado'
      || ($comercial !== '' && in_array(self::grupoEmbudo($comercial), ['entregada', 'perdida', 'por_aclarar', 'excluida'], true));
  }

  /** Causa normalizada de una categoría de motivos_embudo (MotivosEstudio). [causa, subcausa]. */
  public static function causaDeCategoria(string $categoria, ?string $submotivo = null): array
  {
    $k = self::clave($categoria);
    if ($k === 'no se encontro inmueble para su presupuesto') {
      return ['falta_oferta', $submotivo === 'presupuesto' ? 'precio' : ($submotivo === 'disponibilidad' ? 'disponibilidad' : 'precio_o_disponibilidad')];
    }
    if (strpos($k, 'aplazado:') === 0) return ['requisitos', 'estudio_aplazado'];
    if (strpos($k, 'rechazado') === 0) return ['requisitos', 'estudio_rechazado'];
    $k = preg_replace('/^desistido: /', '', $k);
    $mapa = [
      'el cliente dejo de responder' => ['sin_respuesta', null],
      'no cumple los requisitos' => ['requisitos', null],
      'encontro otro inmueble' => ['competencia', null],
      'el cliente desistio (sin detalle)' => ['sin_determinar', null],
      'se volvio captacion' => ['otro_negocio', 'captacion'],
      'tarea duplicada' => ['duplicada', null],
      'arrendatario desistio' => ['sin_determinar', null],
      'propietario desistio o inmueble no disponible' => ['falta_oferta', 'disponibilidad'],
      'demora operativa' => ['demora', null],
      'motivo personal del cliente' => ['otro', 'motivo_personal'],
      'no hubo acuerdo economico' => ['rechazo_oferta', 'precio'],
      'falta de acuerdo en reparaciones' => ['rechazo_oferta', 'caracteristicas'],
      'documentacion incompleta' => ['requisitos', 'documentos'],
      'no consiguio deudor solidario' => ['requisitos', 'codeudor'],
      'reportes o moras del cliente' => ['requisitos', 'centrales_de_riesgo'],
    ];
    return $mapa[$k] ?? ['sin_determinar', null];
  }

  /**
   * Causa de cierre de una tarea separada en declarada (motivo_cierre elegido en el panel o un campo del estudio),
   * inferida (palabras del último mensaje o del último aplazamiento: requiere revisión humana) y desconocida.
   * causa/subcausa = la declarada si hay; si no, la inferida; si no, sin_determinar.
   */
  public static function causaTarea(?string $motivoCierre, ?array $motivo): array
  {
    $declarada = null;
    $inferida = null;
    $m = trim((string) $motivoCierre);
    if ($m !== '') {
      $c = self::causaCierre($m);
      $declarada = ['causa' => $c['causa'], 'subcausa' => $c['subcausa'], 'motivo' => $m, 'etapa' => null, 'fuente' => 'tickets.motivo_cierre', 'evidencia' => null];
    }
    if ($motivo && in_array($motivo['tipo'] ?? '', ['declarada', 'inferida'], true)) {
      [$causa, $sub] = self::causaDeCategoria((string) $motivo['categoria'], $motivo['submotivo'] ?? null);
      $x = ['causa' => $causa, 'subcausa' => $sub, 'motivo' => $motivo['categoria'], 'etapa' => $motivo['etapa'] ?? null,
        'fuente' => $motivo['evidencia']['campo'] ?? null, 'evidencia' => $motivo['evidencia']['evento'] ?? null];
      if ($motivo['tipo'] === 'inferida') $inferida = $x + ['confianza' => 'media', 'requiere_revision' => true];
      elseif ($declarada === null) $declarada = $x;
    }
    $e = $declarada ?? $inferida;
    return [
      'tipo' => $declarada ? 'declarada' : ($inferida ? 'inferida' : 'desconocida'),
      'causa' => $e['causa'] ?? 'sin_determinar',
      'subcausa' => $e['subcausa'] ?? null,
      'fuente' => $e['fuente'] ?? null,
      'evidencia' => $e['evidencia'] ?? null,
      'declarada' => $declarada,
      'inferida' => $inferida,
    ];
  }

  /**
   * Los dos universos que no deben compararse sin validar: el embudo (motivos_embudo: tareas no colocadas, abiertas
   * incluidas) y los cierres (cierre.causa: solo tareas cerradas). Trae el agregado con la regla de
   * reportes/tickets/conversion y el cuadre de cada etapa contra los conteos del embudo.
   */
  public static function universos(array $filas): array
  {
    $tot = count($filas);
    $conEst = $conAp = $col = 0;
    $etapas = ['sin_estudio' => [], 'sin_aprobado' => [], 'sin_colocar' => []];
    $tiposEtapa = [];
    $cerradas = 0;
    $porTipo = ['declarada' => 0, 'inferida' => 0, 'desconocida' => 0];
    $porCausa = [];
    foreach ($filas as $t) {
      if ((int) ($t['estudios'] ?? 0) > 0) $conEst++;
      if ((int) ($t['aprobado'] ?? 0) === 1) $conAp++;
      if ((int) ($t['colocada'] ?? 0) === 1) $col++;
      $m = $t['motivo_embudo'] ?? null;
      if ($m) {
        $etapas[$m['etapa']][] = $m['categoria'];
        $tiposEtapa[$m['etapa']][$m['tipo']] = ($tiposEtapa[$m['etapa']][$m['tipo']] ?? 0) + 1;
      }
      if (!empty($t['cerrada']) && isset($t['causa'])) {
        $cerradas++;
        $porTipo[$t['causa']['tipo']]++;
        $k = $t['causa']['causa'] . ($t['causa']['subcausa'] ? ':' . $t['causa']['subcausa'] : '');
        $porCausa[$k] = ['causa' => $t['causa']['causa'], 'subcausa' => $t['causa']['subcausa'], 'total' => ($porCausa[$k]['total'] ?? 0) + 1];
      }
    }
    usort($porCausa, fn($a, $b) => $b['total'] <=> $a['total']);
    $esperado = ['sin_estudio' => $tot - $conEst, 'sin_aprobado' => $conEst - $conAp, 'sin_colocar' => $conAp - $col];
    $motivos = [];
    foreach ($etapas as $k => $cats) {
      $motivos[$k] = [
        'total' => count($cats),
        'esperado' => $esperado[$k],
        'cuadra' => count($cats) === $esperado[$k],
        'por_tipo' => $tiposEtapa[$k] ?? new stdClass(),
        'categorias' => MotivosEstudio::contar($cats),
      ];
    }
    return [
      'embudo' => [
        'universo' => 'Tareas del filtro no colocadas (colocada = estudio aprobado con contrato entregado), abiertas incluidas.',
        'tareas' => $tot, 'con_estudio' => $conEst, 'con_aprobado' => $conAp, 'colocadas' => $col,
        'motivos_embudo' => $motivos,
      ],
      'cierres' => [
        'universo' => 'Solo tareas cerradas (estado Cerrado o estado comercial de cierre).',
        'tareas_cerradas' => $cerradas,
        'por_tipo' => $porTipo,
        'por_causa' => array_values($porCausa),
      ],
      'regla' => 'motivos_embudo.sin_estudio de una tarea cerrada lee el último registro del historial que no sea «Estado comercial actualizado…» '
        . '(puede ser una reasignación o un mensaje del cliente) y busca palabras de las plantillas de cierre. «No se encontró inmueble para su '
        . 'presupuesto» junta «presupuesto» y «no hay disponibilidad»: submotivo los separa. Una tarea abierta no tiene causa.',
      'comparar' => 'cierre.causa y motivos_embudo no son el mismo universo: compare por etapa con motivo_embudo de cada fila, no los totales.',
    ];
  }

  /** Conciliado por asesor y empresa: las filas de los asesores suman la empresa (búsquedas: ver nota). */
  public static function conciliarPorAsesor(array $filas, array $busquedas, array $nombres): array
  {
    $vacio = fn() => ['tareas' => 0, 'busquedas' => [],
      'por_grupo' => array_fill_keys(['en_gestion', 'por_aclarar', 'entregada', 'vendida', 'postergada', 'perdida', 'excluida'], 0),
      'conciliacion' => array_fill_keys(['coincide', 'entregado_sin_vinculo', 'vinculado_otro_estado', 'sin_entrega'], 0),
      'causas' => ['declarada' => 0, 'inferida' => 0, 'desconocida' => 0]];
    $por = [];
    $emp = $vacio();
    foreach ($filas as $t) {
      $id = trim((string) ($t['id_empleado'] ?? ''));
      $id = $id === '' || $id === '0' ? 'sin_asignar' : $id;
      $por[$id] = $por[$id] ?? $vacio();
      foreach ([&$por[$id], &$emp] as &$a) {
        $a['tareas']++;
        $a['busquedas'][$busquedas[(int) $t['_ID']]['origen'] ?? (int) $t['_ID']] = true;
        $a['por_grupo'][$t['grupo']]++;
        $a['conciliacion'][$t['conciliacion']]++;
        if (!empty($t['cerrada']) && isset($t['causa'])) $a['causas'][$t['causa']['tipo']]++;
      }
      unset($a);
    }
    $fin = function (array $a) { $a['busquedas_unicas'] = count($a['busquedas']); unset($a['busquedas']); return $a; };
    $lista = [];
    foreach ($por as $id => $a) $lista[] = ['id_empleado' => (string) $id, 'nombre' => $nombres[(string) $id] ?? null] + $fin($a);
    usort($lista, fn($a, $b) => $b['tareas'] <=> $a['tareas']);
    $empresa = $fin($emp);
    $cuadra = array_sum(array_column($lista, 'tareas')) === $empresa['tareas'];
    foreach (['por_grupo', 'conciliacion', 'causas'] as $k) {
      foreach ($empresa[$k] as $c => $n) $cuadra = $cuadra && array_sum(array_map(fn($a) => $a[$k][$c], $lista)) === $n;
    }
    return [
      'asesores' => $lista,
      'empresa' => $empresa,
      'cuadra' => $cuadra,
      'nota' => 'Cada tarea cuenta con su asesor actual. Tareas, grupos, conciliación y causas suman la empresa; las búsquedas únicas pueden sumar '
        . 'más que la empresa si una búsqueda trasladada pasó por dos asesores.',
    ];
  }

  /** Tiempos por asesor con la misma regla de la empresa; los tickets de los asesores suman los de la empresa. */
  private static function tiemposPorAsesor(array $tareas, array $limites, array $nombres): array
  {
    $grupos = [];
    foreach ($tareas as $t) $grupos[(string) ($t['id_empleado'] ?? 'sin_asignar')][] = $t;
    $lista = [];
    foreach ($grupos as $id => $ts) {
      $tramos = [];
      foreach (array_keys(self::TRAMOS) as $tramo) $tramos[$tramo] = self::estadisticaTramo($ts, $tramo, $limites[$tramo]['dias'] ?? null);
      $lista[] = ['id_empleado' => (string) $id, 'nombre' => $nombres[(string) $id] ?? null, 'tickets' => count($ts), 'tramos' => $tramos,
        'hitos' => self::coberturaHitos($ts)];
    }
    usort($lista, fn($a, $b) => $b['tickets'] <=> $a['tickets']);
    return ['asesores' => $lista, 'empresa_tickets' => count($tareas), 'cuadra' => array_sum(array_column($lista, 'tickets')) === count($tareas),
      'nota' => 'Universo del equipo (mismo período y canal). Las medianas no se suman ni se promedian entre asesores.'];
  }

  /** Por hito: cuántas tareas lo tienen con fecha, sin fecha o no lo tienen, con hora inferida y por tipo de evidencia. */
  public static function coberturaHitos(array $tareas): array
  {
    $out = [];
    foreach ($tareas as $t) {
      foreach ($t['hitos'] ?? [] as $h => $d) {
        $out[$h] = $out[$h] ?? ['con_fecha' => 0, 'sin_fecha' => 0, 'sin_evento' => 0, 'hora_inferida' => 0,
          'evidencia' => ['directa' => 0, 'indirecta' => 0, 'solo_estado' => 0]];
        $out[$h][$d['estado']] = ($out[$h][$d['estado']] ?? 0) + 1;
        if ($d['tipo_hora'] === 'inferida') $out[$h]['hora_inferida']++;
        if ($d['evidencia'] !== null && isset($out[$h]['evidencia'][$d['evidencia']])) $out[$h]['evidencia'][$d['evidencia']]++;
      }
    }
    return $out;
  }

  private static function nombres(mysqli $db, array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map(fn($i) => trim((string) $i), $ids), fn($i) => $i !== '' && ctype_digit($i))));
    if (!$ids) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $lote) {
      foreach (self::q($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM " . DB_PREFIX . "jet_cct_funcionarios
        WHERE TRIM(id_empleado) IN ('" . implode("','", $lote) . "') GROUP BY TRIM(id_empleado)") as $r) {
        $out[(string) $r['id']] = trim((string) $r['nombre']);
      }
    }
    return $out;
  }

  /**
   * Demanda de la tarea, sin textos: barrio pedido frente al del inmueble consultado (si la tarea nace de un inmueble
   * con código, el panel guarda el barrio de ese inmueble) y frente a los ofrecidos (cotizados); tope del cliente frente
   * al canon cotizado; y lo que se pudo extraer del texto de la solicitud, con fuente, fecha, evento y confianza.
   */
  public static function demanda(array $t, ?array $llamada, array $eventos, array $inmuebles, array $catalogo, ?int $creada, string $tema = 'Arriendo'): array
  {
    $rango = $tema === 'Venta' ? [self::PRECIO_VENTA_MINIMO, self::PRECIO_VENTA_MAXIMO] : [self::CANON_MINIMO, self::CANON_MAXIMO];
    $codigo = trim((string) ($t['id_inmueble'] ?? ''));
    $codigo = ctype_digit($codigo) && (int) $codigo > 0 ? $codigo : null;
    $pref = self::barriosPedidos($t, $llamada);
    $pedidos = $pref['barrios'];
    $barrioCampo = self::barrios($t['barrio'] ?? '');
    if (!$barrioCampo && $llamada) $barrioCampo = self::barrios($llamada['barrio'] ?? '');
    $consultado = $codigo !== null ? ($barrioCampo[0] ?? (trim((string) ($inmuebles[$codigo]['barrio'] ?? '')) ?: null)) : null;
    // Tipo: solo el que pidió el cliente. Si la tarea nace de un anuncio, el tipo del ticket es el del inmueble consultado.
    $tipoTicket = trim((string) ($t['tipo_inmueble'] ?? '')) ?: null;
    $tipoConsultado = $codigo !== null ? ($tipoTicket ?? (trim((string) ($inmuebles[$codigo]['tipo_inmueble'] ?? '')) ?: null)) : null;

    // Desde diciembre de 2026 se le puede preguntar si busca ese mismo tipo y barrio: con Si, los del anuncio también los pide.
    // El barrio ya llega en barrios_pedidos (lo agrega el panel).
    $comoAnuncio = $codigo !== null ? self::siNoTexto(($t['busca_como_anuncio'] ?? '') ?: ($llamada['busca_como_anuncio'] ?? '')) : null;

    $tope = null;
    $fuenteTope = null;
    $descartado = null;
    // Solo el presupuesto que dio el cliente (tarea o llamada). tickets.precio es el precio de un anuncio o de una
    // captación: no es un requisito del cliente.
    foreach ([['tickets.presupuesto', $t['presupuesto'] ?? null], ['llamadas.presupuesto', $llamada['presupuesto'] ?? null]] as [$fuente, $raw]) {
      $n = self::numero($raw);
      if ($n === null) continue;
      if ($n >= $rango[0] && $n <= $rango[1]) { $tope = $n; $fuenteTope = $fuente; break; }
      $descartado = $descartado ?? ['valor' => $n, 'fuente' => $fuente, 'motivo' => $tema === 'Venta' ? 'fuera del rango de un presupuesto de compra' : 'fuera del rango de un canon'];
    }
    if ($tope === null && $descartado === null && ($n = self::numero($t['precio'] ?? null)) !== null) {
      $descartado = ['valor' => $n, 'fuente' => 'tickets.precio', 'motivo' => 'precio de un anuncio o de una captación: no es requisito del cliente'];
    }

    $cotizados = [];
    foreach ($eventos as $e) if ($e['tipo'] === 'cotizacion_enviada') foreach ($e['detalle']['inmuebles'] ?? [] as $c) $cotizados[(string) $c] = true;
    $precios = $admins = $ofrecidos = [];
    foreach (array_keys($cotizados) as $c) {
      $i = $inmuebles[(string) $c] ?? null;
      if (!$i) continue;
      if ($tema !== 'Venta' && ($p = self::numero($i['precio_arriendo'] ?? null)) !== null) $precios[] = $p;
      if (($a = self::numero($i['precio_admin'] ?? null)) !== null) $admins[] = $a;
      if (($b = trim((string) ($i['barrio'] ?? ''))) !== '') $ofrecidos[$b] = true;
    }

    $extraidos = [];
    $textos = [['tickets.descripcion', $t['_texto_descripcion'] ?? '', 'tk:' . $t['_ID'] . ':creada', $creada],
      ['tickets.asunto', $t['_texto_asunto'] ?? '', 'tk:' . $t['_ID'] . ':creada', $creada]];
    if ($llamada) {
      [$tsL] = self::cuando($llamada['fecha'] ?? null, $llamada['cct_created'] ?? null);
      $textos[] = ['llamadas.descripcion', $llamada['_texto_descripcion'] ?? '', 'll:' . $llamada['_ID'], $tsL];
      $textos[] = ['llamadas.observacion', $llamada['_texto_observacion'] ?? '', 'll:' . $llamada['_ID'], $tsL];
    }
    $vistos = [];
    foreach ($textos as [$fuente, $texto, $evento, $ts]) {
      if (trim((string) $texto) === '') continue;
      $hallazgos = [];
      if ($c = self::extraerCanon($texto, $rango)) $hallazgos[] = ['campo' => 'canon_tope', 'valor' => $c['valor'], 'confianza' => $c['confianza']];
      if ($a = self::extraerAdministracion($texto)) $hallazgos[] = ['campo' => 'canon_incluye_administracion', 'valor' => $a['valor'], 'confianza' => $a['confianza']];
      foreach (self::extraerBarrios($texto, $catalogo) as $b) {
        // Nombrar el barrio del anuncio consultado no es una preferencia del cliente.
        if ($consultado !== null && OfertaCobertura::claveBarrio($b['valor']) === OfertaCobertura::claveBarrio($consultado)) continue;
        $hallazgos[] = ['campo' => 'barrio_pedido', 'valor' => $b['valor'], 'confianza' => $b['confianza']];
      }
      foreach ($hallazgos as $h) {
        $k = $h['campo'] . '|' . json_encode($h['valor']);
        if (isset($vistos[$k])) continue;
        $vistos[$k] = true;
        $extraidos[] = $h + ['fuente' => $fuente, 'fecha' => $ts !== null ? self::iso($ts) : null, 'evento' => $evento, 'requiere_revision' => true];
      }
    }

    $minimo = self::numero($t['presupuesto_minimo'] ?? null) ?? self::numero($llamada['presupuesto_minimo'] ?? null);
    if ($minimo !== null && ($minimo > $rango[1] || ($tope !== null && $minimo > $tope))) $minimo = null;
    $urgencia = self::mudanzaInmediata($llamada['cliente_inmediato'] ?? null, $llamada ? self::cuando($llamada['fecha'] ?? null, $llamada['cct_created'] ?? null)[0] : null);

    return [
      'origen_busqueda' => $codigo !== null ? 'anuncio' : 'independiente',
      'tipo_inmueble' => $codigo === null || $comoAnuncio === true ? $tipoTicket : null,
      'busca_como_anuncio' => $comoAnuncio,
      'tipo_inmueble_consultado' => $tipoConsultado,
      'destinacion' => trim((string) ($t['destinacion'] ?? '')) ?: null,
      'uso' => trim((string) ($t['uso'] ?? '')) ?: null,
      'barrios' => $pedidos,
      'barrios_pedidos' => $pedidos,
      'barrios_pedidos_claves' => array_values(array_unique(array_map([OfertaCobertura::class, 'claveBarrio'], $pedidos))),
      'preferencia_barrio' => $pref['preferencia'],
      'barrios_alternativos' => array_values(array_filter($pedidos, fn($b) => $codigo !== null || $b !== ($barrioCampo[0] ?? $pedidos[0]))),
      'habitaciones' => null,
      'area_m2' => null,
      'confirmacion' => null,
      'inmueble_consultado' => $codigo,
      'barrio_inmueble_consultado' => $consultado,
      'barrios_ofrecidos' => array_map('strval', array_keys($ofrecidos)),
      'canon_tope' => $tope,
      'canon_tope_fuente' => $fuenteTope,
      'canon_tope_descartado' => $tope === null ? $descartado : null,
    ] + self::presupuestoDeclarado($t, $llamada, $tope, $fuenteTope, $descartado, $creada, $rango) + [
      'canon_incluye_administracion' => self::siNoTexto($t['incluye_administracion'] ?? null) ?? self::siNoTexto($llamada['incluye_administracion'] ?? null),
      'canon_minimo' => $minimo,
      // En Venta el presupuesto es el precio total de compra. canon_tope y canon_minimo se siguen devolviendo igual en Venta
      // para quien ya los lee, pero ahí no son un canon.
      'precio_compra_maximo' => $tema === 'Venta' ? $tope : null,
      'precio_compra_minimo' => $tema === 'Venta' ? $minimo : null,
      // «No sabe» es una respuesta; null es que no hay dato.
      'canon_incluye_administracion_estado' => $tema === 'Venta' ? null : (['si' => 'si', 'no' => 'no', 'no sabe' => 'no_sabe'][self::clave((string) (($t['incluye_administracion'] ?? '') ?: ($llamada['incluye_administracion'] ?? '')))] ?? null),
      'moneda' => 'COP',
      'estratos_aceptados' => null,
      // El principal es el barrio de la solicitud, si el cliente lo pidió (el de un anuncio no cuenta).
      'barrio_principal' => $codigo === null && $pedidos ? ($barrioCampo && in_array($barrioCampo[0], $pedidos, true) ? $barrioCampo[0] : $pedidos[0]) : null,
      'anuncios_relacionados' => array_merge(
        $codigo !== null ? [['ref' => OfertaCobertura::ref($codigo), 'relacion' => 'consultado']] : [],
        array_map(fn($c) => ['ref' => OfertaCobertura::ref((string) $c), 'relacion' => 'cotizado'], array_values(array_diff(array_map('strval', array_keys($cotizados)), [(string) $codigo])))
      ),      'canon_cotizado' => $precios ? ['minimo' => min($precios), 'maximo' => max($precios), 'inmuebles_con_precio' => count($precios),
        'administracion_minima' => $admins ? min($admins) : null, 'administracion_maxima' => $admins ? max($admins) : null] : null,
      'requisitos' => ($q = trim(mb_substr(strip_tags((string) ($t['factores'] ?? '')), 0, 300))) !== '' ? $q : null,
      'fecha_mudanza' => $llamada && trim((string) ($llamada['mes_inmueble'] ?? '')) !== '' ? trim((string) $llamada['mes_inmueble']) : null,
      'mudanza_inmediata' => $urgencia[0],
      'mudanza_inmediata_origen' => $urgencia[1],
      'inventario_compatible_al_buscar' => null,
      'precio_minimo_disponible' => null,
      'alternativas_presentadas' => array_map('strval', array_keys($cotizados)),
      'extraidos_de_texto' => $extraidos,
    ] + ($tema !== 'Venta' ? ['finalidad_compra' => 'no_aplica'] : (($para = trim((string) (($t['proposito'] ?? '') ?: ($llamada['proposito'] ?? '')))) !== '' ? DemandaRequisitos::finalidad($para) : []));
  }

  /** Lo que escribe el formulario del panel cuando el cliente aún no tiene presupuesto (CommercialCallsService::NO_BUDGET_NOTE). */
  const NOTA_SIN_PRESUPUESTO = 'Presupuesto: aún no lo tiene definido, consultar.';

  /** Desde este día todas las llamadas de arriendo y venta traen la respuesta sobre el presupuesto; antes no se preguntaba siempre. */
  const PRESUPUESTO_PREGUNTADO_DESDE = '2026-12-03';

  /**
   * Si el cliente dijo que tiene presupuesto, por qué falta el valor y quién lo registró. Un valor válido es un Sí aunque antes
   * dijera No (lo definió después). La respuesta sale de tiene_presupuesto o, en lo anterior a ese campo, de la nota exacta que
   * escribe el formulario; nunca de otro texto. Desconocido es null, no «No».
   *  - presupuesto_faltante: no, si_sin_monto, valor_descartado, sin_registro_historico o sin_respuesta (null si hay valor).
   *  - presupuesto_llamada_tarea: igual, distinto, solo_llamada (la tarea lo perdió) o solo_tarea.
   *  - registro_presupuesto: quién escribió la respuesta en la llamada; conciliado si la tarea no dice otra cosa.
   */
  public static function presupuestoDeclarado(array $t, ?array $llamada, ?int $tope, ?string $fuenteTope, ?array $descartado, ?int $creada, array $rango): array
  {
    $leer = function (?array $fila) use ($rango): array {
      $n = self::numero($fila['presupuesto'] ?? null);
      if ($n !== null && $n >= $rango[0] && $n <= $rango[1]) return [true, $n, 'presupuesto'];
      if (($r = self::siNoTexto($fila['tiene_presupuesto'] ?? null)) !== null) return [$r, null, 'tiene_presupuesto'];
      return strpos((string) ($fila['_texto_descripcion'] ?? ''), self::NOTA_SIN_PRESUPUESTO) !== false ? [false, null, 'nota_del_formulario'] : [null, null, null];
    };
    $tarea = $leer($t);
    $origen = $leer($llamada);
    [$de, $uno] = $tope !== null ? [strtok((string) $fuenteTope, '.'), [true, $tope, 'presupuesto']]
      : ($tarea[0] !== null ? ['tickets', $tarea] : ($origen[0] !== null ? ['llamadas', $origen] : [null, [null, null, null]]));
    $cuando = $creada ?? ($llamada ? self::cuando($llamada['fecha'] ?? null, $llamada['cct_created'] ?? null)[0] : null);
    $antes = $cuando === null || self::fechaBogota($cuando) < self::PRESUPUESTO_PREGUNTADO_DESDE;
    $faltante = $tope !== null ? null : ($descartado !== null && ($descartado['fuente'] ?? '') !== 'tickets.precio' ? 'valor_descartado'
      : ($uno[0] === false ? 'no' : ($uno[0] === true ? 'si_sin_monto' : ($antes ? 'sin_registro_historico' : 'sin_respuesta'))));
    $cruce = $tarea[0] === null && $origen[0] === null ? null : ($tarea[0] === null ? 'solo_llamada' : ($origen[0] === null ? 'solo_tarea'
      : ([$tarea[0], $tarea[1]] === [$origen[0], $origen[1]] ? 'igual' : 'distinto')));
    $autor = trim((string) ($llamada['cct_author_id'] ?? ''));
    [$tsL] = $llamada ? self::cuando($llamada['fecha'] ?? null, $llamada['cct_created'] ?? null) : [null];
    return [
      'tiene_presupuesto' => $uno[0],
      'tiene_presupuesto_fuente' => $uno[0] !== null ? $de . '.' . $uno[2] : null,
      'presupuesto_faltante' => $faltante,
      'presupuesto_llamada_tarea' => $cruce,
      'registro_presupuesto' => $origen[0] !== null && ctype_digit($autor) && (int) $autor > 0 ? ['id_empleado' => (int) $autor, 'fecha' => $tsL !== null ? self::iso($tsL) : null,
        'fuente' => 'llamadas.' . $origen[2], 'conciliado' => in_array($cruce, ['igual', 'solo_llamada'], true)] : null,
    ];
  }

  /** Día en Bogotá de un instante. */
  private static function fechaBogota(int $ts): string
  {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(self::ZONA))->format('Y-m-d');
  }

  // Valores del campo barrio que dicen que el cliente no tiene preferencia (no son un barrio).
  const SIN_PREFERENCIA = ['cualquiera', 'cualquier barrio', 'cualquier sector', 'cualquier zona', 'indiferente', 'sin preferencia',
    'no importa', 'no tiene preferencia', 'todos', 'toda la ciudad', 'n/a', 'na', 'no aplica'];

  /**
   * Barrios que pidió el cliente (campo de la tarea o, si no, de la llamada) y su preferencia: expresada, sin_preferencia
   * (el campo dice cualquiera, indiferente…) o no_registrada. Si la tarea nace de un anuncio, barrio es el del inmueble
   * consultado: no es preferencia. barrios_pedidos (desde diciembre de 2026) sí lo es siempre: lo que el cliente pide o
   * acepta, separado por comas, sin el barrio del anuncio.
   */
  public static function barriosPedidos(array $t, ?array $llamada): array
  {
    $codigo = trim((string) ($t['id_inmueble'] ?? ''));
    $anuncio = ctype_digit($codigo) && (int) $codigo > 0;
    $coma = fn($v) => array_values(array_unique(array_filter(array_map('trim', explode(',', strip_tags((string) $v))), fn($b) => $b !== '')));
    $lista = $coma($t['barrios_pedidos'] ?? '') ?: $coma($llamada['barrios_pedidos'] ?? '');
    if (!$lista && $anuncio) return ['barrios' => [], 'preferencia' => 'no_registrada', 'origen' => 'anuncio'];
    if (!$lista) $lista = self::barrios($t['barrio'] ?? '');
    if (!$lista && $llamada) $lista = self::barrios($llamada['barrio'] ?? '');
    $sin = false;
    $out = [];
    foreach ($lista as $b) {
      if (in_array(self::clave($b), self::SIN_PREFERENCIA, true)) { $sin = true; continue; }
      $out[] = $b;
    }
    return ['barrios' => $out, 'preferencia' => $out ? 'expresada' : ($sin ? 'sin_preferencia' : 'no_registrada'), 'origen' => $anuncio ? 'anuncio' : 'independiente'];
  }

  /**
   * Demanda por barrio del universo: cada búsqueda (id_busqueda) suma una vez en cada barrio que pidió y una sola vez en
   * el consolidado, aunque pida varios. $tareas: [_ID => barriosPedidos(…)].
   */
  public static function demandaPorBarrio(array $tareas, array $busquedas): array
  {
    $por = [];
    foreach ($tareas as $id => $p) {
      $b = $busquedas[(int) $id]['origen'] ?? (int) $id;
      $por[$b] = $por[$b] ?? ['barrios' => [], 'pref' => [], 'origen' => []];
      foreach ($p['barrios'] as $nombre) {
        $k = OfertaCobertura::claveBarrio($nombre);
        $por[$b]['barrios'][$k] = $por[$b]['barrios'][$k] ?? $nombre;
      }
      $por[$b]['pref'][$p['preferencia']] = true;
      $por[$b]['origen'][$p['origen'] ?? 'independiente'] = true;
    }
    $out = ['busquedas' => count($por), 'con_barrio' => 0, 'sin_preferencia' => 0, 'desde_anuncio' => 0, 'sin_dato' => 0];
    $barrios = [];
    foreach ($por as $x) {
      if ($x['barrios']) {
        $out['con_barrio']++;
        foreach ($x['barrios'] as $k => $nombre) {
          $barrios[$k] = $barrios[$k] ?? ['barrio' => $nombre, 'clave' => $k, 'busquedas' => 0];
          $barrios[$k]['busquedas']++;
        }
      } elseif (isset($x['pref']['sin_preferencia'])) $out['sin_preferencia']++;
      elseif (isset($x['origen']['anuncio'])) $out['desde_anuncio']++;
      else $out['sin_dato']++;
    }
    usort($barrios, fn($a, $b) => [$b['busquedas'], $a['clave']] <=> [$a['busquedas'], $b['clave']]);
    return $out + ['barrios' => array_values($barrios),
      'nota' => 'Solo campos (barrio de la tarea o de la llamada), no textos. Una búsqueda con dos barrios suma una en cada barrio y una en con_barrio: '
        . 'los barrios no se suman entre sí. desde_anuncio: nació de un anuncio y no registró otra preferencia (el barrio del anuncio no cuenta).'];
  }

  /**
   * ¿Había oferta compatible cuando se pidió? Inmuebles publicados al crear la tarea en los barrios pedidos, del tipo
   * pedido y de la modalidad del tema (un mixto sirve a los dos). $indice: [clave_barrio => [inmueble de
   * OfertaCobertura::cargar]]. Sin barrio o sin tipo pedido: pendiente (nunca cero).
   */
  public static function ofertaCompatible(array $demanda, ?int $creada, string $tema, array $indice): array
  {
    $claves = $demanda['barrios_pedidos_claves'] ?? [];
    $tipo = $demanda['tipo_inmueble'] ?? null;
    $pendiente = fn(string $m) => ['estado' => 'pendiente', 'motivo' => $m, 'disponibles' => null, 'inciertos' => null, 'dentro_del_tope' => null, 'precio_minimo' => null];
    if ($creada === null) return $pendiente('La tarea no tiene fecha de creación.');
    if (!$claves) return $pendiente(($demanda['preferencia_barrio'] ?? '') === 'sin_preferencia' ? 'El cliente no expresó preferencia de barrio.' : 'Sin barrio pedido por el cliente.');
    if ($tipo === null) return $pendiente('Sin tipo de inmueble pedido por el cliente.');
    $modos = $tema === 'Venta' ? ['venta', 'mixta'] : ['arriendo', 'mixta'];
    $tope = $demanda['canon_tope'] ?? null;
    $disp = $inc = $dentro = 0;
    $precios = [];
    foreach ($claves as $k) {
      foreach ($indice[$k] ?? [] as $i) {
        if (!in_array($i['modalidad'], $modos, true) || self::clave((string) $i['tipo']) !== self::clave($tipo)) continue;
        $sit = OfertaCobertura::alCorte($i['intervalos'], $creada);
        if ($sit === 'incierto') { $inc++; continue; }
        if ($sit !== 'disponible') continue;
        $disp++;
        $precio = $tema === 'Venta' ? $i['precio_venta'] : $i['canon'];
        if ($precio !== null) $precios[] = $precio;
        if ($tope !== null && $precio !== null && $precio <= $tope) $dentro++;
      }
    }
    return ['estado' => 'calculado', 'motivo' => null, 'disponibles' => $disp, 'inciertos' => $inc, 'dentro_del_tope' => $tope !== null ? $dentro : null,
      'precio_minimo' => $precios ? min($precios) : null,
      'criterio' => ['fecha' => self::iso($creada), 'barrios' => array_values($claves), 'tipo' => $tipo, 'modalidades' => $modos, 'tope' => $tope,
        'nota' => 'Precio = el actual del inmueble (el de entonces no se guarda).']];
  }

  /** Canon que el cliente menciona en un texto, en pesos, con confianza; null si no hay uno razonable. */
  public static function extraerCanon(string $texto, ?array $rango = null): ?array
  {
    $rango = $rango ?? [self::CANON_MINIMO, self::CANON_MAXIMO];
    $t = self::clave(strip_tags(html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $clave = '(?:presupuesto|canon|arriendo de|hasta|maximo|tope|pagar?|valor de|precio de)';
    $monto = '(\d{1,3}(?:[.,\' ]\d{3})+|(?<!\d)\d{6,8}(?!\d))';
    $millones = '(\d+(?:[.,]\d+)?)\s*(?:millones|millon|mill\b|m\b)';
    $intentos = [
      ["/{$clave}[^0-9]{0,25}\\$?\\s*{$millones}/u", 'media', true],
      ["/{$clave}[^0-9]{0,25}\\$?\\s*{$monto}/u", 'media', false],
      ["/\\$\\s*{$monto}/u", 'baja', false],
      ["/{$millones}/u", 'baja', true],
    ];
    foreach ($intentos as [$re, $confianza, $enMillones]) {
      if (!preg_match($re, $t, $m)) continue;
      $v = $enMillones ? (int) round((float) str_replace(',', '.', $m[1]) * 1000000) : (int) preg_replace('/\D+/', '', $m[1]);
      if ($v >= $rango[0] && $v <= $rango[1]) return ['valor' => $v, 'confianza' => $confianza];
    }
    return null;
  }

  /** ¿El texto dice si el canon incluye administración? ['valor' => bool, 'confianza'] o null. */
  public static function extraerAdministracion(string $texto): ?array
  {
    $t = self::clave(strip_tags($texto));
    if (preg_match('/(mas|\+)\s*(la\s+)?admin|sin\s+(incluir\s+)?(la\s+)?admin|admin\w*\s+aparte|no\s+incluye\s+(la\s+)?admin/u', $t)) {
      return ['valor' => false, 'confianza' => 'media'];
    }
    if (preg_match('/admin\w*\s+incluid|incluid\w*\s+(la\s+)?admin|incluye\s+(la\s+)?admin/u', $t)) return ['valor' => true, 'confianza' => 'media'];
    return null;
  }

  /** Barrios del catálogo nombrados en el texto. Confianza media con «barrio/sector/zona» cerca; si no, baja. */
  public static function extraerBarrios(string $texto, array $catalogo): array
  {
    $t = self::clave(strip_tags($texto));
    if ($t === '' || !$catalogo) return [];
    $genericos = ['centro', 'norte', 'sur', 'jardin', 'jardines', 'country', 'bosque', 'libertad', 'esperanza', 'paraiso', 'porvenir', 'progreso'];
    // La clave de cada barrio se calcula una vez, y solo se buscan los que empiezan con una palabra del texto.
    static $claves = [], $de = null;
    if ($de !== $catalogo) {
      $de = $catalogo;
      $claves = [];
      foreach (array_values($catalogo) as $i => $nombre) if (mb_strlen($k = self::clave((string) $nombre)) >= 4) $claves[preg_match('/^[\p{L}\p{N}]+/u', $k, $m) ? $m[0] : ''][$i] = [$k, (string) $nombre];
    }
    $cerca = $claves[''] ?? [];
    foreach (array_unique(preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $palabra) $cerca += $claves[$palabra] ?? [];
    ksort($cerca);
    $out = [];
    foreach ($cerca as [$k, $nombre]) {
      if (strpos($t, $k) === false || !preg_match('/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '(?![\p{L}\p{N}])/u', $t, $m, PREG_OFFSET_CAPTURE)) continue;
      $antes = substr($t, max(0, $m[0][1] - 30), min(30, $m[0][1]));
      $conPista = (bool) preg_match('/(barrio|sector|zona|por el|en el|cerca)/', $antes);
      $out[$k] = ['valor' => (string) $nombre, 'confianza' => $conPista && !in_array($k, $genericos, true) ? 'media' : 'baja'];
    }
    return array_values($out);
  }

  private static function catalogoBarrios(mysqli $db): array
  {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $tabla = DB_PREFIX . 'jet_cct_barrios';
    if (!self::existe($db, $tabla) || !isset(self::columnas($db, $tabla)['barrio'])) return $cache;
    foreach (self::q($db, "SELECT DISTINCT TRIM(barrio) AS b FROM {$tabla} WHERE TRIM(COALESCE(barrio, '')) <> ''") as $r) $cache[] = (string) $r['b'];
    return $cache;
  }

  /** «Sí» o «No» de un campo del panel; null si está vacío o dice otra cosa. */
  /**
   * ¿La cotización le salió al cliente? Por canal: enviado (lo entregó la cola, con su hora), en_cola, fallido, no_enviado
   * (sin correo o celular válido, o canal bloqueado) o null si no hay registro. envio_confirmado: true si salió por alguno,
   * false si no salió por ninguno, null si no se puede saber. Enviado no prueba que el cliente la leyera.
   */
  public static function envioCotizacion(array $c): array
  {
    $envio = [];
    foreach (['correo', 'whatsapp'] as $canal) {
      $cola = $c['_cola'][$canal] ?? null;
      $panel = self::siNoTexto($c['envio_' . $canal] ?? null);
      $estado = null;
      $fecha = null;
      if ($cola !== null) {
        $s = self::clave((string) $cola['status']);
        $estado = $s === 'sent' ? 'enviado' : (in_array($s, ['failed', 'cancelled', 'canceled'], true) ? 'fallido' : 'en_cola');
        if ($estado === 'enviado' && ($ts = self::ts($cola['sent_at'] ?? null)) !== null) $fecha = self::iso($ts);
      } elseif ($panel !== null) {
        $estado = $panel ? 'en_cola' : 'no_enviado';
      }
      $envio[$canal] = ['estado' => $estado, 'fecha' => $fecha];
    }
    $estados = array_column($envio, 'estado');
    $confirmado = in_array('enviado', $estados, true) ? true : (!array_diff($estados, ['fallido', 'no_enviado']) ? false : null);
    return ['envio' => $envio, 'envio_confirmado' => $confirmado];
  }

  /** ¿Lo necesita ya? «No» siempre lo dijo el cliente; un «Si» solo cuenta desde URGENCIA_CONFIABLE_DESDE. @return array{0:?bool,1:?string} [valor, origen] */
  public static function mudanzaInmediata($valor, ?int $ts): array
  {
    $dicho = self::siNoTexto($valor);
    if ($dicho === false) return [false, 'declarada'];
    if ($dicho === null) return [null, self::clave((string) $valor) === 'por confirmar' ? 'por_confirmar' : null];
    return $ts !== null && $ts >= SkcColombiaBusinessCalendar::timestamp(self::URGENCIA_CONFIABLE_DESDE . ' 00:00:00') ? [true, 'declarada'] : [null, 'valor_por_defecto_del_formulario'];
  }

  private static function siNoTexto($v): ?bool
  {
    return ['si' => true, 'no' => false][self::clave((string) $v)] ?? null;
  }

  /** Barrios que el cliente pide o acepta con su identificador del catálogo; una búsqueda sigue siendo una. */
  public static function barriosAceptados(array $demanda, array $idsCatalogo): array
  {
    $out = [];
    foreach ($demanda['barrios_pedidos'] ?? [] as $b) {
      $k = OfertaCobertura::claveBarrio($b);
      $out[$k] = $out[$k] ?? ['barrio' => $b, 'clave' => $k, 'barrio_ids' => $idsCatalogo[$k] ?? [], 'principal' => $b === ($demanda['barrio_principal'] ?? null)];
    }
    return array_values($out);
  }

  /** Añade a la demanda la oferta compatible al solicitar (null si no se pidió incluir_oferta). */
  public static function conOferta(array $demanda, ?int $creada, string $tema, ?array $indice): array
  {
    $oc = $indice !== null ? self::ofertaCompatible($demanda, $creada, $tema, $indice) : null;
    $demanda['oferta_compatible_al_solicitar'] = $oc;
    if ($oc !== null && $oc['estado'] === 'calculado') {
      $demanda['inventario_compatible_al_buscar'] = $oc['dentro_del_tope'] ?? $oc['disponibles'];
      $demanda['precio_minimo_disponible'] = $oc['precio_minimo'];
    }
    return $demanda;
  }

  /** Inventario con sus intervalos de publicación, por clave de barrio (para la oferta compatible). */
  private static function indiceOferta(mysqli $db, int $ahora): array
  {
    $out = [];
    foreach (OfertaCobertura::cargar($db, $ahora, $ahora, false)['inmuebles'] as $i) $out[$i['clave_barrio']][] = $i;
    return $out;
  }

  /** Barrios pedidos de todas las tareas del universo (campo de la tarea o de su llamada): [_ID => barriosPedidos]. */
  private static function barriosDelUniverso(mysqli $db, array $filas): array
  {
    $ids = array_values(array_filter(array_map(fn($t) => (int) $t['_ID'], $filas)));
    if (!$ids) return [];
    $p = DB_PREFIX;
    $ll = "{$p}jet_cct_cct_llamadas";
    $conLlamada = self::existe($db, $ll) && isset(self::columnas($db, $ll)['barrio']);
    $pedT = isset(self::columnas($db, "{$p}jet_cct_tickets")['barrios_pedidos']) ? 't.barrios_pedidos' : 'NULL';
    $pedL = $conLlamada && isset(self::columnas($db, $ll)['barrios_pedidos']) ? 'l.barrios_pedidos' : 'NULL';
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (self::q($db, "SELECT t._ID, t.barrio, t.id_inmueble, {$pedT} AS barrios_pedidos, {$pedL} AS pedidos_llamada" . ($conLlamada ? ', l.barrio AS barrio_llamada' : ', NULL AS barrio_llamada') . "
        FROM {$p}jet_cct_tickets t" . ($conLlamada ? " LEFT JOIN {$ll} l ON TRIM(COALESCE(t.id_llamada, '')) <> '' AND l._ID = t.id_llamada" : '') . '
        WHERE t._ID IN (' . implode(',', $lote) . ')') as $r) {
        $out[(int) $r['_ID']] = self::barriosPedidos($r, ['barrio' => $r['barrio_llamada'], 'barrios_pedidos' => $r['pedidos_llamada']]);
      }
    }
    return $out;
  }

  /** Barrio, canon y administración de los inmuebles cotizados y consultados: [codigo => fila]. */
  private static function inmueblesCotizados(mysqli $db, array $por): array
  {
    $tabla = DB_PREFIX . 'jet_cct_inmuebles';
    if (!self::existe($db, $tabla)) return [];
    $cols = self::columnas($db, $tabla);
    if (!isset($cols['codigo'])) return [];
    $codigos = [];
    foreach ($por as $x) {
      foreach ($x['cotizaciones'] as $c) foreach (self::inmueblesCotizacion($c['inmuebles'] ?? '') as $k) if (ctype_digit($k)) $codigos[$k] = true;
      $k = trim((string) ($x['ticket']['id_inmueble'] ?? ''));
      if (ctype_digit($k) && (int) $k > 0) $codigos[$k] = true;
    }
    if (!$codigos) return [];
    $sel = fn(string $c) => isset($cols[$c]) ? "i.`{$c}`" : "NULL AS `{$c}`";
    $out = [];
    foreach (array_chunk(array_map('strval', array_keys($codigos)), 500) as $lote) {
      foreach (self::q($db, "SELECT TRIM(i.codigo) AS codigo, {$sel('barrio')}, {$sel('precio_arriendo')}, {$sel('precio_admin')}
        FROM {$tabla} i WHERE TRIM(i.codigo) IN ('" . implode("','", $lote) . "')") as $r) {
        $out[(string) $r['codigo']] = $r;
      }
    }
    return $out;
  }

  /**
   * Cobertura de la demanda en todo el universo y por mes de creación: en qué campo está el barrio y el canon, y cuánto
   * se puede extraer del texto. Sirve para confirmar dónde están los datos (sin devolver textos).
   */
  private static function calidadDemanda(mysqli $db, array $f): array
  {
    $p = DB_PREFIX;
    $donde = self::condicion($db, $f);
    $fecha = ReporteTickets::fechaSql('t.fecha');
    $llam = "{$p}jet_cct_cct_llamadas";
    $hayL = self::existe($db, $llam);
    $lc = $hayL ? self::columnas($db, $llam) : [];
    $lsel = fn(string $c, string $as) => $hayL && isset($lc[$c]) ? "l.`{$c}` AS {$as}" : "NULL AS {$as}";
    $join = $hayL ? "LEFT JOIN {$llam} l ON TRIM(COALESCE(t.id_llamada, '')) <> '' AND BINARY TRIM(t.id_llamada) = BINARY CAST(l._ID AS CHAR)" : '';
    $ld = $hayL ? "LEFT(COALESCE(l.descripcion, ''), 3000)" : "''";
    $lo = $hayL ? "LEFT(COALESCE(l.observacion, ''), 1000)" : "''";
    $filas = self::q($db, "SELECT t._ID, MONTH({$fecha}) AS mes, t.presupuesto, t.precio, t.barrio, t.id_inmueble,
        LEFT(COALESCE(t.descripcion, ''), 3000) AS d, LEFT(COALESCE(t.asunto, ''), 500) AS a,
        {$lsel('presupuesto', 'l_presupuesto')}, {$lsel('barrio', 'l_barrio')}, {$ld} AS ld, {$lo} AS lo,
        CASE WHEN " . ($hayL ? 'l._ID IS NOT NULL' : '0') . " THEN 1 ELSE 0 END AS con_llamada
      FROM {$p}jet_cct_tickets t {$join} WHERE {$donde}");
    $catalogo = self::catalogoBarrios($db);
    $c0 = ['tareas' => 0, 'con_llamada_ligada' => 0, 'barrio_en_campo' => 0, 'barrio_es_del_inmueble_consultado' => 0, 'barrio_pedido_en_campo' => 0,
      'barrio_pedido_en_texto' => 0, 'canon_en_tarea' => 0, 'canon_en_llamada' => 0, 'canon_en_texto' => 0, 'canon_sin_dato' => 0,
      'canon_descartado_por_rango' => 0, 'administracion_en_texto' => 0];
    $tot = $c0;
    $porMes = [];
    $vistas = [];
    foreach ($filas as $r) {
      if (isset($vistas[$r['_ID']])) continue;
      $vistas[$r['_ID']] = true;
      $m = (int) $r['mes'];
      $porMes[$m] = $porMes[$m] ?? $c0;
      $codigo = trim((string) $r['id_inmueble']);
      $conCodigo = ctype_digit($codigo) && (int) $codigo > 0;
      $barrio = self::barrios($r['barrio']) ?: self::barrios($r['l_barrio']);
      $texto = implode("\n", [$r['d'], $r['a'], $r['ld'], $r['lo']]);
      $tipoCanon = null;
      $descartado = false;
      foreach ([['tarea', $r['presupuesto']], ['tarea', $r['precio']], ['llamada', $r['l_presupuesto']]] as [$donde2, $raw]) {
        $n = self::numero($raw);
        if ($n === null) continue;
        if ($n >= self::CANON_MINIMO && $n <= self::CANON_MAXIMO) { $tipoCanon = $donde2; break; }
        $descartado = true;
      }
      $canonTexto = $tipoCanon === null && self::extraerCanon($texto) !== null;
      $barrioTexto = !$barrio && self::extraerBarrios($texto, $catalogo);
      $adm = self::extraerAdministracion($texto) !== null;
      foreach ([&$tot, &$porMes[$m]] as &$c) {
        $c['tareas']++;
        if ((int) $r['con_llamada'] === 1) $c['con_llamada_ligada']++;
        if ($barrio) { $c['barrio_en_campo']++; $c[$conCodigo ? 'barrio_es_del_inmueble_consultado' : 'barrio_pedido_en_campo']++; }
        elseif ($barrioTexto) $c['barrio_pedido_en_texto']++;
        if ($tipoCanon === 'tarea') $c['canon_en_tarea']++;
        elseif ($tipoCanon === 'llamada') $c['canon_en_llamada']++;
        elseif ($canonTexto) $c['canon_en_texto']++;
        else $c['canon_sin_dato']++;
        if ($tipoCanon === null && $descartado) $c['canon_descartado_por_rango']++;
        if ($adm) $c['administracion_en_texto']++;
      }
      unset($c);
    }
    ksort($porMes);
    $mes = [];
    foreach ($porMes as $m => $c) $mes[] = ['mes' => $m] + $c;
    return [
      'totales' => $tot,
      'por_mes' => $mes,
      'origen' => 'El panel comercial guarda el barrio y pregunta el presupuesto en Registrar llamada desde el 25/11/2026 (el módulo de llamadas '
        . 'existe desde el 09/11/2026). Antes, la demanda quedaba en el texto de la solicitud. Si la tarea nace de un inmueble con código, el barrio '
        . 'guardado es el de ese inmueble (consultado), no el que pide el cliente. canon_en_texto y barrio_pedido_en_texto se extraen en el servidor '
        . '(no se envían textos) y requieren revisión humana.',
      'rango_canon' => [self::CANON_MINIMO, self::CANON_MAXIMO],
    ];
  }

  // ======================================================================
  //  Utilidades
  // ======================================================================

  private static function meta(): array
  {
    return [
      'universo' => 'Tareas del tema elegido (Arriendo por defecto, o Venta) por fecha de creación; en Arriendo, mismos vínculos tarea -> estudio -> contrato que reportes/tickets/conversion. Arriendo y Venta nunca se mezclan.',
      'historial' => 'Cada tarea sale una vez, con su historial completo (también lo ocurrido después del período, aunque cambie el mes) y su responsable vigente. corte.meses_cerrados_hasta marca el fin de los meses cerrados.',
      'venta' => 'Con tema=Venta: grupo vendida = estado Vendido; conciliacion compara el estado Vendido con la venta registrada (inmuebles vendidos); hitos de venta: primera_propuesta, primer_seguimiento, pausa_acordada, primera_reactivacion, desistimiento, venta_confirmada; oferta y financiacion salen sin_fuente. compradores=1 quita captaciones, recaptaciones y duplicados. demanda.canon_tope es el presupuesto de compra y canon_cotizado no aplica.',
      'una_fila_por_tarea' => 'Varios estudios, inmuebles o cotizaciones no repiten la tarea. Una tarea trasladada y su reemplazo comparten id_busqueda.',
      'cotizaciones' => 'El informe reportes/cotizaciones cuenta por fecha de emisión: no es el mismo universo que este (fecha de creación de la tarea).',
      'unicos' => 'No sume búsquedas o tickets únicos de varios meses: pida el rango completo.',
      'desistimientos' => 'Los tipos de inmueble de los desistimientos son otro universo que la falta de oferta (causa de cierre).',
      'no_registrado' => [
        'demanda.estratos_aceptados, habitaciones, banos, parqueaderos, area_m2_*, amoblado, caracteristicas_especiales, plazo_compra, forma_pago, confirmacion y el tipo pedido cuando la tarea nace de un anuncio: solo si alguien llenó la ficha del cliente (desde el 22 de diciembre de 2026, en prueba)',
        'demanda.inventario_compatible_al_buscar y precio_minimo_disponible sin incluir_oferta=1 (con él se calculan con la cobertura histórica)',
        'fecha de cancelación y de reprogramación de una cita', 'evidencia de la visita (solo se sabe si la cita tiene observación)',
        'ticket de destino de un traslado (se deduce: siguiente tarea del mismo contacto)',
        'hora en que se marcó realizada una visita (se usa la hora programada de la cita: hora inferida)',
        'financiación de una venta (hito sin_fuente)', 'ofertas de compra anteriores al 22 de diciembre de 2026', 'si una pausa fue acordada con el cliente (solo se sabe que se marcó Postergado)',
      ],
      'definiciones' => [
        'respuesta_efectiva' => 'El cliente respondió: mensaje suyo por el enlace de la tarea (historial con id_empleado = cliente) o llamada del registro con resultado contestada. Una visita NO es respuesta.',
        'contacto_efectivo' => 'Respuesta efectiva o visita realizada (hitos.primer_contacto_efectivo, ultimo_contacto_efectivo).',
        'intento_humano' => 'Primer mensaje de un funcionario al cliente (no plantilla ni sistema), llamada saliente, cotización enviada o cita agendada.',
        'cotizacion_enviada' => 'Registro en cotizaciones de inmuebles ligado a la tarea, con su fecha. evidencia directa si tiene documento (PDF o enlace); indirecta si solo hay registro. detalle.envio dice si salió al cliente por correo o WhatsApp.',
        'visita_realizada' => 'Cita del calendario ligada a la tarea y marcada realizada. Hora = la programada (inferida). evidencia directa si la cita tiene observación; si no, solo_estado. Cancelada o incumplida no es visita.',
        'solicitud' => 'La llamada de origen: id_llamada de la tarea o la última llamada ligada hasta ' . self::VENTANA_SOLICITUD_DIAS . ' días antes de crearla. Una llamada más vieja es de una búsqueda anterior o una fecha migrada (relacion = anterior). Sin llamada de origen, la solicitud es la creación de la tarea (inferida) y el tramo de asignación no se mide.',
        'tipo_hora' => 'real = fecha propia del registro; inferida = fecha de respaldo (cct_created) o programada; desconocida = sin fecha.',
        'precision' => 'hora, o dia si el registro solo guardó la fecha (00:00:00).',
        'estado_hito' => 'con_fecha; sin_fecha = el hecho existe pero sin fecha (no cuenta como pendiente ni como cero); sin_evento.',
        'causa' => 'declarada = motivo_cierre elegido en el panel o campo del estudio (faltante, razon_desistido); inferida = palabras del último mensaje o aplazamiento, requiere revisión; desconocida = sin respaldo.',
        'intervencion_sin_respuesta' => IntervencionesRecuperacion::meta()['definicion'] . ' ' . IntervencionesRecuperacion::meta()['verificacion'] . ' Para un resultado, busque después la entrega (Arriendo) o la venta_confirmada (Venta) en la misma id_busqueda.',
      ],
      'cambios_1_34_0' => 'Nuevos: id_necesidad, operacion y calificacion en cada fila; demanda.atributos, flexibilidad_presupuesto, tope_flexible_cop, finalidad_compra, sector_economico, area_clase y canon_incluye_administracion_estado. Con ficha_al, cada tarea sale en la operación que buscaba ese día. '
        . 'Un dato marcado por confirmar en la ficha ya no toma lo que decía la tarea. Nada de lo anterior cambia de nombre.',
      'cambios_1_21_0' => 'Nuevo oferta_al_solicitar en cada fila: inmuebles compatibles al crear la tarea, con lo que pidió el cliente entonces (llamada, primera respuesta de la ficha o tarea) y los precios de ese día; verificada = false y compatibles = null si falta un dato. '
        . 'La cronología trae las gestiones registradas en el panel (detalle.gestion): llamadas como llamada_saliente; WhatsApp, correo y presencial como intento_humano con su canal; si el cliente respondió, también respuesta_efectiva. Hora = la del registro. '
        . 'Las citas traen detalle.inmuebles e inmuebles_fuente (reporte_de_la_visita o agendados). En Venta, evento oferta_compra e hito oferta. '
        . 'hitos.primera_cotizacion y conteos.cotizaciones ya no cuentan la cotización que se sabe que no salió (van en conteos.cotizaciones_no_enviadas).',
      'cambios_1_52_0' => 'demanda.tiene_presupuesto (Sí, No o desconocido), por qué falta el valor, quién lo registró y si busca lo mismo del anuncio (busca_como_anuncio). Sin respuesta es desconocido, nunca No.',
      'cambios_1_9_0' => 'hitos.primera_respuesta_efectiva ya no cuenta visitas (antes sí: usar hitos.primer_contacto_efectivo para el valor anterior); '
        . 'hitos.solicitud ya no toma llamadas de búsquedas anteriores; demanda.barrios ya no trae el barrio del inmueble consultado.',
      'privacidad' => 'Sin teléfonos, correos, documentos, nombres del cliente ni textos de respuestas o notas. contacto.ref es un seudónimo estable.',
      'acceso' => 'Token de servidor (rol gerencia, equipo o consultor) o sesión: una sesión que no es de administrador solo ve sus tareas.',
      'cambios_1_18_0' => 'mudanza_inmediata deja de ser true cuando el Si venía puesto por el formulario (llamadas anteriores a ' . self::URGENCIA_CONFIABLE_DESDE . '): sale null con '
        . 'mudanza_inmediata_origen = valor_por_defecto_del_formulario. En Venta, precio_compra_minimo y precio_compra_maximo (pesos totales) reemplazan a canon_minimo y canon_tope, que se conservan por compatibilidad. '
        . 'cotizacion_enviada trae detalle.envio por canal y detalle.envio_confirmado: el evento es la cotización creada; que salió al cliente lo dice envio_confirmado (null si no hay registro).',
      'cambios_1_14_0' => 'barrios_pedidos, canon_minimo y canon_incluye_administracion salen de los campos nuevos del panel (barrios_pedidos, presupuesto_minimo, incluye_administracion); '
        . 'una tarea que nace de un anuncio también trae los otros barrios que acepta el cliente. Nuevos: barrio_principal, barrios_aceptados (con identificadores; una búsqueda con varios sigue siendo una), '
        . 'canon_minimo, moneda, estratos_aceptados y anuncios_relacionados.',
      'cambios_1_11_0' => 'demanda solo con requisitos del cliente: tipo_inmueble sale null si la tarea nace de un anuncio (el del anuncio va en tipo_inmueble_consultado); '
        . 'canon_tope ya no toma tickets.precio (precio de un anuncio o captación: queda en canon_tope_descartado); barrios_pedidos quita valores como «cualquiera» (preferencia_barrio = sin_preferencia); '
        . 'un barrio extraído del texto que es el del anuncio no es barrio_pedido. Nuevos: origen_busqueda, preferencia_barrio, barrios_pedidos_claves, tipo_inmueble_consultado, '
        . 'oferta_compatible_al_solicitar (incluir_oferta=1), resumen.demanda_por_barrio.',
      'demanda' => 'Solo requisitos del cliente. origen_busqueda: anuncio (la tarea tiene id_inmueble: su barrio y tipo son del anuncio, no preferencias) o independiente. '
        . 'preferencia_barrio: expresada, sin_preferencia o no_registrada. barrios_pedidos_claves cruza con reportes/oferta/cobertura (por_barrio.clave) y barrios/listar?detalle=1. '
        . 'extraidos_de_texto son indicios hasta que alguien los valide. oferta_compatible_al_solicitar: publicados al crear la tarea en los barrios y el tipo pedidos, '
        . 'de la modalidad del tema; pendiente (nunca cero) si falta barrio o tipo.',
      'cambios_1_10_0' => 'Nuevos: tema=Venta y compradores=1; evento intervencion_sin_respuesta (y venta_confirmada); hitos.primera_intervencion; conteos.intervenciones; controles.venta_por_estado y venta_registrada; grupo vendida (0 en Arriendo); corte.meses_cerrados_hasta. Nada de lo anterior cambia de significado.',
    ];
  }

  private static function tiposEvento(): array
  {
    return [
      'llamada_recibida' => 'Llamada registrada que originó la tarea', 'solicitud_digital' => 'Solicitud por un medio digital (WhatsApp, portal, web…)',
      'tarea_creada' => 'Creación de la tarea', 'asignacion' => 'Asignación inicial o reasignación del responsable',
      'intento_humano' => 'Respuesta escrita por un funcionario al cliente', 'llamada_saliente' => 'Llamada del registro de llamadas (contestada o no)',
      'respuesta_efectiva' => 'El cliente respondió (por el enlace de la tarea o contestó la llamada)',
      'respuesta_automatica' => 'Mensaje del sistema o plantilla al crear: no cuenta como intento',
      'cambio_estado' => 'Cambio del estado comercial', 'reactivacion' => 'La tarea volvió de Postergado',
      'cotizacion_enviada' => 'Cotización con sus inmuebles', 'cita_creada' => 'Cita registrada (detalle.programada_para)',
      'cita_reprogramada' => 'Cita trasladada (sin fecha)', 'cita_cancelada' => 'Cita cancelada (sin fecha): no es visita',
      'cita_incumplida' => 'Cita sin cerrar después de su fin: no es visita', 'visita_realizada' => 'Cita marcada realizada',
      'estudio' => 'Estudio a la aseguradora', 'decision_estudio' => 'Respuesta de la aseguradora',
      'contrato' => 'Contrato de arrendamiento ligado al estudio', 'entrega' => 'Entrega efectiva del contrato',
      'cierre_registrado' => 'Hoja de cierre', 'seguimiento_supervisor' => 'Seguimiento del coordinador',
      'intervencion_sin_respuesta' => 'Intervención efectiva de recuperación del supervisor o de una IA autorizada, verificada contra su evidencia (hora real, precisión minuto o segundo)',
      'oferta_compra' => 'Oferta de compra o respuesta del propietario (Venta): detalle.paso = presentada, contraoferta, mejorada, aceptada, rechazada o retirada',
      'venta_confirmada' => 'Venta registrada en inmuebles vendidos (Venta): fecha = cuándo se registró; detalle.fecha_venta = la fecha de la venta',
    ];
  }

  private static function corte(array $f, int $ahora): array
  {
    if ($f['hasta']) $fin = strtotime($f['hasta'] . ' 23:59:59');
    else {
      $m = $f['month_to'] ?? $f['month'] ?? 12;
      $fin = strtotime(sprintf('%04d-%02d-01 00:00:00', $f['year'], $m) . ' +1 month') - 1;
    }
    return [
      'fecha_corte' => self::iso(min($fin, $ahora)),
      'periodo_abierto' => $fin > $ahora,
      // Inicio del mes en curso: los eventos traen el historial completo de cada tarea (también después del período);
      // para medir resultados de meses cerrados, use solo los anteriores a esta fecha.
      'meses_cerrados_hasta' => self::iso(IntervencionesRecuperacion::corteMesesCerrados($ahora)),
      'actualizacion' => self::iso($ahora),
      'nota' => 'Lee la base en línea en cada consulta: los estados pueden cambiar al actualizarse las tareas.',
    ];
  }

  private static function enlaceHistorial(int $id): ?string
  {
    if (!defined('REPORTES_URL_TAREA_COMERCIAL') || strpos((string) REPORTES_URL_TAREA_COMERCIAL, '{id}') === false) return null;
    return str_replace('{id}', (string) $id, (string) REPORTES_URL_TAREA_COMERCIAL);
  }

  private static function persona(?string $id, array $funcionarios, string $nombre = ''): ?array
  {
    if ($id === null || $id === '' || $id === '0') return null;
    return ['id_empleado' => $id, 'nombre' => $funcionarios[$id] ?? ($nombre !== '' ? $nombre : null)];
  }

  private static function actor(array $a, array $funcionarios): array
  {
    if (($a['tipo'] ?? null) === 'funcionario') $a['nombre'] = isset($a['id_empleado']) ? ($funcionarios[$a['id_empleado']] ?? null) : null;
    return $a;
  }

  private static function barrios($raw): array
  {
    $raw = trim(strip_tags((string) $raw));
    if ($raw === '') return [];
    $out = [];
    foreach (preg_split('/\s*(?:,|;|\/|\by\b|\bo\b)\s*/u', $raw) as $b) if (($b = trim($b)) !== '') $out[$b] = true;
    return array_map('strval', array_keys($out));
  }

  /** Número de un texto de dinero ("$1.500.000", "1500000"). null si no hay. */
  public static function numero($raw): ?int
  {
    $d = preg_replace('/\D+/', '', (string) $raw);
    return $d !== '' && (int) $d > 0 ? (int) $d : null;
  }

  /** Texto en minúsculas, sin tildes ni espacios de más. */
  public static function clave(string $s): string
  {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return preg_replace('/\s+/', ' ', $s);
  }

  /** Unix (segundos) de una fecha CCT: unix, milisegundos o datetime (hora de Bogotá). */
  public static function ts($v): ?int
  {
    if ($v === null || $v === '' || $v === '0' || $v === 0) return null;
    return SkcColombiaBusinessCalendar::timestamp($v);
  }

  public static function iso(int $ts): string
  {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(self::ZONA))->format('c');
  }

  private static function fechaParam($v): ?string
  {
    $v = trim((string) $v);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
  }

  private static function lista($v): array
  {
    if (is_array($v)) $v = implode(',', $v);
    return array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn($x) => $x !== ''));
  }

  private static function siNo($v): bool
  {
    return in_array(strtolower(trim((string) $v)), ['1', 'true', 'si', 'sí'], true);
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando el detalle de demanda', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    static $cache = [];
    if (!isset($cache[$tabla])) {
      $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
      $cache[$tabla] = $r && $r->num_rows > 0;
    }
    return $cache[$tabla];
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    static $cache = [];
    if (!isset($cache[$tabla])) {
      $cache[$tabla] = [];
      $r = $db->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $tabla) . '`');
      if ($r) while ($c = $r->fetch_assoc()) $cache[$tabla][$c['Field']] = true;
    }
    return $cache[$tabla];
  }
}
