<?php
// ClubPphPiloto.php - Piloto de revisión del Club PPH y revista Esencia: solo totales (SKC Red 04, puntos 2 y 3).
//
// Lo agrega ReporteClubPPH.php a GET reportes/club-pph como «piloto». Se cuenta solo aquí: el panel comercial anota y no calcula
// los indicadores.
//
// Lee del panel (un cambio de columnas, resultados o reglas va en los dos):
//   - wp_scm_pph_cohort, wp_scm_pph_reviews y wp_scm_pph_pilot_log (AllyPilot.php): la lista fija, las revisiones y las horas.
//   - wp_scm_contact_permissions y wp_scm_contact_restrictions (MagazinePreference.php): quién aceptó o rechazó la revista.
//   - skc_notification_queue: los mensajes que salieron a los aliados de la lista.
//
// Reglas:
//   - Abrir una ficha no la revisa: solo cuenta una revisión guardada que nadie quitó. Cada ficha cuenta una vez.
//   - Las horas cuentan cuando otra persona las confirmó. Jornada: una persona en un día con horas confirmadas.
//   - Una persona con dos fichas cuenta una vez, si alguien las anotó como repetidas o tienen el mismo documento.
//   - Aceptar la revista exige prueba. Decir que no vale lo mismo que decir que sí; ninguna es meta.
//   - Sin denominador o sin fuente, el valor es null y dice por qué. Nunca cero.

require_once __DIR__ . '/ClubPphFicha.php';

class ClubPphPiloto
{
  const DIAS = 30;
  const REFERENCIA_JORNADA = 12;
  const RESUELTAS = ['resuelta', 'repetida', 'salio'];
  const RESULTADOS = ['resuelta', 'pendiente', 'no_contactable', 'repetida', 'salio'];
  // Clase de cada motivo de ContactRestrictions::REASONS.
  const CLASES = ['no_publicidad' => 'publicidad', 'revoca' => 'publicidad', 'supresion' => 'todo', 'equivocado' => 'destino', 'ahora_no' => 'pausa', 'sin_respuesta' => 'pausa', 'duda' => 'todo', 'fallecio' => 'todo', 'especial' => 'todo'];
  // Pruebas que valen si gerencia no ha cambiado Permisos de publicidad (ContactPolicy::DEFAULTS).
  const PRUEBAS = ['escrito', 'formulario', 'correo', 'mensaje', 'grabacion'];

  // ======================================================================
  //  Filas vigentes
  // ======================================================================

  /** Revisiones sin las que se quitaron, en orden. */
  public static function revisiones(array $filas): array
  {
    $quitadas = array_column(array_filter($filas, fn($f) => $f['resultado'] === 'anulada'), 'id', 'id_revision');
    return array_values(array_filter($filas, fn($f) => $f['resultado'] !== 'anulada' && !isset($quitadas[$f['id']])));
  }

  /** Lo último que dijo cada aliado de cada dato, para ClubPphFicha::evaluar. */
  public static function respuestas(array $revisiones): array
  {
    $out = [];
    foreach (self::revisiones($revisiones) as $r) foreach ((array) json_decode((string) $r['campos'], true) as $k => $v) if (is_array($v)) $out[(int) $r['id_aliado']][$k] = [(string) ($v[0] ?? ''), (string) ($v[1] ?? '')];
    return $out;
  }

  /** Lo último de cada persona y día, con si otra persona lo confirmó: «persona|día» => [horas, confirmada]. */
  public static function horas(array $registro): array
  {
    $h = [];
    foreach ($registro as $r) {
      if ($r['accion'] === 'horas') $h[$r['id_empleado'] . '|' . date('Y-m-d', (int) $r['dia'])] = ['id' => (int) $r['id'], 'horas' => (float) $r['horas'], 'confirmada' => false];
      elseif ($r['accion'] === 'confirma') foreach ($h as $k => $x) if ($x['id'] === (int) $r['id_registro']) $h[$k]['confirmada'] = true;
    }
    return array_filter($h, fn($x) => $x['horas'] > 0);
  }

  // ======================================================================
  //  Contacto: igual que ContactRestrictions, ContactPermissions y MagazinePreference del panel
  // ======================================================================

  private static function telefono($v): string
  {
    $d = (string) preg_replace('/\D+/', '', (string) $v);
    return strlen($d) >= 7 ? substr($d, -10) : '';
  }

  private static function correo($v): string
  {
    $c = mb_strtolower(trim((string) $v), 'UTF-8');
    return filter_var($c, FILTER_VALIDATE_EMAIL) !== false ? $c : '';
  }

  private static function documento($v): string
  {
    $d = (string) preg_replace('/\D+/', '', (string) $v);
    return strlen($d) >= 5 && strlen($d) <= 15 ? $d : '';
  }

  private static function lista($v): array
  {
    return array_values(array_filter(explode(',', (string) $v), 'strlen'));
  }

  /** Filas vigentes y por qué dato se encuentran. $quita: acción que deja otra sin valor; $de: columna con el id. */
  private static function indice(array $filas, string $quita, string $de, array $columnas): array
  {
    $sin = [];
    foreach ($filas as $f) if ($f['accion'] === $quita) $sin[(int) $f[$de]] = true;
    $i = array_fill_keys($columnas, []);
    foreach ($filas as $f) {
      if ($f['accion'] === $quita || isset($sin[(int) $f['id']])) continue;
      foreach ($columnas as $c) foreach (self::lista($f[$c]) as $v) $i[$c][$v][] = $f;
    }
    return $i;
  }

  /** Restricciones de una persona: [fila, por el celular, por el correo]. */
  private static function restricciones(array $f, array $indice): array
  {
    $out = [];
    foreach (['celulares' => self::telefono($f['telefono']), 'correos' => self::correo($f['correo']), 'documentos' => self::documento($f['documento'])] as $c => $v) {
      foreach ($v === '' ? [] : ($indice[$c][$v] ?? []) as $r) { $out[$r['id']] = $out[$r['id']] ?? ['fila' => $r, 'por' => []]; $out[$r['id']]['por'][] = $c; }
    }
    ksort($out);
    return $out;
  }

  /** ¿Algo impide del todo ese canal? (no es de la persona, falleció, dato en duda…) */
  private static function impedido(array $restricciones, string $canal): bool
  {
    foreach ($restricciones as $r) {
      $clase = self::CLASES[$r['fila']['motivo']] ?? 'todo';
      if ($clase === 'todo' || ($clase === 'destino' && in_array($canal === 'email' ? 'correos' : 'celulares', $r['por'], true))) return true;
    }
    return false;
  }

  /** sin_decision, acepta, no_acepta o revocada, y si hoy se le puede enviar por algún medio digital. */
  public static function revista(array $f, array $permisos, array $restricciones, array $pruebas): array
  {
    $acepto = $digital = [];
    foreach (['celulares' => self::telefono($f['telefono']), 'correos' => self::correo($f['correo'])] as $c => $v) {
      foreach ($v === '' ? [] : ($permisos[$c][$v] ?? []) as $p) {
        if (!in_array($p['prueba'], $pruebas, true) || !in_array('esencia', self::lista($p['finalidades']), true)) continue;
        foreach (self::lista($p['canales']) as $canal) {
          if (($canal === 'email' ? self::correo($f['correo']) : self::telefono($f['telefono'])) === '') continue;
          $acepto[$canal] = true;
          // «Impresa» no autoriza a enviársela por un mensaje, y el permiso vale solo para el dato que quedó en él.
          if (($p['formato'] ?? '') !== 'impresa' && ($canal === 'email') === ($c === 'correos')) $digital[$canal] = true;
        }
      }
    }
    $negativa = null;
    $abierta = $enviable = false;
    foreach (['whatsapp', 'email'] as $canal) {
      $freno = null;
      foreach ($restricciones as $r) {
        $x = $r['fila'];
        $clase = self::CLASES[$x['motivo']] ?? 'todo';
        if ($clase === 'destino' && !in_array($canal === 'email' ? 'correos' : 'celulares', $r['por'], true)) continue;
        if (in_array($clase, ['publicidad', 'pausa'], true) && (($x['canales'] !== '' && !in_array($canal, self::lista($x['canales']), true)) || ($x['finalidades'] !== '' && !in_array('esencia', self::lista($x['finalidades']), true)))) continue;
        $total = in_array($clase, ['todo', 'destino'], true);
        if ($freno === null || ($total && !$freno['total'])) $freno = ['motivo' => $x['motivo'], 'clase' => $clase, 'total' => $total];
      }
      if ($freno === null) {
        $abierta = $abierta || isset($acepto[$canal]);
        $enviable = $enviable || isset($digital[$canal]);
      } elseif ($negativa === null && ($freno['clase'] === 'publicidad' || $freno['motivo'] === 'supresion')) $negativa = $freno['motivo'];
    }
    $estado = $abierta ? 'acepta' : ($negativa !== null ? ($negativa === 'revoca' || $acepto ? 'revocada' : 'no_acepta') : ($acepto ? 'acepta' : 'sin_decision'));
    return ['estado' => $estado, 'enviable' => $estado === 'acepta' && $enviable];
  }

  // ======================================================================
  //  Resumen (sin base de datos; tests/ClubPphPilotoTest.php)
  // ======================================================================

  private static function indicador(string $clave, string $nombre, string $formula, $num, $den, ?float $valor, array $mas): array
  {
    return ['clave' => $clave, 'nombre' => $nombre, 'formula' => $formula, 'numerador' => $num, 'denominador' => $den, 'valor' => $valor, 'estado' => $valor === null ? 'sin_evaluar' : 'medido', 'motivo' => $valor === null ? ($mas['motivo'] ?? 'Sin fuente.') : null] + $mas;
  }

  /**
   * @param array $d lista (wp_scm_pph_cohort), revisiones, registro (wp_scm_pph_pilot_log), fichas (id => fila del Club), permisos,
   *   restricciones, pruebas (las que valen) y envios ([['destino', 'fecha', 'revisada']]: publicidad que ya salió)
   * @param bool $exacto con sesión de Reportes: sin proteger los grupos de menos de 5
   */
  public static function resumen(array $d, int $ahora, bool $exacto = false): ?array
  {
    if (!$d['lista']) return null;
    $ids = array_map('intval', array_column($d['lista'], 'id_aliado'));
    $total = count($ids);
    $revisiones = array_values(array_filter(self::revisiones($d['revisiones']), fn($r) => in_array((int) $r['id_aliado'], $ids, true)));
    $primera = $ultima = [];
    foreach ($revisiones as $r) { $primera[(int) $r['id_aliado']] = $primera[(int) $r['id_aliado']] ?? $r; $ultima[(int) $r['id_aliado']] = $r; }
    $inicio = 0;
    foreach ($d['registro'] as $r) if ($r['accion'] === 'inicio') $inicio = (int) $r['dia'];
    $empezo = $inicio > 0 && $inicio <= $ahora;
    $fin = $inicio + self::DIAS * 86400;
    $en = fn(string $resultado) => count(array_filter($ultima, fn($r) => $r['resultado'] === $resultado));
    $resueltas = count(array_filter($ultima, fn($r) => in_array($r['resultado'], self::RESUELTAS, true)));
    $protege = fn(int $n) => !$exacto && $n > 0 && $n < ClubPphFicha::MINIMO ? null : $n;
    // Si solo una cifra queda escondida se sabría restando las otras: se esconde también la siguiente más pequeña.
    $protegeGrupo = function (array $g) use ($protege): array {
      $estados = array_map($protege, array_slice($g, 0, 4, true));
      $vistos = array_filter($estados);
      if (count(array_filter($estados, 'is_null')) === 1 && $vistos) $estados[array_search(min($vistos), $vistos, true)] = null;
      return $estados + array_map($protege, $g);
    };

    // Personas: las fichas que alguien anotó como repetidas, o con el mismo documento, son una sola.
    $padre = [];
    $raiz = function (int $id) use (&$padre): int { while (isset($padre[$id])) $id = $padre[$id]; return $id; };
    $une = function (int $a, int $b) use (&$padre, $raiz): void { $a = $raiz($a); $b = $raiz($b); if ($a !== $b) $padre[max($a, $b)] = min($a, $b); };
    foreach ($ultima as $id => $r) if ($r['resultado'] === 'repetida' && (int) $r['repetida_de'] > 0) $une($id, (int) $r['repetida_de']);
    $docs = [];
    foreach ($ids as $id) {
      $doc = isset($d['fichas'][$id]) ? self::documento($d['fichas'][$id]['documento']) : '';
      if ($doc === '') continue;
      if (isset($docs[$doc])) $une($id, $docs[$doc]); else $docs[$doc] = $id;
    }

    $permisos = self::indice($d['permisos'], 'anula', 'id_autorizacion', ['celulares', 'correos']);
    $frenos = self::indice($d['restricciones'], 'levantar', 'id_restriccion', ['celulares', 'correos', 'documentos']);
    $activas = $confirmadas = [];
    $inactivas = $sinFicha = $noContactar = 0;
    $vacia = ['acepta' => 0, 'no_acepta' => 0, 'revocada' => 0, 'sin_decision' => 0, 'se_le_puede_enviar' => 0];
    $revista = ['lista' => $vacia, 'club' => $vacia];
    $deLaLista = array_flip($ids);
    foreach ($d['fichas'] as $id => $f) {
      $r = self::restricciones($f, $frenos);
      $e = self::revista($f, $permisos, $r, $d['pruebas']);
      foreach (isset($deLaLista[$id]) ? ['lista', 'club'] : ['club'] as $grupo) { $revista[$grupo][$e['estado']]++; if ($e['enviable']) $revista[$grupo]['se_le_puede_enviar']++; }
      if (!isset($deLaLista[$id])) continue;
      if (self::impedido($r, 'llamada')) $noContactar++;
      if (strtolower(trim((string) $f['activo'])) !== 'si') { $inactivas++; continue; }
      $activas[$raiz((int) $id)] = true;
      $u = $ultima[$id] ?? null;
      // El vínculo y el medio valen hasta la próxima revisión.
      if ($u && $u['resultado'] === 'resuelta' && $u['vinculo'] === 'sigue' && $u['canal'] !== '' && (int) $u['proxima'] > $ahora && !self::impedido($r, $u['canal'])) $confirmadas[$raiz((int) $id)] = true;
    }
    foreach ($ids as $id) if (!isset($d['fichas'][$id])) $sinFicha++;

    $horas = self::horas($d['registro']);
    $buenas = array_filter($horas, fn($h) => $h['confirmada']);
    $sumaHoras = round(array_sum(array_column($buenas, 'horas')), 2);
    $dia = fn($r) => $r['id_empleado'] . '|' . date('Y-m-d', (int) $r['fecha']);
    $enJornada = count(array_filter($primera, fn($r) => isset($buenas[$dia($r)])));
    $aTiempo = count(array_filter($primera, fn($r) => (int) $r['fecha'] < $fin));

    // Publicidad que ya les llegó desde que se guardó la lista.
    $desde = min(array_map(fn($f) => (int) $f['fecha'], $d['lista']));
    $destinos = [];
    foreach ($ids as $id) if (isset($d['fichas'][$id])) foreach ([self::telefono($d['fichas'][$id]['telefono']), self::correo($d['fichas'][$id]['correo'])] as $v) if ($v !== '') $destinos[$v] = true;
    $envios = array_filter($d['envios'], fn($e) => $e['fecha'] >= $desde && isset($destinos[strpos($e['destino'], '@') !== false ? self::correo($e['destino']) : self::telefono($e['destino'])]));
    $malos = count(array_filter($envios, fn($e) => !$e['revisada']));

    // Mes a mes, por la fecha en que se guardó cada cosa.
    $mes = [];
    $suma = function (int $t, string $k, $n = 1) use (&$mes): void { $m = date('Y-m', $t); $mes[$m] = $mes[$m] ?? ['revisadas' => 0, 'resueltas' => 0, 'horas_confirmadas' => 0, 'jornadas' => 0]; $mes[$m][$k] += $n; };
    foreach ($primera as $r) $suma((int) $r['fecha'], 'revisadas');
    foreach ($ultima as $r) if (in_array($r['resultado'], self::RESUELTAS, true)) $suma((int) $r['fecha'], 'resueltas');
    foreach ($buenas as $k => $h) { $t = strtotime(substr(strrchr($k, '|'), 1)); $suma($t, 'horas_confirmadas', $h['horas']); $suma($t, 'jornadas'); }
    ksort($mes);

    $grupos = [];
    foreach ($d['lista'] as $f) foreach (self::lista($f['grupos']) as $g) $grupos[$g] = ($grupos[$g] ?? 0) + 1;
    $sinInicio = $inicio === 0 ? 'Falta decir desde qué día cuenta el piloto.' : 'El piloto todavía no empieza.';
    $iso = fn(int $t) => (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
    return [
      'lista' => ['cohorte' => $d['lista'][0]['cohorte'], 'version' => (int) $d['lista'][0]['version'], 'fuente' => $d['lista'][0]['fuente'], 'guardada' => $iso($desde), 'inicio' => $inicio > 0 ? $iso($inicio) : null, 'fin' => $inicio > 0 ? $iso($fin - 1) : null,
        'fichas' => $total, 'por_grupo' => $grupos, 'nota' => 'Una ficha puede estar en dos grupos: no se suman.'],
      'avance' => ['revisadas' => count($primera), 'sin_revisar' => $total - count($primera), 'resueltas' => $resueltas, 'pendientes' => $en('pendiente'), 'no_contactables' => $en('no_contactable'), 'repetidas' => $en('repetida'), 'salieron_del_club' => $en('salio'),
        'activas' => $total - $inactivas - $sinFicha, 'inactivas' => $inactivas, 'ficha_eliminada' => $sinFicha, 'no_contactar' => $protege($noContactar), 'corregidas' => count(array_unique(array_column(array_filter($revisiones, fn($r) => $r['corregidos'] !== ''), 'id_aliado')))],
      'indicadores' => [
        self::indicador('eficacia', 'Eficacia', 'Fichas con revisión guardada en los ' . self::DIAS . ' días ÷ fichas de la lista', $empezo ? $aTiempo : null, $total, $empezo ? round($aTiempo / $total * 100, 1) : null,
          ['unidad' => '%', 'meta' => 100, 'meta_nota' => 'A los ' . self::DIAS . ' días. Propuesta de gerencia.', 'fuente' => 'Revisiones del panel comercial', 'motivo' => $sinInicio, 'fuera_de_plazo' => count($primera) - $aTiempo]),
        self::indicador('eficiencia', 'Eficiencia', 'Horas confirmadas ÷ fichas resueltas', $buenas ? $sumaHoras : null, $resueltas, $buenas && $resueltas ? round($sumaHoras / $resueltas, 2) : null,
          ['unidad' => 'horas por ficha', 'meta' => null, 'meta_nota' => 'La referencia sale de este piloto.', 'fuente' => 'Horas anotadas y confirmadas por otra persona', 'motivo' => $buenas ? 'Todavía no hay fichas resueltas.' : ($horas ? 'Hay horas sin confirmar.' : 'No hay horas anotadas.'), 'horas_por_confirmar' => round(array_sum(array_column(array_filter($horas, fn($h) => !$h['confirmada']), 'horas')), 2)]),
        self::indicador('productividad', 'Productividad', 'Fichas revisadas por primera vez en esas jornadas ÷ jornadas con horas confirmadas', $buenas ? $enJornada : null, count($buenas), $buenas ? round($enJornada / count($buenas), 1) : null,
          ['unidad' => 'fichas por jornada', 'meta' => self::REFERENCIA_JORNADA, 'meta_nota' => 'De gerencia: 221 fichas en 20 jornadas.', 'fuente' => 'Revisiones y horas confirmadas', 'motivo' => $horas ? 'Hay horas sin confirmar.' : 'No hay horas anotadas.']),
        self::indicador('efectividad', 'Efectividad', 'Aliados activos con dónde trabaja y medio confirmados ÷ aliados activos de la lista (personas, no fichas)', $empezo ? count($confirmadas) : null, count($activas), $empezo && $activas ? round(count($confirmadas) / count($activas) * 100, 1) : null,
          ['unidad' => '%', 'meta' => null, 'meta_nota' => 'Primero la línea de base; después se fija la meta.', 'fuente' => 'Última revisión vigente y Bajas y pausas', 'motivo' => $empezo ? 'No hay aliados activos en la lista.' : $sinInicio]),
      ],
      'control' => ['publicidad_enviada' => count($envios), 'sin_revision' => $malos, 'meta' => 0, 'cumple' => $malos === 0, 'desde' => $iso($desde), 'nota' => 'Publicidad que salió a los aliados de la lista. Con la revisión antes de enviar solo sale con autorización probada y sin bajas; sin_revision es lo que salió sin pasar por ella.'],
      'por_mes' => array_map(fn($m, $x) => ['mes' => $m] + $x + ['fichas_de_la_lista' => $total], array_keys($mes), array_values($mes)),
      'revista_esencia' => ['lista' => $protegeGrupo($revista['lista']), 'club' => $protegeGrupo($revista['club']), 'nota' => 'No es una meta: que no la quiera también es una respuesta. null: no se muestra, porque se sabría de menos de ' . ClubPphFicha::MINIMO . ' personas. Con sesión de Reportes salen todas.'],
    ];
  }

  // ======================================================================
  //  Lectura
  // ======================================================================

  public static function deLaRuta(mysqli $db, bool $conSesion = false): ?array
  {
    $hay = function (string $t) use ($db): bool { $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'"); return $r && $r->num_rows > 0; };
    $lee = function (string $sql) use ($db): array { $r = $db->query($sql); if (!$r) throw new RuntimeException('Error consultando el piloto del Club PPH.'); return fetch_all_assoc($r); };
    $t = fn(string $n) => DB_PREFIX . 'scm_' . $n;
    if (!$hay($t('pph_cohort'))) return null;
    // La lista vigente es la última que se guardó.
    $lista = $lee("SELECT cohorte, version, id_aliado, grupos, fuente, fecha FROM `{$t('pph_cohort')}` WHERE cohorte = (SELECT cohorte FROM `{$t('pph_cohort')}` ORDER BY id DESC LIMIT 1) ORDER BY id");
    if (!$lista) return null;
    $c = "'" . $db->real_escape_string($lista[0]['cohorte']) . "'";
    $permisos = [];
    if ($hay($t('contact_permissions'))) $permisos = $lee("SELECT * FROM `{$t('contact_permissions')}` ORDER BY id");
    $fichas = [];
    foreach ($lee('SELECT _ID, telefono, correo, documento, activo FROM `' . DB_PREFIX . "jet_cct_club_pph` WHERE COALESCE(cct_status, '') <> 'trash'") as $f) $fichas[(int) $f['_ID']] = $f;
    return self::resumen([
      'lista' => $lista,
      'revisiones' => $lee("SELECT * FROM `{$t('pph_reviews')}` WHERE cohorte = {$c} ORDER BY id"),
      'registro' => $lee("SELECT * FROM `{$t('pph_pilot_log')}` WHERE cohorte = {$c} ORDER BY id"),
      'fichas' => $fichas, 'permisos' => $permisos,
      'restricciones' => $hay($t('contact_restrictions')) ? $lee("SELECT id, accion, id_restriccion, motivo, canales, finalidades, celulares, correos, documentos FROM `{$t('contact_restrictions')}` ORDER BY id") : [],
      'pruebas' => self::pruebas($lee('SELECT valor FROM `' . DB_PREFIX . "jet_cct_confi_sistema` WHERE funcion = 'control_servicios_comerciales_config' ORDER BY _ID LIMIT 1")[0]['valor'] ?? ''),
      'envios' => $hay('skc_notification_queue') ? self::envios($lee("SELECT destination, sent_at, source_module, meta_json FROM skc_notification_queue WHERE status = 'sent' AND sent_at >= '" . gmdate('Y-m-d H:i:s', (int) $lista[0]['fecha']) . "' AND (source_module IN ('commercial_campaigns', 'commercial_notifications') OR project_code = 'gestor-actores')")) : [],
    ], time(), $conSesion);
  }

  /** Las pruebas que valen, de Permisos de publicidad del panel. */
  public static function pruebas(string $valor): array
  {
    $g = json_decode($valor, true);
    $p = is_array($g) ? ($g['commercial_contact_policy']['pruebas'] ?? null) : null;
    return is_array($p) ? array_values(array_diff(array_filter($p, 'is_string'), ['verbal'])) : self::PRUEBAS;
  }

  /** La publicidad, sin los avisos de servicio, y si pasó por la revisión antes de enviar. */
  public static function envios(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      $m = json_decode((string) $f['meta_json'], true) ?: [];
      if ($f['source_module'] === 'commercial_notifications' ? !empty($m['commercial_notifications']['servicio']) : ($m['gda']['categoria'] ?? '') === 'notif') continue;
      $out[] = ['destino' => (string) $f['destination'], 'fecha' => (int) strtotime($f['sent_at'] . ' UTC'), 'revisada' => !empty($m['gda']['revisada'])];
    }
    return $out;
  }
}
