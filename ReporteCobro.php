<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';
require_once __DIR__ . '/PlazosControlServicios.php';

/**
 * GET reportes/cobro?year=Y
 * Gestión de cobro de Gestión contractual (módulo Cartera › Gestiones de cobro del panel inmobiliario,
 * control-servicios-inmobiliarios):
 *
 * - Gestiones: wp_jet_cct_gestiones_cobro (una fila por contrato gestionado: fecha unix, id_empleado, id_contrato,
 *   tipo_gestion Canon / Administración / Servicios públicos). La «Notificación informativa de fecha de pago» es un
 *   recordatorio masivo, no una gestión de cobro: va aparte (`r`).
 * - Deudas: el auxiliar 1380 que se importa al panel (wp_scm_collection_portfolio + wp_scm_collection_events). Una deuda
 *   (episodio) empieza cuando un auxiliar reporta saldo pendiente (debt_detected, o un saldo manual positivo) y termina
 *   cuando otro ya no lo reporta (payment_received, o saldo manual ≤ 0). Las fechas son las de la importación del
 *   auxiliar. Se escala a prejurídico (aviso o carta prejurídica) o a siniestro (aviso a la aseguradora o etapa).
 *   Recuperado = lo que bajó el saldo dentro de la deuda (abonos y pago final).
 * - Deudores hoy: cuentas actuales con deuda, su etapa, su antigüedad y su última gestión.
 */
class ReporteCobro
{
  const TOL = 0.005;
  const RECORDATORIO = 'notificacion informativa de fecha de pago';
  const ORDEN_ETAPA = ['' => 0, 'prejuridico' => 1, 'siniestro' => 2];

  private static function filas(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) return [];
    $out = [];
    while ($row = $res->fetch_assoc()) $out[] = $row;
    return $out;
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $hay = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $hay[$c['Field']] = true;
    return $hay;
  }

  private static function select(array $hay, array $columnas, string $alias): string
  {
    return implode(', ', array_map(fn ($c) => isset($hay[$c]) ? "{$alias}.`{$c}`" : "NULL AS `{$c}`", $columnas));
  }

  /**
   * Usuarios de WordPress (autores de gestiones sin id_empleado) → [ [usuario => id_empleado], [usuario => nombre] ].
   * Primero por una columna de usuario en funcionarios; si no, por el nombre del usuario igual al del funcionario.
   */
  private static function resolverAutores(mysqli $db, array $usuarios): array
  {
    $aEmp = [];
    $nombres = [];
    $usuarios = array_values(array_filter(array_map('intval', $usuarios)));
    if (!$usuarios) return [$aEmp, $nombres];
    $lista = implode(',', $usuarios);
    $func = DB_PREFIX . 'jet_cct_funcionarios';
    $hayFunc = self::existe($db, $func);
    $colsFunc = $hayFunc ? self::columnas($db, $func) : [];
    foreach (['id_usuario', 'user_id', 'wp_user_id', '_ID'] as $col) {
      if (!isset($colsFunc[$col])) continue;
      foreach (self::filas($db, "SELECT CAST(`{$col}` AS UNSIGNED) AS u, TRIM(id_empleado) AS id FROM `{$func}` WHERE CAST(`{$col}` AS UNSIGNED) IN ({$lista}) AND TRIM(COALESCE(id_empleado, '')) <> ''") as $f) {
        if (!isset($aEmp[(string) $f['u']])) $aEmp[(string) $f['u']] = (string) $f['id'];
      }
    }
    $users = DB_PREFIX . 'users';
    if (self::existe($db, $users)) {
      foreach (self::filas($db, "SELECT ID, display_name FROM `{$users}` WHERE ID IN ({$lista})") as $u) {
        $nombres[(string) $u['ID']] = trim((string) $u['display_name']);
      }
    }
    $faltan = array_diff_key($nombres, $aEmp);
    if ($faltan && $hayFunc) {
      $porNombre = [];
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, nombre FROM `{$func}` WHERE TRIM(COALESCE(id_empleado, '')) <> ''") as $f) {
        $porNombre[self::clave($f['nombre'])] = (string) $f['id'];
      }
      foreach ($faltan as $u => $n) {
        if (isset($porNombre[self::clave($n)])) $aEmp[$u] = $porNombre[self::clave($n)];
      }
    }
    return [$aEmp, $nombres];
  }

  public static function clave(?string $t): string
  {
    $t = mb_strtolower(trim((string) $t), 'UTF-8');
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/\s+/', ' ', $t));
  }

  /** canon | admin | servicios | otro (como managementTypeLabel del panel). */
  public static function tipo(?string $t): string
  {
    $k = self::clave($t);
    if ($k === '') return 'canon';
    if (strpos($k, 'servicio') !== false) return 'servicios';
    if (strpos($k, 'admin') !== false) return 'admin';
    if (strpos($k, 'canon') !== false) return 'canon';
    return 'otro';
  }

  public static function esRecordatorio(?string $obs): bool
  {
    return strpos(self::clave($obs), self::RECORDATORIO) === 0;
  }

  /** Fecha de la gestión: `fecha` (unix) o, si no hay, la creación. */
  public static function fechaGestion(array $g): ?int
  {
    return SkcColombiaBusinessCalendar::timestamp($g['fecha'] ?? null) ?? SkcColombiaBusinessCalendar::timestamp($g['cct_created'] ?? null);
  }

  private static function mayorEtapa(string $a, string $b): string
  {
    return (self::ORDEN_ETAPA[$b] ?? 0) > (self::ORDEN_ETAPA[$a] ?? 0) ? $b : $a;
  }

  /**
   * Etapa de un deudor hoy: la del auxiliar o la de su deuda abierta, la mayor.
   * En el panel la etapa casi nunca se cambia; el aviso a la aseguradora o la carta prejurídica también escalan.
   */
  public static function etapaHoy(string $etapaCartera, string $escDeuda): string
  {
    $cartera = in_array($etapaCartera, ['prejuridico', 'siniestro'], true) ? $etapaCartera : '';
    return self::mayorEtapa($cartera, $escDeuda) ?: 'normal';
  }

  /** Etapa a la que escala un evento ('' si no escala). */
  public static function etapaDeEvento(string $tipo, string $notas): string
  {
    if ($tipo === 'siniestro_notificado') return 'siniestro';
    if ($tipo === 'letter_sent_prejuridico' || $tipo === 'letter_generated_prejuridico') return 'prejuridico';
    if ($tipo === 'stage_changed') {
      $n = self::clave($notas);
      if (strpos($n, 'siniestro') !== false) return 'siniestro';
      if (strpos($n, 'prejur') !== false) return 'prejuridico';
    }
    return '';
  }

  /**
   * Deudas (episodios) de una cuenta a partir de sus eventos en orden.
   * @param array $eventos [{ t, pb, b, ts, n, imp }] (tipo, saldo anterior, saldo, unix, notas, import_id)
   * @param array|null $actual fila de la cartera hoy (status, balance, collection_stage)
   * @return array [{ d0, saldo, max, rec, fin, esc, hoy, h }]
   */
  public static function episodios(array $eventos, ?array $actual = null, int $primeraImportacion = 0): array
  {
    $out = [];
    $ab = null;
    foreach ($eventos as $e) {
      $t = (string) $e['t'];
      $b = $e['b'] === null || $e['b'] === '' ? null : (float) $e['b'];
      $pb = $e['pb'] === null || $e['pb'] === '' ? null : (float) $e['pb'];
      $ts = (int) $e['ts'];
      $empieza = $t === 'debt_detected'
        || ($t === 'manual_balance' && $b !== null && $b > self::TOL && ($pb === null || $pb <= self::TOL));
      if ($ab === null) {
        if ($empieza && $b !== null && $b > self::TOL) {
          $imp = (int) ($e['imp'] ?? 0);
          $ab = ['d0' => $ts, 'saldo' => $b, 'max' => $b, 'ult' => $b, 'rec' => 0.0, 'fin' => null, 'esc' => '', 'h' => $primeraImportacion > 0 && $imp === $primeraImportacion];
        }
        continue;
      }
      $ab['esc'] = self::mayorEtapa($ab['esc'], self::etapaDeEvento($t, (string) ($e['n'] ?? '')));
      if (in_array($t, ['balance_updated', 'manual_balance', 'payment_received'], true)) {
        if ($b !== null) {
          if ($b < $ab['ult']) $ab['rec'] += $ab['ult'] - max($b, 0.0);
          if ($b > $ab['max']) $ab['max'] = $b;
          $ab['ult'] = $b;
        } elseif ($t === 'payment_received') {
          $ab['rec'] += max($ab['ult'], 0.0);
          $ab['ult'] = 0.0;
        }
        if ($t === 'payment_received' || ($b !== null && $b <= self::TOL)) {
          $ab['fin'] = $ts;
          $out[] = $ab;
          $ab = null;
        }
      }
    }
    if ($ab !== null) {
      if (is_array($actual) && (string) ($actual['status'] ?? '') === 'deuda') {
        $ab['esc'] = self::mayorEtapa($ab['esc'], in_array($actual['collection_stage'] ?? '', ['prejuridico', 'siniestro'], true) ? (string) $actual['collection_stage'] : '');
        if (($actual['balance'] ?? null) !== null) {
          $hoy = (float) $actual['balance'];
          if ($hoy < $ab['ult']) $ab['rec'] += $ab['ult'] - max($hoy, 0.0);
          if ($hoy > $ab['max']) $ab['max'] = $hoy;
          $ab['ult'] = $hoy;
        }
      }
      $out[] = $ab;
    }
    return array_map(function ($a) {
      $a['hoy'] = $a['fin'] === null ? $a['ult'] : 0.0;
      unset($a['ult']);
      return $a;
    }, $out);
  }

  /** Gestiones de una deuda: las de su contrato entre la detección y el pago (o hoy). [ts, emp] ordenadas. */
  public static function gestionesDe(array $gestiones, int $d0, ?int $fin, int $ahora): array
  {
    $hasta = $fin ?? $ahora;
    return array_values(array_filter($gestiones, fn ($g) => $g[0] >= $d0 && $g[0] <= $hasta));
  }

  public static function estadisticas(): void
  {
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $ahora = time();
    $zona = new DateTimeZone('America/Bogota');
    $inicioAnio = (new DateTimeImmutable("{$year}-01-01 00:00:00", $zona))->getTimestamp();
    $finAnio = (new DateTimeImmutable(($year + 1) . '-01-01 00:00:00', $zona))->getTimestamp();
    $ym = fn (int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone($zona);
    $diag = [];

    // ---- Cartera del auxiliar 1380 (si el módulo ya existe en la base).
    $tPort = DB_PREFIX . 'scm_collection_portfolio';
    $tEv = DB_PREFIX . 'scm_collection_events';
    $tImp = DB_PREFIX . 'scm_collection_imports';
    $hayCartera = self::existe($db, $tPort) && self::existe($db, $tEv);
    $cuentas = [];
    $eventosPor = [];
    $importaciones = [];
    if ($hayCartera) {
      if (self::existe($db, $tImp)) {
        $importaciones = self::filas($db, "SELECT id, source_date, uploaded_at, debtors, total_balance FROM `{$tImp}` ORDER BY id ASC");
      }
      foreach (self::filas($db, "SELECT id, contract_id, contract_number, property_code, status, balance, collection_stage, is_current, match_status FROM `{$tPort}`") as $p) {
        $cuentas[(int) $p['id']] = $p;
      }
      $res = $db->query("SELECT portfolio_id, import_id, event_type, previous_balance, balance, notes, created_at FROM `{$tEv}` ORDER BY portfolio_id ASC, created_at ASC, id ASC");
      if ($res) {
        while ($e = $res->fetch_assoc()) {
          $ts = SkcColombiaBusinessCalendar::timestamp($e['created_at']);
          if ($ts === null) continue;
          $eventosPor[(int) $e['portfolio_id']][] = ['t' => (string) $e['event_type'], 'pb' => $e['previous_balance'], 'b' => $e['balance'], 'ts' => $ts, 'n' => (string) $e['notes'], 'imp' => (int) $e['import_id']];
        }
      }
    }
    $primera = $importaciones ? (int) $importaciones[0]['id'] : 0;
    $episodios = [];
    foreach ($eventosPor as $pid => $evs) {
      $c = $cuentas[$pid] ?? null;
      foreach (self::episodios($evs, $c, $primera) as $ep) {
        $ep['pid'] = $pid;
        $ep['c'] = (int) ($c['contract_id'] ?? 0);
        $episodios[] = $ep;
      }
    }

    // ---- Gestiones de cobro: desde la deuda más antigua que haga falta (o el año pedido).
    $desde = $inicioAnio;
    foreach ($episodios as $ep) if ($ep['fin'] === null || $ep['d0'] < $finAnio) $desde = min($desde, $ep['d0']);
    $tG = DB_PREFIX . 'jet_cct_gestiones_cobro';
    $gestionesAnio = [];
    $porContrato = [];
    $nG = 0;
    $autores = [];
    if (self::existe($db, $tG)) {
      $hay = self::columnas($db, $tG);
      $fechaSql = $ym($desde)->format('Y-m-d H:i:s');
      $cond = [];
      if (isset($hay['cct_created'])) $cond[] = "g.`cct_created` >= '{$fechaSql}'";
      if (isset($hay['fecha'])) $cond[] = "(g.`fecha` REGEXP '^[0-9]{9,13}$' AND CAST(g.`fecha` AS UNSIGNED) >= {$desde})";
      $where = isset($hay['cct_status']) ? "LOWER(TRIM(COALESCE(g.`cct_status`, 'publish'))) = 'publish'" : '1=1';
      if ($cond) $where .= ' AND (' . implode(' OR ', $cond) . ')';
      $res = $db->query("SELECT " . self::select($hay, ['fecha', 'cct_created', 'id_empleado', 'cct_author_id', 'id_contrato', 'tipo_gestion', 'observacion'], 'g') . " FROM `{$tG}` g WHERE {$where}", MYSQLI_USE_RESULT);
      if ($res) {
        while ($g = $res->fetch_assoc()) {
          $ts = self::fechaGestion($g);
          if ($ts === null || $ts < $desde) continue;
          $nG++;
          $emp = trim((string) ($g['id_empleado'] ?? ''));
          if ($emp === '' || $emp === '0') {
            // Sin id_empleado: el autor es un usuario de WordPress, no un id de empleado.
            $autor = trim((string) ($g['cct_author_id'] ?? ''));
            $emp = $autor !== '' && $autor !== '0' ? 'u:' . $autor : '';
            if ($emp !== '') $autores[$autor] = true;
          }
          $con = (int) preg_replace('/\D+/', '', (string) ($g['id_contrato'] ?? ''));
          $rec = self::esRecordatorio($g['observacion'] ?? '');
          if ($ts >= $inicioAnio && $ts < $finAnio) {
            // [mes, funcionario, contrato, tipo, recordatorio]
            $gestionesAnio[] = [(int) $ym($ts)->format('n'), $emp, $con, self::tipo($g['tipo_gestion'] ?? ''), $rec ? 1 : 0];
          }
          if (!$rec && $con > 0) $porContrato[$con][] = [$ts, $emp];
        }
        $res->free();
      }
    }
    // Autores de WordPress → su id de empleado (o su nombre, si no está en funcionarios).
    $nombreAutor = [];
    if ($autores) {
      [$aEmp, $nombreAutor] = self::resolverAutores($db, array_keys($autores));
      $mapa = function ($e) use ($aEmp) {
        return strncmp($e, 'u:', 2) === 0 && isset($aEmp[substr($e, 2)]) ? $aEmp[substr($e, 2)] : $e;
      };
      foreach ($gestionesAnio as &$g) $g[1] = $mapa($g[1]);
      unset($g);
      foreach ($porContrato as &$lista) foreach ($lista as &$x) $x[1] = $mapa($x[1]);
      unset($lista, $x);
    }
    foreach ($porContrato as &$lista) usort($lista, fn ($a, $b) => $a[0] <=> $b[0]);
    unset($lista);

    // ---- Deudas detectadas en el año (por mes de detección).
    $deudas = [];
    foreach ($episodios as $ep) {
      if ($ep['d0'] < $inicioAnio || $ep['d0'] >= $finAnio || $ep['c'] <= 0) continue;
      $gs = self::gestionesDe($porContrato[$ep['c']] ?? [], $ep['d0'], $ep['fin'], $ahora);
      $deudas[] = [
        'id' => $ep['pid'],
        'm' => (int) $ym($ep['d0'])->format('n'),
        'emp' => $gs ? $gs[0][1] : '',
        'saldo' => round($ep['saldo']),
        'max' => round($ep['max']),
        'rec' => round($ep['rec']),
        'hoy' => round($ep['hoy']),
        'pagada' => $ep['fin'] !== null,
        'esc' => $ep['esc'],
        'ng' => count($gs),
        'dg' => $gs ? PlazosControlServicios::diasCalendario($ep['d0'], $gs[0][0]) : null,
        'dp' => $ep['fin'] !== null ? PlazosControlServicios::diasCalendario($ep['d0'], $ep['fin']) : null,
        'de' => $ep['fin'] === null ? PlazosControlServicios::diasCalendario($ep['d0'], $ahora) : null,
        'h' => $ep['h'],
      ];
    }

    // ---- Deudores hoy (foto): cuentas actuales con deuda y contrato.
    $abiertoPor = [];
    foreach ($episodios as $ep) if ($ep['fin'] === null) $abiertoPor[$ep['pid']] = $ep;
    $hoy = ['total' => 0, 'saldo' => 0, 'normal' => 0, 'prejuridico' => 0, 'siniestro' => 0, 'saldo_prejuridico' => 0, 'saldo_siniestro' => 0,
      'sin_gestion' => 0, 'sin_gestion_30' => 0, 'mas_90' => 0, 'heredadas' => 0, 'sin_cruce' => 0, 'saldo_sin_cruce' => 0, 'por_funcionario' => [], 'mayores' => []];
    $lista = [];
    foreach ($cuentas as $pid => $c) {
      if ((int) $c['is_current'] !== 1) continue;
      $saldo = (float) ($c['balance'] ?? 0);
      if ((string) $c['status'] === 'sin_contrato') {
        if ($saldo > self::TOL) {
          $hoy['sin_cruce']++;
          $hoy['saldo_sin_cruce'] += $saldo;
        }
        continue;
      }
      if ((string) $c['status'] !== 'deuda' || (int) $c['contract_id'] <= 0) continue;
      $ep = $abiertoPor[$pid] ?? null;
      $etapa = self::etapaHoy((string) ($c['collection_stage'] ?? ''), (string) ($ep['esc'] ?? ''));
      $d0 = $ep['d0'] ?? null;
      $gs = $porContrato[(int) $c['contract_id']] ?? [];
      $ult = $gs ? $gs[count($gs) - 1] : null;
      $gDesde = $d0 !== null ? self::gestionesDe($gs, $d0, null, $ahora) : $gs;
      $dias = $d0 !== null ? PlazosControlServicios::diasCalendario($d0, $ahora) : null;
      $sinG = $ult ? PlazosControlServicios::diasCalendario($ult[0], $ahora) : null;
      $hoy['total']++;
      $hoy['saldo'] += $saldo;
      $hoy[$etapa]++;
      if ($etapa !== 'normal') $hoy['saldo_' . $etapa] += $saldo;
      if (!$gDesde) $hoy['sin_gestion']++;
      if ($sinG === null || $sinG > 30) $hoy['sin_gestion_30']++;
      if ($dias !== null && $dias > 90) $hoy['mas_90']++;
      if (!empty($ep['h'])) $hoy['heredadas']++;
      $emp = $ult[1] ?? '';
      if (!isset($hoy['por_funcionario'][$emp])) $hoy['por_funcionario'][$emp] = ['id' => $emp, 'total' => 0, 'saldo' => 0, 'sin_gestion_30' => 0];
      $hoy['por_funcionario'][$emp]['total']++;
      $hoy['por_funcionario'][$emp]['saldo'] += round($saldo);
      if ($sinG === null || $sinG > 30) $hoy['por_funcionario'][$emp]['sin_gestion_30']++;
      $lista[] = ['contrato' => trim((string) ($c['contract_number'] ?? '')), 'inmueble' => trim((string) ($c['property_code'] ?? '')), 'saldo' => round($saldo), 'etapa' => $etapa, 'dias' => $dias, 'h' => !empty($ep['h']), 'sin_gestion' => $sinG, 'emp' => $emp];
    }
    usort($lista, fn ($a, $b) => $b['saldo'] <=> $a['saldo']);
    $hoy['mayores'] = array_slice($lista, 0, 30);
    $hoy['por_funcionario'] = array_values($hoy['por_funcionario']);
    foreach (['saldo', 'saldo_prejuridico', 'saldo_siniestro', 'saldo_sin_cruce'] as $k) $hoy[$k] = round($hoy[$k]);

    // ---- Nombres.
    $ids = [];
    foreach ($gestionesAnio as $g) if ($g[1] !== '') $ids[$g[1]] = true;
    foreach ($deudas as $d) if ($d['emp'] !== '') $ids[$d['emp']] = true;
    foreach ($hoy['por_funcionario'] as $f) if ($f['id'] !== '') $ids[$f['id']] = true;
    $funcionarios = [];
    if ($ids) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $enLista = implode(',', array_map(fn ($i) => "'" . $db->real_escape_string((string) $i) . "'", array_keys($ids)));
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM `{$func}` WHERE TRIM(id_empleado) IN ({$enLista}) GROUP BY TRIM(id_empleado)") as $f) {
        $funcionarios[] = ['id' => (string) $f['id'], 'nombre' => trim((string) $f['nombre'])];
      }
      foreach ($ids as $i => $_) {
        if (strncmp((string) $i, 'u:', 2) === 0 && isset($nombreAutor[substr((string) $i, 2)])) {
          $funcionarios[] = ['id' => (string) $i, 'nombre' => $nombreAutor[substr((string) $i, 2)]];
        }
      }
    }

    $ultima = $importaciones ? $importaciones[count($importaciones) - 1] : null;
    json([
      'success' => true,
      'year' => $year,
      'version' => 1,
      'cartera' => $hayCartera,
      'importaciones' => [
        'total' => count($importaciones),
        'primera' => $importaciones ? (string) $importaciones[0]['uploaded_at'] : null,
        'ultima' => $ultima ? (string) $ultima['uploaded_at'] : null,
        'corte_ultima' => $ultima ? (string) $ultima['source_date'] : null,
        'del_anio' => count(array_filter($importaciones, function ($i) use ($year) { return substr((string) $i['uploaded_at'], 0, 4) === (string) $year; })),
      ],
      'gestiones' => $gestionesAnio,
      'deudas' => $deudas,
      'hoy' => $hoy,
      'funcionarios' => $funcionarios,
      'diagnostico' => ['gestiones_leidas' => $nG, 'cuentas' => count($cuentas), 'eventos' => array_sum(array_map('count', $eventosPor)), 'deudas_total' => count($episodios)],
    ]);
  }
}
