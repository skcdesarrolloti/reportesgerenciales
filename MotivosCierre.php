<?php
// MotivosCierre.php - Por qué se cierran, se desisten y se postergan las tareas comerciales, y cómo se validó. Solo lectura.
//
//   GET reportes/tickets/motivos?year=
//
// Es el mismo reporte del panel comercial (Reportes › Informes › Motivos de cierre y desistimiento, CommercialReasonsReport
// y TaskClosures::summary), por mes y funcionario para filtrar y comparar en Reportes gerenciales:
// - cierres: tareas comerciales cerradas en el año (fecha_cierre; las cerradas antes de que existiera, por su última
//   actividad: pa = 1), agrupadas por mes, funcionario, negocio, estado y motivo, con su código y su categoría.
// - postergadas: tareas que siguen postergadas hoy, por motivo (foto de hoy, no cambia con el año).
// - estudios: estudios rechazados y desistidos por su última modificación (motivo_rechazo, razon_desistido).
// - arriendo: cada cierre y postergación de una tarea de arriendo guardado con el formulario «¿Qué pasó con el cliente?»
//   (wp_scm_task_closures, desde el 21-dic-2026), con su soporte, si quedó por confirmar y lo que respondió el cliente en la
//   encuesta (sin número de tarea, para no ligar la respuesta a un cliente); por_confirmar trae las tareas pendientes de
//   confirmar sin la encuesta. entregadas_solas = tareas Entregado que cerró el acta de entrega sin el formulario (cuentan
//   como «Arrendó con nosotros»), solo desde que existe el formulario.
//
// Las categorías se calculan al leer, con las elegidas en el panel: cambiar la de un motivo reclasifica lo anterior.

require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/CalidadAtencion.php';

class MotivosCierre
{
  const VERSION = 1;

  // ======================================================================
  //  Reglas (sin base de datos; tests/MotivosCierreTest.php)
  // ======================================================================

  /** Suma filas iguales (mismas claves salvo n). */
  public static function agrupar(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      $n = (int) ($f['n'] ?? 1);
      unset($f['n']);
      $k = json_encode($f, JSON_UNESCAPED_UNICODE);
      if (!isset($out[$k])) $out[$k] = $f + ['n' => 0];
      $out[$k]['n'] += $n;
    }
    return array_values($out);
  }

  /** Una tarea cerrada → fila agregable. $lista: desistimiento si quedó Desistido, si no cierre. */
  public static function filaCierre(array $t, int $mes, array $elegidas): array
  {
    $estado = trim((string) $t['estado_comercial']);
    $motivo = trim((string) ($t['motivo_cierre'] ?? ''));
    $lista = $estado === 'Desistido' ? 'desistimiento' : 'cierre';
    return ['m' => $mes, 'emp' => trim((string) $t['id_empleado']), 'neg' => MotivosCatalogo::negocio((string) $t['tema_ayuda']), 'tema' => trim((string) $t['tema_ayuda']),
      'est' => $estado, 'mot' => $motivo, 'cod' => $motivo !== '' ? MotivosCatalogo::codigoMotivo($motivo) : null,
      'cat' => MotivosCatalogo::categoria($lista, $motivo, $elegidas), 'pa' => (int) ($t['_por_actividad'] ?? 0), 'n' => 1];
  }

  /** Un evento de wp_scm_task_closures con su encuesta (si la hay), sin número de tarea. */
  public static function evento(array $c, ?array $s, int $mes, array $elegidas, int $ahora): array
  {
    $pausa = $c['accion'] === 'postergacion';
    $motivo = trim((string) ($c['motivo'] ?? ''));
    $e = [
      'm' => $mes, 'emp' => trim((string) $c['id_empleado']), 'neg' => MotivosCatalogo::negocio((string) $c['tema']), 'acc' => (string) $c['accion'],
      'res' => (string) $c['resultado'] ?: null, 'mot' => $motivo ?: null,
      // Arrendar con nosotros o seguir en otra tarea no tiene motivo de pérdida: sin código, como lo guarda el panel.
      'cod' => (string) $c['motivo_codigo'] ?: ($motivo === '' || $c['resultado'] === 'R01' || in_array($c['resultado'], MotivosCatalogo::ENLAZADOS, true) ? null
        : ($pausa ? MotivosCatalogo::codigoPausa($motivo) : MotivosCatalogo::codigoMotivo($motivo))),
      'cat' => MotivosCatalogo::categoria($pausa ? 'postergacion' : 'desistimiento', $motivo, $elegidas),
      'fuente' => (string) $c['motivo_fuente'] ?: null, 'canal' => (string) $c['canal'] ?: null, 'soporte' => (string) $c['soporte_tipo'] ?: null,
      'confirmar' => (string) $c['revision'] === 'pendiente' ? 1 : 0, 'ofrecido' => (string) $c['ofrecido'] ?: null,
      'inmobiliaria' => trim((string) $c['inmobiliaria']) ?: null, 'intentos' => (int) $c['intentos'],
      'pausa' => $pausa ? ((string) $c['pausa_acordada'] ?: 'desconocido') : null, 'no_contactar' => (int) $c['no_contactar'] === 1 ? 1 : 0,
      'encuesta' => null,
    ];
    if ($s !== null) {
      $estado = CalidadAtencion::estado($s, $ahora);
      $enc = ['est' => $estado, 'nota' => null, 'c' => null, 'rev' => (int) ($s['revisar'] ?? 0) === 1 ? 1 : 0, 'con' => trim((string) ($s['conclusion'] ?? '')) ?: null];
      if ($estado === 'respondida') {
        $cli = CalidadAtencion::respuestas(CalidadAtencion::decodificar($s['respuesta'] ?? ''));
        $enc['nota'] = (int) $s['nota'];
        $enc['resultado'] = $cli['resultado'] ?? null;
        $enc['c'] = CalidadAtencion::contraste($cli, CalidadAtencion::interno($s, $c), (string) $c['accion']);
      }
      $e['encuesta'] = $enc;
    }
    return $e;
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/tickets/motivos?year= */
  public static function reporte(): void
  {
    $db = db();
    $ahora = time();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $p = DB_PREFIX;
    $zona = new DateTimeZone(CalidadAtencion::ZONA);
    $ini = (new DateTimeImmutable("{$year}-01-01 00:00:00", $zona))->getTimestamp();
    $fin = (new DateTimeImmutable(($year + 1) . '-01-01 00:00:00', $zona))->getTimestamp() - 1;
    $elegidas = MotivosCatalogo::elegidasDeLaBase($db);
    $mesDe = fn(int $ts) => CalidadAtencion::mes($ts)[1];
    $diag = [];

    // ---- Tareas cerradas en el año (misma regla de fecha que el panel).
    $tickets = "{$p}jet_cct_tickets";
    $cols = self::columnas($db, $tickets);
    $hayMotivo = isset($cols['motivo_cierre']);
    $hayFechaCierre = isset($cols['fecha_cierre']);
    $tocada = '(COALESCE(t.fecha_actualizacion, 0) + 0)';
    $fecha = $hayFechaCierre ? "(CASE WHEN COALESCE(t.fecha_cierre, 0) + 0 > 0 THEN t.fecha_cierre + 0 ELSE {$tocada} END)" : $tocada;
    $temas = "'" . implode("','", MotivosCatalogo::TEMAS_COMERCIALES) . "'";
    $cerrados = "'" . implode("','", MotivosCatalogo::CERRADOS) . "'";
    $cierres = [];
    $entregadas = [];
    foreach (CalidadAtencion::q($db, "SELECT t._ID, TRIM(t.tema_ayuda) AS tema_ayuda, TRIM(t.estado_comercial) AS estado_comercial, TRIM(CAST(t.id_empleado AS CHAR)) AS id_empleado,
        " . ($hayMotivo ? "TRIM(COALESCE(t.motivo_cierre, ''))" : "''") . " AS motivo_cierre, {$fecha} AS f,
        " . ($hayFechaCierre ? "CASE WHEN COALESCE(t.fecha_cierre, 0) + 0 > 0 THEN 0 ELSE 1 END" : '1') . " AS _por_actividad
      FROM `{$tickets}` t WHERE t.tema_ayuda IN ({$temas}) AND TRIM(t.estado_comercial) IN ({$cerrados}) AND {$fecha} BETWEEN {$ini} AND {$fin}") as $t) {
      $cierres[] = self::filaCierre($t, $mesDe((int) $t['f']), $elegidas);
      if ($t['estado_comercial'] === 'Entregado' && in_array(MotivosCatalogo::negocio($t['tema_ayuda']), ['arriendo', 'arriendo_venta'], true)) $entregadas[(int) $t['_ID']] = (int) $t['f'];
    }
    $diag['tickets_cerrados'] = count($cierres);
    $diag['motivo_cierre'] = $hayMotivo ? 'existe' : 'falta (correr bin/add-task-reason-fields.php en el panel comercial)';

    // ---- Postergadas hoy.
    $postergadas = [];
    if (isset($cols['motivo_postergacion'])) {
      foreach (CalidadAtencion::q($db, "SELECT TRIM(COALESCE(t.motivo_postergacion, '')) AS mot, TRIM(t.tema_ayuda) AS tema, TRIM(CAST(t.id_empleado AS CHAR)) AS emp, COUNT(*) AS n
        FROM `{$tickets}` t WHERE t.tema_ayuda IN ({$temas}) AND TRIM(t.estado_comercial) = 'Postergado' GROUP BY 1, 2, 3") as $r) {
        $postergadas[] = ['emp' => $r['emp'], 'neg' => MotivosCatalogo::negocio($r['tema']), 'mot' => $r['mot'], 'cod' => $r['mot'] !== '' ? MotivosCatalogo::codigoPausa($r['mot']) : null,
          'cat' => MotivosCatalogo::categoria('postergacion', $r['mot'], $elegidas), 'n' => (int) $r['n']];
      }
    }

    // ---- Estudios rechazados y desistidos (por su última modificación, como el panel).
    $estudios = [];
    $te = "{$p}jet_cct_estudios_aseguradoras";
    $ce = CalidadAtencion::existe($db, $te) ? self::columnas($db, $te) : [];
    if (isset($ce['razon_desistido'])) {
      $rech = isset($ce['motivo_rechazo']) ? "TRIM(COALESCE(e.motivo_rechazo, ''))" : "''";
      foreach (CalidadAtencion::q($db, "SELECT TRIM(e.estado) AS estado, {$rech} AS rechazo, TRIM(COALESCE(e.razon_desistido, '')) AS desistido, TRIM(CAST(e.id_empleado AS CHAR)) AS emp, e.cct_modified
        FROM `{$te}` e WHERE e.cct_modified BETWEEN '{$year}-01-01 00:00:00' AND '{$year}-12-31 23:59:59'
          AND (TRIM(e.estado) IN ('Rechazado', 'Desistido') OR LOWER(TRIM(COALESCE(e.estado_contrato, ''))) = 'desistido')") as $r) {
        $rechazo = $r['estado'] === 'Rechazado';
        $mot = $rechazo ? $r['rechazo'] : trim(explode(' · ', $r['desistido'], 2)[0]);
        $ts = DemandaArriendo::ts($r['cct_modified']);
        $estudios[] = ['m' => $ts !== null ? $mesDe($ts) : 0, 'emp' => $r['emp'], 'tipo' => $rechazo ? 'rechazo' : 'desistimiento', 'mot' => $mot,
          'cod' => !$rechazo && $mot !== '' ? MotivosCatalogo::codigoMotivo($mot) : null, 'cat' => $rechazo ? null : MotivosCatalogo::categoria('desistimiento', $mot, $elegidas), 'n' => 1];
      }
    }

    // ---- Arriendo: cierres y postergaciones con el formulario, y su encuesta.
    $tc = "{$p}scm_task_closures";
    $arriendo = ['existe' => false, 'desde' => null, 'eventos' => [], 'por_confirmar' => [], 'entregadas_solas' => []];
    if (CalidadAtencion::existe($db, $tc)) {
      $primero = CalidadAtencion::q($db, "SELECT MIN(fecha) AS f FROM `{$tc}`")[0]['f'] ?? null;
      $filas = CalidadAtencion::q($db, "SELECT * FROM `{$tc}` WHERE fecha BETWEEN {$ini} AND {$fin} ORDER BY fecha, id");
      $par = CalidadAtencion::emparejar($filas, CalidadAtencion::encuestasDeTareas($db, array_column($filas, 'id_tarea')));
      $eventos = [];
      $conForm = [];
      foreach ($filas as $c) {
        // Solo arriendo: las ventas (en prueba o sin el formulario) salen en reportes/tickets/control-cierres.
        if (!in_array(MotivosCatalogo::negocio((string) $c['tema']), ['arriendo', 'arriendo_venta'], true)) continue;
        if ($c['accion'] === 'cierre') $conForm[(int) $c['id_tarea']] = true;
        $eventos[] = self::evento($c, $par[(int) $c['id']] ?? null, $mesDe((int) $c['fecha']), $elegidas, $ahora);
        if ((string) $c['revision'] === 'pendiente') {
          $arriendo['por_confirmar'][] = ['tarea' => (int) $c['id_tarea'], 'm' => $mesDe((int) $c['fecha']), 'fecha' => DemandaArriendo::iso((int) $c['fecha']), 'emp' => trim((string) $c['id_empleado']),
            'res' => (string) $c['resultado'], 'mot' => trim((string) $c['motivo']) ?: null,
            'detalle' => trim((string) $c['detalle']) !== '' ? (string) $c['detalle'] : 'Sin soporte de que el cliente lo confirmó.'];
        }
      }
      // Las que el acta de entrega cerró sin el formulario, solo desde que existe el formulario (antes no hay con qué comparar).
      $solas = [];
      foreach ($entregadas as $id => $f) {
        if ($primero === null || $f < (int) $primero || isset($conForm[$id])) continue;
        $solas[] = ['m' => $mesDe($f), 'id' => $id];
      }
      if ($solas) {
        $hay = [];
        foreach (array_chunk(array_column($solas, 'id'), 1000) as $lote) {
          foreach (CalidadAtencion::q($db, "SELECT DISTINCT id_tarea FROM `{$tc}` WHERE accion = 'cierre' AND id_tarea IN (" . implode(',', $lote) . ')') as $r) $hay[(int) $r['id_tarea']] = true;
        }
        $emp = [];
        foreach (CalidadAtencion::q($db, "SELECT _ID, TRIM(CAST(id_empleado AS CHAR)) AS emp FROM `{$tickets}` WHERE _ID IN (" . implode(',', array_column($solas, 'id')) . ')') as $r) $emp[(int) $r['_ID']] = $r['emp'];
        $sumar = [];
        foreach ($solas as $x) if (!isset($hay[$x['id']])) $sumar[] = ['m' => $x['m'], 'emp' => $emp[$x['id']] ?? '', 'n' => 1];
        $arriendo['entregadas_solas'] = self::agrupar($sumar);
      }
      $arriendo['existe'] = true;
      $arriendo['desde'] = $primero !== null ? DemandaArriendo::iso((int) $primero) : null;
      $arriendo['eventos'] = $eventos;
    }

    $emps = [];
    foreach ([$cierres, $postergadas, $estudios, $arriendo['eventos'], $arriendo['por_confirmar'], $arriendo['entregadas_solas']] as $l) foreach ($l as $f) if (($f['emp'] ?? '') !== '') $emps[$f['emp']] = true;
    $nombres = CalidadAtencion::nombres($db);
    $func = [];
    foreach (array_keys($emps) as $e) $func[$e] = $nombres[$e] ?? 'Funcionario ' . $e;
    $desdeMotivo = null;
    if ($hayFechaCierre) {
      $r = CalidadAtencion::q($db, "SELECT MIN(fecha_cierre + 0) AS f FROM `{$tickets}` WHERE COALESCE(fecha_cierre, 0) + 0 > 0 AND tema_ayuda IN ({$temas})");
      $desdeMotivo = isset($r[0]['f']) && $r[0]['f'] !== null ? DemandaArriendo::iso((int) $r[0]['f']) : null;
    }

    json([
      'success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'year' => $year,
      'catalogo' => MotivosCatalogo::catalogo(),
      'motivo_desde' => $desdeMotivo,
      'cierres' => self::agrupar($cierres),
      'postergadas' => $postergadas,
      'estudios' => self::agrupar($estudios),
      'arriendo' => $arriendo,
      'funcionarios' => $func ?: new stdClass(),
      'diagnostico' => $diag,
    ]);
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $hay = [];
    foreach (CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $hay[$c['Field']] = true;
    return $hay;
  }
}
