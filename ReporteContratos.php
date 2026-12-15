<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// CORS headers MUST come first
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class ReporteContratos
{
  public static function estadisticas()
  {
    $db = db();

    $yearRaw = param('year', null);
    $year = null;
    if ($yearRaw !== null && trim((string) $yearRaw) !== '') {
      $yearInt = (int) $yearRaw;
      if ($yearInt > 0) {
        $year = $yearInt;
      }
    }

    $monthFrom = param('month_from', null);
    $monthTo = param('month_to', null);
    $month = param('month', null);
    if ($monthFrom !== null && trim((string) $monthFrom) !== '' && (int) $monthFrom > 0) {
      $monthFrom = max(1, min(12, (int) $monthFrom));
    } else {
      $monthFrom = null;
    }
    if ($monthTo !== null && trim((string) $monthTo) !== '' && (int) $monthTo > 0) {
      $monthTo = max(1, min(12, (int) $monthTo));
    } else {
      $monthTo = null;
    }
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      $tmp = $monthFrom;
      $monthFrom = $monthTo;
      $monthTo = $tmp;
    }
    if ($month !== null && trim((string) $month) !== '' && (int) $month > 0) {
      $month = max(1, min(12, (int) $month));
    } else {
      $month = null;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }

    $filtroIdEmpleado = param('id_empleado', null);
    $filtroTipoInmueble = param('tipo_inmueble', null);
    $filtroGestionInmueble = param('gestion_inmueble', null);
    $filtroDestinacionInmueble = param('destinacion_inmueble', null);
    $filtroEstado = param('estado', null);
    $filtroEstrato = param('estrato', null);
    $filtroMedio = param('medio', null);
    $fechaBaseMode = trim((string) param('fecha_base', 'general'));

    $tableContratos = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $tableInmuebles = DB_PREFIX . 'jet_cct_inmuebles';

    // Estado calculado del contrato:
    // - Vigente   => estado contiene "entregado"
    // - Expirado  => estado contiene "recibido"
    // - Pendiente => estado contiene "por entregar"
    // - Desistido => estado contiene "desistido"
    $estadoCase = "
      CASE
        WHEN LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%entregado%' THEN 'Vigente'
        WHEN LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%recibido%' THEN 'Expirado'
        WHEN LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%por entregar%' THEN 'Pendiente'
        WHEN LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%desist%' THEN 'Desistido'
        ELSE 'Otro'
      END
    ";

    // Normaliza valores monetarios guardados como texto.
    $valorCanonExpr = "
      CAST(
        REPLACE(
          REPLACE(
            REPLACE(
              REPLACE(
                REPLACE(TRIM(COALESCE(e.valor_canon, '0')), '$', ''),
                'COP',
                ''
              ),
              ' ',
              ''
            ),
            '.',
            ''
          ),
          ',',
          '.'
        ) AS DECIMAL(15,2)
      )
    ";

    $valorAdministracionExpr = "
      CAST(
        REPLACE(
          REPLACE(
            REPLACE(
              REPLACE(
                REPLACE(TRIM(COALESCE(e.valor_administracion, '0')), '$', ''),
                'COP',
                ''
              ),
              ' ',
              ''
            ),
            '.',
            ''
          ),
          ',',
          '.'
        ) AS DECIMAL(15,2)
      )
    ";
    $valorContratoExpr = "({$valorCanonExpr} + {$valorAdministracionExpr})";

    $afianzadoCase = "
      CASE
        WHEN LOWER(TRIM(COALESCE(e.asegurado, ''))) IN ('si', 'afianzado', 'asegurado', '1', 'true') THEN 'Afianzados'
        WHEN LOWER(TRIM(COALESCE(e.asegurado, ''))) = '' OR LOWER(TRIM(COALESCE(e.asegurado, ''))) = 'sin dato' THEN 'Sin dato'
        ELSE 'No afianzados'
      END
    ";

    $copropiedadKeyExpr = function ($alias) {
      return "
        CASE
          WHEN {$alias}.id_copropiedad IS NOT NULL
            AND TRIM({$alias}.id_copropiedad) != ''
            AND TRIM({$alias}.id_copropiedad) != 'Sin dato'
            AND TRIM({$alias}.id_copropiedad) != '0'
            THEN CONCAT('ID:', TRIM({$alias}.id_copropiedad))
          WHEN {$alias}.copropiedad IS NOT NULL AND TRIM({$alias}.copropiedad) != '' AND TRIM({$alias}.copropiedad) != 'Sin dato'
            THEN CONCAT('NOMBRE:', UPPER(TRIM({$alias}.copropiedad)))
          ELSE NULL
        END
      ";
    };

    $copropiedadNombreExpr = function ($alias) {
      return "
        CASE
          WHEN {$alias}.copropiedad IS NOT NULL AND TRIM({$alias}.copropiedad) != '' AND TRIM({$alias}.copropiedad) != 'Sin dato'
            THEN TRIM({$alias}.copropiedad)
          WHEN {$alias}.id_copropiedad IS NOT NULL
            AND TRIM({$alias}.id_copropiedad) != ''
            AND TRIM({$alias}.id_copropiedad) != 'Sin dato'
            AND TRIM({$alias}.id_copropiedad) != '0'
            THEN CONCAT('Copropiedad ', TRIM({$alias}.id_copropiedad))
          ELSE 'Sin dato'
        END
      ";
    };

    $copropiedadKeyContratoExpr = $copropiedadKeyExpr('e');
    $copropiedadNombreContratoExpr = $copropiedadNombreExpr('e');
    $copropiedadKeyInmuebleExpr = $copropiedadKeyExpr('i');
    $fechaBaseExpr = $fechaBaseMode === 'fecha_entrega'
      ? "
      CASE
        WHEN e.fecha_entrega IS NOT NULL AND e.fecha_entrega > 0 THEN e.fecha_entrega
        ELSE NULL
      END
    "
      : ($fechaBaseMode === 'fecha_recibo'
      ? "
      CASE
        WHEN e.fecha_recibo IS NOT NULL AND e.fecha_recibo > 0 THEN e.fecha_recibo
        ELSE NULL
      END
    "
      : "
      CASE
        WHEN e.fecha_entrega IS NOT NULL AND e.fecha_entrega > 0 THEN e.fecha_entrega
        WHEN e.inicio_contrato IS NOT NULL AND e.inicio_contrato > 0 THEN e.inicio_contrato
        ELSE NULL
      END
    ");
    $fechaBaseValidaExpr = "({$fechaBaseExpr}) IS NOT NULL";

    // Construir clausulas WHERE:
    // - whereGeneral: filtros generales del reporte.
    // - whereConFecha: filtros + contratos con fecha de referencia valida.
    //   fecha de referencia = fecha_entrega, o inicio_contrato si fecha_entrega no existe.
    $whereGeneralParts = [];
    if ($year !== null) {
      $whereGeneralParts[] = $fechaBaseValidaExpr;
      $whereGeneralParts[] = "YEAR(FROM_UNIXTIME({$fechaBaseExpr})) = {$year}";
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $whereGeneralParts[] = $fechaBaseValidaExpr;
      $whereGeneralParts[] = "MONTH(FROM_UNIXTIME({$fechaBaseExpr})) BETWEEN {$monthFrom} AND {$monthTo}";
      // day_to: corta el ultimo mes en ese dia (comparar el mes en curso con los mismos dias del ano anterior).
      $dayTo = (int) param('day_to', 0);
      if ($dayTo >= 1 && $dayTo <= 31) {
        $whereGeneralParts[] = "(MONTH(FROM_UNIXTIME({$fechaBaseExpr})) < {$monthTo} OR DAY(FROM_UNIXTIME({$fechaBaseExpr})) <= {$dayTo})";
      }
    } elseif ($month !== null) {
      $whereGeneralParts[] = $fechaBaseValidaExpr;
      $whereGeneralParts[] = "MONTH(FROM_UNIXTIME({$fechaBaseExpr})) = {$month}";
    }

    if ($filtroIdEmpleado) {
      $filtroIdEmpleado = $db->real_escape_string($filtroIdEmpleado);
      $whereGeneralParts[] = "e.id_empleado = '{$filtroIdEmpleado}'";
    }
    if ($filtroTipoInmueble) {
      $filtroTipoInmueble = $db->real_escape_string($filtroTipoInmueble);
      $whereGeneralParts[] = "e.tipo_inmueble = '{$filtroTipoInmueble}'";
    }
    if ($filtroGestionInmueble) {
      $filtroGestionInmueble = $db->real_escape_string($filtroGestionInmueble);
      $whereGeneralParts[] = "e.gestion_inmueble = '{$filtroGestionInmueble}'";
    }
    if ($filtroDestinacionInmueble) {
      $filtroDestinacionInmueble = $db->real_escape_string($filtroDestinacionInmueble);
      $whereGeneralParts[] = "e.destinacion_inmueble = '{$filtroDestinacionInmueble}'";
    }
    if ($filtroEstado) {
      $filtroEstado = $db->real_escape_string($filtroEstado);
      if ($fechaBaseMode === 'fecha_recibo' && $filtroEstado === 'Expirado') {
        $whereGeneralParts[] = "e.fecha_recibo IS NOT NULL AND e.fecha_recibo > 0";
      } elseif ($fechaBaseMode === 'fecha_entrega' && $filtroEstado === 'Vigente') {
        $whereGeneralParts[] = "e.fecha_entrega IS NOT NULL AND e.fecha_entrega > 0";
      } else {
        $whereGeneralParts[] = "{$estadoCase} = '{$filtroEstado}'";
      }
    }
    if ($filtroEstrato) {
      $filtroEstrato = $db->real_escape_string($filtroEstrato);
      $whereGeneralParts[] = "e.estrato = '{$filtroEstrato}'";
    }
    if ($filtroMedio) {
      $filtroMedio = $db->real_escape_string($filtroMedio);
      $whereGeneralParts[] = "e.medio = '{$filtroMedio}'";
    }

    $whereGeneral = "WHERE " . (count($whereGeneralParts) ? implode(" AND ", $whereGeneralParts) : "1=1");
    $whereConFechaParts = $whereGeneralParts;
    if ($year === null) {
      $whereConFechaParts[] = $fechaBaseValidaExpr;
    }
    $whereConFecha = "WHERE " . (count($whereConFechaParts) ? implode(" AND ", $whereConFechaParts) : "1=1");

    $sqlMensual = "
      SELECT MONTH(FROM_UNIXTIME({$fechaBaseExpr})) AS month, COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereConFecha}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$fechaBaseExpr})) AS year, COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereConFecha}
      GROUP BY year
      ORDER BY year ASC
    ";

    $sqlEstadoCalculado = "
      SELECT
        {$estadoCase} AS estado_calcu,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
      GROUP BY {$estadoCase}
    ";

    $sqlDuracion = "
      SELECT
        e.meses_contrato AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.meses_contrato IS NOT NULL
        AND e.meses_contrato != ''
        AND e.meses_contrato != 'Sin dato'
      GROUP BY e.meses_contrato
      ORDER BY total DESC
    ";

    // 5.2 Tipologia de inmuebles arrendados.
    $sqlPorTipoInmueble = "
      SELECT
        e.tipo_inmueble AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.tipo_inmueble IS NOT NULL
        AND e.tipo_inmueble != ''
        AND e.tipo_inmueble != 'Sin dato'
      GROUP BY e.tipo_inmueble
      ORDER BY total DESC
    ";

    $sqlPorGestionInmueble = "
      SELECT
        e.gestion_inmueble AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.gestion_inmueble IS NOT NULL
        AND e.gestion_inmueble != ''
        AND e.gestion_inmueble != 'Sin dato'
      GROUP BY e.gestion_inmueble
      ORDER BY total DESC
    ";

    // 5.3 Destinacion de los inmuebles arrendados.
    $sqlPorDestinacion = "
      SELECT
        e.destinacion_inmueble AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.destinacion_inmueble IS NOT NULL
        AND e.destinacion_inmueble != ''
        AND e.destinacion_inmueble != 'Sin dato'
      GROUP BY e.destinacion_inmueble
      ORDER BY total DESC
    ";

    $sqlPorMedio = "
      SELECT
        e.medio AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.medio IS NOT NULL
        AND e.medio != ''
        AND e.medio != 'Sin dato'
      GROUP BY e.medio
      ORDER BY total DESC
    ";

    $sqlPorFuncionario = "
      SELECT
        e.id_empleado AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.id_empleado IS NOT NULL
        AND e.id_empleado != ''
        AND e.id_empleado != 'Sin dato'
      GROUP BY e.id_empleado
      ORDER BY total DESC
    ";

    // 5.4 Estrato de los inmuebles arrendados.
    $sqlPorEstrato = "
      SELECT
        e.estrato AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.estrato IS NOT NULL
        AND e.estrato != ''
        AND e.estrato != 'Sin dato'
      GROUP BY e.estrato
      ORDER BY total DESC
    ";

    $sqlPorBarrio = "
      SELECT
        e.barrio AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.barrio IS NOT NULL
        AND e.barrio != ''
        AND e.barrio != 'Sin dato'
      GROUP BY e.barrio
      ORDER BY total DESC
      LIMIT 20
    ";

    $sqlEstadoMes = "
      SELECT
        MONTH(FROM_UNIXTIME({$fechaBaseExpr})) AS month,
        {$estadoCase} AS estado,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereConFecha}
      GROUP BY month, {$estadoCase}
      ORDER BY month ASC, total DESC
    ";

    $sqlValoresNuevosPorMes = "
      SELECT
        MONTH(FROM_UNIXTIME({$fechaBaseExpr})) AS month,
        SUM({$valorContratoExpr}) AS total_valor,
        AVG({$valorContratoExpr}) AS promedio_valor
      FROM {$tableContratos} e
      {$whereConFecha}
        AND LOWER(e.estado) LIKE '%entregado%'
      GROUP BY MONTH(FROM_UNIXTIME({$fechaBaseExpr}))
      ORDER BY month ASC
    ";

    $sqlValoresExpiradosPorMes = "
      SELECT
        MONTH(FROM_UNIXTIME({$fechaBaseExpr})) AS month,
        SUM({$valorContratoExpr}) AS total_valor,
        AVG({$valorContratoExpr}) AS promedio_valor
      FROM {$tableContratos} e
      {$whereConFecha}
        AND LOWER(e.estado) LIKE '%recibido%'
      GROUP BY MONTH(FROM_UNIXTIME({$fechaBaseExpr}))
      ORDER BY month ASC
    ";

    $sqlTotalValores = "
      SELECT
        SUM(CASE WHEN LOWER(e.estado) LIKE '%entregado%' THEN {$valorContratoExpr} ELSE 0 END) AS total_nuevos,
        SUM(CASE WHEN LOWER(e.estado) LIKE '%recibido%' THEN {$valorContratoExpr} ELSE 0 END) AS total_expirados,
        SUM({$valorContratoExpr}) AS total_general,
        AVG({$valorContratoExpr}) AS promedio_valor
      FROM {$tableContratos} e
      {$whereGeneral}
    ";

    $sqlPromedios = "
      SELECT
        AVG(CAST(REPLACE(e.tasa_administracion, ',', '.') AS DECIMAL(10,2))) AS prom_tasa_admin,
        AVG(CAST(REPLACE(e.meses_contrato, ',', '.') AS DECIMAL(10,2))) AS prom_duracion_meses,
        AVG({$valorCanonExpr}) AS prom_valor_canon
      FROM {$tableContratos} e
      {$whereGeneral}
        AND e.tasa_administracion IS NOT NULL
        AND e.tasa_administracion != ''
        AND e.meses_contrato IS NOT NULL
        AND e.meses_contrato != ''
        AND e.valor_canon IS NOT NULL
        AND e.valor_canon != ''
    ";

    // 5.5 Valor promedio de inmuebles arrendados en vivienda y comercio.
    $sqlPromedioValorDestinacion = "
      SELECT
        t.categoria,
        COUNT(*) AS total,
        AVG(t.valor_canon_num) AS promedio_valor
      FROM (
        SELECT
          CASE
            WHEN LOWER(TRIM(COALESCE(e.destinacion_inmueble, ''))) LIKE '%vivi%' THEN 'Vivienda'
            WHEN LOWER(TRIM(COALESCE(e.destinacion_inmueble, ''))) LIKE '%comerc%' THEN 'Comercio'
            ELSE 'Otros'
          END AS categoria,
          {$valorCanonExpr} AS valor_canon_num
        FROM {$tableContratos} e
        {$whereGeneral}
          AND e.valor_canon IS NOT NULL
          AND TRIM(e.valor_canon) != ''
      ) t
      WHERE t.categoria IN ('Vivienda', 'Comercio')
      GROUP BY t.categoria
      ORDER BY FIELD(t.categoria, 'Vivienda', 'Comercio')
    ";

    // 5.6 Relacion entre contratos afianzados y no afianzados.
    $sqlRelacionAfianzados = "
      SELECT
        {$afianzadoCase} AS categoria,
        COUNT(*) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
      GROUP BY {$afianzadoCase}
      ORDER BY total DESC
    ";

    // 5.7 Copropiedades vinculadas a la inmobiliaria.
    $sqlCopropiedadesVinculadas = "
      SELECT
        {$copropiedadNombreContratoExpr} AS categoria,
        COUNT(*) AS total_contratos,
        COUNT(
          DISTINCT CASE
            WHEN e.id_inmueble_data IS NOT NULL AND TRIM(e.id_inmueble_data) != '' THEN TRIM(e.id_inmueble_data)
            WHEN e.id_inmueble IS NOT NULL AND TRIM(e.id_inmueble) != '' THEN TRIM(e.id_inmueble)
            ELSE NULL
          END
        ) AS total_inmuebles_contrato
      FROM {$tableContratos} e
      {$whereGeneral}
        AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
      GROUP BY {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ORDER BY total_contratos DESC
      LIMIT 30
    ";

    $sqlTotalCopropiedadesVinculadas = "
      SELECT COUNT(*) AS total
      FROM (
        SELECT {$copropiedadKeyContratoExpr} AS copropiedad_key
        FROM {$tableContratos} e
        {$whereGeneral}
          AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
        GROUP BY {$copropiedadKeyContratoExpr}
      ) c
    ";

    // 5.8 Numero de inmuebles por copropiedad vinculada.
    $sqlInmueblesPorCopropiedad = "
      SELECT
        c.categoria,
        IFNULL(i.total_inmuebles, 0) AS total
      FROM (
        SELECT
          {$copropiedadKeyContratoExpr} AS copropiedad_key,
          {$copropiedadNombreContratoExpr} AS categoria
        FROM {$tableContratos} e
        {$whereGeneral}
          AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
        GROUP BY {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ) c
      LEFT JOIN (
        SELECT
          {$copropiedadKeyInmuebleExpr} AS copropiedad_key,
          COUNT(*) AS total_inmuebles
        FROM {$tableInmuebles} i
        WHERE ({$copropiedadKeyInmuebleExpr}) IS NOT NULL
        GROUP BY {$copropiedadKeyInmuebleExpr}
      ) i ON i.copropiedad_key = c.copropiedad_key
      ORDER BY total DESC, c.categoria ASC
      LIMIT 30
    ";

    // Copropiedades e inmuebles que salen de la inmobiliaria.
    // Se mide con contratos Recibido y fecha_recibo, que representa la fecha
    // efectiva de desocupacion/desvinculacion.
    $sqlCopropiedadesDesvinculadas = "
      SELECT
        {$copropiedadNombreContratoExpr} AS categoria,
        1 AS total,
        COUNT(
          DISTINCT COALESCE(
            NULLIF(TRIM(e.id_inmueble_data), ''),
            NULLIF(TRIM(e.id_inmueble), ''),
            NULLIF(TRIM(e.numero_solicitud), '')
          )
        ) AS total_inmuebles
      FROM {$tableContratos} e
      {$whereGeneral}
        AND LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%recibido%'
        AND e.fecha_recibo IS NOT NULL
        AND e.fecha_recibo > 0
        AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
      GROUP BY {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ORDER BY total_inmuebles DESC, categoria ASC
      LIMIT 30
    ";

    $sqlInmueblesCopropiedadDesvinculada = "
      SELECT
        {$copropiedadNombreContratoExpr} AS categoria,
        COUNT(
          DISTINCT COALESCE(
            NULLIF(TRIM(e.id_inmueble_data), ''),
            NULLIF(TRIM(e.id_inmueble), ''),
            NULLIF(TRIM(e.numero_solicitud), '')
          )
        ) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%recibido%'
        AND e.fecha_recibo IS NOT NULL
        AND e.fecha_recibo > 0
        AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
      GROUP BY {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ORDER BY total DESC, categoria ASC
      LIMIT 30
    ";

    $sqlCopropiedadesDesvinculadasMes = "
      SELECT
        MONTH(FROM_UNIXTIME(e.fecha_recibo)) AS month,
        {$copropiedadNombreContratoExpr} AS categoria,
        1 AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%recibido%'
        AND e.fecha_recibo IS NOT NULL
        AND e.fecha_recibo > 0
        AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
      GROUP BY month, {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ORDER BY month ASC, categoria ASC
    ";

    $sqlInmueblesCopropiedadDesvinculadaMes = "
      SELECT
        MONTH(FROM_UNIXTIME(e.fecha_recibo)) AS month,
        {$copropiedadNombreContratoExpr} AS categoria,
        COUNT(
          DISTINCT COALESCE(
            NULLIF(TRIM(e.id_inmueble_data), ''),
            NULLIF(TRIM(e.id_inmueble), ''),
            NULLIF(TRIM(e.numero_solicitud), '')
          )
        ) AS total
      FROM {$tableContratos} e
      {$whereGeneral}
        AND LOWER(TRIM(COALESCE(e.estado, ''))) LIKE '%recibido%'
        AND e.fecha_recibo IS NOT NULL
        AND e.fecha_recibo > 0
        AND ({$copropiedadKeyContratoExpr}) IS NOT NULL
      GROUP BY month, {$copropiedadKeyContratoExpr}, {$copropiedadNombreContratoExpr}
      ORDER BY month ASC, total DESC
    ";

    $sqlContratos = "
      SELECT
        e._ID,
        e.numero_solicitud,
        e.arrendatario AS cliente,
        e.estado AS estado_contrato,
        e.sucursal,
        e.fecha,
        e.fecha_recibo AS fecha_respuesta,
        e.id_inmueble,
        e.id_inmueble_data,
        e.id_empleado,
        e.fecha_entrega,
        e.inicio_contrato,
        e.meses_contrato,
        e.valor_canon,
        e.valor_administracion,
        e.tasa_administracion,
        e.derechos_inmobiliarios,
        e.aseguradora,
        e.id_copropiedad,
        e.copropiedad,
        e.tipo_inmueble,
        e.gestion_inmueble,
        e.destinacion_inmueble,
        e.estrato,
        -- Barrio: el del contrato; si está vacío, el de su inmueble (id_inmueble_data = _ID, o id_inmueble = codigo).
        COALESCE(
          NULLIF(NULLIF(TRIM(e.barrio), ''), 'Sin dato'),
          (SELECT NULLIF(TRIM(i.barrio), '') FROM {$tableInmuebles} i WHERE CAST(i._ID AS CHAR) = TRIM(e.id_inmueble_data) LIMIT 1),
          (SELECT NULLIF(TRIM(i.barrio), '') FROM {$tableInmuebles} i WHERE TRIM(i.codigo) = TRIM(e.id_inmueble) AND TRIM(e.id_inmueble) <> '' ORDER BY i._ID DESC LIMIT 1)
        ) AS barrio,
        e.medio,
        {$estadoCase} AS estado_calculado
      FROM {$tableContratos} e
      {$whereGeneral}
      ORDER BY e.fecha DESC
    ";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json([
          "error" => true,
          "detail" => $db->error,
          "query" => $sql,
        ], 500);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q($sqlMensual);
    $serieAnual = $q($sqlAnual);
    $estadoCalculado = $q($sqlEstadoCalculado);
    $duracionRangos = $q($sqlDuracion);
    $porTipoInmueble = $q($sqlPorTipoInmueble);
    $porGestionInmueble = $q($sqlPorGestionInmueble);
    $porDestinacion = $q($sqlPorDestinacion);
    $porMedio = $q($sqlPorMedio);
    $porFuncionario = $q($sqlPorFuncionario);
    $porEstrato = $q($sqlPorEstrato);
    $porBarrio = $q($sqlPorBarrio);
    $porEstadoMes = $q($sqlEstadoMes);
    $valoresNuevosPorMes = $q($sqlValoresNuevosPorMes);
    $valoresExpiradosPorMes = $q($sqlValoresExpiradosPorMes);
    $totalValores = $q($sqlTotalValores);
    $promedios = $q($sqlPromedios);
    $promedioValorDestinacionRaw = $q($sqlPromedioValorDestinacion);
    $relacionAfianzadosRaw = $q($sqlRelacionAfianzados);
    $copropiedadesVinculadasRaw = $q($sqlCopropiedadesVinculadas);
    $totalCopropiedadesVinculadasRaw = $q($sqlTotalCopropiedadesVinculadas);
    $inmueblesPorCopropiedadRaw = $q($sqlInmueblesPorCopropiedad);
    $copropiedadesDesvinculadasRaw = $q($sqlCopropiedadesDesvinculadas);
    $inmueblesCopropiedadDesvinculadaRaw = $q($sqlInmueblesCopropiedadDesvinculada);
    $copropiedadesDesvinculadasMesRaw = $q($sqlCopropiedadesDesvinculadasMes);
    $inmueblesCopropiedadDesvinculadaMesRaw = $q($sqlInmueblesCopropiedadDesvinculadaMes);
    $contratosRaw = $q($sqlContratos);

    $total = count($contratosRaw);
    $vigentes = 0;
    $expirados = 0;
    $pendientes = 0;
    $desistidos = 0;

    foreach ($estadoCalculado as $est) {
      if ($est['estado_calcu'] === 'Vigente') {
        $vigentes = (int) $est['total'];
      }
      if ($est['estado_calcu'] === 'Expirado') {
        $expirados = (int) $est['total'];
      }
      if ($est['estado_calcu'] === 'Pendiente') {
        $pendientes = (int) $est['total'];
      }
      if ($est['estado_calcu'] === 'Desistido') {
        $desistidos = (int) $est['total'];
      }
    }

    $mapPorcentaje = function ($data, $baseTotal) {
      return array_map(function ($row) use ($baseTotal) {
        $rowTotal = (int) ($row['total'] ?? 0);
        return [
          "categoria" => isset($row['categoria']) ? $row['categoria'] : 'Sin dato',
          "total" => $rowTotal,
          "porcentaje" => $baseTotal > 0 ? round(($rowTotal / $baseTotal) * 100, 2) : 0,
        ];
      }, array_filter($data, function ($row) {
        return isset($row['categoria']) && $row['categoria'] !== null;
      }));
    };

    $valoresNuevosPorMesFormato = array_map(function ($row) {
      return [
        "month" => (int) ($row['month'] ?? 0),
        "total_valor" => (float) ($row['total_valor'] ?? 0),
        "promedio_valor" => (float) ($row['promedio_valor'] ?? 0),
      ];
    }, $valoresNuevosPorMes);

    $valoresExpiradosPorMesFormato = array_map(function ($row) {
      return [
        "month" => (int) ($row['month'] ?? 0),
        "total_valor" => (float) ($row['total_valor'] ?? 0),
        "promedio_valor" => (float) ($row['promedio_valor'] ?? 0),
      ];
    }, $valoresExpiradosPorMes);

    $totalesValores = [
      "total_nuevos" => (float) ($totalValores[0]['total_nuevos'] ?? 0),
      "total_expirados" => (float) ($totalValores[0]['total_expirados'] ?? 0),
      "total_general" => (float) ($totalValores[0]['total_general'] ?? 0),
      "promedio_valor" => (float) ($totalValores[0]['promedio_valor'] ?? 0),
    ];

    $promedioValorDestinacion = array_map(function ($row) {
      return [
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
        "promedio_valor" => round((float) ($row['promedio_valor'] ?? 0), 2),
      ];
    }, $promedioValorDestinacionRaw);

    $afianzamientoPorcentaje = $mapPorcentaje($relacionAfianzadosRaw, $total);

    $totalContratosConCopropiedad = array_sum(array_map(function ($row) {
      return (int) ($row['total_contratos'] ?? 0);
    }, $copropiedadesVinculadasRaw));

    $copropiedadesVinculadas = array_map(function ($row) use ($totalContratosConCopropiedad) {
      $totalContratos = (int) ($row['total_contratos'] ?? 0);
      return [
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total_contratos" => $totalContratos,
        "total_inmuebles_contrato" => (int) ($row['total_inmuebles_contrato'] ?? 0),
        "porcentaje_contratos" => $totalContratosConCopropiedad > 0
          ? round(($totalContratos / $totalContratosConCopropiedad) * 100, 2)
          : 0,
      ];
    }, $copropiedadesVinculadasRaw);

    $inmueblesPorCopropiedad = array_map(function ($row) {
      return [
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
      ];
    }, $inmueblesPorCopropiedadRaw);

    $copropiedadesDesvinculadas = array_map(function ($row) {
      return [
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
        "total_inmuebles" => (int) ($row['total_inmuebles'] ?? 0),
      ];
    }, $copropiedadesDesvinculadasRaw);

    $inmueblesCopropiedadDesvinculada = array_map(function ($row) {
      return [
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
      ];
    }, $inmueblesCopropiedadDesvinculadaRaw);

    $copropiedadesDesvinculadasMes = array_map(function ($row) {
      return [
        "month" => (int) ($row['month'] ?? 0),
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
      ];
    }, $copropiedadesDesvinculadasMesRaw);

    $inmueblesCopropiedadDesvinculadaMes = array_map(function ($row) {
      return [
        "month" => (int) ($row['month'] ?? 0),
        "categoria" => $row['categoria'] ?? 'Sin dato',
        "total" => (int) ($row['total'] ?? 0),
      ];
    }, $inmueblesCopropiedadDesvinculadaMesRaw);

    $isSinDatoCanon = function ($value) {
      if ($value === null) {
        return true;
      }
      $raw = trim((string) $value);
      if ($raw === '') {
        return true;
      }
      $rawLower = strtolower($raw);
      return in_array($rawLower, ['sin dato', 'n/a', 'na', 'null', '-'], true);
    };

    $canonNormalizado = function ($value) {
      $raw = trim((string) $value);
      $raw = str_replace(['$', 'COP', 'cop', ' '], '', $raw);
      $raw = str_replace('.', '', $raw);
      $raw = str_replace(',', '.', $raw);
      if ($raw === '' || !is_numeric($raw)) {
        return null;
      }
      return (float) $raw;
    };

    $diagnostico = [
      "total_contratos_en_resultado" => $total,
      "con_fecha_referencia" => 0,
      "sin_fecha_referencia" => 0,
      "usando_fecha_entrega" => 0,
      "usando_inicio_contrato" => 0,
      "con_valor_canon" => 0,
      "sin_valor_canon" => 0,
      "valor_canon_no_numerico" => 0,
      "id_copropiedad_cero" => 0,
    ];

    foreach ($contratosRaw as $row) {
      $fechaEntrega = isset($row['fecha_entrega']) ? (int) $row['fecha_entrega'] : 0;
      $fechaInicio = isset($row['inicio_contrato']) ? (int) $row['inicio_contrato'] : 0;
      if ($fechaEntrega > 0) {
        $diagnostico["con_fecha_referencia"]++;
        $diagnostico["usando_fecha_entrega"]++;
      } elseif ($fechaInicio > 0) {
        $diagnostico["con_fecha_referencia"]++;
        $diagnostico["usando_inicio_contrato"]++;
      } else {
        $diagnostico["sin_fecha_referencia"]++;
      }

      $canon = $row['valor_canon'] ?? null;
      if ($isSinDatoCanon($canon)) {
        $diagnostico["sin_valor_canon"]++;
      } else {
        $canonNum = $canonNormalizado($canon);
        if ($canonNum === null) {
          $diagnostico["valor_canon_no_numerico"]++;
        } else {
          $diagnostico["con_valor_canon"]++;
        }
      }

      $idCop = trim((string) ($row['id_copropiedad'] ?? ''));
      if ($idCop === '0') {
        $diagnostico["id_copropiedad_cero"]++;
      }
    }

    $resp = [
      "success" => true,
      "year" => $year,
      "total_year" => array_sum(array_column($serieMensual, 'total')),
      "serie_mensual" => $serieMensual,
      "serie_anual" => $serieAnual,
      "serie_estado_mes" => $porEstadoMes,
      "estado_calculado" => $estadoCalculado,
      "duracion_porcentaje" => $mapPorcentaje($duracionRangos, $total),
      "tipo_inmueble_porcentaje" => $mapPorcentaje($porTipoInmueble, $total),
      "gestion_inmueble_porcentaje" => $mapPorcentaje($porGestionInmueble, $total),
      "destinacion_porcentaje" => $mapPorcentaje($porDestinacion, $total),
      "medio_porcentaje" => $mapPorcentaje($porMedio, $total),
      "funcionario_porcentaje" => $mapPorcentaje($porFuncionario, $total),
      "estrato_porcentaje" => $mapPorcentaje($porEstrato, $total),
      "barrio_porcentaje" => $mapPorcentaje(
        $porBarrio,
        count($porBarrio) > 0 ? array_sum(array_column($porBarrio, 'total')) : 1
      ),
      "promedio_valor_destinacion" => $promedioValorDestinacion,
      "afianzamiento_porcentaje" => $afianzamientoPorcentaje,
      "copropiedades_vinculadas_total" => (int) ($totalCopropiedadesVinculadasRaw[0]['total'] ?? 0),
      "copropiedades_vinculadas" => $copropiedadesVinculadas,
      "inmuebles_por_copropiedad" => $inmueblesPorCopropiedad,
      "copropiedades_desvinculadas" => $copropiedadesDesvinculadas,
      "inmuebles_por_copropiedad_desvinculada" => $inmueblesCopropiedadDesvinculada,
      "copropiedades_desvinculadas_mes" => $copropiedadesDesvinculadasMes,
      "inmuebles_por_copropiedad_desvinculada_mes" => $inmueblesCopropiedadDesvinculadaMes,
      "valores_nuevos_por_mes" => $valoresNuevosPorMesFormato,
      "valores_expirados_por_mes" => $valoresExpiradosPorMesFormato,
      "totales_valores" => $totalesValores,
      "promedios" => [
        "tasa_administracion" => isset($promedios[0]['prom_tasa_admin']) ? round((float) $promedios[0]['prom_tasa_admin'], 2) : 0,
        "duracion_meses" => isset($promedios[0]['prom_duracion_meses']) ? round((float) $promedios[0]['prom_duracion_meses'], 2) : 0,
        "valor_canon" => isset($promedios[0]['prom_valor_canon']) ? round((float) $promedios[0]['prom_valor_canon'], 2) : 0,
      ],
      "filtros_aplicados" => [
        "year" => $year,
        "id_empleado" => $filtroIdEmpleado ?: null,
        "tipo_inmueble" => $filtroTipoInmueble ?: null,
        "gestion_inmueble" => $filtroGestionInmueble ?: null,
        "destinacion_inmueble" => $filtroDestinacionInmueble ?: null,
        "estado" => $filtroEstado ?: null,
        "estrato" => $filtroEstrato ?: null,
        "medio" => $filtroMedio ?: null,
      ],
      "diagnostico" => $diagnostico,
      "contratos" => array_map(function ($row) {
        $row["fecha_ts"] = isset($row["fecha"]) ? (int) $row["fecha"] : null;
        $row["fecha_respuesta_ts"] = isset($row["fecha_respuesta"]) ? (int) $row["fecha_respuesta"] : null;
        return $row;
      }, $contratosRaw),
      "totales" => [
        "total" => $total,
        "vigentes" => $vigentes,
        "expirados" => $expirados,
        "pendientes" => $pendientes,
        "desistidos" => $desistidos,
        "tasa_vigencia" => $total > 0 ? round(($vigentes / $total) * 100, 2) : 0,
      ],
    ];

    json($resp);
  }
}
