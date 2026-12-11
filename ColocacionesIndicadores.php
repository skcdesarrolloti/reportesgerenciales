<?php
// ColocacionesIndicadores.php
// Datos para Eficiencia y Efectividad de Colocaciones (arriendo).
//
// colocaciones: contratos con fecha_entrega (igual que el reporte de
//   colocaciones) por anio/mes de entrega y funcionario, con canon y
//   administracion, dias en vitrina (publicacion del inmueble -> entrega) y
//   canon pedido (precio_arriendo del inmueble) frente al canon logrado.
// publicados: inmuebles publicados para arriendo por anio/mes de publicacion,
//   cuantos se colocaron (contrato entregado) y cuantos en 60 dias o menos.
// aprobado a entrega (en colocaciones): dias desde que la aseguradora aprobo el
//   estudio (fecha_respuesta del estudio aprobado ligado al contrato por
//   id_contrato_mandato_arrendamiento) hasta la entrega: aprob_sum / aprob_n y
//   aprob_plazo (entregados en DIAS_APROBADO dias o menos).
//
// El contrato se cruza con el inmueble por id_inmueble_data (= _ID del
// inmueble) o, si no, por id_inmueble (= codigo del inmueble).

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/CaptacionesIndicadores.php';

class ColocacionesIndicadores
{
  const TABLA_CONTRATOS = 'wp_jet_cct_contratos_arrendamiento';
  const TABLA_INMUEBLES = 'wp_jet_cct_inmuebles';
  const DIAS_ESTANDAR = 60;
  const TABLA_ESTUDIOS = 'wp_jet_cct_estudios_aseguradoras';
  const DIAS_APROBADO = 15;
  // Canon mensual mayor a esto es un error de digitacion (p. ej. un precio de venta): no suma valor.
  const CANON_MAXIMO = 50000000;

  public static function estadisticas()
  {
    try {
      json(self::calcular(db()));
    } catch (\Throwable $e) {
      json(["error" => true, "message" => "Error calculando los indicadores de colocaciones", "detail" => $e->getMessage()], 500);
    }
  }

  public static function armarColocaciones(array $filas, array $nombres): array
  {
    $out = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $out[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'funcionario_id' => $id,
        'funcionario' => $id === '' || $id === '0' ? 'Sin responsable' : ($nombres[$id] ?? "Funcionario {$id}"),
        'total' => (int) ($f['total'] ?? 0),
        'canon' => round((float) ($f['canon'] ?? 0)),
        'admin' => round((float) ($f['admin'] ?? 0)),
        'vitrina_sum' => (int) ($f['vitrina_sum'] ?? 0),
        'vitrina_n' => (int) ($f['vitrina_n'] ?? 0),
        'en_plazo' => (int) ($f['en_plazo'] ?? 0),
        'pedido_sum' => round((float) ($f['pedido_sum'] ?? 0)),
        'logrado_sum' => round((float) ($f['logrado_sum'] ?? 0)),
        'precio_n' => (int) ($f['precio_n'] ?? 0),
        'aprob_sum' => (int) ($f['aprob_sum'] ?? 0),
        'aprob_n' => (int) ($f['aprob_n'] ?? 0),
        'aprob_plazo' => (int) ($f['aprob_plazo'] ?? 0),
      ];
    }
    return $out;
  }

  public static function armarPublicados(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      $out[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'publicados' => (int) ($f['publicados'] ?? 0),
        'colocados' => (int) ($f['colocados'] ?? 0),
        'en_plazo' => (int) ($f['en_plazo'] ?? 0),
      ];
    }
    return $out;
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
    $cc = self::columnas($db, self::TABLA_CONTRATOS);
    $hayI = fn($c) => in_array($c, $ci, true);
    $hayC = fn($c) => in_array($c, $cc, true);
    $txt = fn(string $col): string => "CONVERT(NULLIF(TRIM({$col}), '') USING utf8mb4) COLLATE utf8mb4_unicode_ci";

    $fechaPub = CaptacionesIndicadores::expresionFecha($hayI('fecha_publicacion') ? "i.`fecha_publicacion`" : "i.`cct_created`");
    $precioPedido = $hayI('precio_arriendo') ? CaptacionesIndicadores::expresionPrecio("i.`precio_arriendo`") : 'NULL';
    $canon = CaptacionesIndicadores::expresionPrecio("e.`valor_canon`");
    $admin = $hayC('valor_administracion') ? CaptacionesIndicadores::expresionPrecio("e.`valor_administracion`") : '0';
    $entrega = CaptacionesIndicadores::expresionFecha("e.`fecha_entrega`");
    $func = $hayC('id_empleado') ? "TRIM(COALESCE(e.`id_empleado`, ''))" : "''";
    $codigo = $hayI('codigo') ? 'codigo' : null;

    // Inmueble del contrato: por _ID (id_inmueble_data) y, si no, por codigo (id_inmueble).
    $joinI = "LEFT JOIN `" . self::TABLA_INMUEBLES . "` i1 ON " . ($hayC('id_inmueble_data') ? "i1._ID = CAST(NULLIF(TRIM(e.`id_inmueble_data`), '') AS UNSIGNED)" : '1=0');
    $joinI .= "\n LEFT JOIN `" . self::TABLA_INMUEBLES . "` i2 ON " . ($codigo && $hayC('id_inmueble') ? "i1._ID IS NULL AND " . $txt("i2.`{$codigo}`") . " = " . $txt("e.`id_inmueble`") : '1=0');
    $pubI = fn($alias) => str_replace('i.`', "{$alias}.`", $fechaPub);
    $pedI = fn($alias) => str_replace('i.`', "{$alias}.`", $precioPedido);
    $publicacion = "COALESCE(" . $pubI('i1') . ", " . $pubI('i2') . ")";
    $pedido = "COALESCE(" . $pedI('i1') . ", " . $pedI('i2') . ")";
    $plazo = self::DIAS_ESTANDAR;
    $maximo = self::CANON_MAXIMO;

    // Estudio aprobado del contrato: primera fecha de respuesta de un estudio aprobado ligado a el.
    $ce = self::columnas($db, self::TABLA_ESTUDIOS);
    $hayE = fn($c) => in_array($c, $ce, true);
    $joinAprob = '';
    $aprobado = 'NULL';
    if ($hayE('id_contrato_mandato_arrendamiento') && $hayE('estado') && $hayE('fecha_respuesta')) {
      $respuesta = CaptacionesIndicadores::expresionFecha("s.`fecha_respuesta`");
      $joinAprob = "LEFT JOIN (
          SELECT TRIM(s.`id_contrato_mandato_arrendamiento`) AS cid, MIN(DATE({$respuesta})) AS aprobado
          FROM `" . self::TABLA_ESTUDIOS . "` s
          WHERE LOWER(TRIM(COALESCE(s.`estado`, ''))) LIKE 'aprob%'
            AND TRIM(COALESCE(s.`id_contrato_mandato_arrendamiento`, '')) NOT IN ('', '0')
            AND s.`fecha_respuesta` IS NOT NULL AND s.`fecha_respuesta` > 0
          GROUP BY TRIM(s.`id_contrato_mandato_arrendamiento`)
        ) ap ON BINARY ap.cid = BINARY CAST(e._ID AS CHAR)";
      $aprobado = 'ap.aprobado';
    }
    $plazoAprob = self::DIAS_APROBADO;

    $colocaciones = self::filas($db, "
      SELECT YEAR(x.entrega) AS year, MONTH(x.entrega) AS month, x.funcionario_id,
             COUNT(*) AS total, SUM(COALESCE(x.canon, 0)) AS canon, SUM(COALESCE(x.admin, 0)) AS admin,
             SUM(CASE WHEN x.vitrina BETWEEN 0 AND 365 THEN x.vitrina ELSE 0 END) AS vitrina_sum,
             SUM(CASE WHEN x.vitrina BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS vitrina_n,
             SUM(CASE WHEN x.vitrina BETWEEN 0 AND {$plazo} THEN 1 ELSE 0 END) AS en_plazo,
             SUM(CASE WHEN x.pedido > 0 AND x.canon > 0 THEN x.pedido ELSE 0 END) AS pedido_sum,
             SUM(CASE WHEN x.pedido > 0 AND x.canon > 0 THEN x.canon ELSE 0 END) AS logrado_sum,
             SUM(CASE WHEN x.pedido > 0 AND x.canon > 0 THEN 1 ELSE 0 END) AS precio_n,
             SUM(CASE WHEN x.desde_aprob BETWEEN 0 AND 365 THEN x.desde_aprob ELSE 0 END) AS aprob_sum,
             SUM(CASE WHEN x.desde_aprob BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS aprob_n,
             SUM(CASE WHEN x.desde_aprob BETWEEN 0 AND {$plazoAprob} THEN 1 ELSE 0 END) AS aprob_plazo
      FROM (
        SELECT {$entrega} AS entrega, {$func} AS funcionario_id,
               CASE WHEN {$canon} > {$maximo} THEN NULL ELSE {$canon} END AS canon,
               CASE WHEN {$canon} > {$maximo} THEN NULL ELSE {$admin} END AS admin,
               DATEDIFF({$entrega}, {$publicacion}) AS vitrina,
               CASE WHEN {$pedido} > {$maximo} THEN NULL ELSE {$pedido} END AS pedido,
               DATEDIFF({$entrega}, {$aprobado}) AS desde_aprob
        FROM `" . self::TABLA_CONTRATOS . "` e
        {$joinI}
        {$joinAprob}
        WHERE e.`fecha_entrega` IS NOT NULL AND e.`fecha_entrega` > 0
      ) x
      WHERE x.entrega IS NOT NULL
      GROUP BY YEAR(x.entrega), MONTH(x.entrega), x.funcionario_id
    ");

    // Publicados para arriendo y su primera colocacion posterior.
    $publicados = [];
    if ($hayC('id_inmueble_data') || ($codigo && $hayC('id_inmueble'))) {
      $arriendo = $hayI('tipo_negocio') ? "AND UPPER(COALESCE(i.`tipo_negocio`, '')) LIKE '%ARRIENDO%'" : '';
      $cruce = [];
      if ($hayC('id_inmueble_data')) $cruce[] = "CAST(NULLIF(TRIM(c.`id_inmueble_data`), '') AS UNSIGNED) = i._ID";
      if ($codigo && $hayC('id_inmueble')) $cruce[] = $txt("c.`id_inmueble`") . " = " . $txt("i.`{$codigo}`");
      $entregaC = CaptacionesIndicadores::expresionFecha("c.`fecha_entrega`");
      $publicados = self::filas($db, "
        SELECT YEAR(z.pub) AS year, MONTH(z.pub) AS month,
               COUNT(*) AS publicados,
               SUM(CASE WHEN z.dias IS NOT NULL THEN 1 ELSE 0 END) AS colocados,
               SUM(CASE WHEN z.dias BETWEEN 0 AND {$plazo} THEN 1 ELSE 0 END) AS en_plazo
        FROM (
          SELECT {$fechaPub} AS pub,
                 (SELECT MIN(DATEDIFF({$entregaC}, {$fechaPub}))
                  FROM `" . self::TABLA_CONTRATOS . "` c
                  WHERE c.`fecha_entrega` > 0 AND (" . implode(' OR ', $cruce) . ")
                    AND {$entregaC} >= DATE({$fechaPub})) AS dias
          FROM `" . self::TABLA_INMUEBLES . "` i
          WHERE {$fechaPub} >= '2022-01-01' {$arriendo}
        ) z
        WHERE z.pub IS NOT NULL
        GROUP BY YEAR(z.pub), MONTH(z.pub)
      ");
    }

    $nombres = [];
    $rs = $db->query("SELECT id_empleado, nombre FROM wp_jet_cct_funcionarios");
    while ($rs && ($n = $rs->fetch_assoc())) $nombres[trim((string) $n['id_empleado'])] = trim((string) $n['nombre']);

    return [
      'dias_estandar' => self::DIAS_ESTANDAR,
      'dias_aprobado' => self::DIAS_APROBADO,
      'generado' => date('Y-m-d H:i:s'),
      'colocaciones' => self::armarColocaciones($colocaciones, $nombres),
      'publicados' => self::armarPublicados($publicados),
    ];
  }
}
