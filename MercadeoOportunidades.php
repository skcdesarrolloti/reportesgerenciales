<?php
// MercadeoOportunidades.php - Oportunidades de propietarios: cada tarea de captación, haya o no captación. Solo lectura.
//
//   GET reportes/mercadeo/oportunidades
//
// Responde la propuesta «Oportunidades de Mercadeo y resultados comerciales» (Ingeniería Comercial, fase 1.1): cuántas
// oportunidades de propietarios hubo por mes y canal, cuántas se captaron, cuántas se publicaron y qué quedó pendiente,
// incluidas las perdidas y las que siguen sin resultado. Las rutas que ya existían solo traen lo que llegó a captación
// (reportes/captaciones, reportes/captaciones/eventos); aquí está también lo que nunca llegó.
//
// Universo: tareas comerciales de tema Captación o Recaptación (jet_cct_tickets). Una precaptación (contacto en ruta) que
// no pasó a tarea es un contacto, no una oportunidad: se cuenta en reportes/precaptaciones/conversion.
// Resultado: el inmueble ligado a la tarea (VinculoTareaInmueble, como reportes/captaciones/eventos) y sus eventos con la
// misma ref, id_ciclo e id_captacion. Una tarea con varios inmuebles da una oportunidad por inmueble.
//
// La meta de captación cuenta solo las nuevas: las recaptaciones van aparte (resultado.tipo_captacion). Lo que no cuadra
// entre la tarea y el inmueble no se corrige aquí: sale en conciliacion para que el equipo lo revise en el panel.
// Lo que el panel no guarda sale null y se dice en meta.pendiente: campaña, solicitud y área de Mercadeo y la historia de
// la calificación. Nunca se deduce.

require_once __DIR__ . '/CaptacionesEventos.php';
require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/CalidadAtencion.php';
require_once __DIR__ . '/MediosOrigen.php';

class MercadeoOportunidades
{
  const VERSION = 1;
  const LIMITE = 500;
  const TEMAS = ['Captacion', 'Recaptacion'];
  const FECHAS_BASE = ['creada_en', 'calificada_en', 'updated_at'];
  const ESTADOS = ['en_gestion', 'pausada', 'perdida', 'descartada', 'captada', 'publicada'];
  const PLAZOS = [30, 60];
  /** Un mes es de cobertura fiable para un campo si al menos este % de sus oportunidades lo tiene (y los siguientes también). */
  const FIABLE = 90;
  const DIA = 86400;
  /** Días antes de crear la tarea en que pudo registrarse el inmueble (código adelantado) y seguir siendo su captación. */
  const ANTICIPO = 60;

  // ======================================================================
  //  Reglas (sin base de datos; tests/MercadeoOportunidadesTest.php)
  // ======================================================================

  /** Seudónimo estable del propietario (HMAC con la clave de seudónimos del servidor). */
  public static function propietario(array $t, string $secreto): ?string
  {
    $own = trim((string) ($t['id_propietario'] ?? ''));
    $clave = ctype_digit($own) && (int) $own > 0 ? 'own:' . (int) $own : DemandaArriendo::claveContacto($t);
    return $clave !== null ? 'p_' . substr(hash_hmac('sha256', 'propietario:' . $clave, $secreto), 0, 16) : null;
  }

  /** Clave del canal: el medio de la tarea en minúsculas, sin tildes y con guion bajo. */
  public static function canal(?string $medio): ?string
  {
    $k = trim(DemandaArriendo::clave((string) $medio));
    if ($k === '') return null;
    return trim((string) preg_replace('/[^a-z0-9]+/', '_', $k), '_') ?: null;
  }

  /**
   * Estado de la oportunidad al corte: publicada y captada salen de los eventos con fecha hasta el corte (o del estado
   * Captado si la ficha no está ligada); lo demás, del estado comercial de hoy de la tarea.
   */
  public static function estado(string $estadoComercial, ?int $captada, ?int $publicada, int $corte): string
  {
    $e = trim($estadoComercial);
    if ($publicada !== null && $publicada <= $corte) return 'publicada';
    if (($captada !== null && $captada <= $corte) || in_array($e, ['Captado', 'Recaptado'], true)) return 'captada';
    if (in_array($e, ['Duplicado', 'Trasladado'], true)) return 'descartada';
    if (in_array($e, MotivosCatalogo::CERRADOS, true)) return 'perdida';
    if (in_array($e, MotivosCatalogo::POSTERGADOS, true)) return 'pausada';
    return 'en_gestion';
  }

  /**
   * Calificación (criterio de gerencia, decisión 5, 2026-12-24): contacto, para qué lo ofrece (modalidad), inmueble identificable
   * (ref, o tipo y barrio), responsable y, mientras siga abierta, un próximo paso con fecha. La autorización del propietario no se
   * registra en la tarea: no se exige y el meta lo dice. Sin ninguno de los datos del inmueble: desconocida.
   * Las tareas repetidas o trasladadas quedan descartadas.
   */
  public static function calificacion(array $o): array
  {
    if ($o['estado'] === 'descartada') return ['estado' => 'descartada', 'faltan' => []];
    $faltan = [];
    if ($o['ref'] === null && ($o['necesidad']['tipo'] === null || $o['necesidad']['barrio'] === null)) $faltan[] = 'unidad_identificable';
    if ($o['modalidad'] === null) $faltan[] = 'modalidad';
    if (count($faltan) === 2 && $o['necesidad']['tipo'] === null && $o['necesidad']['barrio'] === null) return ['estado' => 'desconocida', 'faltan' => $faltan];
    foreach (['contacto', 'responsable'] as $k) if (empty($o[$k])) $faltan[] = $k;
    if (in_array($o['estado'], ['en_gestion', 'pausada'], true) && empty($o['proximo_paso'])) $faltan[] = 'proxima_accion';
    return ['estado' => $faltan ? 'incompleta' : 'calificada', 'faltan' => $faltan];
  }

  /**
   * Para qué ofrece el inmueble el propietario, cuando la tarea todavía no tiene ficha: la columna del panel (desde
   * diciembre de 2026), la frase «Ofrece su inmueble para…» que el panel escribe en la descripción, o la categoría de la
   * precaptación. Si nada lo dice, desconocida: no se supone. @return array{0:?string,1:?string} [modalidad, fuente]
   */
  public static function modalidadOfrecida(array $t): array
  {
    foreach (['modalidad_oferta', 'uso'] as $k) if (($m = OfertaCobertura::modalidad($t[$k] ?? '')) !== null) return [$m, 'tarea'];
    foreach (['_texto_oferta' => 'texto_de_la_tarea', '_texto_oferta_llamada' => 'texto_de_la_llamada'] as $k => $fuente) {
      if (preg_match('/Ofrece su inmueble para (arrendar o vender|arrendar|vender)\b/iu', (string) ($t[$k] ?? ''), $x)) {
        return [['arrendar o vender' => 'mixta', 'arrendar' => 'arriendo', 'vender' => 'venta'][mb_strtolower($x[1], 'UTF-8')], $fuente];
      }
    }
    foreach (['destinacion', '_categoria_precaptacion'] as $k) if (($m = OfertaCobertura::modalidad($t[$k] ?? '')) !== null) return [$m, 'precaptacion'];
    return [null, null];
  }

  /** Línea de negocio pedida: arriendo incluye la mixta, venta también; todas incluye las de modalidad desconocida. */
  public static function entraLinea(?string $modalidad, string $linea): bool
  {
    if ($linea === 'todas') return true;
    if ($modalidad === null) return false;
    return $modalidad === 'mixta' || $modalidad === $linea;
  }

  /**
   * Resultado de una tarea en un inmueble: la captación que la tarea originó (la ligada a ella o, si no, la primera
   * después de crear la tarea), la primera publicación y la colocación de ese mismo ciclo.
   * @param array $eventos CaptacionesEventos::deInmueble del inmueble
   */
  public static function resultado(array $inmueble, array $eventos, int $tarea, ?int $creada): array
  {
    $cap = null;
    foreach ($eventos as $e) {
      if ($e['tipo'] !== 'captada') continue;
      if ((int) (CaptacionesEventos::origen($inmueble, $e)['id_ticket_captacion'] ?? 0) === $tarea) { $cap = $e; break; }
    }
    if ($cap === null) {
      foreach ($eventos as $e) {
        if ($e['tipo'] === 'captada' && $e['ts'] !== null && ($creada === null || $e['ts'] >= $creada - self::DIA)) { $cap = $e; break; }
      }
    }
    // El inmueble se registró poco antes de crear la tarea (código adelantado) y se publicó después: es la misma captación.
    if ($cap === null && $creada !== null) {
      $despues = array_filter($eventos, fn($e) => in_array($e['tipo'], ['publicada', 'reactivada'], true) && $e['ts'] !== null && $e['ts'] >= $creada - self::DIA);
      foreach (array_reverse($eventos) as $e) {
        if ($despues && $e['tipo'] === 'captada' && $e['ts'] !== null && $e['ts'] < $creada && $e['ts'] >= $creada - self::ANTICIPO * self::DIA) { $cap = $e; break; }
      }
    }
    $pub = $col = null;
    if ($cap !== null) {
      foreach ($eventos as $e) {
        if ($e['id_ciclo'] !== $cap['id_ciclo'] || $e['ts'] === null || ($cap['ts'] !== null && $e['ts'] < $cap['ts'])) continue;
        if ($pub === null && in_array($e['tipo'], ['publicada', 'reactivada'], true)) $pub = $e;
        if ($col === null && $e['tipo'] === 'colocada') $col = $e;
      }
    }
    $act = 0;
    foreach ($eventos as $e) $act = max($act, (int) ($e['actualizado'] ?? 0));
    return ['ref' => $inmueble['ref'], 'modalidad' => $inmueble['modalidad'] ?? null, 'tipo_captacion' => self::tipoCaptacion($cap, $inmueble), 'id_captacion' => $cap['id_captacion'] ?? null, 'id_ciclo' => $cap['id_ciclo'] ?? null,
      'captada' => $cap['ts'] ?? null, 'publicada' => $pub['ts'] ?? null, 'id_publicacion' => $pub['id_publicacion'] ?? null,
      'colocada' => $col['ts'] ?? null, 'id_colocacion' => $col['id_evento'] ?? null, 'operacion' => $col['operacion'] ?? null, 'actualizado' => $act ?: null,
      'actual' => $inmueble['actual'] ?? null];
  }

  /**
   * Las oportunidades de una tarea: una por inmueble ligado (la primera conserva OP-T<id>, las demás llevan su ref) o una
   * sola sin inmueble. $t trae la tarea, $inmuebles los ligados [[inmueble, eventos]], $prec sus precaptaciones.
   */
  public static function deTarea(array $t, array $inmuebles, array $prec, int $corte, string $secreto, array $elegidas): array
  {
    $id = (int) $t['_ID'];
    $creada = DemandaArriendo::ts($t['fecha'] ?? null) ?? DemandaArriendo::ts($t['cct_created'] ?? null);
    $res = [];
    foreach ($inmuebles as [$i, $ev]) $res[] = self::resultado($i, $ev, $id, $creada);
    usort($res, fn($a, $b) => [$a['captada'] === null ? 1 : 0, $a['captada'] ?? 0, $a['ref']] <=> [$b['captada'] === null ? 1 : 0, $b['captada'] ?? 0, $b['ref']]);
    if (!$res) $res = [null];
    $out = [];
    foreach ($res as $n => $r) {
      $o = self::armar($t, $r, $creada, $prec, $corte, $secreto, $elegidas);
      $o['id_oportunidad'] = 'OP-T' . $id . ($n === 0 ? '' : '-' . $r['ref']);
      $o['unidades_en_la_tarea'] = count(array_filter($res));
      $out[] = self::conVersion($o);
    }
    return $out;
  }

  private static function armar(array $t, ?array $r, ?int $creada, array $prec, int $corte, string $secreto, array $elegidas): array
  {
    $iso = fn(?int $x) => $x !== null ? DemandaArriendo::iso($x) : null;
    $captada = $r['captada'] ?? null;
    $publicada = $r['publicada'] ?? null;
    if ($captada !== null && $captada > $corte) $captada = $publicada = null;
    if ($publicada !== null && $publicada > $corte) $publicada = null;
    $colocada = isset($r['colocada']) && $r['colocada'] !== null && $r['colocada'] <= $corte ? $r['colocada'] : null;
    $estadoCom = trim((string) ($t['estado_comercial'] ?? ''));
    $estado = self::estado($estadoCom, $captada, $publicada, $corte);
    [$modalidad, $fuenteModalidad] = isset($r['modalidad']) ? [$r['modalidad'], 'ficha_del_inmueble'] : self::modalidadOfrecida($t);
    // Las tareas de precaptación guardaban la modalidad (Arriendo, Venta) en destinacion: eso no es una destinación.
    $destinacion = OfertaCobertura::modalidad($t['destinacion'] ?? '') === null ? (trim((string) ($t['destinacion'] ?? '')) ?: null) : null;
    $barrio = trim(strip_tags((string) ($t['barrio'] ?? ''))) ?: ($r['actual']['barrio'] ?? null);
    $tipo = trim((string) ($t['tipo_inmueble'] ?? '')) ?: ($r['actual']['tipo'] ?? null);
    $precio = OfertaCobertura::numero($t['precio'] ?? null);
    $motivo = trim((string) ($t['motivo_cierre'] ?? ''));
    $perdida = in_array($estado, ['perdida', 'descartada'], true);
    $ultima = max(DemandaArriendo::ts($t['fecha_actualizacion'] ?? null) ?? 0, DemandaArriendo::ts($t['cct_modified'] ?? null) ?? 0) ?: null;
    $lograda = in_array($estado, ['captada', 'publicada'], true);
    $tipoCap = $lograda ? ($r['tipo_captacion'] ?? null) : null;
    $o = [
      'id_oportunidad' => null, 'version' => null,
      'id_propietario' => self::propietario($t, $secreto),
      'linea' => $modalidad === 'mixta' ? 'arriendo_y_venta' : $modalidad,
      'modalidad' => $modalidad, 'modalidad_fuente' => $fuenteModalidad,
      'id_inmueble_provisional' => null, 'ref' => $r['ref'] ?? null,
      'id_precaptacion' => $prec ? (int) min($prec) : null, 'id_ticket_captacion' => (int) $t['_ID'], 'tema' => trim((string) $t['tema_ayuda']),
      'procedencia' => [
        'id_canal_origen' => self::canal($t['medio'] ?? null), 'canal' => trim((string) ($t['medio'] ?? '')) ?: null,
        // Origen y canal según MediosOrigen (sin tocar el medio): dónde nos conoció y por dónde escribió.
        'origen' => $t['_origen']['origen'] ?? null, 'canal_contacto' => $t['_origen']['canal_contacto'] ?? null,
        'medio_contacto' => $t['_origen']['canal_contacto']['nombre'] ?? null, 'id_campana' => null, 'area_generadora' => 'sin_atribuir', 'id_responsable' => trim((string) ($t['id_empleado'] ?? '')) ?: null,
        'evidencia_origen' => trim((string) ($t['medio'] ?? '')) !== '' ? 'medio_de_la_tarea' : ($prec ? 'precaptacion_en_ruta' : null), 'fecha_atribucion' => null,
      ],
      'necesidad' => [
        'id_solicitud_mercadeo' => null, 'barrio' => $barrio, 'clave_barrio' => $barrio !== null ? OfertaCobertura::claveBarrio($barrio) : null, 'barrio_ids' => [],
        'tipo' => $tipo, 'destinacion' => $destinacion, 'estrato' => $r['actual']['estrato'] ?? null,
        'canon' => $modalidad !== 'venta' ? $precio : null, 'precio_venta' => $modalidad === 'venta' ? $precio : null, 'moneda' => 'COP',
        'fuente' => 'tarea (valores de hoy de la tarea; estrato de la ficha del inmueble)',
      ],
      'gestion' => [
        'creada_en' => $iso($creada), 'calificada_en' => null, 'estado' => $estado, 'estado_comercial' => $estadoCom ?: null,
        'motivo_perdida' => $perdida && $motivo !== '' ? ['texto' => $motivo, 'codigo' => MotivosCatalogo::codigoMotivo($motivo), 'categoria' => MotivosCatalogo::categoria($estadoCom === 'Desistido' ? 'desistimiento' : 'cierre', $motivo, $elegidas)] : null,
        'cerrada_en' => $perdida ? $iso(DemandaArriendo::ts($t['fecha_cierre'] ?? null) ?? $ultima) : null,
        'ultima_gestion' => $iso($ultima), 'proxima_accion' => self::proximaAccion($t, $estado, time()),
        'traslado_por_aceptar_desde' => $iso($t['_traslado'] ?? null), 'alertas' => $t['_alertas'] ?? [],
      ],
      'calificacion' => null,
      'resultado' => [
        // La meta cuenta solo las nuevas. null = no hay inmueble con qué comprobarlo.
        'tipo_captacion' => $tipoCap, 'cuenta_para_la_meta' => $lograda && $tipoCap !== null ? $tipoCap === 'nueva' : null,
        'ref' => $r['ref'] ?? null, 'id_captacion' => $captada !== null ? $r['id_captacion'] : null, 'id_ciclo' => $captada !== null ? $r['id_ciclo'] : null,
        'fecha_captacion' => $iso($captada), 'fecha_publicacion' => $iso($publicada), 'id_publicacion' => $publicada !== null ? $r['id_publicacion'] : null,
        'fecha_colocacion' => $iso($colocada), 'id_colocacion' => $colocada !== null ? $r['id_colocacion'] : null, 'operacion_colocacion' => $colocada !== null ? $r['operacion'] : null,
        'dias_a_captacion' => $captada !== null && $creada !== null ? round(max(0, $captada - $creada) / self::DIA, 1) : null,
        'dias_a_publicacion' => $publicada !== null && $captada !== null ? round(max(0, $publicada - $captada) / self::DIA, 1) : null,
        'captada_sin_ficha' => $estado === 'captada' && $captada === null,
      ],
      'conciliacion' => self::conciliacion($t, $r, $estado, $captada, $publicada),
      'control' => [
        'updated_at' => $iso(max($ultima ?? 0, $r['actualizado'] ?? 0) ?: null), 'anulada_en' => null,
        'id_canonico' => $estado === 'descartada' && !empty($t['_tarea_relacionada']) ? 'OP-T' . (int) $t['_tarea_relacionada'] : null,
        'origen_evidencia' => 'jet_cct_tickets' . ($r ? ' + historia del inmueble (reportes/captaciones/eventos)' : ''),
      ],
      '_ts' => ['creada_en' => $creada, 'captada' => $captada, 'publicada' => $publicada, 'updated_at' => max($ultima ?? 0, $r['actualizado'] ?? 0) ?: null],
    ];
    $o['calificacion'] = self::calificacion(['estado' => $estado, 'ref' => $o['ref'], 'modalidad' => $modalidad, 'necesidad' => $o['necesidad'],
      'contacto' => $o['id_propietario'] !== null, 'responsable' => !in_array($o['procedencia']['id_responsable'], [null, '0'], true), 'proximo_paso' => $o['gestion']['proxima_accion'] !== null && strtotime($o['gestion']['proxima_accion']['fecha']) >= strtotime('today')]) + ['criterio' => 'gerencia_v2'];
    if ($o['calificacion']['estado'] === 'calificada') {
      $o['gestion']['calificada_en'] = $o['gestion']['creada_en'];
      $o['_ts']['calificada_en'] = $creada;
      $o['calificacion']['fecha_fuente'] = 'creacion_de_la_tarea';
    } else {
      $o['_ts']['calificada_en'] = null;
    }
    return $o;
  }

  /** version: cambia si cambia cualquier dato (sin updated_at). */
  public static function conVersion(array $o): array
  {
    $x = $o;
    unset($x['version'], $x['_ts'], $x['control']['updated_at']);
    $o['version'] = substr(hash('sha256', json_encode($x, JSON_UNESCAPED_UNICODE)), 0, 12);
    return $o;
  }

  /** AAAA-MM en Bogotá. */
  public static function mes(?int $ts): ?string
  {
    return $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(OfertaCobertura::ZONA))->format('Y-m');
  }

  /**
   * Cuadro de control. Cohorte = mes de la fecha base (calificación por defecto): una oportunidad de enero captada en
   * febrero cuenta en la conversión de enero y en la ejecución de febrero (dos tablas, nunca sumadas). La conversión a 30
   * y 60 días solo cuenta las que ya cumplieron el plazo al corte (observables). Las tasas van con numerador y denominador.
   */
  public static function resumen(array $ops, int $corte, string $base): array
  {
    $vacio = fn() => ['oportunidades' => 0, 'calificadas' => 0, 'incompletas' => 0, 'desconocidas' => 0, 'descartadas' => 0, 'propietarios_distintos' => 0, 'sin_propietario' => 0,
      'en_gestion' => 0, 'pausadas' => 0, 'perdidas' => 0, 'captadas' => 0, 'captadas_nuevas' => 0, 'recaptaciones' => 0, 'captadas_sin_comprobar' => 0,
      'publicadas' => 0, 'captadas_sin_publicar' => 0, 'por_conciliar' => 0, 'sin_proxima_accion' => 0,
      'conversion_30' => ['captadas' => 0, 'observables' => 0], 'conversion_60' => ['captadas' => 0, 'observables' => 0],
      'dias_a_publicacion' => ['suma' => 0.0, 'n' => 0], '_prop' => []];
    $cohorte = [];
    $total = $vacio();
    $ejec = [];
    foreach ($ops as $o) {
      $ts = $o['_ts'][$base] ?? null;
      $mes = self::mes($ts) ?? 'sin_fecha';
      $canal = $o['procedencia']['id_canal_origen'] ?? 'sin_canal';
      $canal = $canal ?? 'sin_canal';
      foreach ([&$cohorte[$mes][$canal], &$total] as &$g) {
        if ($g === null) $g = $vacio();
        $g['oportunidades']++;
        $cal = $o['calificacion']['estado'];
        if ($cal === 'calificada') $g['calificadas']++;
        elseif ($cal === 'incompleta') $g['incompletas']++;
        elseif ($cal === 'desconocida') $g['desconocidas']++;
        else $g['descartadas']++;
        if ($o['id_propietario'] !== null) $g['_prop'][$o['id_propietario']] = true; else $g['sin_propietario']++;
        $e = $o['gestion']['estado'];
        if ($e === 'en_gestion') $g['en_gestion']++;
        if ($e === 'pausada') $g['pausadas']++;
        if ($e === 'perdida') $g['perdidas']++;
        if ($e === 'captada' || $e === 'publicada') {
          $g['captadas']++;
          $g[['nueva' => 'captadas_nuevas', 'recaptacion' => 'recaptaciones'][$o['resultado']['tipo_captacion'] ?? ''] ?? 'captadas_sin_comprobar']++;
        }
        if (!empty($o['conciliacion']['pendiente'])) $g['por_conciliar']++;
        if (in_array($e, ['en_gestion', 'pausada'], true) && $o['gestion']['proxima_accion'] === null) $g['sin_proxima_accion']++;
        if ($e === 'publicada') $g['publicadas']++;
        if ($e === 'captada') $g['captadas_sin_publicar']++;
        $c0 = $o['_ts']['calificada_en'];
        $cap = $o['_ts']['captada'];
        foreach (self::PLAZOS as $d) {
          if ($c0 === null || $c0 + $d * self::DIA > $corte) continue;
          $g['conversion_' . $d]['observables']++;
          if ($cap !== null && $cap <= $c0 + $d * self::DIA) $g['conversion_' . $d]['captadas']++;
        }
        if ($o['resultado']['dias_a_publicacion'] !== null) { $g['dias_a_publicacion']['suma'] += $o['resultado']['dias_a_publicacion']; $g['dias_a_publicacion']['n']++; }
      }
      unset($g);
      // Ejecución: por el mes en que pasó (captación o publicación), aparte de la cohorte.
      foreach (['captada' => 'captaciones', 'publicada' => 'publicaciones'] as $k => $col) {
        $m = self::mes($o['_ts'][$k]);
        if ($m === null) continue;
        $ejec[$m][$canal][$col] = ($ejec[$m][$canal][$col] ?? 0) + 1;
        if ($k === 'captada') {
          $tc = ['nueva' => 'nuevas', 'recaptacion' => 'recaptaciones'][$o['resultado']['tipo_captacion'] ?? ''] ?? null;
          if ($tc !== null) $ejec[$m][$canal][$tc] = ($ejec[$m][$canal][$tc] ?? 0) + 1;
        }
      }
    }
    $cerrar = function (array $g) {
      $g['propietarios_distintos'] = count($g['_prop']);
      unset($g['_prop']);
      $g['dias_a_publicacion']['promedio'] = $g['dias_a_publicacion']['n'] > 0 ? round($g['dias_a_publicacion']['suma'] / $g['dias_a_publicacion']['n'], 1) : null;
      $g['dias_a_publicacion']['suma'] = round($g['dias_a_publicacion']['suma'], 1);
      return $g;
    };
    ksort($cohorte);
    $filas = [];
    foreach ($cohorte as $m => $canales) {
      ksort($canales);
      foreach ($canales as $c => $g) $filas[] = ['mes' => $m, 'canal' => $c] + $cerrar($g);
    }
    ksort($ejec);
    $filasE = [];
    foreach ($ejec as $m => $canales) {
      ksort($canales);
      foreach ($canales as $c => $g) $filasE[] = ['mes' => $m, 'canal' => $c, 'captaciones' => $g['captaciones'] ?? 0, 'nuevas' => $g['nuevas'] ?? 0, 'recaptaciones' => $g['recaptaciones'] ?? 0, 'publicaciones' => $g['publicaciones'] ?? 0];
    }
    return ['fecha_base' => $base, 'cohorte' => $filas, 'total' => $cerrar($total), 'ejecucion' => $filasE];
  }

  /**
   * Cobertura de cada campo por mes de creación y desde cuándo es fiable: el primer mes desde el cual todos los meses
   * tienen el campo en al menos FIABLE % de sus oportunidades. null = nunca lo es.
   */
  public static function cobertura(array $ops): array
  {
    $campos = [
      'id_propietario' => fn($o) => $o['id_propietario'] !== null,
      'canal' => fn($o) => $o['procedencia']['id_canal_origen'] !== null,
      'barrio' => fn($o) => $o['necesidad']['barrio'] !== null,
      'tipo' => fn($o) => $o['necesidad']['tipo'] !== null,
      'modalidad' => fn($o) => $o['modalidad'] !== null,
      'precio' => fn($o) => $o['necesidad']['canon'] !== null || $o['necesidad']['precio_venta'] !== null,
      'motivo_perdida' => fn($o) => $o['gestion']['estado'] !== 'perdida' ? null : $o['gestion']['motivo_perdida'] !== null,
      'ref_de_captadas' => fn($o) => !in_array($o['gestion']['estado'], ['captada', 'publicada'], true) ? null : $o['ref'] !== null,
      'id_precaptacion' => fn($o) => $o['id_precaptacion'] !== null,
      'proxima_accion' => fn($o) => !in_array($o['gestion']['estado'], ['en_gestion', 'pausada'], true) ? null : $o['gestion']['proxima_accion'] !== null,
      'tipo_captacion' => fn($o) => !in_array($o['gestion']['estado'], ['captada', 'publicada'], true) ? null : $o['resultado']['tipo_captacion'] !== null,
      'id_canonico' => fn($o) => $o['gestion']['estado'] !== 'descartada' ? null : $o['control']['id_canonico'] !== null,
      'area_generadora' => fn($o) => false, 'id_campana' => fn($o) => false, 'medio_contacto' => fn($o) => false,
    ];
    $por = [];
    foreach ($ops as $o) {
      $m = self::mes($o['_ts']['creada_en']) ?? 'sin_fecha';
      foreach ($campos as $c => $tiene) {
        $v = $tiene($o);
        if ($v === null) continue;
        $por[$c][$m] = $por[$c][$m] ?? ['con' => 0, 'de' => 0];
        $por[$c][$m]['de']++;
        if ($v) $por[$c][$m]['con']++;
      }
    }
    $out = [];
    foreach (array_keys($campos) as $c) {
      $meses = $por[$c] ?? [];
      unset($meses['sin_fecha']);
      ksort($meses);
      $con = array_sum(array_column($meses, 'con'));
      $de = array_sum(array_column($meses, 'de'));
      $fiable = null;
      foreach (array_reverse($meses, true) as $m => $x) {
        if ($x['de'] > 0 && $x['con'] * 100 >= self::FIABLE * $x['de']) $fiable = $m;
        else break;
      }
      $out[$c] = ['con_dato' => $con, 'aplica' => $de, 'porcentaje' => $de > 0 ? round($con * 100 / $de, 2) : null, 'fiable_desde' => $fiable];
    }
    return $out;
  }

  /** Canales con su primera y última oportunidad (catálogo con vigencias). */
  public static function canales(array $ops): array
  {
    $c = [];
    foreach ($ops as $o) {
      $k = $o['procedencia']['id_canal_origen'] ?? 'sin_canal';
      $ts = $o['_ts']['creada_en'];
      $c[$k] = $c[$k] ?? ['id_canal' => $k, 'nombres' => [], 'oportunidades' => 0, 'desde' => null, 'hasta' => null];
      $c[$k]['oportunidades']++;
      if ($o['procedencia']['canal'] !== null) $c[$k]['nombres'][$o['procedencia']['canal']] = true;
      if ($ts !== null) {
        $c[$k]['desde'] = $c[$k]['desde'] === null ? $ts : min($c[$k]['desde'], $ts);
        $c[$k]['hasta'] = $c[$k]['hasta'] === null ? $ts : max($c[$k]['hasta'], $ts);
      }
    }
    ksort($c);
    return array_values(array_map(fn($x) => ['id_canal' => $x['id_canal'], 'nombres' => array_keys($x['nombres']), 'oportunidades' => $x['oportunidades'],
      'desde' => self::mes($x['desde']), 'hasta' => self::mes($x['hasta'])], $c));
  }

  /**
   * nueva, recaptacion o null si no se sabe. La dice el hecho de captación de la tarea; sin él, la ficha ligada. Una tarea
   * cerrada como Captado o Recaptado sin inmueble queda sin clasificar: no hay con qué comprobarlo.
   */
  public static function tipoCaptacion(?array $cap, ?array $inmueble): ?string
  {
    if ($cap !== null && $cap['condicion'] !== null) return $cap['condicion'] === 'recaptado' ? 'recaptacion' : 'nueva';
    foreach ($inmueble['hechos'] ?? [] as $h) {
      if ($h['tipo'] === 'captada' && array_key_exists('recaptacion', $h)) return !empty($h['recaptacion']) ? 'recaptacion' : 'nueva';
    }
    return null;
  }

  /**
   * Qué no cuadra entre la tarea y el inmueble, para que el equipo lo revise. ref_sugerida es el inmueble que el panel le
   * mencionó al propietario al publicar: es una pista, no un vínculo. Un inmueble captado que sigue en borrador («Por
   * publicar») es el camino normal: solo cuenta como publicada si ya se publicó.
   */
  public static function conciliacion(array $t, ?array $r, string $estado, ?int $captada, ?int $publicada = null): array
  {
    $com = trim((string) ($t['estado_comercial'] ?? ''));
    $gen = trim((string) ($t['estado'] ?? ''));
    $dicha = in_array($com, ['Captado', 'Recaptado'], true);
    $pista = $r === null ? ($t['_ref_mensaje'] ?? null) : null;
    $m = [];
    if ($dicha && $r === null) $m[] = 'captada_sin_inmueble';
    if ($dicha && $r !== null && $captada === null) $m[] = 'fecha_de_captacion_no_coincide';
    if (!$dicha && $estado !== 'descartada' && ($publicada !== null || $pista !== null)) $m[] = 'publicada_y_la_tarea_dice_otra_cosa';
    if ($gen !== '' && !$m && ($gen === 'Cerrado') !== (in_array($com, MotivosCatalogo::CERRADOS, true) || in_array($com, ['Captado', 'Recaptado', 'Duplicado', 'Trasladado', 'Entregado', 'Vendido'], true))) $m[] = 'estados_que_no_coinciden';
    if ($estado === 'descartada' && empty($t['_tarea_relacionada'])) $m[] = 'repetida_sin_la_otra_tarea';
    return ['pendiente' => (bool) $m, 'motivos' => $m, 'ref_sugerida' => $pista];
  }

  /**
   * Lo que sigue en una oportunidad abierta: la fecha para retomarla con lo que se va a hacer, la próxima cita del
   * calendario o el recordatorio. null = nadie ha dejado un próximo paso.
   */
  public static function proximaAccion(array $t, string $estado, int $ahora): ?array
  {
    if (!in_array($estado, ['en_gestion', 'pausada'], true)) return null;
    $fila = fn(string $tipo, int $f, ?string $texto = null) => ['tipo' => $tipo, 'fecha' => DemandaArriendo::iso($f), 'vencida' => $f < $ahora, 'texto' => $texto];
    $retomar = DemandaArriendo::ts($t['fecha_retomar'] ?? null);
    if ($retomar !== null) return $fila('retomar', $retomar, ($t['_proxima_accion'] ?? '') !== '' ? $t['_proxima_accion'] : null);
    $citas = array_filter($t['_citas'] ?? [], fn($x) => $x >= $ahora);
    if ($citas) return $fila('cita', min($citas));
    foreach (['fecha_cita' => 'cita', 'fecha_recordatorio' => 'recordatorio'] as $c => $tipo) {
      $f = DemandaArriendo::ts($t[$c] ?? null);
      if ($f !== null) return $fila($tipo, $f);
    }
    return !empty($t['_citas']) ? $fila('cita', max($t['_citas'])) : null;
  }

  /** Algo no cuadra o, si sigue abierta, nadie dejó un próximo paso. */
  public static function porRevisar(array $o): bool
  {
    return !empty($o['conciliacion']['pendiente']) || (in_array($o['gestion']['estado'], ['en_gestion', 'pausada'], true) && $o['gestion']['proxima_accion'] === null);
  }

  /** Página estable por cursor «ts~id_oportunidad» sobre la fecha base. */
  public static function pagina(array $ops, string $base, string $cursor, int $limite): array
  {
    $clave = fn($o) => [$o['_ts'][$base] ?? 0, $o['id_oportunidad']];
    usort($ops, fn($a, $b) => $clave($a) <=> $clave($b));
    $resto = $ops;
    if (preg_match('/^(\d+)~(.+)$/', $cursor, $m)) $resto = array_values(array_filter($ops, fn($o) => $clave($o) > [(int) $m[1], $m[2]]));
    $filas = array_slice($resto, 0, $limite);
    $u = $filas ? end($filas) : null;
    return ['filas' => $filas, 'siguiente_cursor' => $u && count($resto) > $limite ? ($u['_ts'][$base] ?? 0) . '~' . $u['id_oportunidad'] : null];
  }

  /** Cinco casos para revisar: perdida, captada sin publicar, publicada, en gestión y pausada o descartada. */
  public static function ejemplos(array $ops): array
  {
    usort($ops, fn($a, $b) => ($b['_ts']['creada_en'] ?? 0) <=> ($a['_ts']['creada_en'] ?? 0));
    $quiero = ['perdida' => ['perdida'], 'captada_sin_publicar' => ['captada'], 'publicada' => ['publicada'], 'en_gestion' => ['en_gestion'], 'pausada_o_descartada' => ['pausada', 'descartada']];
    $out = array_fill_keys(array_keys($quiero), null);
    foreach ($ops as $o) {
      foreach ($quiero as $k => $estados) {
        if ($out[$k] === null && in_array($o['gestion']['estado'], $estados, true) && ($k !== 'perdida' || $o['gestion']['motivo_perdida'] !== null)) { $out[$k] = self::salida($o); break; }
      }
    }
    foreach ($ops as $o) if ($out['perdida'] === null && $o['gestion']['estado'] === 'perdida') $out['perdida'] = self::salida($o);
    return $out;
  }

  public static function salida(array $o): array
  {
    unset($o['_ts']);
    return $o;
  }

  public static function meta(): array
  {
    return [
      'universo' => 'Cada tarea comercial de tema Captación o Recaptación es una oportunidad de propietario, con o sin captación. Una tarea con varios inmuebles ligados da una por inmueble: la primera conserva OP-T<id> y las demás OP-T<id>-<ref>. Las precaptaciones sin tarea son contactos (reportes/precaptaciones/conversion).',
      'estado' => 'publicada y captada salen de los eventos del inmueble con fecha hasta el corte (o del estado Captado si la tarea no tiene ficha ligada: captada_sin_ficha); perdida = tarea cerrada sin captación; descartada = Duplicado o Trasladado; pausada = Postergado; en_gestion = abierta. El estado comercial es el de hoy.',
      'calificacion' => 'Criterio de gerencia (gerencia_v2, desde el 24 de diciembre de 2026): contacto, modalidad conocida, inmueble identificable (ref, o tipo y barrio), responsable y, si sigue abierta, próximo paso con fecha sin vencer. La autorización del propietario no se registra en la tarea y no se exige. calificada_en = creación de la tarea; el panel no guarda la historia de la calificación. Sin ningún dato: desconocida.',
      'meta' => 'La meta de captación cuenta solo las nuevas (decisión de Dirección, 22-dic-2026). resultado.tipo_captacion: nueva o recaptacion según el hecho de captación o la ficha del inmueble; null si no hay inmueble ligado. cuenta_para_la_meta es true solo para las nuevas. La cifra oficial de la meta sigue en ejecucion/mensual, que ya cuenta solo fichas nuevas por su publicación.',
      'conciliacion' => 'Lo que no cuadra entre la tarea y el inmueble: captada_sin_inmueble, fecha_de_captacion_no_coincide (el inmueble ligado se captó mucho antes de crear la tarea), publicada_y_la_tarea_dice_otra_cosa (el inmueble ya se publicó; si sigue por publicar no se marca), estados_que_no_coinciden y repetida_sin_la_otra_tarea. ref_sugerida es el inmueble que el panel le mencionó al propietario al publicar: es una pista. Se corrige en el panel comercial › Captaciones por revisar; esta ruta no cambia nada.',
      'proxima_accion' => 'Fecha para retomar (con el texto de lo que se va a hacer), próxima cita del calendario o recordatorio. null en una oportunidad abierta = nadie ha dejado un próximo paso. alertas: las que el panel tiene abiertas para esa tarea. traslado_por_aceptar_desde: quien la recibió todavía no la acepta y responde quien la entregó.',
      'fechas' => 'ISO 8601 con zona de Bogotá. corte limita los resultados a esa fecha (si es futura se usa hoy: corte_efectivo).',
      'conversion' => 'conversion_30 y conversion_60 = captadas dentro del plazo desde la calificación ÷ calificadas que ya cumplieron el plazo al corte. Consolide con numeradores y denominadores, nunca promediando tasas.',
      'cohorte_y_ejecucion' => 'resumen.cohorte va por el mes de la fecha base; resumen.ejecucion por el mes de la captación o la publicación. No se suman: una oportunidad de enero captada en febrero está en la cohorte de enero y en la ejecución de febrero. La ejecución oficial (ejecucion/mensual) cuenta fichas nuevas por su publicación y tiene otro alcance.',
      'mixta' => 'linea=arriendo incluye las mixtas, linea=venta también; en todas cuentan una vez. Sin modalidad conocida solo entran en todas.',
      'identificadores' => 'ref, id_ciclo e id_captacion son los de reportes/captaciones/eventos, reportes/oferta/cobertura y ejecucion/mensual. id_propietario es un seudónimo HMAC (cambia si cambia REPORTES_SEUDONIMO_CLAVE).',
      'incremental' => 'actualizado_desde trae lo creado o cambiado desde esa fecha. Actualice por id_oportunidad y version; confirme el cursor al completar el lote. Una tarea borrada deja de salir: compare control.total y control.huella.',
      'procedencia' => 'id_canal_origen y canal son el medio de la tarea. origen (dónde nos conoció) y canal_contacto (por dónde escribió) salen de ese medio con el catálogo de reportes/mercadeo/medios o de la corrección de la tarea; codigo null = por confirmar. Un cambio en el catálogo cambia version pero no updated_at.',
      'pendiente' => ['procedencia.id_campana', 'procedencia.area_generadora (sin evidencia de Mercadeo: sin_atribuir)', 'procedencia.fecha_atribucion',
        'necesidad.id_solicitud_mercadeo', 'id_inmueble_provisional', 'historia de la calificación', 'control.anulada_en', 'control.id_canonico y proxima_accion.texto: solo desde que el panel los pide (diciembre de 2026, en prueba)'],
      'privacidad' => 'Sin nombres, teléfonos, correos, documentos, dirección ni código comercial. Solo lectura.',
    ];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/mercadeo/oportunidades */
  public static function oportunidades(): void
  {
    $alcance = DemandaArriendo::alcance();
    $db = db();
    $ahora = time();
    $zona = new DateTimeZone(OfertaCobertura::ZONA);
    $error = function (string $m) { json(['success' => false, 'error' => true, 'message' => $m], 400); };
    $fecha = function (string $k, string $hora) use ($error, $zona) {
      $v = trim((string) param($k, ''));
      if ($v === '') return null;
      if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v .= $hora;
      try { return (new DateTimeImmutable($v, $zona))->getTimestamp(); } catch (Exception $e) { $error("{$k}: fecha AAAA-MM-DD o ISO 8601."); }
    };
    $linea = strtolower(trim((string) param('linea', 'todas'))) ?: 'todas';
    if (!in_array($linea, ['arriendo', 'venta', 'todas'], true)) $error('linea: arriendo, venta o todas.');
    $base = trim((string) param('fecha_base', 'creada_en')) ?: 'creada_en';
    if (!in_array($base, self::FECHAS_BASE, true)) $error('fecha_base: ' . implode(', ', self::FECHAS_BASE) . '.');
    $desde = $fecha('desde', ' 00:00:00');
    $hasta = $fecha('hasta', ' 23:59:59');
    $corte = min($ahora, $fecha('corte', ' 23:59:59') ?? $ahora);
    $actualizado = $fecha('actualizado_desde', ' 00:00:00');
    $estados = array_values(array_filter(array_map('trim', explode(',', (string) param('estado', '')))));
    if (array_diff($estados, self::ESTADOS)) $error('estado: ' . implode(', ', self::ESTADOS) . '.');
    $canales = array_values(array_filter(array_map('trim', explode(',', (string) param('canal', '')))));
    $revisar = (string) param('revisar', '0') === '1';
    $limite = (int) param('limite', param('limit', 200));
    $limite = max(1, min(self::LIMITE, $limite ?: 200));
    $cursor = trim((string) param('cursor', ''));
    $ids = array_values(array_filter($alcance['ids'] ?? [], fn($i) => $i !== '' && $i !== 'sin_asignar'));

    $ops = self::cargar($db, $corte);
    $sel = [];
    $fueraLinea = 0;
    foreach ($ops as $o) {
      $ts = $o['_ts']['creada_en'];
      if ($ts !== null && $ts > $corte) continue;
      if ($ids && !in_array((string) $o['procedencia']['id_responsable'], $ids, true)) continue;
      if (!self::entraLinea($o['modalidad'], $linea)) { $fueraLinea++; continue; }
      $tb = $o['_ts'][$base];
      if ($desde !== null && ($tb === null || $tb < $desde)) continue;
      if ($hasta !== null && ($tb === null || $tb > $hasta)) continue;
      if ($actualizado !== null && ($o['_ts']['updated_at'] ?? 0) < $actualizado) continue;
      if ($canales && !in_array($o['procedencia']['id_canal_origen'] ?? 'sin_canal', $canales, true)) continue;
      if ($estados && !in_array($o['gestion']['estado'], $estados, true)) continue;
      if ($revisar && !self::porRevisar($o)) continue;
      $sel[] = $o;
    }
    $iso = fn(?int $x) => $x !== null ? DemandaArriendo::iso($x) : null;
    $huella = array_map(fn($o) => $o['id_oportunidad'] . ':' . $o['version'], $sel);
    sort($huella);
    $resp = [
      'success' => true, 'version' => self::VERSION, 'generado' => $iso($ahora), 'corte_efectivo' => $iso($corte),
      'filters' => ['linea' => $linea, 'desde' => $iso($desde), 'hasta' => $iso($hasta), 'fecha_base' => $base, 'corte' => $iso($corte), 'actualizado_desde' => $iso($actualizado),
        'estado' => $estados ?: null, 'canal' => $canales ?: null, 'revisar' => $revisar ?: null, 'rol' => $alcance['rol'] ?? null, 'id_empleado' => $ids ?: null],
    ];
    if ((string) param('ejemplos', '0') === '1') {
      json($resp + ['ejemplos' => self::ejemplos($sel), 'meta' => self::meta()]);
    }
    $pag = self::pagina($sel, $base, $cursor, $limite);
    $resp += [
      'total' => count($sel),
      'siguiente_cursor' => $pag['siguiente_cursor'],
      'control' => ['total' => count($sel), 'fuera_de_la_linea' => $fueraLinea, 'sin_fecha_base' => count(array_filter($sel, fn($o) => $o['_ts'][$base] === null)),
        'huella' => substr(hash('sha256', implode('|', $huella)), 0, 16)],
    ];
    if ((string) param('incluir_resumen', '1') !== '0') {
      $resp['resumen'] = self::resumen($sel, $corte, $base === 'updated_at' ? 'creada_en' : $base);
      $resp['cobertura'] = self::cobertura($sel);
      $resp['canales'] = self::canales($sel);
    }
    $resp['oportunidades'] = array_map([self::class, 'salida'], $pag['filas']);
    $resp['meta'] = self::meta();
    json($resp);
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Lo que la llamada y la precaptación dicen de la modalidad (modalidadOfrecida), solo donde la tarea no lo tiene. */
  private static function completarModalidad(mysqli $db, array &$tareas, array $prec): void
  {
    $p = DB_PREFIX;
    $llamadas = $precs = [];
    foreach ($tareas as $k => $t) {
      if (self::modalidadOfrecida($t)[0] !== null) continue;
      if ((int) ($t['id_llamada'] ?? 0) > 0) $llamadas[(int) $t['id_llamada']][] = $k;
      foreach (array_keys($prec[(int) $t['_ID']] ?? []) as $id) $precs[(int) $id][] = $k;
    }
    if ($llamadas && CalidadAtencion::existe($db, "{$p}jet_cct_cct_llamadas")) {
      foreach (array_chunk(array_keys($llamadas), 1000) as $lote) {
        foreach (CalidadAtencion::q($db, "SELECT _ID, SUBSTRING(descripcion, LOCATE('Ofrece su inmueble para', descripcion), 60) AS texto FROM {$p}jet_cct_cct_llamadas
          WHERE _ID IN (" . implode(',', $lote) . ") AND descripcion LIKE '%Ofrece su inmueble para%'") as $r) {
          foreach ($llamadas[(int) $r['_ID']] as $k) $tareas[$k]['_texto_oferta_llamada'] = $r['texto'];
        }
      }
    }
    if ($precs && CalidadAtencion::existe($db, "{$p}jet_cct_precaptaciones")) {
      foreach (array_chunk(array_keys($precs), 1000) as $lote) {
        foreach (CalidadAtencion::q($db, "SELECT _ID, categoria FROM {$p}jet_cct_precaptaciones WHERE _ID IN (" . implode(',', $lote) . ')') as $r) {
          foreach ($precs[(int) $r['_ID']] as $k) $tareas[$k]['_categoria_precaptacion'] = $r['categoria'];
        }
      }
    }
  }

  /**
   * Lo que el panel guarda de cada tarea de captación desde la fase 6 (tablas scm_captation_*) y sus citas del calendario.
   * Una tabla que aún no existe no aporta nada: el campo queda vacío.
   */
  private static function completarSeguimiento(mysqli $db, array &$tareas): void
  {
    $p = DB_PREFIX;
    $k = [];
    foreach ($tareas as $i => $t) $k[(int) $t['_ID']] = $i;
    if (!$k) return;
    if (CalidadAtencion::existe($db, "{$p}scm_captation_log")) {
      foreach (CalidadAtencion::q($db, "SELECT id_tarea, accion, tarea_relacionada, proxima_accion FROM {$p}scm_captation_log ORDER BY id") as $r) {
        if (!isset($k[(int) $r['id_tarea']])) continue;
        if ((int) $r['tarea_relacionada'] > 0) $tareas[$k[(int) $r['id_tarea']]]['_tarea_relacionada'] = (int) $r['tarea_relacionada'];
        if ($r['accion'] === 'postergacion') $tareas[$k[(int) $r['id_tarea']]]['_proxima_accion'] = trim((string) $r['proxima_accion']);
      }
    }
    if (CalidadAtencion::existe($db, "{$p}scm_captation_handoffs")) {
      foreach (CalidadAtencion::q($db, "SELECT id_tarea, fecha FROM {$p}scm_captation_handoffs WHERE estado = 'pendiente'") as $r) if (isset($k[(int) $r['id_tarea']])) $tareas[$k[(int) $r['id_tarea']]]['_traslado'] = (int) $r['fecha'];
    }
    if (CalidadAtencion::existe($db, "{$p}scm_captation_reviews")) {
      foreach (CalidadAtencion::q($db, "SELECT id_tarea, regla, detectada, limite, nivel FROM {$p}scm_captation_reviews WHERE estado = 'abierta' ORDER BY id") as $r) {
        if (isset($k[(int) $r['id_tarea']])) $tareas[$k[(int) $r['id_tarea']]]['_alertas'][] = ['regla' => $r['regla'], 'desde' => DemandaArriendo::iso((int) $r['detectada']), 'limite' => (int) $r['limite'] > 0 ? DemandaArriendo::iso((int) $r['limite']) : null, 'en_supervision' => (int) $r['nivel'] >= 3];
      }
    }
    if (CalidadAtencion::existe($db, 'calendario_actividades')) {
      $zona = new DateTimeZone(OfertaCobertura::ZONA);
      $abiertas = array_filter(array_keys($k), fn($id) => trim((string) ($tareas[$k[$id]]['estado'] ?? '')) !== 'Cerrado');
      foreach (array_chunk($abiertas, 1000) as $lote) {
        foreach (CalidadAtencion::q($db, 'SELECT id_ticket, fecha_inicio, estado FROM calendario_actividades WHERE id_ticket IN (' . implode(',', $lote) . ") AND estado = 'No'") as $r) {
          try { $tareas[$k[(int) $r['id_ticket']]]['_citas'][] = (new DateTimeImmutable((string) $r['fecha_inicio'], $zona))->getTimestamp(); } catch (Exception $e) { continue; }
        }
      }
    }
  }

  /** El inmueble que el panel le mencionó al propietario al publicar, si es uno solo y existe. @param array<int,mixed> $ids @return array<int,string> tarea => ref */
  private static function refsEnMensajes(mysqli $db, array $ids): array
  {
    $p = DB_PREFIX;
    $codigos = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (CalidadAtencion::q($db, "SELECT id_ticket, respuesta FROM {$p}jet_cct_historial_del_ticket WHERE id_ticket IN ('" . implode("','", array_map('intval', $lote)) . "') AND respuesta LIKE '%ha sido publicado%'") as $r) {
        foreach (self::codigosPublicados((string) $r['respuesta']) as $c) $codigos[(int) $r['id_ticket']][$c] = true;
      }
    }
    $codigos = array_map(fn($x) => (string) array_key_first($x), array_filter($codigos, fn($x) => count($x) === 1));
    if (!$codigos) return [];
    $hay = array_column(CalidadAtencion::q($db, "SELECT DISTINCT TRIM(codigo) AS c FROM {$p}jet_cct_inmuebles WHERE codigo IN ('" . implode("','", array_unique($codigos)) . "')"), 'c', 'c');
    return array_map([OfertaCobertura::class, 'ref'], array_filter($codigos, fn($c) => isset($hay[$c])));
  }

  /** Códigos de «Su inmueble código 91371 ha sido publicado…». Misma regla que CaptationReview en el panel comercial. @return list<string> */
  public static function codigosPublicados(string $html): array
  {
    $x = (string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return preg_match_all('/inmueble\s+c[oó]digo\s*#?\s*(\d{4,8})\s*,?\s*ha sido publicado/iu', $x, $m) ? array_values(array_unique($m[1])) : [];
  }

  /** Oportunidades creadas entre dos días (AAAA-MM-DD, Bogotá), al corte de hoy, para otros informes. */
  public static function delPeriodo(mysqli $db, string $desde, string $hasta): array
  {
    $zona = new DateTimeZone(OfertaCobertura::ZONA);
    $a = (new DateTimeImmutable($desde . ' 00:00:00', $zona))->getTimestamp();
    $b = (new DateTimeImmutable($hasta . ' 23:59:59', $zona))->getTimestamp();
    return array_values(array_filter(self::cargar($db, time()), fn($o) => $o['_ts']['creada_en'] !== null && $o['_ts']['creada_en'] >= $a && $o['_ts']['creada_en'] <= $b));
  }

  private static function cargar(mysqli $db, int $corte): array
  {
    $p = DB_PREFIX;
    $tickets = "{$p}jet_cct_tickets";
    $cols = [];
    foreach (CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$tickets}`") as $c) $cols[$c['Field']] = true;
    $opc = fn(string $c) => isset($cols[$c]) ? "t.`{$c}`" : "NULL AS `{$c}`";
    // Captación y Recaptación, con o sin tilde (igual que el vínculo de reportes/captaciones/eventos).
    $tareas = array_filter(CalidadAtencion::q($db, "SELECT t._ID, t.fecha, t.cct_created, t.cct_modified, t.fecha_actualizacion, t.tema_ayuda, t.medio, t.estado, t.estado_comercial,
        TRIM(CAST(t.id_empleado AS CHAR)) AS id_empleado, t.tipo_inmueble, t.destinacion, t.uso, t.precio, t.barrio, t.fecha_cita, t.fecha_recordatorio,
        t.celular_solicitante, t.celular_wsp, t.id_cliente, t.correo_solicitante, {$opc('id_propietario')},
        {$opc('motivo_cierre')}, {$opc('fecha_cierre')}, {$opc('fecha_retomar')}, {$opc('modalidad_oferta')}, {$opc('id_llamada')},
        CASE WHEN t.descripcion LIKE '%Ofrece su inmueble para%' THEN SUBSTRING(t.descripcion, LOCATE('Ofrece su inmueble para', t.descripcion), 60) END AS _texto_oferta
      FROM `{$tickets}` t WHERE t.tema_ayuda LIKE 'Capta%' OR t.tema_ayuda LIKE 'Recapta%'"), fn($t) => in_array(DemandaArriendo::clave((string) $t['tema_ayuda']), ['captacion', 'recaptacion'], true));
    // Inmuebles ligados a cada tarea (con su historia en eventos).
    $porTarea = [];
    foreach (CaptacionesEventos::cargar($db) as $i) {
      $eventos = null;
      foreach ($i['tareas'] as $x) {
        $eventos = $eventos ?? CaptacionesEventos::deInmueble($i);
        $porTarea[(int) $x['id']][$i['ref']] = [$i, $eventos];
      }
    }
    // Precaptaciones de cada tarea.
    $prec = [];
    if (CalidadAtencion::existe($db, "{$p}scm_precaptacion_proceso")) {
      foreach (CalidadAtencion::q($db, "SELECT precaptacion_id, task_id FROM {$p}scm_precaptacion_proceso WHERE task_id > 0") as $r) $prec[(int) $r['task_id']][(int) $r['precaptacion_id']] = true;
    }
    if (CalidadAtencion::existe($db, "{$p}jet_cct_precaptaciones")) {
      foreach (CalidadAtencion::q($db, "SELECT _ID, TRIM(COALESCE(id_ticket_asignado, '')) AS a, TRIM(COALESCE(id_ticket, '')) AS b FROM {$p}jet_cct_precaptaciones
        WHERE TRIM(COALESCE(id_ticket_asignado, '')) NOT IN ('', '0') OR TRIM(COALESCE(id_ticket, '')) NOT IN ('', '0')") as $r) {
        foreach ([$r['a'], $r['b']] as $t) if (ctype_digit($t) && (int) $t > 0) $prec[(int) $t][(int) $r['_ID']] = true;
      }
    }
    self::completarModalidad($db, $tareas, $prec);
    self::completarSeguimiento($db, $tareas);
    $mensajes = self::refsEnMensajes($db, array_values(array_filter(array_map(fn($t) => (int) $t['_ID'], $tareas), fn($id) => empty($porTarea[$id]))));
    $catalogo = MediosOrigen::cargar($db);
    $corregidas = MediosOrigen::correcciones($db, array_column($tareas, '_ID'));
    $secreto = DemandaArriendo::secretoSeudonimo();
    $elegidas = MotivosCatalogo::elegidasDeLaBase($db);
    $barrios = OfertaCobertura::idsCatalogo($db);
    $out = [];
    foreach ($tareas as $t) {
      $t['_origen'] = MediosOrigen::resolver($catalogo, $t['medio'] ?? null, null, $corregidas[(int) $t['_ID']] ?? null);
      $t['_ref_mensaje'] = $mensajes[(int) $t['_ID']] ?? null;
      foreach (self::deTarea($t, array_values($porTarea[(int) $t['_ID']] ?? []), array_keys($prec[(int) $t['_ID']] ?? []), $corte, $secreto, $elegidas) as $o) {
        $o['necesidad']['barrio_ids'] = $o['necesidad']['clave_barrio'] !== null ? ($barrios[$o['necesidad']['clave_barrio']] ?? []) : [];
        $out[] = $o;
      }
    }
    return $out;
  }
}
