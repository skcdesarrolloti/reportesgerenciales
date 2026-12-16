<?php
// CaptacionesIndicadores.php
// Datos para Eficacia, Eficiencia, Efectividad y Productividad de Captacion.
//
// captaciones: inmuebles captados (tipo_captacion = Nueva, como el reporte de
//   captaciones) por anio/mes de fecha_publicacion, funcionario y negocio,
//   con el canon y el precio de venta sumados.
// tareas: tareas de captacion (tema_ayuda = Captacion) por anio/mes de la tarea
//   y funcionario, cuantas terminaron en inmueble captado (vinculo tarea -> inmueble
//   de VinculoTareaInmueble: id_ticket del CCT, meta id-ticket, tarea o historial), cuantas en 30 dias o menos y los dias de tarea a captacion.
// colocacion de lo captado (en cada fila de captaciones, solo arriendo):
//   colocables = captaciones de arriendo (o arriendo/venta); maduras = las que
//   ya cumplieron 60 dias; en_plazo_col = maduras con contrato entregado en 60
//   dias o menos; colocadas = con contrato en cualquier plazo; pedido_sum /
//   logrado_sum / precio_n = canon captado frente al canon del primer contrato.
//   El contrato se cruza como en ColocacionesIndicadores (id_inmueble_data =
//   _ID del inmueble o id_inmueble = codigo), en PHP: colocacionCaptaciones.
// venta de lo captado (captaciones de venta o arriendo/venta): vendibles = esas
//   captaciones; vendidas = con una venta registrada en jet_cct_inmuebles_vendidos
//   (id_inmueble = codigo) desde la fecha de captacion; dias_venta_sum = dias de
//   captacion a venta. Es la misma tabla que ejecuta el presupuesto de ventas, y
//   tiene ventas desde el 31-ago-2026: lo vendido antes no aparece. En PHP: ventaCaptaciones.
// El canon captado no suma si pasa de CANON_MAXIMO (error de digitacion), ni el precio de
// venta si queda fuera de VENTA_MINIMO..VENTA_MAXIMO.

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/VinculoTareaInmueble.php';

class CaptacionesIndicadores
{
  const TABLA_INMUEBLES = 'wp_jet_cct_inmuebles';
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  const DIAS_ESTANDAR = 30;
  const TABLA_CONTRATOS = 'wp_jet_cct_contratos_arrendamiento';
  const TABLA_VENDIDOS = 'wp_jet_cct_inmuebles_vendidos';
  const DIAS_COLOCACION = 60;
  // Canon mayor a esto es un error de digitacion (p. ej. un precio de venta).
  const CANON_MAXIMO = 50000000;
  // Precio de venta fuera de este rango es un error de digitacion (un canon escrito como venta,
  // ceros de mas): el inmueble cuenta como captacion, pero su valor no suma. Lo usan tambien
  // ReporteCaptaciones y ReporteOferta, para que el valor sea el mismo en todas las vistas.
  const VENTA_MINIMO = 10000000;
  const VENTA_MAXIMO = 20000000000;

  /** Condicion SQL: canon valido (mayor a 0 y hasta CANON_MAXIMO). $expr = expresionPrecio(...). */
  public static function condicionCanon(string $expr): string
  {
    return "({$expr} > 0 AND {$expr} <= " . self::CANON_MAXIMO . ")";
  }

  /** Condicion SQL: precio de venta valido (entre VENTA_MINIMO y VENTA_MAXIMO). */
  public static function condicionVenta(string $expr): string
  {
    return "({$expr} >= " . self::VENTA_MINIMO . " AND {$expr} <= " . self::VENTA_MAXIMO . ")";
  }

  public static function estadisticas()
  {
    try {
      json(self::calcular(db()));
    } catch (\Throwable $e) {
      json(["error" => true, "message" => "Error calculando los indicadores de captacion", "detail" => $e->getMessage()], 500);
    }
  }

  /** Fecha que puede venir como timestamp (segundos o milisegundos) o texto. */
  public static function expresionFecha(string $col): string
  {
    return "(CASE WHEN {$col} REGEXP '^[0-9]+$' AND CAST({$col} AS UNSIGNED) > 0 THEN FROM_UNIXTIME(CASE WHEN CAST({$col} AS UNSIGNED) >= 1000000000000 THEN CAST({$col} AS UNSIGNED) / 1000 ELSE CAST({$col} AS UNSIGNED) END)"
      . " ELSE STR_TO_DATE(LEFT({$col}, 10), '%Y-%m-%d') END)";
  }

  /** Precio guardado como texto ("$1.500.000") a numero. */
  public static function expresionPrecio(string $col): string
  {
    // "1500000.00" o "1500000,5" son decimales; "1.500.000" o "$1,500,000" usan separador de miles.
    $limpio = "TRIM(COALESCE({$col}, ''))";
    return "(CASE WHEN {$limpio} REGEXP '^[0-9]+[.,][0-9]{1,2}\$' THEN CAST(REPLACE({$limpio}, ',', '.') AS DECIMAL(18,2))"
      . " ELSE CAST(NULLIF(REPLACE(REPLACE(REPLACE(REPLACE({$limpio}, '\$', ''), ',', ''), '.', ''), ' ', ''), '') AS DECIMAL(18,2)) END)";
  }

  /** arriendo | venta | ambos segun tipo_negocio. */
  public static function negocio($valor): string
  {
    $v = strtolower(trim((string) $valor));
    $arr = strpos($v, 'arriendo') !== false;
    $ven = strpos($v, 'venta') !== false;
    if ($arr && $ven) return 'ambos';
    if ($ven) return 'venta';
    return 'arriendo';
  }

  public static function armarCaptaciones(array $filas, array $nombres): array
  {
    $out = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $out[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => self::nombre($id, $nombres),
        'negocio' => self::negocio($f['negocio'] ?? ''),
        'total' => (int) ($f['total'] ?? 0),
        'canon' => round((float) ($f['canon'] ?? 0)),
        'venta' => round((float) ($f['venta'] ?? 0)),
        'colocables' => (int) ($f['colocables'] ?? 0),
        'maduras' => (int) ($f['maduras'] ?? 0),
        'en_plazo_col' => (int) ($f['en_plazo_col'] ?? 0),
        'colocadas' => (int) ($f['colocadas'] ?? 0),
        'pedido_sum' => round((float) ($f['pedido_sum'] ?? 0)),
        'logrado_sum' => round((float) ($f['logrado_sum'] ?? 0)),
        'precio_n' => (int) ($f['precio_n'] ?? 0),
        'vendibles' => (int) ($f['vendibles'] ?? 0),
        'vendidas' => (int) ($f['vendidas'] ?? 0),
        'dias_venta_sum' => (int) ($f['dias_venta_sum'] ?? 0),
      ];
    }
    return $out;
  }

  public static function armarTareas(array $filas, array $nombres): array
  {
    $out = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $out[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => self::nombre($id, $nombres),
        'tareas' => (int) ($f['tareas'] ?? 0),
        'con_inmueble' => (int) ($f['con_inmueble'] ?? 0),
        'en_plazo' => (int) ($f['en_plazo'] ?? 0),
        'dias_sum' => (int) ($f['dias_sum'] ?? 0),
        'dias_n' => (int) ($f['dias_n'] ?? 0),
      ];
    }
    return $out;
  }

  /**
   * Cruza captaciones de arriendo con su primer contrato entregado desde la
   * fecha de captacion. El contrato se reconoce por id_inmueble_data (= _ID) o
   * por id_inmueble (= codigo). Devuelve sumas por "year|month|funcionario|negocio".
   * $caps: [id, codigo, fecha, funcionario_id, negocio, canon]
   * $contratos: [id_inmueble_data, id_inmueble, entrega, canon]
   */
  public static function colocacionCaptaciones(array $caps, array $contratos, string $hoy): array
  {
    $porId = [];
    $porCodigo = [];
    foreach ($contratos as $c) {
      $entrega = (string) ($c['entrega'] ?? '');
      if ($entrega === '') continue;
      $x = [$entrega, (float) ($c['canon'] ?? 0)];
      $id = trim((string) ($c['id_inmueble_data'] ?? ''));
      if ($id !== '' && ctype_digit($id) && (int) $id > 0) $porId[(string) (int) $id][] = $x;
      $cod = strtolower(trim((string) ($c['id_inmueble'] ?? '')));
      if ($cod !== '') $porCodigo[$cod][] = $x;
    }
    $limite = date('Y-m-d', strtotime($hoy . ' -' . self::DIAS_COLOCACION . ' days'));
    $out = [];
    foreach ($caps as $k) {
      $fecha = (string) ($k['fecha'] ?? '');
      if ($fecha === '') continue;
      $cands = array_merge($porId[(string) (int) ($k['id'] ?? 0)] ?? [], $porCodigo[strtolower(trim((string) ($k['codigo'] ?? '')))] ?? []);
      $primero = null;
      foreach ($cands as $c) {
        if ($c[0] >= $fecha && ($primero === null || $c[0] < $primero[0])) $primero = $c;
      }
      $clave = (int) substr($fecha, 0, 4) . '|' . (int) substr($fecha, 5, 2) . '|' . trim((string) ($k['funcionario_id'] ?? '')) . '|' . (string) ($k['negocio'] ?? '');
      $s = $out[$clave] ?? ['colocables' => 0, 'maduras' => 0, 'en_plazo_col' => 0, 'colocadas' => 0, 'pedido_sum' => 0.0, 'logrado_sum' => 0.0, 'precio_n' => 0];
      $s['colocables']++;
      $madura = $fecha <= $limite;
      if ($madura) $s['maduras']++;
      if ($primero) {
        $s['colocadas']++;
        $dias = (int) round((strtotime($primero[0]) - strtotime($fecha)) / 86400);
        if ($madura && $dias <= self::DIAS_COLOCACION) $s['en_plazo_col']++;
        $pedido = (float) ($k['canon'] ?? 0);
        $logrado = $primero[1];
        if ($pedido > 0 && $pedido <= self::CANON_MAXIMO && $logrado > 0 && $logrado <= self::CANON_MAXIMO) {
          $s['pedido_sum'] += $pedido;
          $s['logrado_sum'] += $logrado;
          $s['precio_n']++;
        }
      }
      $out[$clave] = $s;
    }
    return $out;
  }

  /**
   * Cruza captaciones de venta con su primera venta registrada desde la fecha de
   * captacion (id_inmueble de la venta = codigo del inmueble). Devuelve sumas por
   * "year|month|funcionario|negocio": vendibles, vendidas y dias_venta_sum.
   * $caps: [codigo, fecha, funcionario_id, negocio]; $ventas: [id_inmueble, fecha].
   */
  public static function ventaCaptaciones(array $caps, array $ventas): array
  {
    $porCodigo = [];
    foreach ($ventas as $v) {
      $cod = strtolower(trim((string) ($v['id_inmueble'] ?? '')));
      $fecha = (string) ($v['fecha'] ?? '');
      if ($cod !== '' && $fecha !== '') $porCodigo[$cod][] = $fecha;
    }
    $out = [];
    foreach ($caps as $k) {
      $fecha = (string) ($k['fecha'] ?? '');
      if ($fecha === '') continue;
      $primera = null;
      foreach ($porCodigo[strtolower(trim((string) ($k['codigo'] ?? '')))] ?? [] as $f) {
        if ($f >= $fecha && ($primera === null || $f < $primera)) $primera = $f;
      }
      $clave = (int) substr($fecha, 0, 4) . '|' . (int) substr($fecha, 5, 2) . '|' . trim((string) ($k['funcionario_id'] ?? '')) . '|' . (string) ($k['negocio'] ?? '');
      $s = $out[$clave] ?? ['vendibles' => 0, 'vendidas' => 0, 'dias_venta_sum' => 0];
      $s['vendibles']++;
      if ($primera !== null) {
        $s['vendidas']++;
        $s['dias_venta_sum'] += (int) round((strtotime($primera) - strtotime($fecha)) / 86400);
      }
      $out[$clave] = $s;
    }
    return $out;
  }

  /**
   * Agrupa tareas de captacion por anio/mes/funcionario con su primera captacion.
   * $planas: [fecha, funcionario_id, id (_ID), id_ticket]; $captada: ref => fecha (VinculoTareaInmueble).
   * El inmueble guarda el _ID de la tarea o, en registros viejos, su id_ticket.
   */
  public static function agruparTareas(array $planas, array $captada): array
  {
    $out = [];
    foreach ($planas as $t) {
      $fecha = substr((string) ($t['fecha'] ?? ''), 0, 10);
      if ($fecha === '') continue;
      $func = trim((string) ($t['funcionario_id'] ?? ''));
      $k = substr($fecha, 0, 7) . '|' . $func;
      $g = $out[$k] ?? ['year' => (int) substr($fecha, 0, 4), 'month' => (int) substr($fecha, 5, 2), 'funcionario_id' => $func, 'tareas' => 0, 'con_inmueble' => 0, 'en_plazo' => 0, 'dias_sum' => 0, 'dias_n' => 0];
      $g['tareas']++;
      $id = trim((string) ($t['id'] ?? ''));
      $viejo = trim((string) ($t['id_ticket'] ?? ''));
      $cap = $captada[$id] ?? (($viejo !== '' && $viejo !== '0') ? ($captada[$viejo] ?? null) : null);
      if ($cap !== null) {
        $g['con_inmueble']++;
        $dias = (int) round((strtotime($cap) - strtotime($fecha)) / 86400);
        if ($dias >= 0 && $dias <= self::DIAS_ESTANDAR) $g['en_plazo']++;
        if ($dias >= 0 && $dias <= 365) {
          $g['dias_sum'] += $dias;
          $g['dias_n']++;
        }
      }
      $out[$k] = $g;
    }
    return array_values($out);
  }

  /** Suma la colocacion a las filas agrupadas de captaciones (misma clave). */
  public static function sumarColocacion(array $filas, array $colocacion): array
  {
    foreach ($filas as &$f) {
      $clave = (int) $f['year'] . '|' . (int) $f['month'] . '|' . trim((string) ($f['funcionario_id'] ?? '')) . '|' . (string) ($f['negocio'] ?? '');
      if (isset($colocacion[$clave])) $f = array_merge($f, $colocacion[$clave]);
    }
    unset($f);
    return $filas;
  }

  private static function nombre(string $id, array $nombres): string
  {
    return $id === '' || $id === '0' ? 'Sin responsable' : ($nombres[$id] ?? "Funcionario {$id}");
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $cols = [];
    $rs = $db->query("SHOW COLUMNS FROM `{$tabla}`");
    while ($rs && ($c = $rs->fetch_assoc())) $cols[] = $c['Field'];
    return $cols;
  }

  private static function filas(mysqli $db, string $sql): array
  {
    $rs = $db->query($sql);
    if (!$rs) throw new \RuntimeException($db->error);
    return $rs->fetch_all(MYSQLI_ASSOC);
  }

  private static function calcular(mysqli $db): array
  {
    $ci = self::columnas($db, self::TABLA_INMUEBLES);
    $ct = self::columnas($db, self::TABLA_TAREAS);
    $tieneI = fn($c) => in_array($c, $ci, true);
    $tieneT = fn($c) => in_array($c, $ct, true);

    $fechaI = self::expresionFecha($tieneI('fecha_publicacion') ? "i.`fecha_publicacion`" : "i.`cct_created`");
    $nueva = $tieneI('tipo_captacion') ? "AND UPPER(TRIM(COALESCE(i.`tipo_captacion`, ''))) = 'NUEVA'" : '';
    $canon = $tieneI('precio_arriendo') ? self::expresionPrecio("i.`precio_arriendo`") : '0';
    $venta = $tieneI('precio_venta') ? self::expresionPrecio("i.`precio_venta`") : '0';
    $negocio = $tieneI('tipo_negocio') ? "COALESCE(i.`tipo_negocio`, '')" : "''";
    $func = $tieneI('id_funcionario') ? "TRIM(COALESCE(i.`id_funcionario`, ''))" : "''";

    // Colocacion de lo captado: primer contrato entregado despues de la captacion.
    // Se traen captaciones de arriendo y contratos en dos consultas planas y se
    // cruzan en PHP (una subconsulta por inmueble tardaba casi un minuto).
    $cc = self::columnas($db, self::TABLA_CONTRATOS);
    $tieneC = fn($c) => in_array($c, $cc, true);
    $maximo = self::CANON_MAXIMO;

    $captaciones = self::filas($db, "
      SELECT YEAR(x.fecha) AS year, MONTH(x.fecha) AS month, x.funcionario_id, x.negocio,
             COUNT(*) AS total, SUM(CASE WHEN x.canon <= {$maximo} THEN COALESCE(x.canon, 0) ELSE 0 END) AS canon,
             SUM(CASE WHEN " . self::condicionVenta('x.venta') . " THEN x.venta ELSE 0 END) AS venta
      FROM (
        SELECT {$fechaI} AS fecha, {$func} AS funcionario_id, {$negocio} AS negocio, {$canon} AS canon, {$venta} AS venta
        FROM `" . self::TABLA_INMUEBLES . "` i
        WHERE 1=1 {$nueva}
      ) x
      WHERE x.fecha IS NOT NULL
      GROUP BY YEAR(x.fecha), MONTH(x.fecha), x.funcionario_id, x.negocio
    ");

    if ($tieneC('fecha_entrega') && ($tieneC('id_inmueble_data') || ($tieneC('id_inmueble') && $tieneI('codigo')))) {
      $codigoI = $tieneI('codigo') ? "TRIM(COALESCE(i.`codigo`, ''))" : "''";
      $porColocar = self::filas($db, "
        SELECT y.* FROM (
          SELECT i._ID AS id, {$codigoI} AS codigo, DATE({$fechaI}) AS fecha, {$func} AS funcionario_id, {$negocio} AS negocio, {$canon} AS canon
          FROM `" . self::TABLA_INMUEBLES . "` i
          WHERE UPPER({$negocio}) LIKE '%ARRIENDO%' {$nueva}
        ) y
        WHERE y.fecha >= '2022-01-01'
      ");
      $dataC = $tieneC('id_inmueble_data') ? "TRIM(COALESCE(c.`id_inmueble_data`, ''))" : "''";
      $codC = $tieneC('id_inmueble') ? "TRIM(COALESCE(c.`id_inmueble`, ''))" : "''";
      $canonC = $tieneC('valor_canon') ? self::expresionPrecio("c.`valor_canon`") : 'NULL';
      $contratos = self::filas($db, "
        SELECT z.* FROM (
          SELECT {$dataC} AS id_inmueble_data, {$codC} AS id_inmueble, DATE(" . self::expresionFecha("c.`fecha_entrega`") . ") AS entrega, {$canonC} AS canon
          FROM `" . self::TABLA_CONTRATOS . "` c
          WHERE c.`fecha_entrega` IS NOT NULL AND c.`fecha_entrega` > 0
        ) z
        WHERE z.entrega >= '2022-01-01'
      ");
      $captaciones = self::sumarColocacion($captaciones, self::colocacionCaptaciones($porColocar, $contratos, date('Y-m-d')));
    }

    // Venta de lo captado: captaciones de venta frente a las ventas registradas (mismo cruce, en PHP).
    $cv = self::columnas($db, self::TABLA_VENDIDOS);
    if ($tieneI('codigo') && in_array('id_inmueble', $cv, true) && in_array('fecha', $cv, true)) {
      $porVender = self::filas($db, "
        SELECT y.* FROM (
          SELECT TRIM(COALESCE(i.`codigo`, '')) AS codigo, DATE({$fechaI}) AS fecha, {$func} AS funcionario_id, {$negocio} AS negocio
          FROM `" . self::TABLA_INMUEBLES . "` i
          WHERE UPPER({$negocio}) LIKE '%VENTA%' {$nueva}
        ) y
        WHERE y.fecha >= '2022-01-01'
      ");
      $ventas = self::filas($db, "
        SELECT z.* FROM (
          SELECT TRIM(COALESCE(v.`id_inmueble`, '')) AS id_inmueble, DATE(" . self::expresionFecha("v.`fecha`") . ") AS fecha
          FROM `" . self::TABLA_VENDIDOS . "` v
        ) z
        WHERE z.fecha IS NOT NULL
      ");
      $captaciones = self::sumarColocacion($captaciones, self::ventaCaptaciones($porVender, $ventas));
    }

    // Tarea -> inmueble desde todas las fuentes (VinculoTareaInmueble). El cruce se hace en PHP.
    $tareas = [];
    $vinculos = [];
    $derivada = VinculoTareaInmueble::derivada($db);
    if ($tieneT('tema_ayuda')) {
      if ($derivada) {
        $vinculos = self::filas($db, "
          SELECT v.ref, v.fuente, v.inmueble_id, DATE({$fechaI}) AS fecha
          FROM {$derivada} v
          JOIN `" . self::TABLA_INMUEBLES . "` i ON i._ID = v.inmueble_id
        ");
      }
      $fechaT = self::expresionFecha($tieneT('fecha') ? "t.`fecha`" : "t.`cct_created`");
      $funcT = $tieneT('id_empleado') ? "TRIM(COALESCE(t.`id_empleado`, ''))" : "''";
      $idTicketT = $tieneT('id_ticket') ? "TRIM(COALESCE(t.`id_ticket`, ''))" : "''";
      $planas = self::filas($db, "
        SELECT x.* FROM (
          SELECT DATE({$fechaT}) AS fecha, {$funcT} AS funcionario_id, CAST(t._ID AS CHAR) AS id, {$idTicketT} AS id_ticket
          FROM `" . self::TABLA_TAREAS . "` t
          WHERE UPPER(TRIM(COALESCE(t.`tema_ayuda`, ''))) IN ('CAPTACION', 'CAPTACIÓN')
        ) x
        WHERE x.fecha IS NOT NULL
      ");
      $tareas = self::agruparTareas($planas, VinculoTareaInmueble::primeraPorTarea($vinculos));
    }

    $nombres = [];
    $rs = $db->query("SELECT id_empleado, nombre FROM wp_jet_cct_funcionarios");
    while ($rs && ($n = $rs->fetch_assoc())) $nombres[trim((string) $n['id_empleado'])] = trim((string) $n['nombre']);

    return [
      'dias_estandar' => self::DIAS_ESTANDAR,
      'dias_colocacion' => self::DIAS_COLOCACION,
      'generado' => date('Y-m-d H:i:s'),
      'captaciones' => self::armarCaptaciones($captaciones, $nombres),
      'tareas' => self::armarTareas($tareas, $nombres),
      // Inmuebles con vinculo a su tarea, por mes y fuente (cct, postmeta, tarea, historial, alguna).
      'vinculos_fuentes' => array_values(array_filter(VinculoTareaInmueble::resumenFuentes($vinculos), fn($v) => $v['year'] >= 2024)),
    ];
  }
}
