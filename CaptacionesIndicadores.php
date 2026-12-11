<?php
// CaptacionesIndicadores.php
// Datos para Eficacia, Eficiencia, Efectividad y Productividad de Captacion.
//
// captaciones: inmuebles captados (tipo_captacion = Nueva, como el reporte de
//   captaciones) por anio/mes de fecha_publicacion, funcionario y negocio,
//   con el canon y el precio de venta sumados.
// tareas: tareas de captacion (tema_ayuda = Captacion) por anio/mes de la tarea
//   y funcionario, cuantas terminaron en inmueble captado (inmuebles.id_ticket
//   = la tarea), cuantas en 30 dias o menos y los dias de tarea a captacion.
// colocacion de lo captado (en cada fila de captaciones, solo arriendo):
//   colocables = captaciones de arriendo (o arriendo/venta); maduras = las que
//   ya cumplieron 60 dias; en_plazo_col = maduras con contrato entregado en 60
//   dias o menos; colocadas = con contrato en cualquier plazo; pedido_sum /
//   logrado_sum / precio_n = canon captado frente al canon del primer contrato.
//   El contrato se cruza como en ColocacionesIndicadores (id_inmueble_data =
//   _ID del inmueble o id_inmueble = codigo).
// El canon captado no suma si pasa de CANON_MAXIMO (error de digitacion).

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class CaptacionesIndicadores
{
  const TABLA_INMUEBLES = 'wp_jet_cct_inmuebles';
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  const DIAS_ESTANDAR = 30;
  const TABLA_CONTRATOS = 'wp_jet_cct_contratos_arrendamiento';
  const DIAS_COLOCACION = 60;
  // Canon mayor a esto es un error de digitacion (p. ej. un precio de venta).
  const CANON_MAXIMO = 50000000;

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
    $cc = self::columnas($db, self::TABLA_CONTRATOS);
    $tieneC = fn($c) => in_array($c, $cc, true);
    $txt = fn(string $col): string => "CONVERT(NULLIF(TRIM({$col}), '') USING utf8mb4) COLLATE utf8mb4_unicode_ci";
    $cruce = [];
    if ($tieneC('id_inmueble_data')) $cruce[] = "CAST(NULLIF(TRIM(c.`id_inmueble_data`), '') AS UNSIGNED) = i._ID";
    if ($tieneC('id_inmueble') && $tieneI('codigo')) $cruce[] = $txt("c.`id_inmueble`") . " = " . $txt("i.`codigo`");
    $plazoCol = self::DIAS_COLOCACION;
    $maximo = self::CANON_MAXIMO;
    $colocacion = "NULL AS dias_col, NULL AS logrado";
    if ($cruce && $tieneC('fecha_entrega')) {
      $entregaC = self::expresionFecha("c.`fecha_entrega`");
      $canonC = $tieneC('valor_canon') ? self::expresionPrecio("c.`valor_canon`") : 'NULL';
      $contratos = "FROM `" . self::TABLA_CONTRATOS . "` c
                    WHERE c.`fecha_entrega` > 0 AND (" . implode(' OR ', $cruce) . ") AND {$entregaC} >= DATE({$fechaI})";
      // Solo desde 2022 y solo arriendo: es lo que se mide y acota el costo de la consulta.
      $aplica = "{$fechaI} >= '2022-01-01' AND UPPER({$negocio}) LIKE '%ARRIENDO%'";
      $colocacion = "CASE WHEN {$aplica} THEN (SELECT MIN(DATEDIFF({$entregaC}, {$fechaI})) {$contratos}) END AS dias_col,
               CASE WHEN {$aplica} THEN (SELECT {$canonC} {$contratos} ORDER BY {$entregaC} LIMIT 1) END AS logrado";
    }

    $captaciones = self::filas($db, "
      SELECT YEAR(x.fecha) AS year, MONTH(x.fecha) AS month, x.funcionario_id, x.negocio,
             COUNT(*) AS total, SUM(CASE WHEN x.canon <= {$maximo} THEN COALESCE(x.canon, 0) ELSE 0 END) AS canon, SUM(COALESCE(x.venta, 0)) AS venta,
             SUM(x.colocable) AS colocables,
             SUM(CASE WHEN x.colocable = 1 AND x.madura = 1 THEN 1 ELSE 0 END) AS maduras,
             SUM(CASE WHEN x.colocable = 1 AND x.madura = 1 AND x.dias_col BETWEEN 0 AND {$plazoCol} THEN 1 ELSE 0 END) AS en_plazo_col,
             SUM(CASE WHEN x.colocable = 1 AND x.dias_col IS NOT NULL THEN 1 ELSE 0 END) AS colocadas,
             SUM(CASE WHEN x.colocable = 1 AND x.canon > 0 AND x.canon <= {$maximo} AND x.logrado > 0 AND x.logrado <= {$maximo} THEN x.canon ELSE 0 END) AS pedido_sum,
             SUM(CASE WHEN x.colocable = 1 AND x.canon > 0 AND x.canon <= {$maximo} AND x.logrado > 0 AND x.logrado <= {$maximo} THEN x.logrado ELSE 0 END) AS logrado_sum,
             SUM(CASE WHEN x.colocable = 1 AND x.canon > 0 AND x.canon <= {$maximo} AND x.logrado > 0 AND x.logrado <= {$maximo} THEN 1 ELSE 0 END) AS precio_n
      FROM (
        SELECT {$fechaI} AS fecha, {$func} AS funcionario_id, {$negocio} AS negocio, {$canon} AS canon, {$venta} AS venta,
               CASE WHEN {$fechaI} >= '2022-01-01' AND UPPER({$negocio}) LIKE '%ARRIENDO%' THEN 1 ELSE 0 END AS colocable,
               CASE WHEN {$fechaI} <= DATE_SUB(CURDATE(), INTERVAL {$plazoCol} DAY) THEN 1 ELSE 0 END AS madura,
               {$colocacion}
        FROM `" . self::TABLA_INMUEBLES . "` i
        WHERE 1=1 {$nueva}
      ) x
      WHERE x.fecha IS NOT NULL
      GROUP BY YEAR(x.fecha), MONTH(x.fecha), x.funcionario_id, x.negocio
    ");

    $tareas = [];
    if ($tieneT('tema_ayuda') && $tieneI('id_ticket')) {
      $fechaT = self::expresionFecha($tieneT('fecha') ? "t.`fecha`" : "t.`cct_created`");
      $funcT = $tieneT('id_empleado') ? "TRIM(COALESCE(t.`id_empleado`, ''))" : "''";
      // Primera captacion de cada tarea. El inmueble guarda el id de la tarea (_ID o, en registros viejos, su id_ticket).
      $porTarea = "(
        SELECT TRIM(i.`id_ticket`) AS ref, MIN({$fechaI}) AS captada
        FROM `" . self::TABLA_INMUEBLES . "` i
        WHERE TRIM(COALESCE(i.`id_ticket`, '')) NOT IN ('', '0')
        GROUP BY TRIM(i.`id_ticket`)
      )";
      $joinViejo = $tieneT('id_ticket')
        ? "LEFT JOIN {$porTarea} i2 ON CONVERT(i2.ref USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(NULLIF(TRIM(t.`id_ticket`), '') USING utf8mb4) COLLATE utf8mb4_unicode_ci"
        : '';
      $captada = $tieneT('id_ticket') ? 'COALESCE(i1.captada, i2.captada)' : 'i1.captada';
      $dias = self::DIAS_ESTANDAR;
      $tareas = self::filas($db, "
        SELECT YEAR(y.fecha) AS year, MONTH(y.fecha) AS month, y.funcionario_id,
               COUNT(*) AS tareas,
               SUM(CASE WHEN y.captada IS NOT NULL THEN 1 ELSE 0 END) AS con_inmueble,
               SUM(CASE WHEN y.dias BETWEEN 0 AND {$dias} THEN 1 ELSE 0 END) AS en_plazo,
               SUM(CASE WHEN y.dias BETWEEN 0 AND 365 THEN y.dias ELSE 0 END) AS dias_sum,
               SUM(CASE WHEN y.dias BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS dias_n
        FROM (
          SELECT {$fechaT} AS fecha, {$funcT} AS funcionario_id, {$captada} AS captada,
                 DATEDIFF({$captada}, {$fechaT}) AS dias
          FROM `" . self::TABLA_TAREAS . "` t
          LEFT JOIN {$porTarea} i1 ON CONVERT(i1.ref USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(CAST(t._ID AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci
          {$joinViejo}
          WHERE UPPER(TRIM(COALESCE(t.`tema_ayuda`, ''))) IN ('CAPTACION', 'CAPTACIÓN')
        ) y
        WHERE y.fecha IS NOT NULL
        GROUP BY YEAR(y.fecha), MONTH(y.fecha), y.funcionario_id
      ");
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
    ];
  }
}
