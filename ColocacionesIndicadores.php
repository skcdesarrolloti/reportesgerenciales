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
  const TABLA_TAREAS = 'wp_jet_cct_tickets';
  // El embudo por medio arranca aqui: antes casi no se ligaba la tarea con su estudio.
  const DESDE_EMBUDO = '2024-01-01';
  const DIAS_APROBADO = 15;
  // Canon mensual mayor a esto es un error de digitacion (p. ej. un precio de venta): no suma valor.
  const CANON_MAXIMO = 50000000;

  public static function estadisticas()
  {
    try {
      json(['success' => true] + self::calcular(db()));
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
        // Medio del arrendatario: el de la tarea ligada (contrato <- estudio -> tarea) o, si no hay
        // vinculo, el escrito en el contrato. fuente: tarea | manual | sin.
        'medio' => trim((string) ($f['medio'] ?? '')) ?: 'Sin dato',
        'fuente' => (string) ($f['fuente'] ?? 'sin'),
        // Año y mes (AAAAMM) en que se creó la tarea ligada; null sin tarea. Separa las colocaciones del
        // periodo que vienen de tareas del periodo de las que vienen de tareas anteriores.
        'tarea_ym' => isset($f['tarea_ym']) ? (int) $f['tarea_ym'] : null,
        'medio_igual' => (int) ($f['medio_igual'] ?? 0),
        'ingreso' => round((float) ($f['ingreso'] ?? 0)),
        'tarea_sum' => (int) ($f['tarea_sum'] ?? 0),
        'tarea_n' => (int) ($f['tarea_n'] ?? 0),
        'maduro6' => (int) ($f['maduro6'] ?? 0),
        'caido6' => (int) ($f['caido6'] ?? 0),
        'maduro12' => (int) ($f['maduro12'] ?? 0),
        'caido12' => (int) ($f['caido12'] ?? 0),
      ];
    }
    return $out;
  }

  /** Embudo de tareas de arriendo por mes de la tarea, medio y consultor. */
  public static function armarEmbudoMedio(array $filas, array $nombres): array
  {
    $out = [];
    foreach ($filas as $f) {
      $id = trim((string) ($f['funcionario_id'] ?? ''));
      $out[] = [
        'year' => (int) $f['year'],
        'month' => (int) $f['month'],
        'medio' => trim((string) ($f['medio'] ?? '')) ?: 'Sin dato',
        'funcionario_id' => $id,
        'funcionario' => $id === '' || $id === '0' ? 'Sin responsable' : ($nombres[$id] ?? "Funcionario {$id}"),
        'tareas' => (int) ($f['tareas'] ?? 0),
        'con_estudio' => (int) ($f['con_estudio'] ?? 0),
        'estudios' => (int) ($f['estudios'] ?? 0),
        'aprobados' => (int) ($f['aprobados'] ?? 0),
        'rechazados' => (int) ($f['rechazados'] ?? 0),
        'aplazados' => (int) ($f['aplazados'] ?? 0),
        'desistidos' => (int) ($f['desistidos'] ?? 0),
        'con_aprobado' => (int) ($f['con_aprobado'] ?? 0),
        'colocadas' => (int) ($f['colocadas'] ?? 0),
        // Colocadas que ademas tienen estudio aprobado: base de «aprobadas que se colocan»
        // (una tarea puede colocarse sin estudio aprobado registrado; esa no entra en la tasa).
        'colocadas_aprobado' => (int) ($f['colocadas_aprobado'] ?? 0),
        'canon' => round((float) ($f['canon'] ?? 0)),
        'ingreso' => round((float) ($f['ingreso'] ?? 0)),
        'tarea_sum' => (int) ($f['tarea_sum'] ?? 0),
        'tarea_n' => (int) ($f['tarea_n'] ?? 0),
      ];
    }
    return $out;
  }

  /** "10" / "8,5" (porcentaje guardado como texto) a numero entre 0 y 100; si no, 0. */
  private static function expresionPorcentaje(string $col): string
  {
    $v = "CAST(REPLACE(TRIM(COALESCE({$col}, '')), ',', '.') AS DECIMAL(9,4))";
    return "(CASE WHEN TRIM(COALESCE({$col}, '')) REGEXP '^[0-9]+([.,][0-9]+)?\$' AND {$v} > 0 AND {$v} <= 100 THEN {$v} ELSE 0 END)";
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

    // Tarea del contrato: la del estudio ligado al contrato (estudio.id_ticket) y, si no hay, la que el
    // contrato guarda en id_ticket_cliente. Se verificó en la base (dic. 2026): cuando hay las dos, coinciden
    // siempre (152 de 152 en 2026, 34 de 34 en 2025) y siempre es tarea de Arriendo; id_ticket_cliente liga
    // el 100% de 2026 y el 97% de 2025 (el estudio solo el 28% de 2025).
    $joinTarea = '';
    $tareaMedio = 'NULL';
    $tareaFecha = 'NULL';
    $hayTarea = 'FALSE';
    $tidCliente = $hayC('id_ticket_cliente')
      ? "CASE WHEN TRIM(COALESCE(e.`id_ticket_cliente`, '')) REGEXP '^[0-9]+\$' AND CAST(TRIM(e.`id_ticket_cliente`) AS UNSIGNED) > 0 THEN CAST(TRIM(e.`id_ticket_cliente`) AS UNSIGNED) END"
      : 'NULL';
    $hayEstudioTarea = $hayE('id_contrato_mandato_arrendamiento') && $hayE('id_ticket');
    if ($hayEstudioTarea || $hayC('id_ticket_cliente')) {
      $tidEstudio = $hayEstudioTarea ? 'lt.tid' : 'NULL';
      $joinTarea = !$hayEstudioTarea ? '' : "LEFT JOIN (
          SELECT TRIM(s.`id_contrato_mandato_arrendamiento`) AS cid, MAX(CAST(TRIM(s.`id_ticket`) AS UNSIGNED)) AS tid
          FROM `" . self::TABLA_ESTUDIOS . "` s
          WHERE TRIM(COALESCE(s.`id_contrato_mandato_arrendamiento`, '')) NOT IN ('', '0')
            AND TRIM(COALESCE(s.`id_ticket`, '')) REGEXP '^[0-9]+\$' AND CAST(TRIM(s.`id_ticket`) AS UNSIGNED) > 0
          GROUP BY TRIM(s.`id_contrato_mandato_arrendamiento`)
        ) lt ON BINARY lt.cid = BINARY CAST(e._ID AS CHAR)
        ";
      $joinTarea .= "LEFT JOIN `" . self::TABLA_TAREAS . "` tk ON tk._ID = COALESCE({$tidEstudio}, {$tidCliente})";
      $tareaMedio = $txt("tk.`medio`");
      $tareaFecha = CaptacionesIndicadores::expresionFecha("tk.`fecha`");
      $hayTarea = 'tk._ID IS NOT NULL';
    }
    $medioC = $hayC('medio') ? $txt("e.`medio`") : 'NULL';
    $medio = "COALESCE(CASE WHEN {$hayTarea} THEN {$tareaMedio} END, {$medioC}, 'Sin dato')";
    $fuente = "CASE WHEN {$hayTarea} THEN 'tarea' WHEN {$medioC} IS NOT NULL THEN 'manual' ELSE 'sin' END";
    $medioIgual = "CASE WHEN {$hayTarea} AND UPPER({$tareaMedio}) = UPPER({$medioC}) THEN 1 ELSE 0 END";
    // Ingreso para SKC, igual que Compensacion (base-real): base = canon + cuota de administracion del inmueble;
    // ingreso = base x % administracion (comision mensual) + base x % derechos inmobiliarios.
    $pctAdmin = $hayC('tasa_administracion') ? self::expresionPorcentaje("e.`tasa_administracion`") : '0';
    $pctDerechos = $hayC('derechos_inmobiliarios') ? self::expresionPorcentaje("e.`derechos_inmobiliarios`") : '0';
    // Permanencia: contratos recibidos (fecha_recibo) antes de 6 o 12 meses de entregados.
    $recibo = $hayC('fecha_recibo') ? CaptacionesIndicadores::expresionFecha("e.`fecha_recibo`") : 'NULL';

    $colocaciones = self::filas($db, "
      SELECT YEAR(x.entrega) AS year, MONTH(x.entrega) AS month, x.funcionario_id, x.medio, x.fuente, x.tarea_ym,
             SUM(x.medio_igual) AS medio_igual,
             SUM((COALESCE(x.canon, 0) + COALESCE(x.admin, 0)) * (x.pct_admin + x.pct_derechos) / 100) AS ingreso,
             SUM(CASE WHEN x.desde_tarea BETWEEN 0 AND 365 THEN x.desde_tarea ELSE 0 END) AS tarea_sum,
             SUM(CASE WHEN x.desde_tarea BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS tarea_n,
             SUM(CASE WHEN x.entrega <= CURDATE() - INTERVAL 6 MONTH THEN 1 ELSE 0 END) AS maduro6,
             SUM(CASE WHEN x.entrega <= CURDATE() - INTERVAL 6 MONTH AND x.recibo IS NOT NULL AND x.recibo < x.entrega + INTERVAL 6 MONTH THEN 1 ELSE 0 END) AS caido6,
             SUM(CASE WHEN x.entrega <= CURDATE() - INTERVAL 12 MONTH THEN 1 ELSE 0 END) AS maduro12,
             SUM(CASE WHEN x.entrega <= CURDATE() - INTERVAL 12 MONTH AND x.recibo IS NOT NULL AND x.recibo < x.entrega + INTERVAL 12 MONTH THEN 1 ELSE 0 END) AS caido12,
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
               DATEDIFF({$entrega}, {$aprobado}) AS desde_aprob,
               {$medio} AS medio, {$fuente} AS fuente, {$medioIgual} AS medio_igual,
               {$pctAdmin} AS pct_admin, {$pctDerechos} AS pct_derechos,
               DATEDIFF({$entrega}, {$tareaFecha}) AS desde_tarea,
               CASE WHEN {$hayTarea} THEN YEAR({$tareaFecha}) * 100 + MONTH({$tareaFecha}) END AS tarea_ym,
               DATE({$recibo}) AS recibo
        FROM `" . self::TABLA_CONTRATOS . "` e
        {$joinI}
        {$joinAprob}
        {$joinTarea}
        WHERE e.`fecha_entrega` IS NOT NULL AND e.`fecha_entrega` > 0
      ) x
      WHERE x.entrega IS NOT NULL
      GROUP BY YEAR(x.entrega), MONTH(x.entrega), x.funcionario_id, x.medio, x.fuente, x.tarea_ym
    ");

    // Embudo de tareas de arriendo por medio: tarea -> estudio(s) -> aprobado -> contrato entregado.
    // Cada tarea cuenta una vez (por la fecha de la tarea); los estudios se cuentan uno a uno.
    $embudoMedio = [];
    if ($hayE('id_ticket')) {
      $fechaT = CaptacionesIndicadores::expresionFecha("t.`fecha`");
      $canonC = CaptacionesIndicadores::expresionPrecio("c.`valor_canon`");
      $adminC = $hayC('valor_administracion') ? "COALESCE(" . CaptacionesIndicadores::expresionPrecio("c.`valor_administracion`") . ", 0)" : '0';
      $pctAdminC = $hayC('tasa_administracion') ? self::expresionPorcentaje("c.`tasa_administracion`") : '0';
      $pctDerechosC = $hayC('derechos_inmobiliarios') ? self::expresionPorcentaje("c.`derechos_inmobiliarios`") : '0';
      $entregaC2 = CaptacionesIndicadores::expresionFecha("c.`fecha_entrega`");
      $estado = "LOWER(TRIM(COALESCE(s.`estado`, '')))";
      $joinContrato = $hayE('id_contrato_mandato_arrendamiento')
        ? "LEFT JOIN `" . self::TABLA_CONTRATOS . "` c
             ON TRIM(COALESCE(s.`id_contrato_mandato_arrendamiento`, '')) NOT IN ('', '0')
            AND BINARY TRIM(s.`id_contrato_mandato_arrendamiento`) = BINARY CAST(c._ID AS CHAR)
            AND c.`fecha_entrega` IS NOT NULL AND c.`fecha_entrega` > 0"
        : "LEFT JOIN `" . self::TABLA_CONTRATOS . "` c ON 1 = 0";
      $embudoMedio = self::filas($db, "
        SELECT YEAR(y.f) AS year, MONTH(y.f) AS month, y.medio, y.funcionario_id,
               COUNT(*) AS tareas, SUM(y.estudios > 0) AS con_estudio, SUM(y.estudios) AS estudios,
               SUM(y.aprobados) AS aprobados, SUM(y.rechazados) AS rechazados, SUM(y.aplazados) AS aplazados,
               SUM(y.desistidos) AS desistidos, SUM(y.aprobados > 0) AS con_aprobado, SUM(y.colocada) AS colocadas,
               SUM(y.colocada > 0 AND y.aprobados > 0) AS colocadas_aprobado,
               SUM(y.canon) AS canon, SUM(y.ingreso) AS ingreso,
               SUM(CASE WHEN y.dias BETWEEN 0 AND 365 THEN y.dias ELSE 0 END) AS tarea_sum,
               SUM(CASE WHEN y.dias BETWEEN 0 AND 365 THEN 1 ELSE 0 END) AS tarea_n
        FROM (
          SELECT t._ID, {$fechaT} AS f,
                 COALESCE(" . $txt("t.`medio`") . ", 'Sin dato') AS medio,
                 TRIM(COALESCE(t.`id_empleado`, '')) AS funcionario_id,
                 COUNT(s._ID) AS estudios,
                 SUM(CASE WHEN {$estado} LIKE 'aprob%' THEN 1 ELSE 0 END) AS aprobados,
                 SUM(CASE WHEN {$estado} LIKE 'rechaz%' OR {$estado} LIKE 'desaprob%' THEN 1 ELSE 0 END) AS rechazados,
                 SUM(CASE WHEN {$estado} LIKE 'aplaz%' THEN 1 ELSE 0 END) AS aplazados,
                 SUM(CASE WHEN {$estado} LIKE 'desist%' THEN 1 ELSE 0 END) AS desistidos,
                 MAX(CASE WHEN c._ID IS NOT NULL THEN 1 ELSE 0 END) AS colocada,
                 MAX(CASE WHEN c._ID IS NOT NULL AND {$canonC} <= {$maximo} THEN {$canonC} ELSE 0 END) AS canon,
                 MAX(CASE WHEN c._ID IS NOT NULL AND {$canonC} <= {$maximo} THEN ({$canonC} + {$adminC}) * ({$pctAdminC} + {$pctDerechosC}) / 100 ELSE 0 END) AS ingreso,
                 MIN(CASE WHEN c._ID IS NOT NULL THEN DATEDIFF({$entregaC2}, {$fechaT}) END) AS dias
          FROM `" . self::TABLA_TAREAS . "` t
          LEFT JOIN `" . self::TABLA_ESTUDIOS . "` s
            ON TRIM(COALESCE(s.`id_ticket`, '')) NOT IN ('', '0')
           AND BINARY TRIM(s.`id_ticket`) = BINARY CAST(t._ID AS CHAR)
          {$joinContrato}
          WHERE UPPER(TRIM(COALESCE(t.`tema_ayuda`, ''))) = 'ARRIENDO'
            AND {$fechaT} >= '" . self::DESDE_EMBUDO . "'
          GROUP BY t._ID
        ) y
        WHERE y.f IS NOT NULL
        GROUP BY YEAR(y.f), MONTH(y.f), y.medio, y.funcionario_id
      ");
    }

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
      'embudo_medio' => self::armarEmbudoMedio($embudoMedio, $nombres),
    ];
  }
}
