<?php
// LlamadasVinculadas.php - Las llamadas de cada tarea y si quien busca es comisionista, dentro de
// reportes/tickets/conversion/detalle con incluir_llamadas=1 (SKC 2.2). Solo gerencia y solo lectura.
//
// - filas[].llamadas_vinculadas: todas las llamadas ligadas a la tarea, también las posteriores y las que no tienen fecha.
// - filas[].intermediacion: lo que se sabe de quien busca. «No» puesto solo por el formulario no prueba nada: sale null.
// - filas[].inmuebles_busqueda: el inmueble consultado, los cotizados y los entregados, por separado, y qué no cuadra.
// - resumen.recurrentes: contactos con dos o más búsquedas en el filtro. Repetirse no es ser comisionista.
//
// La fuente de cada marca la guarda el panel en scm_broker_marks (src/Commercial/Calls/BrokerMarks.php): si cambia una columna o
// una fuente allá, cambia aquí.

class LlamadasVinculadas
{
  const MARCAS = 'scm_broker_marks';
  const FUENTES = ['automatico', 'declaracion', 'verificacion', 'sin_respuesta'];

  // ======================================================================
  //  Reglas (sin base de datos; tests/LlamadasVinculadasTest.php)
  // ======================================================================

  /**
   * Lo que se sabe de una llamada. es_comisionista solo es true o false si alguien lo dijo o se comprobó.
   * @param string $valor llamada.comisionista (Si, No, Por confirmar o vacío)
   * @param array|null $marca La última fila de scm_broker_marks de esa llamada
   */
  public static function marca(string $valor, ?array $marca): array
  {
    $valor = trim($valor);
    // Una marca de un valor que ya no es el de la llamada no la describe.
    if ($marca !== null && trim((string) $marca['valor']) !== $valor) $marca = null;
    $origen = $marca !== null && in_array($marca['fuente'], self::FUENTES, true) ? $marca['fuente']
      // Antes del registro de marcas: un Si lo puso alguien; un No podía venir puesto por el formulario.
      : (['Si' => 'declaracion', 'No' => 'automatico'][$valor] ?? ($valor === '' ? 'sin_registro' : 'sin_respuesta'));
    $confirmado = in_array($origen, ['declaracion', 'verificacion'], true) && in_array($valor, ['Si', 'No'], true);
    $ts = $marca !== null ? (int) $marca['fecha'] : 0;
    return [
      'es_comisionista' => $confirmado ? $valor === 'Si' : null,
      'origen_marca' => $origen,
      'valor_registrado' => $valor !== '' ? $valor : null,
      'fecha_marca' => $ts > 0 ? DemandaArriendo::iso($ts) : null,
      'fecha_validacion' => $origen === 'verificacion' && $ts > 0 ? DemandaArriendo::iso($ts) : null,
    ];
  }

  /**
   * Lo que se sabe de quien busca, según sus llamadas: manda la última comprobada, después la última que dijo el cliente.
   * @param array $llamadas llamadas_vinculadas de una tarea o de varias del mismo contacto, en orden
   */
  public static function intermediacion(array $llamadas): array
  {
    $mejor = null;
    $valores = [];
    foreach (['declaracion', 'verificacion'] as $origen) {
      foreach ($llamadas as $l) if ($l['origen_marca'] === $origen && $l['es_comisionista'] !== null) { $mejor = $l; $valores[$l['es_comisionista'] ? 'si' : 'no'] = true; }
    }
    return [
      'es_comisionista' => $mejor['es_comisionista'] ?? null,
      'origen_marca' => $mejor['origen_marca'] ?? null,
      'fecha_validacion' => $mejor['fecha_validacion'] ?? null,
      'id_llamada' => $mejor['id'] ?? null,
      'contradictoria' => count($valores) > 1,
    ];
  }

  /** Qué no cuadra entre la tarea, sus llamadas y la ficha del inmueble consultado. */
  public static function discrepancias(array $consultado, array $llamadas): array
  {
    $out = [];
    $k = fn($v) => DemandaArriendo::clave((string) $v);
    $b = fn($v) => OfertaCobertura::claveBarrio((string) $v);
    $ver = function (string $campo, string $contra, $a, $z, $id = null) use (&$out, $k, $b) {
      if ($a === null || $z === null || $a === '' || $z === '') return;
      $f = $campo === 'barrio' ? $b : $k;
      if ($f($a) !== $f($z)) $out[] = ['campo' => $campo, 'contra' => $contra, 'en_tarea' => $a, 'en_' . $contra => $z] + ($id !== null ? ['id_llamada' => $id] : []);
    };
    foreach ($llamadas as $l) {
      $i = $l['inmueble'];
      if (!empty($i['ref']) && !empty($consultado['ref']) && $i['ref'] !== $consultado['ref']) { $out[] = ['campo' => 'inmueble', 'contra' => 'llamada', 'en_tarea' => $consultado['ref'], 'en_llamada' => $i['ref'], 'id_llamada' => $l['id']]; continue; }
      // Otra búsqueda del cliente (una llamada anterior) puede pedir otra cosa: no es una discrepancia.
      if ($l['relacion'] === 'anterior') continue;
      $ver('tipo_inmueble', 'llamada', $consultado['tipo'] ?? null, $i['tipo'] ?? null, $l['id']);
      $ver('barrio', 'llamada', $consultado['barrio'] ?? null, $i['barrio'] ?? null, $l['id']);
    }
    if (!empty($consultado['ref'])) {
      $ver('tipo_inmueble', 'ficha', $consultado['tipo'] ?? null, $consultado['ficha']['tipo'] ?? null);
      $ver('barrio', 'ficha', $consultado['barrio'] ?? null, $consultado['ficha']['barrio'] ?? null);
    }
    return $out;
  }

  /** El tipo y el barrio de la ficha en una fecha: el primer cambio posterior dice lo que había. $cambios: [campo => [[ts, anterior]…]]. */
  public static function fichaEn(?array $hoy, array $cambios, ?int $desde, ?int $ts): ?array
  {
    if ($hoy === null) return null;
    $v = function (string $campo) use ($hoy, $cambios, $ts) {
      if ($ts !== null) foreach ($cambios[$campo] ?? [] as [$cuando, $antes]) if ($cuando > $ts) return $antes !== '' ? $antes : null;
      return trim((string) ($hoy[$campo] ?? '')) ?: null;
    };
    // Antes del historial la ficha es la de hoy: puede haber cambiado sin dejar rastro.
    return ['tipo' => $v('tipo_inmueble'), 'barrio' => $v('barrio'), 'comprobada' => $ts !== null && $desde !== null && $ts >= $desde];
  }

  /**
   * Contactos con dos o más búsquedas en el filtro. Una tarea trasladada y la que la reemplaza son una búsqueda, y dos
   * búsquedas del mismo anuncio siguen siendo dos.
   * @return array [clave del contacto => [id_busqueda => [id_tarea…]]]
   */
  public static function repetidos(array $filas, array $busquedas): array
  {
    $por = [];
    foreach ($filas as $t) {
      $clave = $t['contacto_clave'] ?? DemandaArriendo::claveContacto($t);
      if ($clave !== null) $por[$clave][(int) ($busquedas[(int) $t['_ID']]['origen'] ?? $t['_ID'])][] = (int) $t['_ID'];
    }
    return array_filter($por, fn($b) => count($b) > 1);
  }

  /**
   * Contactos con dos búsquedas distintas abiertas con la misma llamada: no quedó registrada otra.
   * @param array $llamadas [id_tarea => [id_llamada…]]
   */
  public static function conMismaLlamada(array $repetidos, array $llamadas): int
  {
    $n = 0;
    foreach ($repetidos as $b) {
      $veces = [];
      foreach ($b as $ids) {
        $suyas = [];
        foreach ($ids as $id) foreach ($llamadas[$id] ?? [] as $l) $suyas[$l] = true;
        foreach (array_keys($suyas) as $l) $veces[$l] = ($veces[$l] ?? 0) + 1;
      }
      if ($veces && max($veces) > 1) $n++;
    }
    return $n;
  }

  /** Solo cantidades. $marcas y $contratos salen con incluir_llamadas: [clave => intermediacion] y [id_tarea => [id_contrato…]]. */
  public static function resumen(array $repetidos, ?array $marcas = null, ?array $contratos = null, ?array $llamadas = null): array
  {
    $tareas = $busquedas = 0;
    $base = [];
    foreach ($repetidos as $clave => $b) {
      $busquedas += count($b);
      $tareas += array_sum(array_map('count', $b));
      $base[strstr($clave, ':', true)] = ($base[strstr($clave, ':', true)] ?? 0) + 1;
    }
    $out = ['contactos' => count($repetidos), 'busquedas' => $busquedas, 'tareas' => $tareas, 'por_base' => $base ?: new stdClass(),
      'nota' => 'Contactos (id_cliente_anonimo) con dos o más id_busqueda en el filtro. Repetirse no los hace comisionistas ni limita su atención. Un teléfono compartido junta a varias personas: base dice con qué se reconoció.'];
    if ($marcas !== null) {
      $n = ['comisionistas_comprobados' => 0, 'comisionistas_declarados' => 0, 'no_comisionistas' => 0, 'por_confirmar' => 0];
      foreach (array_keys($repetidos) as $clave) {
        $m = $marcas[$clave] ?? ['es_comisionista' => null];
        $n[$m['es_comisionista'] === null ? 'por_confirmar' : ($m['es_comisionista'] ? ($m['origen_marca'] === 'verificacion' ? 'comisionistas_comprobados' : 'comisionistas_declarados') : 'no_comisionistas')]++;
      }
      $out['intermediacion'] = $n;
    }
    if ($contratos !== null) {
      $unicos = [];
      $con = 0;
      foreach ($repetidos as $b) {
        $suyos = [];
        foreach ($b as $ids) foreach ($ids as $id) foreach ($contratos[$id] ?? [] as $c) $suyos[$c] = $unicos[$c] = true;
        if ($suyos) $con++;
      }
      $out['contactos_con_entrega'] = $con;
      $out['contratos_entregados'] = count($unicos);
    }
    if ($llamadas !== null) $out['contactos_con_la_misma_llamada'] = self::conMismaLlamada($repetidos, $llamadas);
    return $out;
  }

  /** La llamada que creó la tarea no puede ser posterior a ella: si su fecha es la del registro, no se sabe cuándo fue. */
  public static function relacion(string $relacion, string $estadoFecha, string $vinculo): string
  {
    return $relacion === 'posterior' && $estadoFecha !== 'real' && $vinculo !== 'solo_llamada' ? 'sin_fecha' : $relacion;
  }

  /** Contrato sin su número: el mismo en todas las tareas, para no contar dos veces una entrega. */
  public static function idContrato(int $id): string
  {
    return 'k_' . substr(hash_hmac('sha256', 'contrato:' . $id, DemandaArriendo::secretoSeudonimo()), 0, 16);
  }

  /** Las llamadas de los clientes solo las lee gerencia: ni un consultor ni un equipo. */
  public static function permitido(string $rol): bool
  {
    return $rol === 'gerencia';
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Agrega a las filas del detalle sus llamadas, la intermediación y los inmuebles. */
  public static function aplicar(mysqli $db, array $filas): array
  {
    if (!$filas) return $filas;
    $ids = array_map(fn($f) => (int) $f['id'], $filas);
    $llamadas = self::deTareas($db, $ids);
    $entregas = self::entregas($db, $ids);
    $codigos = [];
    foreach ($filas as $f) {
      if ($f['demanda']['inmueble_consultado'] !== null) $codigos[(string) $f['demanda']['inmueble_consultado']] = true;
      foreach ($f['demanda']['alternativas_presentadas'] as $c) $codigos[(string) $c] = true;
      foreach ($entregas[(int) $f['id']] ?? [] as $e) $codigos[$e['codigo']] = true;
    }
    foreach ($llamadas as $lista) foreach ($lista as $l) if ($l['codigo'] !== '') $codigos[$l['codigo']] = true;
    [$fichas, $cambios, $desde] = self::fichas($db, array_map('strval', array_keys($codigos)));
    $inmueble = function (string $c, ?int $ts) use ($fichas, $cambios, $desde) {
      return ['ref' => OfertaCobertura::ref($c), 'codigo_inmueble' => $c, 'ficha' => self::fichaEn($fichas[$c] ?? null, $cambios[$c] ?? [], $desde, $ts)];
    };
    $tareas = [];
    foreach (CalidadAtencion::q($db, 'SELECT _ID, fecha, cct_created, tipo_inmueble, barrio, id_llamada FROM `' . DB_PREFIX . 'jet_cct_tickets` WHERE _ID IN (' . implode(',', $ids) . ')') as $t) $tareas[(int) $t['_ID']] = $t;
    foreach ($filas as &$f) {
      $id = (int) $f['id'];
      $t = $tareas[$id] ?? [];
      $creada = DemandaArriendo::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
      $suyas = $llamadas[$id] ?? [];
      $relacion = DemandaArriendo::relacionLlamadas($suyas, trim((string) ($t['id_llamada'] ?? '')), $creada);
      $f['llamadas_vinculadas'] = array_map(function ($l) use ($relacion, $inmueble) {
        [$ts, $estado] = DemandaArriendo::cuando($l['fecha'], $l['cct_created']);
        $sinDato = fn($v) => trim((string) $v) !== '' ? trim((string) $v) : null;
        $i = $l['codigo'] !== '' ? $inmueble($l['codigo'], $ts) : ['ref' => null, 'codigo_inmueble' => null, 'ficha' => null];
        return ['id' => 'll:' . $l['_ID'], 'fecha' => $ts !== null ? DemandaArriendo::iso($ts) : null, 'estado_fecha' => $estado, 'motivo' => $sinDato($l['tema_ayuda']), 'medio' => $sinDato($l['medio']),
          'relacion' => self::relacion($relacion[(int) $l['_ID']] ?? 'sin_fecha', $estado, $l['vinculo']), 'vinculo' => $l['vinculo'], 'id_tarea_en_llamada' => (int) trim((string) $l['id_ticket']) ?: null] + self::marca((string) $l['comisionista'], $l['marca'])
          + ['inmueble' => ['ref' => $i['ref'], 'codigo_inmueble' => $i['codigo_inmueble'], 'tipo' => $sinDato($l['tipo_inmueble']), 'barrio' => $sinDato($l['barrio']), 'ficha' => $i['ficha']]];
      }, $suyas);
      $f['intermediacion'] = self::intermediacion($f['llamadas_vinculadas']);
      $c = $f['demanda']['inmueble_consultado'];
      $consultado = ($c !== null ? $inmueble((string) $c, $creada) : ['ref' => null, 'codigo_inmueble' => null, 'ficha' => null])
        + ['tipo' => trim((string) ($t['tipo_inmueble'] ?? '')) ?: null, 'barrio' => trim((string) ($t['barrio'] ?? '')) ?: null];
      $f['inmuebles_busqueda'] = [
        'consultado' => $consultado,
        'cotizados' => array_map(fn($x) => $inmueble((string) $x, $creada), $f['demanda']['alternativas_presentadas']),
        'entregados' => array_map(fn($e) => ['id_contrato' => self::idContrato($e['id']), 'fecha' => $e['ts'] > 0 ? DemandaArriendo::iso($e['ts']) : null] + ($e['codigo'] !== '' ? $inmueble($e['codigo'], $e['ts'] ?: null) : ['ref' => null, 'codigo_inmueble' => null, 'ficha' => null])
          + ['es_el_consultado' => $c !== null && $e['codigo'] !== '' ? (string) $c === $e['codigo'] : null], $entregas[$id] ?? []),
        'discrepancias' => self::discrepancias($consultado, $f['llamadas_vinculadas']),
      ];
    }
    unset($f);
    return $filas;
  }

  /** Lo que se sabe de cada contacto repetido y sus contratos, para el resumen. */
  public static function deRepetidos(mysqli $db, array $repetidos): array
  {
    $ids = [];
    foreach ($repetidos as $b) foreach ($b as $x) $ids = array_merge($ids, $x);
    if (!$ids) return [[], [], []];
    $llamadas = self::deTareas($db, $ids);
    $marcas = [];
    foreach ($repetidos as $clave => $b) {
      $suyas = [];
      foreach ($b as $x) foreach ($x as $id) foreach ($llamadas[$id] ?? [] as $l) $suyas[(int) $l['_ID']] = ['id' => 'll:' . $l['_ID']] + self::marca((string) $l['comisionista'], $l['marca']);
      ksort($suyas);
      $marcas[$clave] = self::intermediacion($suyas);
    }
    return [$marcas, array_map(fn($e) => array_map(fn($x) => self::idContrato($x['id']), $e), self::entregas($db, $ids)), array_map(fn($x) => array_map(fn($l) => (int) $l['_ID'], $x), $llamadas)];
  }

  /**
   * Las llamadas de unas tareas, por los dos lados: la que dice su tarea (id_ticket) y la que la tarea dice que la creó
   * (id_llamada). Si no coinciden, la llamada sale en las dos tareas y vinculo lo dice.
   */
  private static function deTareas(mysqli $db, array $ids): array
  {
    $tabla = DB_PREFIX . 'jet_cct_cct_llamadas';
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids || !CalidadAtencion::existe($db, $tabla)) return [];
    $cols = array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$tabla}`"), 'Field');
    $sel = implode(', ', array_map(fn($c) => in_array($c, $cols, true) ? "l.`{$c}`" : "NULL AS `{$c}`", ['_ID', 'id_ticket', 'fecha', 'cct_created', 'tema_ayuda', 'medio', 'comisionista', 'id_inmueble', 'tipo_inmueble', 'barrio']));
    $out = $creo = $todas = [];
    foreach (array_chunk($ids, 500) as $lote) {
      $en = implode(',', $lote);
      foreach (CalidadAtencion::q($db, 'SELECT _ID, id_llamada FROM `' . DB_PREFIX . "jet_cct_tickets` WHERE _ID IN ({$en})") as $t) if (ctype_digit($l = trim((string) $t['id_llamada'])) && (int) $l > 0) $creo[(int) $l][] = (int) $t['_ID'];
      foreach (CalidadAtencion::q($db, "SELECT {$sel} FROM `{$tabla}` l WHERE TRIM(l.id_ticket) IN ('" . implode("','", $lote) . "')") as $r) $todas[(int) $r['_ID']] = $r;
    }
    foreach (array_chunk(array_diff(array_keys($creo), array_keys($todas)), 500) as $lote) foreach (CalidadAtencion::q($db, "SELECT {$sel} FROM `{$tabla}` l WHERE l._ID IN (" . implode(',', $lote) . ')') as $r) $todas[(int) $r['_ID']] = $r;
    ksort($todas);
    $marcas = self::marcas($db, array_keys($todas));
    $pedidas = array_flip($ids);
    foreach ($todas as $id => $r) {
      $r['marca'] = $marcas[$id] ?? null;
      $c = trim((string) $r['id_inmueble']);
      $r['codigo'] = ctype_digit($c) && (int) $c > 0 ? $c : '';
      $dice = (int) trim((string) $r['id_ticket']);
      foreach (array_unique(array_merge([$dice], $creo[$id] ?? [])) as $t) {
        if (!isset($pedidas[$t])) continue;
        $suya = in_array($t, $creo[$id] ?? [], true);
        $out[$t][] = $r + ['vinculo' => $dice === $t ? ($suya ? 'coincide' : 'solo_llamada') : 'solo_tarea'];
      }
    }
    return $out;
  }

  /** La última marca de cada llamada: [id_llamada => fila]. */
  private static function marcas(mysqli $db, array $ids): array
  {
    $t = DB_PREFIX . self::MARCAS;
    if (!$ids || !CalidadAtencion::existe($db, $t)) return [];
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) foreach (CalidadAtencion::q($db, "SELECT id_llamada, valor, fuente, fecha FROM `{$t}` WHERE id_llamada IN (" . implode(',', $lote) . ') ORDER BY id') as $r) $out[(int) $r['id_llamada']] = $r;
    return $out;
  }

  /** Contratos entregados de cada tarea, por su estudio o por la tarea del cliente: [id_tarea => [{id, ts, codigo}]]. */
  private static function entregas(mysqli $db, array $ids): array
  {
    $t = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids || !CalidadAtencion::existe($db, $t)) return [];
    $v = ReporteTickets::vinculosArriendo($db);
    $sin = "'" . implode("','", OfertaCobertura::CONTRATO_SIN_EFECTO) . "'";
    $directo = in_array('id_ticket_cliente', array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$t}`"), 'Field'), true);
    $out = [];
    foreach (array_chunk($ids, 500) as $lote) {
      $en = implode(',', $lote);
      $filas = CalidadAtencion::q($db, "SELECT DISTINCT t._ID AS tid, c._ID AS id, c.fecha_entrega + 0 AS ts, c.id_inmueble FROM `" . DB_PREFIX . "jet_cct_tickets` t {$v['join_estudio']} {$v['join_contrato']} WHERE t._ID IN ({$en}) AND {$v['entregado']} AND LOWER(TRIM(COALESCE(c.estado, ''))) NOT IN ({$sin})");
      if ($directo) $filas = array_merge($filas, CalidadAtencion::q($db, "SELECT CAST(c.id_ticket_cliente AS UNSIGNED) AS tid, c._ID AS id, c.fecha_entrega + 0 AS ts, c.id_inmueble FROM `{$t}` c WHERE TRIM(c.id_ticket_cliente) IN ('" . implode("','", $lote) . "') AND c.fecha_entrega + 0 > 0 AND LOWER(TRIM(COALESCE(c.estado, ''))) NOT IN ({$sin})"));
      foreach ($filas as $r) {
        $c = trim((string) $r['id_inmueble']);
        $out[(int) $r['tid']][(int) $r['id']] = ['id' => (int) $r['id'], 'ts' => (int) $r['ts'], 'codigo' => ctype_digit($c) && (int) $c > 0 ? $c : ''];
      }
    }
    return array_map('array_values', $out);
  }

  /** Tipo y barrio de hoy de unos inmuebles, sus cambios y desde cuándo hay historial. */
  private static function fichas(mysqli $db, array $codigos): array
  {
    $codigos = array_values(array_filter($codigos, fn($c) => ctype_digit($c)));
    $t = DB_PREFIX . 'jet_cct_inmuebles';
    if (!$codigos || !CalidadAtencion::existe($db, $t)) return [[], [], null];
    $h = DB_PREFIX . OfertaCompatible::CAMBIOS;
    $conHistorial = CalidadAtencion::existe($db, $h);
    $fichas = $cambios = [];
    foreach (array_chunk($codigos, 500) as $lote) {
      $en = "'" . implode("','", $lote) . "'";
      foreach (CalidadAtencion::q($db, "SELECT TRIM(codigo) AS codigo, tipo_inmueble, barrio FROM `{$t}` WHERE TRIM(codigo) IN ({$en}) ORDER BY _ID") as $r) $fichas[(string) $r['codigo']] = $r;
      if ($conHistorial) foreach (CalidadAtencion::q($db, "SELECT codigo, campo, anterior, fecha FROM `{$h}` WHERE codigo IN ({$en}) AND campo IN ('tipo_inmueble', 'barrio') ORDER BY fecha, id") as $r) $cambios[(string) $r['codigo']][(string) $r['campo']][] = [(int) $r['fecha'], trim((string) $r['anterior'])];
    }
    $desde = $conHistorial ? (CalidadAtencion::q($db, "SELECT MIN(fecha) AS f FROM `{$h}`")[0]['f'] ?? null) : null;
    return [$fichas, $cambios, $desde !== null ? (int) $desde : null];
  }

  public static function meta(): array
  {
    return [
      'llamadas_vinculadas' => 'Todas las llamadas ligadas a la tarea, también posteriores o sin fecha (estado_fecha: real, inferida del registro o desconocida). relacion: origen, previa, anterior, posterior o sin_fecha. vinculo: coincide (la llamada y la tarea se nombran), solo_llamada (el cliente volvió con el mismo interés) o solo_tarea (la llamada dice otra tarea o ninguna: id_tarea_en_llamada). Antes de noviembre de 2026 se podía abrir otra tarea con la misma llamada y esta quedaba apuntando solo a la última; aquí sale en las dos.',
      'reasignaciones' => 'Desde noviembre de 2026 una llamada abre una sola tarea. El cambio de responsable va en asignaciones y el traslado a otra tarea en ticket_anterior y ticket_destino, con el mismo id_busqueda.',
      'es_comisionista' => 'true o false solo si lo dijo el cliente (declaracion) o alguien lo comprobó (verificacion). null = sin confirmar: no se preguntó, no se sabe, lo leyó la IA o es el No que ponía el formulario (automatico). Nunca se deduce por cuántas veces llama, y vale solo para esa llamada.',
      'inmuebles_busqueda' => 'consultado, cotizados y entregados van aparte. tipo y barrio son los que quedaron en la tarea o la llamada; ficha es la del inmueble en esa fecha, y comprobada = false si aún no había historial (es la de hoy). entregados[].id_contrato es opaco y se repite si es el mismo contrato.',
      'sin_resultado' => 'Una tarea finalizada sin resultado conocido sale con resultado_busqueda.estado = por_aclarar.',
      'privacidad' => 'Solo gerencia. Sin nombres, teléfonos, correos, direcciones ni observaciones.',
    ];
  }
}
