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

class ReporteCompetencias
{
  protected static function cfg($tipo)
  {
    $configs = [
      'precaptaciones' => [
        'table'      => DB_PREFIX . 'jet_cct_precaptaciones',
        'date_col'   => 'fecha',
        'id_field'   => 'id_empleado',
        'barrio'     => 'barrio',
        'categoria'  => 'categoria',
        'destinacion' => 'tipo_inmueble',
        'competencia' => 'competencia',
      ],
      'avisos' => [
        'table'      => DB_PREFIX . 'jet_cct_retoques',
        'date_col'   => 'fecha',
        'id_field'   => 'id_empleado',
        'barrio'     => 'barrio',
        'categoria'  => 'categoria',
        'destinacion' => 'tipo_inmueble',
        'competencia' => 'competencia',
      ],
    ];

    return isset($configs[$tipo]) ? $configs[$tipo] : null;
  }

  public static function estadisticas()
  {
    $db   = db();
    $tipo = strtolower(param('tipo', 'precaptaciones'));
    $year = (int) param('year', date('Y'));

    $cfg = self::cfg($tipo);
    if (!$cfg) {
      json(["error" => true, "message" => "Tipo invalido"], 400);
    }

    $table = $cfg['table'];
    $dateCol = $cfg['date_col'];
    $competenciaCol = $cfg['competencia'];
    $barrioCol = $cfg['barrio'];
    $categoriaCol = $cfg['categoria'];
    $destinacionCol = $cfg['destinacion'];

    $whereYear = "WHERE {$dateCol} IS NOT NULL 
                   AND YEAR(FROM_UNIXTIME({$dateCol})) = {$year}
                   AND {$competenciaCol} IS NOT NULL
                   AND {$competenciaCol} != ''";

    $sqlBase = "
      SELECT 
        {$barrioCol} AS barrio,
        {$categoriaCol} AS categoria,
        {$destinacionCol} AS destinacion,
        {$competenciaCol} AS competencia
      FROM {$table}
      {$whereYear}
    ";

    $res = $db->query($sqlBase);
    if (!$res) {
      json(["error" => true, "detail" => $db->error], 500);
    }

    $rows = fetch_all_assoc($res);

    $normalize = function ($value, $default = 'Sin dato') {
      $clean = trim((string)$value);
      return $clean === '' ? $default : $clean;
    };

    // Convierte "a:2:{...}" o "valor1,valor2" en array limpio
    $parseCompetencias = function ($raw) {
      $out = [];
      $raw = trim((string)$raw);
      if ($raw === '') {
        return $out;
      }

      $un = @unserialize($raw);
      if ($un !== false && is_array($un)) {
        $out = $un;
      } else {
        $out = explode(',', $raw);
      }

      $out = array_map(function ($v) {
        return trim((string)$v);
      }, $out);
      $out = array_filter($out, function ($v) {
        return $v !== '';
      });

      return array_values($out);
    };

    $totalCompetencias = 0;
    $competidores = [];
    $porBarrio = [];
    $porCategoria = [];
    $porDestinacion = [];
    $matrizBarrio = [];

    foreach ($rows as $row) {
      $barrio = $normalize($row['barrio']);
      $categoria = $normalize($row['categoria']);
      $destinacion = $normalize($row['destinacion']);
      $listaCompetencias = $parseCompetencias($row['competencia']);

      foreach ($listaCompetencias as $comp) {
        $totalCompetencias++;
        $claveComp = strtoupper(trim($comp));
        $nombreComp = $comp === '' ? 'Sin dato' : $comp;

        if (!isset($competidores[$claveComp])) {
          $competidores[$claveComp] = ['competidor' => $nombreComp, 'total' => 0];
        }
        $competidores[$claveComp]['total']++;

        $kBarrio = $barrio . '|' . $claveComp;
        if (!isset($porBarrio[$kBarrio])) {
          $porBarrio[$kBarrio] = [
            'barrio' => $barrio,
            'competidor' => $nombreComp,
            'total' => 0,
          ];
        }
        $porBarrio[$kBarrio]['total']++;

        $kCat = $categoria . '|' . $claveComp;
        if (!isset($porCategoria[$kCat])) {
          $porCategoria[$kCat] = [
            'categoria' => $categoria,
            'competidor' => $nombreComp,
            'total' => 0,
          ];
        }
        $porCategoria[$kCat]['total']++;

        $kDest = $destinacion . '|' . $claveComp;
        if (!isset($porDestinacion[$kDest])) {
          $porDestinacion[$kDest] = [
            'destinacion' => $destinacion,
            'competidor' => $nombreComp,
            'total' => 0,
          ];
        }
        $porDestinacion[$kDest]['total']++;

        if (!isset($matrizBarrio[$barrio])) {
          $matrizBarrio[$barrio] = ['barrio' => $barrio, 'total' => 0];
        }
        $matrizBarrio[$barrio]['total']++;
      }
    }

    $competidoresList = array_values($competidores);
    usort($competidoresList, function ($a, $b) {
      return $b['total'] <=> $a['total'];
    });
    $competidoresList = array_slice($competidoresList, 0, 20);

    $porBarrioList = array_values($porBarrio);
    usort($porBarrioList, function ($a, $b) {
      if ($a['barrio'] === $b['barrio']) {
        return $b['total'] <=> $a['total'];
      }
      return strcmp($a['barrio'], $b['barrio']);
    });

    $porCategoriaList = array_values($porCategoria);
    usort($porCategoriaList, function ($a, $b) {
      if ($a['categoria'] === $b['categoria']) {
        return $b['total'] <=> $a['total'];
      }
      return strcmp($a['categoria'], $b['categoria']);
    });

    $porDestinacionList = array_values($porDestinacion);
    usort($porDestinacionList, function ($a, $b) {
      if ($a['destinacion'] === $b['destinacion']) {
        return $b['total'] <=> $a['total'];
      }
      return strcmp($a['destinacion'], $b['destinacion']);
    });

    $matrizBarrioList = array_values($matrizBarrio);
    usort($matrizBarrioList, function ($a, $b) {
      return $b['total'] <=> $a['total'];
    });

    json([
      "success" => true,
      "tipo" => $tipo,
      "year" => $year,
      "total_competencias" => $totalCompetencias,
      "competidores" => $competidoresList,
      "por_barrio" => $porBarrioList,
      "por_categoria" => $porCategoriaList,
      "por_destinacion" => $porDestinacionList,
      "matriz_barrio" => $matrizBarrioList,
    ]);
  }
}
