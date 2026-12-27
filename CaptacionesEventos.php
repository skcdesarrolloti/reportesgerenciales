<?php
// CaptacionesEventos.php - Historia de cada inmueble en eventos: captada, publicada, reactivada, retirada, colocada y
// anulada, con la misma ref seudónima de reportes/oferta/cobertura. Solo lectura.
//
//   GET reportes/captaciones/eventos
//
// Por qué hace falta: en ejecucion/mensual (tipo Captaciones) y en reportes/captaciones una «captación» es una ficha de
// inmueble con tipo_captacion = Nueva contada en su fecha_publicacion, que el panel sobrescribe al republicar. Aquí la
// captación (fecha_captacion) y cada publicación son eventos distintos, con su fecha y su identificador.
//
// Fuentes: ficha del inmueble (fecha_captacion, fecha_publicacion), recaptaciones, historial del inmueble (Captacion,
// Publicado, Publicado nuevamente, Despublicado, Cambio de estado, Vendido, Código adelantado eliminado),
// despublicaciones, contratos entregados e inmuebles vendidos. El origen sale de la tarea de captación y de su
// precaptación. Lo que el panel no guarda (campaña, solicitud y gestor de Mercadeo, valores de la ficha al evento) sale
// null: nunca se deduce.

require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/VinculoTareaInmueble.php';

class CaptacionesEventos
{
  const VERSION = 1;
  const LIMITE = 500;
  const TIPOS = ['captada', 'publicada', 'reactivada', 'retirada', 'colocada', 'anulada'];
  // El mismo hecho anotado en dos tablas a menos de esto es uno solo.
  const MISMO_HECHO = 86400;
  const MISMO_RETIRO = 172800;
  const ORDEN = ['captada' => 0, 'publicada' => 1, 'reactivada' => 1, 'colocada' => 2, 'retirada' => 3, 'anulada' => 4];

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/captaciones/eventos */
  public static function eventos()
  {
    $alcance = DemandaArriendo::alcance();
    $db = db();
    $f = self::filtros($alcance);
    $inmuebles = self::cargar($db);
    $ids = OfertaCobertura::idsCatalogo($db);
    $todos = [];
    foreach ($inmuebles as $i) {
      if ($f['ids'] && !in_array((string) ($i['responsable'] ?? 'sin_asignar'), $f['ids'], true)) continue;
      if ($f['modos'] && !in_array($i['modalidad'], $f['modos'], true)) continue;
      foreach (self::deInmueble($i) as $e) $todos[] = $e + ['_inmueble' => $i];
    }
    if ((string) param('ejemplos', '0') === '1') {
      json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()), 'ejemplos' => self::ejemplos($todos, $ids, CaptacionCalidad::paraEventos($db, $todos)), 'meta' => self::meta()]);
    }
    $sel = array_values(array_filter($todos, fn($e) => self::pasa($e, $f)));
    usort($sel, fn($a, $b) => [$a['ts'] ?? 0, $a['id_evento']] <=> [$b['ts'] ?? 0, $b['id_evento']]);
    $pag = self::pagina($sel, $f['cursor'], $f['limit']);
    $calidad = CaptacionCalidad::paraEventos($db, $pag['filas']);
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['desde' => $f['desde'] !== null ? DemandaArriendo::iso($f['desde']) : null, 'hasta' => $f['hasta'] !== null ? DemandaArriendo::iso($f['hasta']) : null,
        'actualizado_desde' => $f['actualizado'] !== null ? DemandaArriendo::iso($f['actualizado']) : null, 'tipo' => $f['tipos'] ?: null, 'ref' => $f['refs'] ?: null,
        'tipo_negocio' => $f['modos'] ?: null, 'rol' => $alcance['rol']],
      'control' => self::control($sel),
      'paginacion' => $pag['paginacion'],
      'eventos' => array_map(fn($e) => self::salida($e, $ids, $calidad[$e['id_evento']] ?? null), $pag['filas']),
      'meta' => self::meta(),
    ]);
  }

  /** Unix de una fecha del panel. Medianoche UTC es un registro que solo guardó el día: se lleva a ese día en Bogotá. */
  public static function fecha($v): ?int
  {
    $t = DemandaArriendo::ts($v);
    return $t !== null && $t % 86400 === 0 ? $t + 5 * 3600 : $t;
  }

  // ======================================================================
  //  Reglas (sin base de datos; tests/CaptacionesEventosTest.php)
  // ======================================================================

  /**
   * Eventos de un inmueble, en orden, con su ciclo. $i['hechos']: [['tipo' => captada|publicacion|retirada|colocada|anulada,
   * 'id', 'ts', 'fuente', 'modificado', + datos]]. Una publicación es «publicada» si es la primera del ciclo o renueva un
   * anuncio que seguía publicado, y «reactivada» si vuelve después de un retiro.
   */
  public static function deInmueble(array $i): array
  {
    $h = self::sinRepetir($i['hechos']);
    $orden = ['captada' => 0, 'publicacion' => 1, 'colocada' => 2, 'retirada' => 3, 'anulada' => 4];
    usort($h, fn($a, $b) => [$a['ts'] === null ? 1 : 0, $a['ts'], $orden[$a['tipo']], $a['id']] <=> [$b['ts'] === null ? 1 : 0, $b['ts'], $orden[$b['tipo']], $b['id']]);
    $ciclo = 1;
    $capt = null;       // captación vigente
    $pub = null;        // última publicación
    $abierta = false;   // hay un anuncio publicado
    $publicadaEnCiclo = false;
    $cerrada = false;   // hubo retiro o colocación desde la última publicación
    $out = [];
    foreach ($h as $x) {
      $condicion = null;
      $tipo = $x['tipo'];
      if ($tipo === 'captada') {
        if ($capt !== null || $publicadaEnCiclo) { $ciclo++; $publicadaEnCiclo = false; }
        $condicion = !empty($x['recaptacion']) ? 'recaptado' : 'nuevo';
        $capt = $x['id'];
        $cerrada = $abierta ? $cerrada : false;
      } elseif ($tipo === 'publicacion') {
        if ($cerrada || (!$abierta && $pub !== null)) {
          $tipo = 'reactivada';
          $condicion = 'reactivado';
          if ($publicadaEnCiclo) $ciclo++;
        } else {
          $tipo = 'publicada';
          $condicion = $abierta || !empty($x['de_nuevo']) ? 'republicado' : ($capt !== null && self::esRecaptada($h, $capt) ? 'reactivado' : 'nuevo');
        }
        $pub = $x['id'];
        $abierta = true;
        $cerrada = false;
        $publicadaEnCiclo = true;
      } elseif ($tipo === 'retirada' || $tipo === 'colocada') {
        if ($tipo === 'retirada') { $abierta = false; $cerrada = true; }
      }
      $e = ['id_evento' => $x['id'], 'tipo' => $tipo, 'condicion' => $condicion, 'ts' => $x['ts'], 'ref' => $i['ref'], 'id_ciclo' => $i['ref'] . '-' . $ciclo,
        'id_captacion' => $capt, 'id_publicacion' => $tipo === 'captada' || $tipo === 'anulada' ? null : $pub, 'fuente' => $x['fuente'],
        'motivo' => $x['motivo'] ?? null, 'canon' => $x['canon'] ?? null, 'precio_venta' => $x['precio_venta'] ?? null, 'operacion' => $x['operacion'] ?? null,
        'ticket' => $x['ticket'] ?? null, 'actualizado' => max($x['modificado'] ?? 0, $x['ts'] ?? 0) ?: null];
      // La versión cambia si cambia cualquier dato del hecho o su lugar en la historia (correcciones retroactivas).
      $e['version'] = substr(hash('sha256', json_encode(array_diff_key($e, ['actualizado' => 1]))), 0, 12);
      $out[] = $e;
    }
    return $out;
  }

  private static function esRecaptada(array $hechos, string $id): bool
  {
    foreach ($hechos as $x) if ($x['id'] === $id) return !empty($x['recaptacion']);
    return false;
  }

  /** Un mismo hecho anotado en dos fuentes cuenta una vez: gana la primera de la lista (la más directa). */
  public static function sinRepetir(array $hechos): array
  {
    $out = [];
    foreach ($hechos as $x) {
      $margen = $x['tipo'] === 'retirada' ? self::MISMO_RETIRO : ($x['tipo'] === 'colocada' ? 0 : self::MISMO_HECHO);
      foreach ($out as $k => $y) {
        if ($y['tipo'] !== $x['tipo'] || $x['ts'] === null || $y['ts'] === null || $margen === 0 || abs($x['ts'] - $y['ts']) > $margen) continue;
        if ($y['fuente'] === $x['fuente'] && $x['tipo'] !== 'captada') continue; // dos filas de la misma tabla son dos hechos
        foreach (['motivo', 'ticket', 'de_nuevo', 'recaptacion'] as $c) if (empty($out[$k][$c]) && !empty($x[$c])) $out[$k][$c] = $x[$c];
        $out[$k]['modificado'] = max($y['modificado'] ?? 0, $x['modificado'] ?? 0) ?: null;
        continue 2;
      }
      $out[] = $x;
    }
    return $out;
  }

  /** Tarea de captación del evento: la suya o, si no, la última creada antes de la captación. */
  public static function origen(array $i, array $e): array
  {
    $t = null;
    foreach ($i['tareas'] as $x) if ((string) $x['id'] === (string) $e['ticket']) $t = $x;
    if ($t === null) {
      foreach ($i['tareas'] as $x) {
        if ($x['creada'] !== null && $e['ts'] !== null && $x['creada'] > $e['ts'] + self::MISMO_HECHO) continue;
        if ($t === null || ($x['creada'] ?? 0) > ($t['creada'] ?? 0)) $t = $x;
      }
    }
    return [
      'id_ticket_captacion' => $t ? (int) $t['id'] : null,
      'evidencia_ticket' => $t ? $t['fuente'] : null,
      'id_precaptacion' => $t && $t['precaptaciones'] ? (int) min($t['precaptaciones']) : null,
      'canal' => $t && $t['canal'] ? $t['canal'] : ($i['procedencia'] ?? null),
      'canal_fuente' => $t && $t['canal'] ? 'tarea_de_captacion' : (($i['procedencia'] ?? null) !== null ? 'procedencia_de_la_ficha' : null),
      'fecha_asignacion' => $t && $t['creada'] !== null ? DemandaArriendo::iso($t['creada']) : null,
      'solicitud_mercadeo' => null, 'id_campana' => null, 'gestor_mercadeo' => null,
      'atribucion' => 'pendiente',
    ];
  }

  /** Totales para comprobar una sincronización: mismo filtro y misma huella = nada cambió. */
  public static function control(array $eventos): array
  {
    $tipos = array_fill_keys(self::TIPOS, 0);
    $meses = [];
    $refs = $cap = $pub = $semanas = [];
    $huella = [];
    $sinFecha = 0;
    foreach ($eventos as $e) {
      $tipos[$e['tipo']]++;
      $refs[$e['ref']] = true;
      $huella[] = $e['id_evento'] . ':' . $e['version'];
      if ($e['tipo'] === 'captada') $cap[$e['ref']] = true;
      if ($e['tipo'] === 'publicada' || $e['tipo'] === 'reactivada') $pub[$e['ref']] = true;
      if ($e['ts'] === null) { $sinFecha++; continue; }
      $d = (new DateTimeImmutable('@' . $e['ts']))->setTimezone(new DateTimeZone(OfertaCobertura::ZONA));
      foreach ([[&$meses, $d->format('Y-m')], [&$semanas, $d->modify('monday this week')->format('Y-m-d')]] as [&$g, $k]) {
        $g[$k] = $g[$k] ?? array_fill_keys(self::TIPOS, 0);
        $g[$k][$e['tipo']]++;
      }
      unset($g);
    }
    sort($huella);
    ksort($meses);
    ksort($semanas);
    return ['eventos' => count($eventos), 'inmuebles' => count($refs), 'por_tipo' => $tipos, 'captadas_sin_publicacion_en_el_filtro' => count(array_diff_key($cap, $pub)),
      'sin_fecha' => $sinFecha, 'por_mes' => $meses ?: new stdClass(), 'por_semana' => $semanas ?: new stdClass(), 'huella' => substr(hash('sha256', implode('|', $huella)), 0, 16)];
  }

  /** Página por cursor «ts:id_evento» (estable aunque lleguen eventos nuevos al final). */
  public static function pagina(array $eventos, string $cursor, int $limit): array
  {
    $resto = $eventos;
    if (preg_match('/^(\d+)~(.+)$/', $cursor, $m)) {
      $resto = array_values(array_filter($eventos, fn($e) => [$e['ts'] ?? 0, $e['id_evento']] > [(int) $m[1], $m[2]]));
    }
    $filas = array_slice($resto, 0, $limit);
    $u = $filas ? end($filas) : null;
    return ['filas' => $filas, 'paginacion' => ['total' => count($eventos), 'limit' => $limit, 'cursor' => $cursor !== '' ? $cursor : null,
      'siguiente_cursor' => $u && count($resto) > $limit ? ($u['ts'] ?? 0) . '~' . $u['id_evento'] : null]];
  }

  public static function pasa(array $e, array $f): bool
  {
    if ($f['tipos'] && !in_array($e['tipo'], $f['tipos'], true)) return false;
    if ($f['refs'] && !in_array($e['ref'], $f['refs'], true)) return false;
    if ($f['desde'] !== null && ($e['ts'] === null || $e['ts'] < $f['desde'])) return false;
    if ($f['hasta'] !== null && ($e['ts'] === null || $e['ts'] > $f['hasta'])) return false;
    return $f['actualizado'] === null || ($e['actualizado'] ?? 0) >= $f['actualizado'];
  }

  /** $calidad: CaptacionCalidad::paraEventos, solo en captada. */
  public static function salida(array $e, array $idsCatalogo, ?array $calidad = null): array
  {
    $i = $e['_inmueble'];
    $iso = fn(?int $t) => $t !== null ? DemandaArriendo::iso($t) : null;
    $ahora = $i['actual'];
    return [
      'id_evento' => $e['id_evento'], 'version' => $e['version'], 'tipo' => $e['tipo'], 'condicion' => $e['condicion'],
      'fecha' => $iso($e['ts']), 'precision' => $e['ts'] === null ? null : (DemandaArriendo::soloFecha($e['ts']) ? 'dia' : 'segundo'), 'updated_at' => $iso($e['actualizado']),
      'ref' => $e['ref'], 'id_ciclo' => $e['id_ciclo'], 'id_captacion' => $e['id_captacion'], 'id_publicacion' => $e['id_publicacion'],
      'fuente' => $e['fuente'], 'motivo' => $e['motivo'], 'operacion' => $e['operacion'],
      'responsable' => $i['responsable'] !== null ? ['id_empleado' => $i['responsable']] : null,
      'origen' => self::origen($i, $e),
      'al_evento' => ['canon' => $e['canon'], 'precio_venta' => $e['precio_venta'], 'moneda' => 'COP',
        'publicado' => $e['ts'] !== null ? ['disponible' => true, 'no' => false, 'incierto' => null][OfertaCobertura::alCorte($i['intervalos'], $e['ts'])] : null,
        'ocupado' => $e['ts'] !== null ? OfertaCobertura::contratoAlCorte($i['contratos'], $e['ts']) !== null : null,
        'ficha_modificada_despues' => $e['ts'] !== null && $ahora['modificada'] !== null ? $ahora['modificada'] > $e['ts'] + self::MISMO_HECHO : null,
        'calidad_inicial' => $calidad],
      'actual' => ['modalidad' => $i['modalidad'], 'barrio' => $ahora['barrio'], 'clave_barrio' => $ahora['clave'], 'barrio_ids' => $idsCatalogo[$ahora['clave']] ?? [],
        'tipo' => $ahora['tipo'], 'estrato' => $ahora['estrato'], 'canon' => $ahora['canon'], 'precio_venta' => $ahora['precio_venta'], 'administracion' => $ahora['administracion'],
        'moneda' => 'COP', 'estado' => $ahora['estado'], 'publicado' => $ahora['publico'], 'ocupado' => $ahora['ocupado'], 'ficha_actualizada' => $iso($ahora['modificada'])],
    ];
  }

  /** Un caso completo, una reactivación y una anulación, con todos sus eventos (los más recientes). */
  public static function ejemplos(array $todos, array $ids, array $calidad = []): array
  {
    $por = [];
    foreach ($todos as $e) $por[$e['ref']][] = $e;
    uasort($por, fn($a, $b) => max(array_map(fn($e) => $e['ts'] ?? 0, $b)) <=> max(array_map(fn($e) => $e['ts'] ?? 0, $a)));
    $casos = ['caso_completo' => null, 'reactivacion' => null, 'anulacion' => null];
    foreach ($por as $l) {
      $t = array_column($l, 'tipo');
      if (!$casos['caso_completo'] && $t[0] === 'captada' && in_array('publicada', $t, true) && in_array('colocada', $t, true) && self::origen($l[0]['_inmueble'], $l[0])['id_ticket_captacion']) $casos['caso_completo'] = $l;
      elseif (!$casos['reactivacion'] && $t[0] === 'captada' && in_array('retirada', $t, true) && in_array('reactivada', $t, true)) $casos['reactivacion'] = $l;
      elseif (!$casos['anulacion'] && in_array('anulada', $t, true)) $casos['anulacion'] = $l;
    }
    return array_map(fn($l) => $l ? array_map(fn($e) => self::salida($e, $ids, $calidad[$e['id_evento']] ?? null), $l) : null, $casos);
  }

  public static function meta(): array
  {
    return [
      'tipos' => [
        'captada' => 'fecha_captacion de la ficha (id cap:i…) o una recaptación registrada (cap:r…).',
        'publicada' => 'Primera publicación del ciclo o renovación de un anuncio que seguía publicado (condicion = republicado).',
        'reactivada' => 'Vuelve a publicarse después de un retiro.', 'retirada' => 'Despublicación o cambio a un estado no público (motivo).',
        'colocada' => 'Arriendo: entrega de un contrato con efecto. Venta: venta registrada (hay registro desde agosto de 2026).',
        'anulada' => 'Código adelantado eliminado antes de completarse.',
      ],
      'corregida' => 'No es un tipo: una corrección conserva id_evento y cambia version y updated_at. Reprocese por id_evento y version. Un registro borrado en el panel deja de salir: se nota en control (totales y huella).',
      'incremental' => 'actualizado_desde trae lo creado o corregido desde esa fecha. La fecha de modificación es la del registro de origen; si solo cambió el orden de la historia, compare la huella de control del período.',
      'identificadores' => 'ref: la misma de reportes/oferta/cobertura, reportes/portales y ejecucion/mensual. id_ciclo cambia con cada recaptación o reactivación. id_captacion e id_publicacion señalan el evento vigente.',
      'ejecucion_mensual' => 'Una captación de ejecucion/mensual es una ficha Nueva contada en su última publicación: su _ID es el de la ficha, fecha_evento es esa publicación en UTC y sus filas traen la misma ref e id_captacion (cap:i + _ID). '
        . 'Cruce por ref, no por hora: si un inmueble se republica sin retirarlo, cobertura conserva el inicio del anuncio y ejecución toma la fecha nueva. Dos fichas pueden tener el mismo código: son una sola ref.',
      'fechas' => 'ISO 8601 con zona de Bogotá. precision = dia si el registro solo guardó la fecha.',
      'al_evento' => 'canon y precio_venta solo si el hecho los registró (contrato o venta). El panel no guarda la ficha de cada fecha: actual trae los valores de hoy y ficha_modificada_despues avisa si pudieron cambiar.',
      'calidad_inicial' => 'Solo en captada: los cinco criterios por operación con lo que había al publicarla por primera vez. aplica = false si no es una captación nueva publicada (motivo). registro = sin_registro si el panel no guardó cómo entró. El indicador del mes está en reportes/captaciones/calidad.',
      'atribucion' => 'Siempre pendiente: el panel comercial aún no guarda la solicitud de Mercadeo, la campaña ni el gestor. Compatibilidad y tarea vinculada no prueban gestión de Mercadeo.',
      'pendiente' => ['origen.solicitud_mercadeo', 'origen.id_campana', 'origen.gestor_mercadeo', 'valores históricos de la ficha'],
      'privacidad' => 'Sin código comercial, dirección, propietario, arrendatario ni contacto.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function filtros(array $alcance): array
  {
    $lista = fn(string $k) => array_values(array_filter(array_map('trim', explode(',', (string) param($k, ''))), fn($x) => $x !== ''));
    $error = function (string $m) { json(['success' => false, 'error' => true, 'message' => $m], 400); };
    $fecha = function (string $k, string $hora) use ($error) {
      $v = trim((string) param($k, ''));
      if ($v === '') return null;
      if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v .= $hora;
      try { return (new DateTimeImmutable($v, new DateTimeZone(OfertaCobertura::ZONA)))->getTimestamp(); } catch (Exception $e) { $error("{$k}: fecha ISO 8601."); }
    };
    $tipos = $lista('tipo');
    if (array_diff($tipos, self::TIPOS)) $error('tipo: ' . implode(', ', self::TIPOS) . '.');
    $neg = $lista('tipo_negocio');
    $modos = array_values(array_filter(array_map([OfertaCobertura::class, 'modalidad'], $neg)));
    if (count($modos) !== count($neg)) $error('tipo_negocio: Arriendo, Venta o Arriendo/Venta.');
    $limit = (int) param('limit', self::LIMITE);
    return ['desde' => $fecha('desde', ' 00:00:00'), 'hasta' => $fecha('hasta', ' 23:59:59'), 'actualizado' => $fecha('actualizado_desde', ' 00:00:00'),
      'tipos' => $tipos, 'refs' => $lista('ref'), 'modos' => $modos, 'ids' => $alcance['ids'] ?? [], 'cursor' => trim((string) param('cursor', '')),
      'limit' => max(1, min(self::LIMITE, $limit ?: self::LIMITE))];
  }

  /** Inmuebles con sus hechos, contratos, intervalos y tareas de captación. */
  public static function cargar(mysqli $db): array
  {
    $p = DB_PREFIX;
    $ts = fn($v) => self::fecha($v);
    $mod = fn(array $r) => $ts($r['cct_modified'] ?? null);
    $out = [];
    $porId = [];
    foreach (self::q($db, "SELECT _ID, TRIM(CAST(codigo AS CHAR)) AS codigo, estado, fecha_captacion, fecha_publicacion, tipo_captacion, tipo_inmueble, tipo_negocio, barrio, estrato,
        precio_arriendo, precio_venta, precio_admin, procedencia, TRIM(COALESCE(id_funcionario, '')) AS id_funcionario, cct_modified, fecha_actualizacion
      FROM {$p}jet_cct_inmuebles WHERE TRIM(COALESCE(codigo, '')) <> '' ORDER BY _ID") as $r) {
      $c = (string) $r['codigo'];
      $porId[(int) $r['_ID']] = $c;
      // Código repetido en dos fichas: es el mismo inmueble; gana la pública y las dos aportan sus fechas.
      $previo = $out[$c] ?? null;
      $publico = OfertaCobertura::esPublico((string) $r['estado']);
      $hechos = $previo['hechos'] ?? [];
      $hechos[] = ['tipo' => 'captada', 'id' => 'cap:i' . $r['_ID'], 'ts' => $ts($r['fecha_captacion']), 'fuente' => 'inmuebles.fecha_captacion',
        'modificado' => null, 'recaptacion' => DemandaArriendo::clave((string) $r['tipo_captacion']) === 'recaptacion'];
      $pub = $previo['_pub'] ?? [];
      if ($ts($r['fecha_publicacion']) !== null) $pub[] = ['tipo' => 'publicacion', 'id' => 'pub:i' . $r['_ID'] . ':' . $ts($r['fecha_publicacion']), 'ts' => $ts($r['fecha_publicacion']), 'fuente' => 'inmuebles.fecha_publicacion', 'modificado' => null];
      if ($previo !== null && ($previo['actual']['publico'] || !$publico)) { $out[$c]['hechos'] = $hechos; $out[$c]['_pub'] = $pub; continue; }
      $m = OfertaCobertura::modalidad($r['tipo_negocio']);
      $out[$c] = ['codigo' => $c, 'ref' => OfertaCobertura::ref($c), 'modalidad' => $m, 'procedencia' => trim((string) $r['procedencia']) ?: null,
        'responsable' => $r['id_funcionario'] !== '' && $r['id_funcionario'] !== '0' ? $r['id_funcionario'] : null, 'hechos' => $hechos, '_pub' => $pub,
        'contratos' => [], 'eventos_pub' => [], 'intervalos' => [], 'tareas' => [], '_fp' => $ts($r['fecha_publicacion']),
        'actual' => ['barrio' => trim((string) $r['barrio']) ?: null, 'clave' => OfertaCobertura::claveBarrio((string) $r['barrio']) ?: 'sin barrio', 'tipo' => trim((string) $r['tipo_inmueble']) ?: null,
          'estrato' => trim((string) $r['estrato']) ?: null, 'canon' => $m !== 'venta' ? OfertaCobertura::numero($r['precio_arriendo']) : null,
          'precio_venta' => $m !== 'arriendo' ? OfertaCobertura::numero($r['precio_venta']) : null, 'administracion' => OfertaCobertura::numero($r['precio_admin']),
          'estado' => trim((string) $r['estado']) ?: null, 'publico' => $publico, 'ocupado' => false, 'modificada' => max($ts($r['fecha_actualizacion']) ?? 0, $mod($r) ?? 0) ?: null]];
    }
    $nuevo = fn(string $c) => ['codigo' => $c, 'ref' => OfertaCobertura::ref($c), 'modalidad' => null, 'procedencia' => null, 'responsable' => null, 'hechos' => [], '_pub' => [],
      'contratos' => [], 'eventos_pub' => [], 'intervalos' => [], 'tareas' => [], '_fp' => null, 'actual' => ['barrio' => null, 'clave' => 'sin barrio', 'tipo' => null, 'estrato' => null, 'canon' => null,
        'precio_venta' => null, 'administracion' => null, 'estado' => null, 'publico' => false, 'ocupado' => false, 'modificada' => null]];

    if (self::existe($db, "{$p}jet_cct_recaptaciones")) {
      foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, id_ticket, cct_created, cct_modified FROM {$p}jet_cct_recaptaciones") as $r) {
        if (isset($out[$r['codigo']])) array_unshift($out[$r['codigo']]['hechos'], ['tipo' => 'captada', 'id' => 'cap:r' . $r['_ID'], 'ts' => $ts($r['fecha']) ?? $ts($r['cct_created']),
          'fuente' => 'recaptaciones', 'modificado' => $mod($r), 'recaptacion' => true, 'ticket' => trim((string) $r['id_ticket']) ?: null]);
      }
    }
    foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created, cct_modified, tipo_reporte, TRIM(COALESCE(id_ticket, '')) AS id_ticket, LEFT(COALESCE(observacion, ''), 200) AS obs
      FROM {$p}jet_cct_historial_del_inmueble WHERE tipo_reporte IN ('Captacion', 'Captación', 'Publicado', 'Publicado nuevamente', 'Despublicado', 'Cambio de estado', 'Vendido', 'Código adelantado eliminado') ORDER BY _ID") as $r) {
      $c = (string) $r['codigo'];
      $t = $ts($r['fecha']) ?? $ts($r['cct_created']);
      if ($c === '' || $t === null) continue;
      $k = DemandaArriendo::clave((string) $r['tipo_reporte']);
      $base = ['ts' => $t, 'fuente' => 'historial_del_inmueble', 'modificado' => $mod($r), 'ticket' => $r['id_ticket'] !== '' && $r['id_ticket'] !== '0' ? $r['id_ticket'] : null];
      if ($k === 'codigo adelantado eliminado') {
        $out[$c] = $out[$c] ?? $nuevo($c);
        $out[$c]['hechos'][] = ['tipo' => 'anulada', 'id' => 'anu:h' . $r['_ID'], 'motivo' => 'codigo_adelantado_eliminado'] + $base;
        continue;
      }
      if (!isset($out[$c])) continue;
      if ($k === 'captacion') { // no es otra captación: aporta la tarea y la fecha exacta a la de la ficha
        $out[$c]['hechos'][] = ['tipo' => 'captada', 'id' => 'cap:h' . $r['_ID']] + $base;
        continue;
      }
      $e = OfertaCobertura::eventoHistorial((string) $r['tipo_reporte'], (string) $r['obs']);
      if ($e === null) continue;
      $out[$c]['eventos_pub'][] = ['ts' => $t, 'fuente' => 'historial_del_inmueble'] + $e;
      $out[$c]['hechos'][] = $e['tipo'] === 'publicacion'
        ? ['tipo' => 'publicacion', 'id' => 'pub:h' . $r['_ID'], 'de_nuevo' => $k === 'publicado nuevamente' || stripos((string) $r['obs'], 'de nuevo') !== false] + $base
        : ['tipo' => 'retirada', 'id' => 'ret:h' . $r['_ID'], 'motivo' => $e['motivo']] + $base;
    }
    foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created, cct_modified, estado FROM {$p}jet_cct_despublicaciones ORDER BY _ID") as $r) {
      $t = $ts($r['fecha']) ?? $ts($r['cct_created']);
      if ($t === null || !isset($out[$r['codigo']])) continue;
      $motivo = trim((string) $r['estado']) ?: null;
      $out[$r['codigo']]['eventos_pub'][] = ['ts' => $t, 'tipo' => 'retiro', 'motivo' => $motivo, 'fuente' => 'despublicaciones'];
      $out[$r['codigo']]['hechos'][] = ['tipo' => 'retirada', 'id' => 'ret:d' . $r['_ID'], 'ts' => $t, 'fuente' => 'despublicaciones', 'modificado' => $mod($r), 'motivo' => $motivo];
    }
    foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha_entrega, fecha_recibo, estado, valor_canon, cct_modified FROM {$p}jet_cct_contratos_arrendamiento WHERE TRIM(COALESCE(id_inmueble, '')) <> ''") as $r) {
      if (!isset($out[$r['codigo']])) continue;
      $c = ['id' => (int) $r['_ID'], 'entrega' => $ts($r['fecha_entrega']), 'recibo' => $ts($r['fecha_recibo']), 'estado' => (string) $r['estado']];
      $out[$r['codigo']]['contratos'][] = $c;
      if ($c['entrega'] === null || $c['entrega'] > time() || OfertaCobertura::contratoAlCorte([['recibo' => null] + $c], $c['entrega']) === null) continue;
      $out[$r['codigo']]['hechos'][] = ['tipo' => 'colocada', 'id' => 'col:c' . $r['_ID'], 'ts' => $c['entrega'], 'fuente' => 'contratos_arrendamiento.fecha_entrega', 'modificado' => $mod($r),
        'operacion' => 'arriendo', 'canon' => OfertaCobertura::numero($r['valor_canon'])];
    }
    if (self::existe($db, "{$p}jet_cct_inmuebles_vendidos")) {
      foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, valor, cct_modified FROM {$p}jet_cct_inmuebles_vendidos") as $r) {
        if (isset($out[$r['codigo']])) $out[$r['codigo']]['hechos'][] = ['tipo' => 'colocada', 'id' => 'col:v' . $r['_ID'], 'ts' => $ts($r['fecha']), 'fuente' => 'inmuebles_vendidos',
          'modificado' => $mod($r), 'operacion' => 'venta', 'precio_venta' => OfertaCobertura::numero($r['valor'])];
      }
    }
    $ahora = time();
    foreach ($out as $c => $i) {
      $out[$c]['hechos'] = array_merge(self::ordenarCaptaciones($i['hechos']), $i['_pub']);
      $out[$c]['intervalos'] = OfertaCobertura::intervalos($i['_fp'], $i['eventos_pub'], (string) $i['actual']['estado']);
      $out[$c]['actual']['ocupado'] = OfertaCobertura::contratoAlCorte($i['contratos'], $ahora) !== null;
      unset($out[$c]['_pub'], $out[$c]['eventos_pub']);
    }
    return self::conTareas($db, $out, $porId);
  }

  /**
   * La captación de la ficha manda sobre la nota del historial; esta solo aporta la tarea. Una nota sin captación cercana
   * no crea otra: el panel también la escribe al completar la información del inmueble.
   */
  public static function ordenarCaptaciones(array $hechos): array
  {
    $cap = array_values(array_filter($hechos, fn($x) => $x['tipo'] === 'captada' && strpos($x['id'], 'cap:h') !== 0 && $x['ts'] !== null));
    $notas = array_filter($hechos, fn($x) => $x['tipo'] === 'captada' && strpos($x['id'], 'cap:h') === 0);
    $resto = array_values(array_filter($hechos, fn($x) => $x['tipo'] !== 'captada'));
    foreach ($notas as $n) {
      $mejor = null;
      foreach ($cap as $k => $x) if ($mejor === null || abs($x['ts'] - $n['ts']) < abs($cap[$mejor]['ts'] - $n['ts'])) $mejor = $k;
      if ($mejor === null) $cap[] = $n;
      elseif (empty($cap[$mejor]['ticket'])) $cap[$mejor]['ticket'] = $n['ticket'];
    }
    return array_merge($cap, $resto);
  }

  /** Tareas de captación ligadas a cada inmueble, con su canal y sus precaptaciones. */
  private static function conTareas(mysqli $db, array $out, array $porId): array
  {
    $p = DB_PREFIX;
    $pares = [];
    foreach (VinculoTareaInmueble::consultas($db) as $fuente => $sql) {
      foreach (self::q($db, $sql) as $r) if (ctype_digit((string) $r['ref']) && isset($porId[(int) $r['inmueble_id']])) $pares[(int) $r['ref']][$porId[(int) $r['inmueble_id']]] = $pares[(int) $r['ref']][$porId[(int) $r['inmueble_id']]] ?? $fuente;
    }
    if (!$pares) return $out;
    $prec = [];
    if (self::existe($db, "{$p}scm_precaptacion_proceso")) {
      foreach (self::q($db, "SELECT precaptacion_id, task_id FROM {$p}scm_precaptacion_proceso WHERE task_id > 0") as $r) $prec[(int) $r['task_id']][(int) $r['precaptacion_id']] = true;
    }
    foreach (self::q($db, "SELECT _ID, TRIM(COALESCE(id_ticket_asignado, '')) AS a, TRIM(COALESCE(id_ticket, '')) AS b FROM {$p}jet_cct_precaptaciones
      WHERE TRIM(COALESCE(id_ticket_asignado, '')) NOT IN ('', '0') OR TRIM(COALESCE(id_ticket, '')) NOT IN ('', '0')") as $r) {
      foreach ([$r['a'], $r['b']] as $t) if (ctype_digit($t) && (int) $t > 0) $prec[(int) $t][(int) $r['_ID']] = true;
    }
    foreach (array_chunk(array_keys($pares), 1000) as $lote) {
      foreach (self::q($db, "SELECT _ID, tema_ayuda, medio, fecha, cct_created FROM {$p}jet_cct_tickets WHERE _ID IN (" . implode(',', $lote) . ')') as $r) {
        // id_inmueble_data también lo llenan las tareas de venta: solo valen las de captación.
        if (!in_array(DemandaArriendo::clave((string) $r['tema_ayuda']), ['captacion', 'recaptacion'], true)) continue;
        foreach ($pares[(int) $r['_ID']] as $c => $fuente) {
          $out[$c]['tareas'][] = ['id' => (int) $r['_ID'], 'canal' => trim((string) $r['medio']) ?: null, 'creada' => DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']),
            'fuente' => $fuente, 'precaptaciones' => array_keys($prec[(int) $r['_ID']] ?? [])];
        }
      }
    }
    return $out;
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando los eventos de captación', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }
}
