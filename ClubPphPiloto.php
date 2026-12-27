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
require_once __DIR__ . '/PermisosContacto.php';

class ClubPphPiloto
{
  const DIAS = 30;
  const REFERENCIA_JORNADA = 12;
  const RESUELTAS = ['resuelta', 'repetida', 'salio'];
  const RESULTADOS = ['resuelta', 'pendiente', 'no_contactable', 'repetida', 'salio'];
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
  //  La revista: igual que MagazinePreference del panel
  // ======================================================================

  /** ¿Algo impide del todo ese canal? (no es de la persona, falleció, dato en duda…) */
  private static function impedido(array $restricciones, string $canal): bool
  {
    $x = PermisosContacto::freno($restricciones, $canal, '');
    return $x !== null && $x['total'];
  }

  /** sin_decision, acepta, no_acepta o revocada, y si hoy se le puede enviar por algún medio digital. */
  public static function revista(array $f, array $permisos, array $restricciones, array $pruebas): array
  {
    $a = PermisosContacto::acepto([PermisosContacto::telefono($f['telefono'])], [PermisosContacto::correo($f['correo'])], 'esencia', $permisos, $pruebas);
    $negativa = null;
    $abierta = $enviable = false;
    foreach (['whatsapp', 'email'] as $canal) {
      $freno = PermisosContacto::freno($restricciones, $canal, 'esencia');
      if ($freno === null) {
        $abierta = $abierta || isset($a['dijo'][$canal]);
        $enviable = $enviable || isset($a['enviable'][$canal]);
      } elseif ($negativa === null && ($freno['clase'] === 'publicidad' || $freno['motivo'] === 'supresion')) $negativa = $freno['motivo'];
    }
    $estado = $abierta ? 'acepta' : ($negativa !== null ? ($negativa === 'revoca' || $a['dijo'] ? 'revocada' : 'no_acepta') : ($a['dijo'] ? 'acepta' : 'sin_decision'));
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
      $doc = isset($d['fichas'][$id]) ? PermisosContacto::documento($d['fichas'][$id]['documento']) : '';
      if ($doc === '') continue;
      if (isset($docs[$doc])) $une($id, $docs[$doc]); else $docs[$doc] = $id;
    }

    $permisos = PermisosContacto::permisos($d['permisos']);
    $frenos = PermisosContacto::frenos($d['restricciones']);
    $activas = $confirmadas = [];
    $inactivas = $sinFicha = $noContactar = 0;
    $vacia = ['acepta' => 0, 'no_acepta' => 0, 'revocada' => 0, 'sin_decision' => 0, 'se_le_puede_enviar' => 0];
    $revista = ['lista' => $vacia, 'club' => $vacia];
    $deLaLista = array_flip($ids);
    foreach ($d['fichas'] as $id => $f) {
      $r = PermisosContacto::deLaPersona([PermisosContacto::telefono($f['telefono'])], [PermisosContacto::correo($f['correo'])], [PermisosContacto::documento($f['documento'])], $frenos);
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
    foreach ($ids as $id) if (isset($d['fichas'][$id])) foreach ([PermisosContacto::telefono($d['fichas'][$id]['telefono']), PermisosContacto::correo($d['fichas'][$id]['correo'])] as $v) if ($v !== '') $destinos[$v] = true;
    $envios = array_filter($d['envios'], fn($e) => $e['fecha'] >= $desde && isset($destinos[strpos($e['destino'], '@') !== false ? PermisosContacto::correo($e['destino']) : PermisosContacto::telefono($e['destino'])]));
    $malos = count(array_filter($envios, fn($e) => !$e['revisada']));

    // Mes a mes, por la fecha en que se guardó cada cosa.
    $mes = [];
    $suma = function (int $t, string $k, $n = 1) use (&$mes): void { $m = date('Y-m', $t); $mes[$m] = $mes[$m] ?? ['revisadas' => 0, 'resueltas' => 0, 'horas_confirmadas' => 0, 'jornadas' => 0]; $mes[$m][$k] += $n; };
    foreach ($primera as $r) $suma((int) $r['fecha'], 'revisadas');
    foreach ($ultima as $r) if (in_array($r['resultado'], self::RESUELTAS, true)) $suma((int) $r['fecha'], 'resueltas');
    foreach ($buenas as $k => $h) { $t = strtotime(substr(strrchr($k, '|'), 1)); $suma($t, 'horas_confirmadas', $h['horas']); $suma($t, 'jornadas'); }
    ksort($mes);

    $grupos = [];
    foreach ($d['lista'] as $f) foreach (PermisosContacto::lista($f['grupos']) as $g) $grupos[$g] = ($grupos[$g] ?? 0) + 1;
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
    $contacto = PermisosContacto::leer($db);
    $fichas = [];
    foreach ($lee('SELECT _ID, telefono, correo, documento, activo FROM `' . DB_PREFIX . "jet_cct_club_pph` WHERE COALESCE(cct_status, '') <> 'trash'") as $f) $fichas[(int) $f['_ID']] = $f;
    return self::resumen([
      'lista' => $lista,
      'revisiones' => $lee("SELECT * FROM `{$t('pph_reviews')}` WHERE cohorte = {$c} ORDER BY id"),
      'registro' => $lee("SELECT * FROM `{$t('pph_pilot_log')}` WHERE cohorte = {$c} ORDER BY id"),
      'fichas' => $fichas, 'permisos' => $contacto['permisos'], 'restricciones' => $contacto['restricciones'], 'pruebas' => $contacto['pruebas'],
      'envios' => $hay('skc_notification_queue') ? self::envios($lee("SELECT destination, sent_at, source_module, meta_json FROM skc_notification_queue WHERE status = 'sent' AND sent_at >= '" . gmdate('Y-m-d H:i:s', (int) $lista[0]['fecha']) . "' AND (source_module IN ('commercial_campaigns', 'commercial_notifications') OR project_code = 'gestor-actores')")) : [],
    ], time(), $conSesion);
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
