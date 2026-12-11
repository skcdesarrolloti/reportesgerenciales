<?php

/**
 * Pendientes y cumplimiento de revisiones (preventivas y servicios publicos).
 *
 * Las reglas de pendientes replican control-servicios-inmobiliarios:
 * PendingQueriesConcern, PublicServicesSchedule y PublicServicesDateRecovery.
 * Si cambian alla, deben cambiar aqui.
 */
class RevisionesCumplimiento
{
  // Version 2: pendientes del dia con las reglas de la app nativa.
  const VERSION = 2;
  const ZONA = 'America/Bogota';

  private static function zona()
  {
    return new DateTimeZone(self::ZONA);
  }

  private static function fecha($ts)
  {
    return (new DateTimeImmutable('@' . (int)$ts))->setTimezone(self::zona());
  }

  public static function timestamp($valor)
  {
    if ($valor === null || trim((string)$valor) === '') return 0;
    if (is_numeric($valor)) {
      $ts = (int)$valor;
      return $ts > 9999999999 ? (int)floor($ts / 1000) : max(0, $ts);
    }
    return max(0, (int)strtotime((string)$valor));
  }

  private static function primerTimestamp(array $valores)
  {
    foreach ($valores as $valor) {
      $ts = self::timestamp($valor);
      if ($ts > 0) return $ts;
    }
    return 0;
  }

  private static function serieVacia()
  {
    $serie = [];
    for ($mes = 1; $mes <= 12; $mes++) $serie[$mes] = ['month' => $mes, 'total' => 0];
    return $serie;
  }

  private static function claveServicio($valor)
  {
    $valor = function_exists('mb_strtolower') ? mb_strtolower(trim((string)$valor), 'UTF-8') : strtolower(trim((string)$valor));
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $valor);
    $valor = (string)preg_replace('/[^a-z]/', '', $ascii !== false ? $ascii : $valor);
    if (in_array($valor, ['energia', 'luz', 'electricidad'], true)) return 'energia';
    if (in_array($valor, ['agua', 'acueducto', 'alcantarillado'], true)) return 'agua';
    if (in_array($valor, ['gas', 'gasnatural'], true)) return 'gas';
    return '';
  }

  /** Una lista vacia explicita significa sin servicios; las cuentas solo se usan si el campo esta vacio. */
  public static function tieneServicios(array $contrato)
  {
    $raw = $contrato['servicios_publicos'] ?? '';
    $valores = [];
    if (is_string($raw) && trim($raw) !== '') {
      $deserializado = @unserialize($raw, ['allowed_classes' => false]);
      if (is_array($deserializado)) {
        $valores = $deserializado;
      } else {
        $json = json_decode($raw, true);
        $valores = is_array($json) ? $json : preg_split('/[,;|]+/', $raw);
      }
    }
    foreach ($valores as $valor) {
      if (is_scalar($valor) && self::claveServicio($valor) !== '') return true;
    }
    if (trim((string)$raw) !== '') return false;
    foreach (['luz', 'agua', 'gas'] as $cuenta) {
      if (trim((string)($contrato[$cuenta] ?? '')) !== '') return true;
    }
    return false;
  }

  private static function siguienteServicio($ts)
  {
    $fecha = self::fecha($ts);
    $destino = $fecha->modify('first day of this month')->modify('+3 months');
    return $destino
      ->setDate((int)$destino->format('Y'), (int)$destino->format('n'), min((int)$fecha->format('j'), (int)$destino->format('t')))
      ->getTimestamp();
  }

  private static function inicialServicio($tsEntrega, $mes)
  {
    if ($mes < 1 || $mes > 12) return $tsEntrega;
    $fecha = self::fecha($tsEntrega);
    $anio = (int)$fecha->format('Y') + ($mes < (int)$fecha->format('n') ? 1 : 0);
    $destino = $fecha->setDate($anio, $mes, 1);
    return $destino->setDate($anio, $mes, min((int)$fecha->format('j'), (int)$destino->format('t')))->getTimestamp();
  }

  /**
   * Fecha real de la ultima revision de contratos sin ultima_revision_servicios.
   * Exige el mismo contrato e inmueble; rechaza fechas de relleno o futuras.
   */
  public static function fechasRecuperadas(array $contratos, array $revisiones, $ahora)
  {
    $porId = [];
    foreach ($contratos as $contrato) {
      $id = (int)($contrato['_ID'] ?? 0);
      if ($id > 0 && self::timestamp($contrato['ultima_revision_servicios'] ?? null) === 0) {
        $porId[$id] = $contrato;
      }
    }
    $fechas = [];
    foreach ($revisiones as $revision) {
      $id = (int)($revision['id_contrato'] ?? 0);
      $contrato = $porId[$id] ?? null;
      if (!$contrato || trim((string)$revision['id_contrato']) !== (string)$id) continue;
      if (trim((string)($contrato['id_inmueble'] ?? '')) === ''
        || (string)($revision['id_inmueble'] ?? '') !== (string)$contrato['id_inmueble']) continue;
      $codigo = trim((string)($revision['contrato'] ?? ''));
      if ($codigo !== trim((string)($contrato['contrato'] ?? '')) && !in_array($codigo, ['', 'Contrato sin entregar'], true)) continue;

      $ts = self::timestamp($revision['fecha'] ?? null);
      if ($ts === 0) {
        $porServicio = array_filter(array_map(['RevisionesCumplimiento', 'timestamp'], [
          $revision['fecha_revision_luz'] ?? null,
          $revision['fecha_revision_agua'] ?? null,
          $revision['fecha_revision_gas'] ?? null,
        ]));
        $ts = $porServicio ? max($porServicio) : 0;
      }
      if ($ts < 946702800 || $ts > $ahora) continue;
      if ($ts > ($fechas[$id] ?? 0)) $fechas[$id] = $ts;
    }
    return $fechas;
  }

  /**
   * @param array $contratos contratos en estado Entregado
   * @param array $fechasRecuperadas [_ID => timestamp] de fechasRecuperadas()
   */
  public static function contarPendientes(array $contratos, array $fechasRecuperadas, $ahora)
  {
    $hoy = self::fecha($ahora);
    $anio = (int)$hoy->format('Y');
    // Servicios: "pendientes hasta la fecha" de la app, de enero al cierre del mes de corte.
    $desde = $hoy->setDate($anio, 1, 1)->setTime(0, 0, 0)->getTimestamp();
    $hasta = $hoy->modify('last day of this month')->setTime(23, 59, 59)->getTimestamp();

    $preventiva = 0;
    $preventivaHastaFecha = 0;
    $servicios = 0;
    $porMesPreventiva = self::serieVacia();
    $porMesServicios = self::serieVacia();

    foreach ($contratos as $contrato) {
      $base = self::primerTimestamp([
        $contrato['fecha_entrega'] ?? null,
        $contrato['inicio_contrato'] ?? null,
        $contrato['fecha'] ?? null,
      ]);

      $entrega = self::timestamp($contrato['fecha_entrega'] ?? null);
      $ultimaPrev = self::timestamp($contrato['ultima_revision_preventiva'] ?? null);
      $entregadoEsteAnio = $entrega > 0 && (int)self::fecha($entrega)->format('Y') === $anio;
      $revisadoEsteAnio = $ultimaPrev > 0 && (int)self::fecha($ultimaPrev)->format('Y') === $anio;
      if (!$entregadoEsteAnio && !$revisadoEsteAnio) {
        $preventiva++;
        if ($ultimaPrev > 0) {
          $vence = self::fecha($ultimaPrev)->modify('+12 months');
        } else {
          $ref = self::fecha($base > 0 ? $base : $ahora);
          $vence = $ref->setDate($anio, (int)$ref->format('n'), (int)$ref->format('j'));
        }
        $porMesPreventiva[(int)$vence->format('n')]['total']++;
        if ($vence->getTimestamp() <= $hasta) $preventivaHastaFecha++;
      }

      if (!self::tieneServicios($contrato)) continue;
      $ultimaServ = self::timestamp($contrato['ultima_revision_servicios'] ?? null);
      if ($ultimaServ <= 0) $ultimaServ = (int)($fechasRecuperadas[(int)($contrato['_ID'] ?? 0)] ?? 0);
      $vence = $ultimaServ > 0
        ? self::siguienteServicio($ultimaServ)
        : self::inicialServicio($base > 0 ? $base : $ahora, (int)($contrato['mes_revision_servicios'] ?? 0));
      $manual = self::timestamp($contrato['proxima_revision_servicios'] ?? null);
      if ($manual > 0) $vence = $manual;
      if ($vence >= $desde && $vence <= $hasta) {
        $servicios++;
        $porMesServicios[(int)self::fecha($vence)->format('n')]['total']++;
      }
    }

    return [
      'pendientes_preventiva' => $preventiva,
      'pendientes_servicios' => $servicios,
      'pendientes_preventiva_hasta_fecha' => $preventivaHastaFecha,
      'por_mes_preventiva' => array_values($porMesPreventiva),
      'por_mes_servicios' => array_values($porMesServicios),
    ];
  }

  public static function porcentaje($realizadas, $total)
  {
    if ($total <= 0) return 100.0;
    return round(min(100, ($realizadas / $total) * 100), 1);
  }

  /**
   * Ubica cada revision del anio en su mes de vencimiento: la revision anterior del contrato
   * mas el ciclo. Sin revision anterior no hay vencimiento conocido y cuenta en el mes hecha.
   * @param array $revisiones filas con id_contrato y fecha, en cualquier orden y de todos los anios
   */
  public static function clasificarRevisiones(array $revisiones, $mesesCiclo, $anio)
  {
    $realizadas = array_fill(1, 12, 0);
    $aTiempo = array_fill(1, 12, 0);
    $tarde = array_fill(1, 12, 0);

    usort($revisiones, function ($a, $b) {
      return (int)$a['fecha'] <=> (int)$b['fecha'];
    });
    $anterior = [];
    foreach ($revisiones as $revision) {
      $ts = (int)$revision['fecha'];
      if ($ts <= 0) continue;
      $contrato = trim((string)($revision['id_contrato'] ?? ''));
      $hecha = self::fecha($ts);
      $previa = $contrato !== '' ? ($anterior[$contrato] ?? null) : null;
      if ($contrato !== '') $anterior[$contrato] = $ts;
      if ((int)$hecha->format('Y') !== $anio) continue;

      $mesHecha = (int)$hecha->format('n');
      $realizadas[$mesHecha]++;
      if ($previa === null) {
        $aTiempo[$mesHecha]++;
        continue;
      }
      $vence = self::fecha($previa)->modify('first day of this month')->modify('+' . (int)$mesesCiclo . ' months');
      if ((int)$vence->format('Y') !== $anio) continue;
      $mesVence = (int)$vence->format('n');
      if ($mesHecha <= $mesVence) {
        $aTiempo[$mesVence]++;
      } else {
        $tarde[$mesVence]++;
      }
    }
    return ['realizadas' => $realizadas, 'a_tiempo' => $aTiempo, 'tarde' => $tarde];
  }

  /** Pendientes con vencimiento hasta el corte, sin meses posteriores. */
  private static function pendientesHastaFecha(array $pendientes, $clave)
  {
    if ($clave === 'servicios') return (int)($pendientes['pendientes_servicios'] ?? 0);
    if (isset($pendientes['pendientes_preventiva_hasta_fecha'])) {
      return (int)$pendientes['pendientes_preventiva_hasta_fecha'];
    }
    $corte = !empty($pendientes['fecha_corte']) ? (int)date('n', strtotime($pendientes['fecha_corte'])) : 12;
    $total = 0;
    foreach (array_slice(array_values($pendientes['por_mes_preventiva'] ?? []), 0, $corte) as $fila) {
      $total += (int)($fila['total'] ?? 0);
    }
    return $total;
  }

  private static function metricas(array $pendientes, array $clasificadas, $clave, $version, $mes)
  {
    $serie = [];
    $porMes = array_values($pendientes['por_mes_' . $clave] ?? []);
    for ($m = 1; $m <= 12; $m++) {
      $pendientesMes = (int)($porMes[$m - 1]['total'] ?? 0);
      if ($version >= self::VERSION) {
        $realizadas = $clasificadas['a_tiempo'][$m];
        $tarde = $clasificadas['tarde'][$m];
        $total = $realizadas + $tarde + $pendientesMes;
      } else {
        // Snapshots anteriores guardaban el total a realizar en por_mes.
        $realizadas = $clasificadas['realizadas'][$m];
        $tarde = 0;
        $total = $pendientesMes;
      }
      $serie[$m] = [
        'mes' => $m,
        'realizadas' => $realizadas,
        'tarde' => $tarde,
        'pendientes' => $pendientesMes,
        'total' => $total,
        'porcentaje' => self::porcentaje($realizadas, $total),
      ];
    }
    $realizadas = array_sum($clasificadas['realizadas']);
    $pendientesTotal = $version >= self::VERSION
      ? self::pendientesHastaFecha($pendientes, $clave)
      : (int)($pendientes['pendientes_' . $clave] ?? 0);
    return [
      'serie' => array_values($serie),
      'mes' => $serie[$mes],
      'acumulado' => [
        'realizadas' => $realizadas,
        'pendientes' => $pendientesTotal,
        'total' => $realizadas + $pendientesTotal,
        'porcentaje' => self::porcentaje($realizadas, $realizadas + $pendientesTotal),
      ],
    ];
  }

  /**
   * @param array $pendientes bloque pendientes_revisiones del snapshot
   * @param array $revisionesPreventiva filas de clasificarRevisiones()
   * @param array $revisionesServicios filas de clasificarRevisiones()
   */
  public static function resumen(array $pendientes, array $revisionesPreventiva, array $revisionesServicios, $mes, $anio)
  {
    $version = (int)($pendientes['version'] ?? 1);
    $preventiva = self::metricas($pendientes, self::clasificarRevisiones($revisionesPreventiva, 12, $anio), 'preventiva', $version, $mes);
    $servicios = self::metricas($pendientes, self::clasificarRevisiones($revisionesServicios, 3, $anio), 'servicios', $version, $mes);
    return [
      'version' => $version,
      'fecha_corte' => $pendientes['fecha_corte'] ?? null,
      'realizadas_preventiva' => $preventiva['mes']['realizadas'],
      'realizadas_servicios' => $servicios['mes']['realizadas'],
      // Total a realizar del mes: Compensacion lo usa como "tocaban".
      'pendientes_preventiva' => $preventiva['mes']['total'],
      'pendientes_servicios' => $servicios['mes']['total'],
      'preventiva' => $preventiva,
      'servicios' => $servicios,
    ];
  }
}
