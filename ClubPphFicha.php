<?php
// ClubPphFicha.php - Padrón vigente del Club PPH y calidad de sus fichas, solo totales (SKC Red 03 §1 y 04 §1).
//
// Lo agrega ReporteClubPPH.php a GET reportes/club-pph como «padron» y «calidad».
//
// Reglas:
//   - Qué le falta a una ficha sale de club_pph_ficha.json, COPIA de resources/club-pph/ficha.json del panel comercial
//     (AllyFile.php). La versión 1 es la marca «Información incompleta» de siempre, que no mira ningún dato; la 2, los campos
//     que el formulario pide. El correo, el documento y la tarjeta física nunca causan la alerta.
//   - El barrio donde trabaja sale del directorio (jet_cct_barrios) y de lo que el equipo decidió por conjunto en el panel
//     (wp_scm_pph_buildings, AllyBuildings.php). Lo que no se pudo ubicar va en sin_asignar: nunca se asigna por parecido.
//   - Dos fichas son de la misma persona solo si tienen el mismo documento. Un teléfono repetido o un nombre igual no une a nadie.
//   - No salen nombres, teléfonos, correos ni documentos, y un grupo de menos de MINIMO fichas no se muestra solo.

require_once __DIR__ . '/BarriosMapa.php';

class ClubPphFicha
{
  const ARCHIVO = __DIR__ . '/club_pph_ficha.json';
  const MINIMO = 5;
  const FALTA = ['ausente', 'formato_invalido'];

  // ======================================================================
  //  La ficha: igual que AllyFile del panel
  // ======================================================================

  public static function reglas(): array
  {
    static $r = null;
    if ($r === null) {
      $r = is_file(self::ARCHIVO) ? json_decode((string) file_get_contents(self::ARCHIVO), true) : null;
      if (!is_array($r) || empty($r['versiones'])) throw new RuntimeException('Falta club_pph_ficha.json en el servidor.');
    }
    return $r;
  }

  public static function vigente(): array
  {
    $v = self::reglas()['versiones'];
    return $v[count($v) - 1];
  }

  /**
   * @param array $dijo lo último que dijo de cada dato en el piloto: campo => [estado, huella] (ClubPphPiloto::respuestas)
   * @return array{campos:array<string,string>, faltan:string[], motivo:?string} estado de cada campo y los que causan la alerta
   */
  public static function evaluar(array $f, int $ahora, array $dijo = []): array
  {
    $regla = self::vigente();
    $conjunto = !in_array(trim((string) ($f['cargo'] ?? '')), $regla['sin_copropiedad'], true);
    $campos = $faltan = [];
    $motivo = null;
    foreach ($regla['campos'] as $k => $c) {
      $e = !$conjunto && !empty($c['copropiedad']) ? 'no_aplica' : self::estado($f, $k, $c['formato'] ?? '', $regla, $ahora);
      [$respuesta, $huella] = $dijo[$k] ?? ['', ''];
      if ($e === 'sin_verificar' && $respuesta === 'confirmado' && $huella === self::huella($f[$k] ?? '')) $e = 'confirmado';
      if ($e === 'ausente' && $respuesta === 'prefiere_no_informar' && $c['clase'] !== 'indispensable') $e = 'prefiere_no_informar';
      $campos[$k] = $e;
      if ($c['clase'] === 'opcional' || !in_array($e, self::FALTA, true)) continue;
      $faltan[] = $k;
      if ($motivo !== 'indispensable') $motivo = $c['clase'];
    }
    return ['campos' => $campos, 'faltan' => $faltan, 'motivo' => $motivo];
  }

  /** Para saber si un dato confirmado cambió después (AllyFile::print). */
  public static function huella($v): string
  {
    return substr(hash('sha256', trim((string) $v)), 0, 16);
  }

  private static function estado(array $f, string $k, string $formato, array $regla, int $ahora): string
  {
    $v = trim((string) ($f[$k] ?? ''));
    if (in_array(BarriosMapa::normalizar($v), $regla['vacios'], true)) return 'ausente';
    $d = preg_replace('/\D+/', '', $v);
    $bien = true;
    if ($formato === 'telefono') {
      $pais = preg_replace('/\D+/', '', (string) ($f['indicativo'] ?? ''));
      if ($pais !== '' && $pais !== '57') $bien = strlen($d) >= 7 && strlen($d) <= 15;
      else $bien = preg_match('/^(3\d{9}|60\d{8})$/D', strlen($d) === 12 && strpos($d, '57') === 0 ? substr($d, 2) : $d) === 1;
    } elseif ($formato === 'correo') $bien = filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    elseif ($formato === 'documento') $bien = strlen($d) >= 5 && strlen($d) <= 15;
    elseif ($formato === 'nacimiento') $bien = (int) $v >= strtotime("-{$regla['edad'][1]} years", $ahora) && (int) $v <= strtotime("-{$regla['edad'][0]} years", $ahora);
    return $bien ? 'sin_verificar' : 'formato_invalido';
  }

  // ======================================================================
  //  Dónde queda: directorio y decisiones por conjunto
  // ======================================================================

  /** nombre normalizado => ['id', 'barrio'], también con sus nombres equivalentes (AllyBuildings::directory del panel). */
  public static function directorio(array $barrios): array
  {
    $exacto = $tambien = [];
    $alias = BarriosMapa::EQUIVALENTES + BarriosMapa::APROXIMADOS;
    foreach ($barrios as $b) {
      $k = BarriosMapa::normalizar((string) $b['barrio']);
      if ($k === '' || isset($exacto[$k])) continue;
      $exacto[$k] = ['id' => (int) $b['id'], 'barrio' => trim((string) $b['barrio'])];
      if (isset($alias[$k]) && !isset($tambien[$alias[$k]])) $tambien[$alias[$k]] = $exacto[$k];
    }
    foreach ($alias as $n => $oficial) if (isset($exacto[$oficial]) && !isset($tambien[$n])) $tambien[$n] = $exacto[$oficial];
    return $exacto + $tambien;
  }

  /** Lo vigente de wp_scm_pph_buildings: clave del conjunto => id_barrio. */
  public static function vigentes(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      unset($out[$f['clave']]);
      if ($f['decision'] === 'ubicar') $out[$f['clave']] = (int) $f['id_barrio'];
    }
    return $out;
  }

  // ======================================================================
  //  Resumen (sin base de datos; tests/ClubPphFichaTest.php)
  // ======================================================================

  /**
   * Un conteo que se puede mostrar: cero, o MINIMO o más. Entre 1 y 4 sale null, y también si lo que falta para el total queda
   * entre 1 y 4, porque se sabría por resta.
   */
  private static function celda(int $n, ?int $total = null): ?int
  {
    $chico = fn(int $x) => $x > 0 && $x < self::MINIMO;
    return $chico($n) || ($total !== null && $chico($total - $n)) ? null : $n;
  }

  /** Barrios o conjuntos del período para otro sistema: los de menos de MINIMO, juntos. @param array $filas [[$campo, 'total']] */
  public static function juntarPequenos(array $filas, string $campo): array
  {
    $chicos = array_filter($filas, fn($f) => (int) $f['total'] < self::MINIMO);
    $out = array_values(array_diff_key($filas, $chicos));
    if ($chicos) $out[] = [$campo => 'Otros con menos de ' . self::MINIMO, 'total' => (string) array_sum(array_column($chicos, 'total')), 'grupos' => count($chicos)];
    return $out;
  }

  /**
   * Grupos con su conteo; los de menos de MINIMO se juntan. Si juntos tampoco llegan (o es uno solo y se sabría por resta), se
   * les suma el siguiente más pequeño.
   * @param array $grupos clave => ['nombre'=>, 'id'=>, 'filas'=>[]]
   */
  private static function agrupar(array $grupos, bool $conId): array
  {
    uasort($grupos, fn($a, $b) => [count($b['filas']), $a['nombre']] <=> [count($a['filas']), $b['nombre']]);
    $chicos = array_filter($grupos, fn($g) => count($g['filas']) < self::MINIMO);
    $grandes = array_diff_key($grupos, $chicos);
    while ($chicos && $grandes && (count($chicos) < 2 || array_sum(array_map(fn($g) => count($g['filas']), $chicos)) < self::MINIMO)) {
      $k = array_key_last($grandes);
      $chicos[$k] = $grandes[$k];
      unset($grandes[$k]);
    }
    $items = [];
    foreach ($grandes as $g) $items[] = ($conId ? ['barrio_id' => $g['id']] : []) + ['nombre' => $g['nombre']] + self::conteo($g['filas']);
    $junto = $chicos ? array_merge(...array_values(array_map(fn($g) => $g['filas'], $chicos))) : [];
    return ['items' => $items, 'grupos_pequenos' => $chicos ? (count($junto) >= self::MINIMO ? ['grupos' => count($chicos)] + self::conteo($junto) : ['grupos' => count($chicos), 'fichas' => null]) : null];
  }

  /** Fichas de un grupo: cuántas, activas, con alerta y qué falta. */
  private static function conteo(array $filas): array
  {
    $n = fn(callable $c) => self::celda(count(array_filter($filas, $c)), count($filas));
    $faltan = [];
    foreach (self::vigente()['campos'] as $k => $c) if ($c['clase'] !== 'opcional') $faltan[$k] = $n(fn($f) => in_array($k, $f['e']['faltan'], true));
    return ['fichas' => count($filas), 'activas' => $n(fn($f) => $f['activo']), 'con_alerta' => $n(fn($f) => $f['e']['faltan'] !== []), 'con_marca_anterior' => $n(fn($f) => $f['marca']), 'sin_tarjeta' => $n(fn($f) => !$f['tarjeta']), 'faltan' => $faltan];
  }

  /**
   * @param array $fichas filas de jet_cct_club_pph sin las de la papelera
   * @param array $barrios [['id', 'barrio']]
   * @param array $decisiones filas de wp_scm_pph_buildings, en orden
   * @param array $filtros texto, barrio_id, territorio (trabajo o residencia), cargo, activo (Si o No), alta_hasta (marca de tiempo)
   * @param array $dijo id del aliado => lo que confirmó o prefirió no decir en el piloto
   */
  public static function resumen(array $fichas, array $barrios, array $decisiones, array $filtros, int $ahora, array $dijo = []): array
  {
    $dir = self::directorio($barrios);
    $porId = array_column($dir, 'barrio', 'id');
    $ubicados = self::vigentes($decisiones);
    $regla = self::vigente();
    $si = fn($v) => strtolower(trim((string) $v)) === 'si';
    $texto = BarriosMapa::normalizar((string) ($filtros['texto'] ?? ''));
    $filas = [];
    foreach ($fichas as $f) {
      $conjunto = BarriosMapa::normalizar((string) $f['nombre_copropiedad']);
      $trabaja = !in_array(trim((string) $f['cargo']), $regla['sin_copropiedad'], true);
      $decidido = $trabaja ? ($ubicados[$conjunto] ?? null) : null;
      $trabajo = $decidido !== null && isset($porId[$decidido]) ? $decidido : ($dir[BarriosMapa::normalizar((string) $f['barrio_copropiedad'])]['id'] ?? null);
      $x = ['activo' => $si($f['activo']), 'marca' => !$si($f['informacion_completa']), 'tarjeta' => $si($f['tiene_tarjeta']), 'cargo' => trim((string) $f['cargo']) ?: 'Sin cargo', 'trabaja' => $trabaja,
        'conjunto' => $conjunto, 'conjunto_nombre' => trim((string) preg_replace('/\s+/u', ' ', (string) $f['nombre_copropiedad'])), 'trabajo' => $trabaja ? $trabajo : null, 'residencia' => $dir[BarriosMapa::normalizar((string) $f['barrio_residencia'])]['id'] ?? null,
        'cumple' => (int) $f['cumpleanos'], 'documento' => (string) preg_replace('/\D+/', '', (string) $f['documento']), 'telefono' => substr((string) preg_replace('/\D+/', '', (string) $f['telefono']), -10), 'e' => self::evaluar($f, $ahora, $dijo[(int) ($f['_ID'] ?? 0)] ?? [])];
      if (!empty($filtros['alta_hasta']) && (int) $f['fecha'] > $filtros['alta_hasta']) continue;
      if ($texto !== '' && strpos(BarriosMapa::normalizar($f['nombre_copropiedad'] . ' | ' . $f['barrio_copropiedad']), $texto) === false) continue;
      if (!empty($filtros['barrio_id']) && $x[($filtros['territorio'] ?? '') === 'residencia' ? 'residencia' : 'trabajo'] !== (int) $filtros['barrio_id']) continue;
      if (($filtros['cargo'] ?? '') !== '' && BarriosMapa::normalizar($x['cargo']) !== BarriosMapa::normalizar($filtros['cargo'])) continue;
      if (($filtros['activo'] ?? '') !== '' && $x['activo'] !== $si($filtros['activo'])) continue;
      $filas[] = $x;
    }
    $total = count($filas);
    if ($total > 0 && $total < self::MINIMO) return ['padron' => ['fichas' => null, 'motivo' => 'grupo_pequeno', 'minimo' => self::MINIMO], 'calidad' => null];
    $n = fn(callable $c) => self::celda(count(array_filter($filas, $c)), $total);

    // Identidad: solo el documento une dos fichas.
    $docs = $tels = [];
    foreach ($filas as $f) {
      if (in_array($f['e']['campos']['documento'], ['sin_verificar', 'confirmado'], true)) $docs[$f['documento']] = ($docs[$f['documento']] ?? 0) + 1;
      if ($f['telefono'] !== '') $tels[$f['telefono']] = ($tels[$f['telefono']] ?? 0) + 1;
    }
    $repetidos = array_filter($tels, fn($v) => $v > 1);
    $porBarrio = function (string $campo, array $de) use ($porId) {
      $g = [];
      foreach ($de as $f) if ($f[$campo] !== null) { $g[$f[$campo]] = $g[$f[$campo]] ?? ['id' => $f[$campo], 'nombre' => $porId[$f[$campo]], 'filas' => []]; $g[$f[$campo]]['filas'][] = $f; }
      $sin = count(array_filter($de, fn($f) => $f[$campo] === null));
      return self::agrupar($g, true) + ['sin_asignar' => self::celda($sin), 'no_aplican' => null];
    };
    $por = function (callable $clave, callable $nombre, array $de) {
      $g = [];
      foreach ($de as $f) { $k = (string) $clave($f); $g[$k] = $g[$k] ?? ['id' => null, 'nombre' => $nombre($f), 'filas' => []]; $g[$k]['filas'][] = $f; }
      return self::agrupar($g, false);
    };
    $enConjunto = array_values(array_filter($filas, fn($f) => $f['trabaja']));
    $trabajo = $porBarrio('trabajo', $enConjunto);
    $trabajo['no_aplican'] = self::celda($total - count($enConjunto));

    // Qué falta, campo por campo, y qué falta a la vez en la misma ficha.
    $campos = $juntos = [];
    foreach ($regla['campos'] as $k => $c) {
      $fila = ['campo' => $k, 'nombre' => $c['nombre'], 'clase' => $c['clase'], 'causa_alerta' => $c['clase'] !== 'opcional'];
      foreach (['ausente', 'formato_invalido', 'sin_verificar', 'no_aplica', 'confirmado', 'prefiere_no_informar'] as $e) $fila[$e] = $n(fn($f) => $f['e']['campos'][$k] === $e);
      // Un solo estado escondido se sabría restando los otros: se esconde también el siguiente más pequeño.
      $estados = array_intersect_key($fila, ['ausente' => 1, 'formato_invalido' => 1, 'sin_verificar' => 1, 'no_aplica' => 1, 'confirmado' => 1, 'prefiere_no_informar' => 1]);
      $vistos = array_filter($estados);
      if (count(array_filter($estados, 'is_null')) === 1 && $vistos) $fila[array_search(min($vistos), $vistos, true)] = null;
      $campos[] = $fila;
    }
    foreach ($filas as $f) if ($f['e']['faltan']) $juntos[implode('+', $f['e']['faltan'])] = ($juntos[implode('+', $f['e']['faltan'])] ?? 0) + 1;
    arsort($juntos);
    $visibles = array_filter($juntos, fn($v) => $v >= self::MINIMO);
    $resto = array_sum($juntos) - array_sum($visibles);

    return [
      'padron' => [
        'fichas' => $total, 'activas' => $n(fn($f) => $f['activo']), 'inactivas' => $n(fn($f) => !$f['activo']),
        'por_cargo' => $por(fn($f) => BarriosMapa::normalizar($f['cargo']), fn($f) => $f['cargo'], $filas),
        'por_activo' => $por(fn($f) => $f['activo'] ? 'Si' : 'No', fn($f) => $f['activo'] ? 'Si' : 'No', $filas),
        'por_barrio_trabajo' => $trabajo,
        'por_barrio_residencia' => $porBarrio('residencia', $filas),
        'por_conjunto' => $por(fn($f) => $f['conjunto'], fn($f) => $f['conjunto_nombre'] ?: 'Sin dato', $enConjunto),
        'conjuntos_ubicados_por_el_equipo' => count(array_unique(array_column(array_filter($enConjunto, fn($f) => isset($ubicados[$f['conjunto']])), 'conjunto'))),
        'identidad' => [
          'afiliaciones' => $total,
          'personas_unicas_resueltas' => self::celda(count($docs)),
          'duplicados_por_documento' => self::celda(array_sum($docs) - count($docs)),
          'identidad_por_verificar' => self::celda($total - array_sum($docs)),
          'telefonos_repetidos' => ['telefonos' => self::celda(count($repetidos)), 'fichas' => self::celda(array_sum($repetidos))],
        ],
      ],
      'calidad' => [
        'con_alerta' => $n(fn($f) => $f['e']['faltan'] !== []), 'sin_alerta' => $n(fn($f) => $f['e']['faltan'] === []), 'sin_evaluacion' => 0,
        'por_motivo' => ['falta_un_dato_indispensable' => $n(fn($f) => $f['e']['motivo'] === 'indispensable'), 'solo_campos_sin_respuesta' => $n(fn($f) => $f['e']['motivo'] === 'respuesta')],
        'por_campo' => $campos,
        'faltantes_simultaneos' => ['items' => array_map(fn($k, $v) => ['campos' => explode('+', $k), 'fichas' => $v], array_keys($visibles), array_values($visibles)), 'otras_combinaciones' => ['combinaciones' => count($juntos) - count($visibles), 'fichas' => self::celda($resto)]],
        'tarjeta_fisica' => ['entregada' => $n(fn($f) => $f['tarjeta']), 'sin_entregar' => $n(fn($f) => !$f['tarjeta']), 'sin_entregar_y_sin_alerta' => $n(fn($f) => !$f['tarjeta'] && $f['e']['faltan'] === [])],
        'marca_anterior' => [
          'con_marca' => $n(fn($f) => $f['marca']), 'con_marca_y_sin_alerta' => $n(fn($f) => $f['marca'] && $f['e']['faltan'] === []), 'sin_marca_y_con_alerta' => $n(fn($f) => !$f['marca'] && $f['e']['faltan'] !== []),
          'sin_tarjeta' => $n(fn($f) => $f['marca'] && !$f['tarjeta']), 'sin_cumpleanos' => $n(fn($f) => $f['marca'] && $f['cumple'] === 0),
          'sin_cumpleanos_en_el_listado' => $n(fn($f) => $f['marca'] && $f['cumple'] <= 0), 'sin_tarjeta_ni_cumpleanos_en_el_listado' => $n(fn($f) => $f['marca'] && !$f['tarjeta'] && $f['cumple'] <= 0),
        ],
      ],
    ];
  }

  // ======================================================================
  //  Lectura
  // ======================================================================

  /** Lo que se agrega a reportes/club-pph. @param array $pedido parámetros de la consulta, sin revisar */
  public static function deLaRuta(mysqli $db, array $pedido): array
  {
    $ahora = time();
    $limpio = fn(string $k, int $max = 80) => mb_substr(trim(strip_tags(is_scalar($pedido[$k] ?? null) ? (string) $pedido[$k] : '')), 0, $max, 'UTF-8');
    $hasta = $limpio('alta_hasta', 10);
    if ($hasta !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $hasta, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) json(['success' => false, 'error' => true, 'message' => 'alta_hasta debe ser una fecha AAAA-MM-DD.'], 400);
    $territorio = strtolower($limpio('territorio')) ?: 'trabajo';
    if (!in_array($territorio, ['trabajo', 'residencia'], true)) json(['success' => false, 'error' => true, 'message' => 'territorio debe ser trabajo o residencia.'], 400);
    $idBarrio = $limpio('barrio_id', 12);
    if ($idBarrio !== '' && !ctype_digit($idBarrio)) json(['success' => false, 'error' => true, 'message' => 'barrio_id es el id de barrios/listar.'], 400);
    $filtros = ['texto' => $limpio('texto'), 'barrio_id' => (int) $idBarrio, 'territorio' => $territorio, 'cargo' => $limpio('cargo'), 'activo' => $limpio('activo', 2),
      'alta_hasta' => $hasta === '' ? 0 : (new DateTimeImmutable($hasta . ' 23:59:59', new DateTimeZone('America/Bogota')))->getTimestamp()];

    $t = DB_PREFIX . 'jet_cct_club_pph';
    $r = $db->query("SELECT _ID, cct_status, fecha, nombre, cargo, telefono, indicativo, correo, documento, sexo, cumpleanos, barrio_residencia, municipio, nombre_copropiedad, barrio_copropiedad, activo, tiene_tarjeta, informacion_completa
      FROM `{$t}` WHERE COALESCE(cct_status, '') <> 'trash' ORDER BY _ID");
    $b = $db->query('SELECT _ID AS id, TRIM(barrio) AS barrio FROM `' . DB_PREFIX . "jet_cct_barrios` WHERE TRIM(COALESCE(barrio, '')) <> '' ORDER BY _ID");
    if (!$r || !$b) json(['success' => false, 'error' => true, 'message' => 'Error consultando el Club PPH.'], 500);
    $barrios = fetch_all_assoc($b);
    if ($filtros['barrio_id'] && !in_array($filtros['barrio_id'], array_map('intval', array_column($barrios, 'id')), true)) json(['success' => false, 'error' => true, 'message' => 'Ese barrio no está en barrios/listar.'], 404);
    $x = self::resumen(fetch_all_assoc($r), $barrios, self::leerDecisiones($db), $filtros, $ahora, ClubPphPiloto::respuestas(self::leerRevisiones($db)));
    $iso = (new DateTimeImmutable('@' . $ahora))->setTimezone(new DateTimeZone('America/Bogota'))->format('c');
    $regla = self::vigente();
    $anterior = self::reglas()['versiones'][0];
    return [
      'padron' => ['corte' => $iso, 'filtros' => ['texto' => $filtros['texto'] ?: null, 'barrio_id' => $filtros['barrio_id'] ?: null, 'territorio' => $territorio, 'cargo' => $filtros['cargo'] ?: null, 'activo' => $filtros['activo'] ?: null, 'alta_hasta' => $hasta ?: null]] + $x['padron'],
      'calidad' => $x['calidad'] === null ? null : ['regla' => ['version' => $regla['version'], 'desde' => $regla['desde'], 'descripcion' => $regla['descripcion']], 'regla_anterior' => ['version' => $anterior['version'], 'hasta' => $anterior['hasta'], 'descripcion' => $anterior['descripcion']]] + $x['calidad'],
      'notas_del_padron' => [
        'Es el Club como está hoy, con todas las altas. Lo demás de la respuesta son solo las afiliaciones del período. No hay historial de las fichas: un corte anterior no se puede reconstruir; alta_hasta deja fuera a quienes entraron después.',
        'null en un conteo quiere decir entre 1 y ' . (self::MINIMO - 1) . ' fichas (se protege). confirmado y prefiere_no_informar salen de las revisiones del piloto. Los grupos de menos de ' . self::MINIMO . ' van juntos en grupos_pequenos.',
        'por_barrio_trabajo es donde queda el conjunto; por_barrio (del período) y por_barrio_residencia, donde vive el aliado.',
        'texto busca en el conjunto y en su barrio, como el listado del panel. No busca nombres, teléfonos ni documentos.',
      ],
    ];
  }

  /** Revisiones del piloto (AllyPilot del panel); sin la tabla, ninguna. */
  private static function leerRevisiones(mysqli $db): array
  {
    $t = DB_PREFIX . 'scm_pph_reviews';
    $hay = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    if (!$hay || $hay->num_rows === 0) return [];
    $r = $db->query("SELECT id, id_aliado, resultado, id_revision, campos FROM `{$t}` ORDER BY id");
    return $r ? fetch_all_assoc($r) : [];
  }

  /** Decisiones por conjunto del panel; sin la tabla (el módulo no se ha usado), ninguna. */
  private static function leerDecisiones(mysqli $db): array
  {
    $t = DB_PREFIX . 'scm_pph_buildings';
    $hay = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    if (!$hay || $hay->num_rows === 0) return [];
    $r = $db->query("SELECT clave, decision, id_barrio FROM `{$t}` ORDER BY id");
    return $r ? fetch_all_assoc($r) : [];
  }
}
