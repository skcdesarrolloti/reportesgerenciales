<?php
// Llamadas.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class Llamadas
{
  protected static function table()
  {
    return DB_PREFIX . "jet_cct_cct_llamadas";
  }

  protected static function query($sql)
  {
    $db = db();
    $res = $db->query($sql);

    if (!$res) {
      // Si es error de tabla no existe, devolver array vacío
      if (strpos($db->error, "doesn't exist") !== false) {
        return [];
      }

      json([
        "error"   => true,
        "message" => "Error de consulta SQL",
        "detail"  => $db->error,
        "sql"     => $sql
      ], 500);
    }

    return fetch_all_assoc($res);
  }

  // =============================
  //   API PRINCIPAL DE ESTADÍSTICAS
  // =============================
  public static function estadisticas()
  {
    $db = db();
    $table = self::table();
    $historicalMinTs = 1640995200; // 2022-01-01 00:00:00 UTC

    // ----------------------------
    // FILTROS
    // ----------------------------
    $year = param("year");
    $id_empleado = param("id_empleado");
    $tipo_inmueble = param("tipo_inmueble");
    $destinacion_inmueble = param("destinacion_inmueble");
    $medio = param("medio");
    $merece_ticket = param("merece_ticket");
    $motivo = param("motivo");
    $presupuesto = param("presupuesto");
    $includeAdvanced = param("include_advanced");
    $includeAdvanced = !($includeAdvanced === "0" || $includeAdvanced === 0 || $includeAdvanced === "false");

    $filter = "";
    $filterWithoutYear = "";
    $andClause = [];
    $andClauseWithoutYear = [];

    // Año
    if ($year && is_numeric($year)) {
      $yearInt = intval($year);
      $yearStart = mktime(0, 0, 0, 1, 1, $yearInt);
      $yearEnd = mktime(0, 0, 0, 1, 1, $yearInt + 1);
      $andClause[] = "fecha >= {$yearStart} AND fecha < {$yearEnd}";
    }

    // Filtro de rango de meses (para "Acumulado del año" y "Año anterior")
    $monthFrom = param("month_from", null);
    $monthTo   = param("month_to", null);
    if ($monthFrom !== null && $monthFrom !== '' && (int) $monthFrom > 0) {
      $monthFrom = max(1, min(12, (int) $monthFrom));
    } else {
      $monthFrom = null;
    }
    if ($monthTo !== null && $monthTo !== '' && (int) $monthTo > 0) {
      $monthTo = max(1, min(12, (int) $monthTo));
    } else {
      $monthTo = null;
    }
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      $tmp = $monthFrom;
      $monthFrom = $monthTo;
      $monthTo = $tmp;
    }
    $monthParam = param("month", null);
    if ($monthParam !== null && $monthParam !== '' && (int) $monthParam > 0) {
      $month = max(1, min(12, (int) $monthParam));
    } else {
      $month = null;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $tsFrom = mktime(0, 0, 0, $monthFrom, 1, $yearInt);
      $endDay = (int) date('t', mktime(0, 0, 0, $monthTo, 1, $yearInt));
      $tsTo = mktime(23, 59, 59, $monthTo, $endDay, $yearInt);
      $andClause[] = "fecha >= {$tsFrom} AND fecha <= {$tsTo}";
    } elseif ($month !== null) {
      $tsFrom = mktime(0, 0, 0, $month, 1, $yearInt);
      $endDay = (int) date('t', mktime(0, 0, 0, $month, 1, $yearInt));
      $tsTo = mktime(23, 59, 59, $month, $endDay, $yearInt);
      $andClause[] = "fecha >= {$tsFrom} AND fecha <= {$tsTo}";
    }

    // Funcionario
    if ($id_empleado) {
      $andClause[] = "id_empleado = '" . $db->real_escape_string($id_empleado) . "'";
      $andClauseWithoutYear[] = "id_empleado = '" . $db->real_escape_string($id_empleado) . "'";
    }

    // Tipo inmueble
    if ($tipo_inmueble) {
      $andClause[] = "tipo_inmueble = '" . $db->real_escape_string($tipo_inmueble) . "'";
      $andClauseWithoutYear[] = "tipo_inmueble = '" . $db->real_escape_string($tipo_inmueble) . "'";
    }

    // Destinacion inmueble
    if ($destinacion_inmueble) {
      $andClause[] = "destinacion = '" . $db->real_escape_string($destinacion_inmueble) . "'";
      $andClauseWithoutYear[] = "destinacion = '" . $db->real_escape_string($destinacion_inmueble) . "'";
    }

    // Medio
    if ($medio) {
      $andClause[] = "medio = '" . $db->real_escape_string($medio) . "'";
      $andClauseWithoutYear[] = "medio = '" . $db->real_escape_string($medio) . "'";
    }

    // Merece ticket
    if ($merece_ticket) {
      $andClause[] = "merece_ticket = '" . $db->real_escape_string($merece_ticket) . "'";
      $andClauseWithoutYear[] = "merece_ticket = '" . $db->real_escape_string($merece_ticket) . "'";
    }

    // Motivo (tema_ayuda)
    if ($motivo) {
      $andClause[] = "tema_ayuda = '" . $db->real_escape_string($motivo) . "'";
      $andClauseWithoutYear[] = "tema_ayuda = '" . $db->real_escape_string($motivo) . "'";
    }

    // Presupuesto
    if ($presupuesto) {
      $andClause[] = "presupuesto = '" . $db->real_escape_string($presupuesto) . "'";
      $andClauseWithoutYear[] = "presupuesto = '" . $db->real_escape_string($presupuesto) . "'";
    }

    // Construir WHERE clauses
    $whereClause = !empty($andClause) ? " WHERE " . implode(" AND ", $andClause) : "";
    $whereClauseWithoutYear = !empty($andClauseWithoutYear) ? " WHERE " . implode(" AND ", $andClauseWithoutYear) : "";

    // Helper rápido
    $Q = function ($sql) {
      return Llamadas::query($sql);
    };

    $data = [];

    // ===========================================
    // 🔥 DESGLOSE DEL AÑO SELECCIONADO
    // ===========================================

    // TOTAL REAL de llamadas (incluye todas, incluso sin tema_ayuda)
    $totalLlamadasResult = $Q("
            SELECT COUNT(*) AS total FROM $table $whereClause
        ");
    $data["total_llamadas"] = $totalLlamadasResult[0]["total"] ?? 0;

    // TICKETS REALMENTE CREADOS - JOIN con la tabla real de tickets
    // Esto asegura que solo contamos tickets que EXISTEN en el sistema
    $ticketsTable = DB_PREFIX . 'jet_cct_tickets';
    
    // Crear WHERE calificado para evitar ambiguedad con columnas en JOIN
    $whereClauseQualified = preg_replace(
      ['/\bFROM_UNIXTIME\(fecha/', '/(?<!\.)\bfecha\b/', '/\btema_ayuda\b/', '/\btipo_inmueble\b/', '/\bmedio\b/', '/\bmerece_ticket\b/', '/\bdestinacion\b/', '/\bpresupuesto\b/', '/\bid_empleado\b/'],
      ['FROM_UNIXTIME(l.fecha', 'l.fecha', 'l.tema_ayuda', 'l.tipo_inmueble', 'l.medio', 'l.merece_ticket', 'l.destinacion', 'l.presupuesto', 'l.id_empleado'],
      $whereClause
    );
    
    $ticketsCreadosResult = $Q("
            SELECT COUNT(DISTINCT t._ID) AS total 
            FROM $table l
            INNER JOIN $ticketsTable t ON l.id_ticket = CAST(t._ID AS CHAR) COLLATE utf8mb4_unicode_ci
            $whereClauseQualified
        ");
    $data["tickets_creados"] = $ticketsCreadosResult[0]["total"] ?? 0;

    // DESGLOSE DE TICKETS POR ESTADO COMERCIAL
    // Muestra la conversión desde llamadas hasta estado final del ticket
    $data["tickets_por_estado_comercial"] = $Q("
            SELECT 
                COALESCE(t.estado_comercial, 'Sin estado') AS estado,
                COUNT(DISTINCT t._ID) AS total
            FROM $table l
            INNER JOIN $ticketsTable t ON l.id_ticket = CAST(t._ID AS CHAR) COLLATE utf8mb4_unicode_ci
            $whereClauseQualified
            GROUP BY t.estado_comercial
            ORDER BY total DESC
        ");

    // CONTEO DE TICKETS ENTREGADOS (CONVERSIÓN)
    // Estos son los tickets que llegaron a estado "Entregado"
    $ticketsEntregadosResult = $Q("
            SELECT COUNT(DISTINCT t._ID) AS total
            FROM $table l
            INNER JOIN $ticketsTable t ON l.id_ticket = CAST(t._ID AS CHAR) COLLATE utf8mb4_unicode_ci
            $whereClauseQualified
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "t.estado_comercial = 'Entregado'
        ");
    $data["tickets_entregados"] = $ticketsEntregadosResult[0]["total"] ?? 0;
    $data["por_motivo"] = $Q("
            SELECT tema_ayuda AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "tema_ayuda IS NOT NULL AND tema_ayuda != ''
            GROUP BY tema_ayuda
            ORDER BY total DESC
        ");

    $data["merece_ticket"] = $Q("
            SELECT merece_ticket AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "merece_ticket IS NOT NULL AND merece_ticket != ''
            GROUP BY merece_ticket
        ");

    $data["por_medio"] = $Q("
            SELECT medio AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "medio IS NOT NULL AND medio != ''
            GROUP BY medio
            ORDER BY total DESC
        ");

    $data["por_tipo_inmueble"] = $Q("
            SELECT tipo_inmueble AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "tipo_inmueble IS NOT NULL AND tipo_inmueble != ''
            GROUP BY tipo_inmueble
            ORDER BY total DESC
        ");

    $data["por_destinacion"] = $Q("
            SELECT destinacion AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "destinacion IS NOT NULL AND destinacion != ''
            GROUP BY destinacion
            ORDER BY total DESC
        ");

    $data["por_uso"] = $Q("
            SELECT uso AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "uso IS NOT NULL AND uso != ''
            GROUP BY uso
            ORDER BY total DESC
        ");

    // Por funcionario (consultor)
    $data["por_funcionario"] = $Q("
            SELECT
              l.id_empleado AS funcionario,
              COALESCE(f.nombre, l.id_empleado, 'Sin funcionario') AS nombre,
              COUNT(*) AS total
            FROM $table l
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON l.id_empleado COLLATE utf8mb4_unicode_ci = f.id_empleado COLLATE utf8mb4_unicode_ci
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "l.id_empleado IS NOT NULL AND l.id_empleado != '' AND l.id_empleado != 'Sin dato'
            GROUP BY l.id_empleado, f.nombre
            ORDER BY total DESC
        ");

    // ===========================================
    // 🔥 OPCIONES PARA DROPDOWNS (sin filtro de año)
    // ===========================================
    // Estas queries llenan los dropdowns, sin aplicar el filtro de año
    // para que siempre haya opciones disponibles en los selectores

    // Para dropdown de funcionarios, necesitamos evitar ambigüedad al usar JOIN
    // Construimos una versión modificada del WHERE sin el filtro de id_empleado
    $andClauseWithoutYearForJoin = array_filter($andClauseWithoutYear, function ($clause) {
      return strpos($clause, 'id_empleado') === false;
    });
    $whereClauseForJoin = !empty($andClauseWithoutYearForJoin) ? " WHERE " . implode(" AND ", $andClauseWithoutYearForJoin) : "";

    $data["dropdown_tipo_inmueble"] = $Q("
            SELECT tipo_inmueble AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "tipo_inmueble IS NOT NULL AND tipo_inmueble != '' AND tipo_inmueble != 'Sin dato'
            GROUP BY tipo_inmueble
            ORDER BY total DESC
        ");

    $data["dropdown_destinacion"] = $Q("
            SELECT destinacion AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "destinacion IS NOT NULL AND destinacion != '' AND destinacion != 'Sin dato'
            GROUP BY destinacion
            ORDER BY total DESC
        ");

    $data["dropdown_medio"] = $Q("
            SELECT medio AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "medio IS NOT NULL AND medio != '' AND medio != 'Sin dato'
            GROUP BY medio
            ORDER BY total DESC
        ");

    $data["dropdown_merece_ticket"] = $Q("
            SELECT merece_ticket AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "merece_ticket IS NOT NULL AND merece_ticket != '' AND merece_ticket != 'Sin dato'
            GROUP BY merece_ticket
        ");

    $data["dropdown_motivo"] = $Q("
            SELECT tema_ayuda AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "tema_ayuda IS NOT NULL AND tema_ayuda != '' AND tema_ayuda != 'Sin dato'
            GROUP BY tema_ayuda
            ORDER BY total DESC
        ");

    $data["dropdown_funcionarios"] = $Q("
            SELECT 
              l.id_empleado AS categoria,
              COALESCE(f.nombre, l.id_empleado) AS nombre,
              COUNT(*) AS total
            FROM $table l
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON l.id_empleado = f.id_empleado COLLATE utf8mb4_unicode_ci
            $whereClauseForJoin
            " . (!empty($whereClauseForJoin) ? "AND " : "WHERE ") . "l.id_empleado IS NOT NULL AND l.id_empleado != '' AND l.id_empleado != 'Sin dato'
            GROUP BY l.id_empleado, f.nombre
            ORDER BY total DESC
        ");

    $data["dropdown_presupuesto"] = $Q("
            SELECT presupuesto AS categoria, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "presupuesto IS NOT NULL AND presupuesto != '' AND presupuesto != 'Sin dato'
            GROUP BY presupuesto
            ORDER BY presupuesto+0 ASC
        ");

    // ---------------------------------
    // PRESUPUESTO (ordenado numéricamente)
    // ---------------------------------
    $data["por_presupuesto"] = $Q("
            SELECT presupuesto AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "presupuesto IS NOT NULL AND presupuesto!='' AND presupuesto!='Sin dato'
            GROUP BY presupuesto
            ORDER BY presupuesto+0 ASC
        ");

    if ($includeAdvanced) {
      // ---------------------------------
      // FACTORES IMPORTANTES (multivalor)
      // ---------------------------------
      $factoresQuery = "
            SELECT TRIM(factor) AS categoria, COUNT(*) AS total
            FROM (
                SELECT SUBSTRING_INDEX(
                        SUBSTRING_INDEX(factores_importantes, ',', n.n),
                    ',', -1) AS factor
                FROM $table
                JOIN (
                    SELECT 1 n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6
                ) n
                    ON n.n <= 1 + LENGTH(factores_importantes) - LENGTH(REPLACE(factores_importantes, ',', ''))
                $whereClause
            ) x
            WHERE factor IS NOT NULL AND factor!='' AND factor!='Sin dato'
            GROUP BY categoria
            ORDER BY total DESC
        ";
      $data["por_factores"] = $Q($factoresQuery);

      // ---------------------------------
      // OBSERVACIONES
      // ---------------------------------
      $data["por_observacion"] = $Q("
            SELECT observacion AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "observacion IS NOT NULL AND observacion!='' AND observacion!='Sin dato'
            GROUP BY observacion
            ORDER BY total DESC
        ");

      // ---------------------------------
      // FUNCIONARIO PORCENTAJE
      // ---------------------------------
      $data["funcionario_porcentaje"] = $Q("
            SELECT id_empleado AS categoria, COUNT(*) AS total
            FROM $table
            $whereClause
            " . (!empty($whereClause) ? "AND " : "WHERE ") . "id_empleado IS NOT NULL AND id_empleado!='' AND id_empleado!='Sin dato'
            GROUP BY id_empleado
            ORDER BY total DESC
        ");
    } else {
      $data["por_factores"] = [];
      $data["por_observacion"] = [];
      $data["funcionario_porcentaje"] = [];
    }

    // ==================================================
    // 🔥 SERIES HISTÓRICAS – AÑO POR AÑO
    // ==================================================

    $data["serie_anual_total_llamadas"] = $Q("
            SELECT FROM_UNIXTIME(fecha,'%Y') AS year, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "fecha >= {$historicalMinTs}
            GROUP BY year
            ORDER BY year ASC
        ");

    $data["serie_anual_ticket"] = $Q("
            SELECT FROM_UNIXTIME(fecha,'%Y') AS year, COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "merece_ticket='Si' AND fecha >= {$historicalMinTs}
            GROUP BY year
            ORDER BY year ASC
        ");

    // ==================================================
    // 🔥 SERIE MENSUAL (para comparativa mes a mes)
    // ==================================================
    // Construir WHERE clause para serie mensual con año obligatorio
    $whereSerieM = [];
    if ($year && is_numeric($year)) {
      $yearIntSerie = intval($year);
      $yearStartSerie = mktime(0, 0, 0, 1, 1, $yearIntSerie);
      $yearEndSerie = mktime(0, 0, 0, 1, 1, $yearIntSerie + 1);
      $whereSerieM[] = "fecha >= {$yearStartSerie} AND fecha < {$yearEndSerie}";
    }
    // Agregar otros filtros (sin año)
    $whereSerieM = array_merge($whereSerieM, $andClauseWithoutYear);
    $whereSerieClause = !empty($whereSerieM) ? " WHERE " . implode(" AND ", $whereSerieM) : "";

    $data["serie_mensual"] = $Q("
            SELECT MONTH(FROM_UNIXTIME(fecha)) AS month, COUNT(*) AS total
            FROM $table
            $whereSerieClause
            GROUP BY month
            ORDER BY month ASC
        ");

    // ==================================================
    // SERIE MENSUAL HISTÓRICA (todos los años)
    // ==================================================
    $data["serie_mensual_historico"] = $Q("
            SELECT 
              FROM_UNIXTIME(fecha,'%Y') AS year,
              MONTH(FROM_UNIXTIME(fecha)) AS month,
              COUNT(*) AS total
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "fecha >= {$historicalMinTs}
            GROUP BY year, month
            ORDER BY year ASC, month ASC
        ");

    // ==================================================
    // SERIE ACUMULADO (suma continua por año)
    // ==================================================
    $data["serie_acumulado"] = $Q("
            SELECT 
              FROM_UNIXTIME(fecha,'%Y') AS year,
              COUNT(*) AS total_year,
              SUM(COUNT(*)) OVER (ORDER BY FROM_UNIXTIME(fecha,'%Y')) AS acumulado
            FROM $table
            $whereClauseWithoutYear
            " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "fecha >= {$historicalMinTs}
            GROUP BY year
            ORDER BY year ASC
        ");

    // ==================================================
    // DESGLOSE AÑO-A-AÑO (Motivo, Medio, Tipo, Uso…)
    // ==================================================

    $data["motivo_por_anio"] = $Q("
    SELECT 
        tema_ayuda AS motivo,
        FROM_UNIXTIME(fecha,'%Y') AS year,
        COUNT(*) AS total
    FROM $table
    $whereClauseWithoutYear
    " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "tema_ayuda IS NOT NULL 
      AND tema_ayuda!=''
      AND fecha >= {$historicalMinTs}
    GROUP BY motivo, year
    ORDER BY motivo, year ASC
");


    $data["medio_por_anio"] = $Q("
    SELECT 
        medio,
        FROM_UNIXTIME(fecha,'%Y') AS year,
        COUNT(*) AS total
    FROM $table
    $whereClauseWithoutYear
    " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "medio IS NOT NULL 
      AND medio!=''
      AND fecha >= {$historicalMinTs}
    GROUP BY medio, year
    ORDER BY medio, year ASC
");


    $data["tipo_inmueble_anual"] = $Q("
    SELECT 
        tipo_inmueble AS tipo,
        FROM_UNIXTIME(fecha,'%Y') AS year,
        COUNT(*) AS total
    FROM $table
    $whereClauseWithoutYear
    " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "tipo_inmueble IS NOT NULL 
      AND tipo_inmueble!=''
      AND fecha >= {$historicalMinTs}
    GROUP BY tipo, year
    ORDER BY tipo, year ASC
");

    $data["destinacion_anual"] = $Q("
    SELECT 
        destinacion,
        FROM_UNIXTIME(fecha,'%Y') AS year,
        COUNT(*) AS total
    FROM $table
    $whereClauseWithoutYear
    " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "destinacion IS NOT NULL
      AND destinacion!=''
      AND fecha >= {$historicalMinTs}
    GROUP BY destinacion, year
    ORDER BY destinacion, year ASC
");


    $data["uso_anual"] = $Q("
    SELECT 
        uso,
        FROM_UNIXTIME(fecha,'%Y') AS year,
        COUNT(*) AS total
    FROM $table
    $whereClauseWithoutYear
    " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "uso IS NOT NULL 
      AND uso!=''
      AND fecha >= {$historicalMinTs}
    GROUP BY uso, year
    ORDER BY uso, year ASC
");


    // ==================================================
    // 🔥 TOP 10 MOTIVOS CON MAYOR CRECIMIENTO (FIX)
    // ==================================================
    if ($includeAdvanced) {
      $data["top_crecimiento_motivo"] = $Q("
            SELECT 
                motivo,
                MIN(year_val) AS first_year,
                MAX(year_val) AS last_year,
                SUBSTRING_INDEX(GROUP_CONCAT(total ORDER BY year_val ASC), ',', 1) AS total_inicio,
                SUBSTRING_INDEX(GROUP_CONCAT(total ORDER BY year_val DESC), ',', 1) AS total_fin,
                (
                    SUBSTRING_INDEX(GROUP_CONCAT(total ORDER BY year_val DESC), ',', 1)
                    -
                    SUBSTRING_INDEX(GROUP_CONCAT(total ORDER BY year_val ASC), ',', 1)
                ) AS crecimiento
            FROM (
                SELECT 
                    tema_ayuda AS motivo,
                    FROM_UNIXTIME(fecha, '%Y') AS year_val,
                    COUNT(*) AS total
                FROM $table
                $whereClauseWithoutYear
                " . (!empty($whereClauseWithoutYear) ? "AND " : "WHERE ") . "tema_ayuda IS NOT NULL AND tema_ayuda!='' AND fecha >= {$historicalMinTs}
                GROUP BY motivo, year_val
            ) x
            GROUP BY motivo
            ORDER BY crecimiento DESC
            LIMIT 10
        ");
    } else {
      $data["top_crecimiento_motivo"] = [];
    }

    // ==================================================
    // 🔥 SEMÁFORO DE DESEMPEÑO ANUAL
    // ==================================================
    $rowsVariacion = $data["serie_anual_total_llamadas"];
    $calif = [];

    for ($i = 1; $i < count($rowsVariacion); $i++) {
      $prev = $rowsVariacion[$i - 1]["total"];
      $curr = $rowsVariacion[$i]["total"];

      if ($prev == 0) {
        $variacion = 0;
      } else {
        $variacion = (($curr - $prev) / $prev) * 100;
      }

      $calif[] = [
        "year" => $rowsVariacion[$i]["year"],
        "variacion" => round($variacion, 2),
        "color" =>
        $variacion > 5 ? "green" : ($variacion >= -5 ? "yellow" : "red"),
        "mensaje" =>
        $variacion > 5
          ? "Crecimiento fuerte"
          : ($variacion >= -5
            ? "Estabilidad"
            : "Decrecimiento importante")
      ];
    }

    $data["calificacion_anual"] = $calif;

    // ============================================
    // RESPUESTA FINAL
    // ============================================
    json([
      "success" => true,
      "year" => $year,
      "data" => $data
    ]);
  }
}
