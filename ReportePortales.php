<?php
// ReportePortales.php - Auditoría de anuncios en portales (Finca Raíz, Ciencuadras, Proppit y Mercado Libre). Solo lectura.
//
//   GET reportes/portales/conciliacion   inventario elegible frente a lo registrado en cada portal, por operación
//   GET reportes/portales/anuncios       un registro por anuncio, con lo último que respondió el portal
//   GET reportes/portales/lectura        inventario elegible frente a lo que el portal mostró en su última lectura diaria
//   GET reportes/portales/cupos          cupos internos y contratados, alertas y, con desde y hasta, lo usado día por día
//   GET reportes/portales/resultados     visitas, contactos, personas distintas y primer origen por portal
//   GET reportes/portales/origen         búsquedas, estudios y entregas por el canal que llegó primero, y su costo
//
// La fuente es el panel de portales (proyecto portales-sucasa), que escribe en esta misma base: integrations, properties
// (code = código SKC), property_sync_statuses (un registro por inmueble, portal y variante) y, desde su tarea diaria
// portals:read-catalog, portal_catalog_readings, _listings y _changes. Reportes no llama a los portales, no publica y no
// retira nada.
//
// ALCANCE: «conciliacion» y «anuncios» usan el REGISTRO del panel; «lectura», lo que se vio en el portal. En el registro, un
// anuncio registrado como publicado puede no estar visible, y las copias repetidas o los anuncios que el panel no conoce no se ven
// aquí. El precio y la operación del portal salen de su última respuesta guardada, cuando la trae. Lo que no se sabe sale
// null («pendiente»), nunca cero.

require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/OfertaCobertura.php';

class ReportePortales
{
  const VERSION = 1;
  const LIMITE = 500;

  // Cómo publica cada portal un inmueble en arriendo y venta (según los mapeadores del panel de portales):
  // una = un aviso con una sola operación (arriendo si tiene canon); juntas = un aviso con las dos; separadas = dos avisos.
  const PORTALES = [
    'fincaraiz' => ['nombre' => 'Finca Raíz', 'mixto' => 'una'],
    'ciencuadras' => ['nombre' => 'Ciencuadras', 'mixto' => 'juntas'],
    'proppit' => ['nombre' => 'Proppit', 'mixto' => 'una'],
    'mercadolibre' => ['nombre' => 'Mercado Libre', 'mixto' => 'separadas'],
  ];

  const CLASES = ['coincide', 'precio_distinto', 'ausente', 'en_proceso', 'rechazado', 'contrato_vigente', 'retiro_pendiente',
    'operacion_no_elegible', 'por_homologar'];

  const CLASES_LECTURA = ['coincide', 'precio_distinto', 'duplicado', 'no_visible', 'retirado_visible', 'contrato_vigente', 'operacion_no_elegible', 'por_homologar'];
  // Una lectura diaria con más de este tiempo se marca desactualizada.
  const HORAS_VIGENCIA = 36;

  // Productos destacados: columna de cupo (funcionarios y límite en confi_sistema) => [portal, producto, unidad, columna del inmueble].
  const PRODUCTOS = [
    'finca_raiz_silver' => ['fincaraiz', 'Silver', 'ascenso_por_uso', 'finca_raiz_silver'],
    'finca_raiz_gold' => ['fincaraiz', 'Gold', 'cupo_simultaneo', 'finca_raiz_gold'],
    'finca_raiz_black' => ['fincaraiz', 'Black', 'cupo_simultaneo', 'finca_raiz_black'],
    'ciencuadras_ascendidos' => ['ciencuadras', 'Ascendidos', 'ascenso_por_uso', 'ciencuadras_ascendido'],
    'ciencuadras_destacados' => ['ciencuadras', 'Destacados', 'cupo_simultaneo', 'ciencuadras_destacado'],
    'proppit_promocionados' => ['proppit', 'Promocionados', 'cupo_simultaneo', 'proppit_promocionado'],
    'mercado_libre_destacados' => ['mercadolibre', 'Destacados', 'cupo_simultaneo', 'mercado_libre_destacado'],
  ];
  // Cargos que reciben cupos (WordPressHighlightService::QUOTA_CARGO_IDS del panel de portales).
  const CARGOS_CON_CUPO = ['13', '14', '12', '11', '1', '6', '9', '10', '17'];

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET reportes/portales/conciliacion */
  public static function conciliacion()
  {
    $conCodigo = self::acceso();
    $db = db();
    $f = self::filtros();
    $clase = trim((string) param('clase', ''));
    if ($clase !== '' && !in_array($clase, self::CLASES, true)) {
      json(['success' => false, 'error' => true, 'message' => 'clase: ' . implode(', ', self::CLASES) . '.'], 400);
    }
    $base = self::base($db, $f);
    $fuente = self::inmuebles($db);
    $detalle = [];
    $resumen = [];
    foreach ($base['portales'] as $slug) {
      $regs = $base['registros'][$slug] ?? [];
      $filas = $regs ? self::conciliarPortal($slug, $fuente['inmuebles'], $regs) : [];
      $resumen[] = self::resumenPortal($slug, $regs, $filas);
      foreach ($filas as $x) if ($clase === '' || $x['clase'] === $clase) $detalle[] = $x;
    }
    $conDetalle = (string) param('incluir_detalle', '0') === '1';
    $pag = self::pagina($detalle, $f);
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['portal' => $f['portal'], 'ambiente' => $f['ambiente'], 'clase' => $clase ?: null],
      'inventario' => $fuente['resumen'],
      'portales' => $resumen,
      'paginacion' => $conDetalle ? $pag['paginacion'] : null,
      'detalle' => $conDetalle ? array_map(fn($x) => self::salidaConciliacion($x, $conCodigo), $pag['filas']) : null,
      'meta' => self::meta(),
    ]);
  }

  /** GET reportes/portales/anuncios */
  public static function anuncios()
  {
    $conCodigo = self::acceso();
    $db = db();
    $f = self::filtros();
    $estado = trim((string) param('estado', ''));
    $operacion = self::operacion((string) param('operacion', ''), true);
    $base = self::base($db, $f);
    $inmuebles = self::inmuebles($db)['inmuebles'];
    $filas = [];
    $vistos = [];
    foreach (self::vistos($db, $f['ambiente']) as $slug => $l) foreach ($l as $v) $vistos[$slug . '|' . mb_strtolower($v['referencia'])] = $v;
    foreach ($base['portales'] as $slug) {
      foreach ($base['registros'][$slug] ?? [] as $r) {
        if ($estado !== '' && $r['estado'] !== $estado) continue;
        $filas[] = self::anuncio($slug, $r, $inmuebles[$r['codigo']] ?? null, $conCodigo, $vistos[$slug . '|' . mb_strtolower((string) $r['external_id'])] ?? null);
      }
    }
    // Se filtra antes de paginar: el total y el cursor son los de la operación pedida.
    $totales = self::totalesPorOperacion($filas);
    $pag = self::pagina(self::porOperacion($filas, $operacion), $f);
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['portal' => $f['portal'], 'ambiente' => $f['ambiente'], 'estado' => $estado ?: null, 'operacion' => $operacion],
      'paginacion' => $pag['paginacion'],
      'totales' => $totales,
      'anuncios' => $pag['filas'],
      'meta' => self::meta(),
    ]);
  }

  /** GET reportes/portales/lectura */
  public static function lectura()
  {
    $conCodigo = self::acceso();
    $db = db();
    $f = self::filtros();
    $clase = trim((string) param('clase', ''));
    if ($clase !== '' && !in_array($clase, self::CLASES_LECTURA, true)) {
      json(['success' => false, 'error' => true, 'message' => 'clase: ' . implode(', ', self::CLASES_LECTURA) . '.'], 400);
    }
    $dias = max(1, min(90, (int) param('dias', 7) ?: 7));
    $slugs = $f['portal'] ? [$f['portal']] : array_keys(self::PORTALES);
    $lecturas = self::lecturas($db, $f['ambiente']);
    $vistos = self::vistos($db, $f['ambiente']);
    $fuente = self::inmuebles($db);
    $portales = [];
    $detalle = [];
    foreach ($slugs as $slug) {
      $l = $lecturas[$slug] ?? null;
      $activos = array_values(array_filter($vistos[$slug] ?? [], fn($v) => $v['activo']));
      $filas = $l !== null && $l['valida'] !== null ? self::conciliarLectura($slug, $fuente['inmuebles'], $activos, $l['valida']['cobertura']) : null;
      $portales[] = self::resumenLectura($slug, $l, $activos, $filas, time());
      foreach ($filas ?? [] as $x) if ($clase === '' || $x['clase'] === $clase) $detalle[] = $x;
    }
    $conDetalle = (string) param('incluir_detalle', '0') === '1';
    $pag = self::pagina($detalle, $f);
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['portal' => $f['portal'], 'ambiente' => $f['ambiente'], 'clase' => $clase ?: null, 'dias' => $dias],
      'inventario' => $fuente['resumen'],
      'portales' => $portales,
      'paginacion' => $conDetalle ? $pag['paginacion'] : null,
      'detalle' => $conDetalle ? array_map(fn($x) => self::salidaConciliacion($x, $conCodigo), $pag['filas']) : null,
      'cambios' => (string) param('incluir_cambios', '0') === '1' ? self::cambios($db, $slugs, $f['ambiente'], $dias, $conCodigo) : null,
      'meta' => self::metaLectura(),
    ]);
  }

  /** GET reportes/portales/cupos */
  public static function cupos()
  {
    self::acceso();
    $db = db();
    $p = DB_PREFIX;
    $limites = [];
    foreach (self::q($db, "SELECT funcion, valor FROM {$p}jet_cct_confi_sistema WHERE funcion IN ('" . implode("','", array_keys(self::PRODUCTOS)) . "')") as $r) {
      if (is_numeric(trim((string) $r['valor']))) $limites[$r['funcion']] = (int) $r['valor'];
    }
    $colsF = self::columnas($db, "{$p}jet_cct_funcionarios");
    $colsI = self::columnas($db, "{$p}jet_cct_inmuebles");
    $asignados = [];
    $fichas = [];
    foreach (self::PRODUCTOS as $k => [, , , $colInm]) {
      if (isset($colsF[$k])) {
        $r = self::q($db, "SELECT SUM(GREATEST(0, CAST(COALESCE(NULLIF(TRIM(`{$k}`), ''), '0') AS SIGNED))) AS n FROM {$p}jet_cct_funcionarios
          WHERE activo = 'Si' AND TRIM(id_cargo) IN ('" . implode("','", self::CARGOS_CON_CUPO) . "')");
        $asignados[$k] = (int) ($r[0]['n'] ?? 0);
      }
      if (isset($colsI[$colInm])) {
        $fichas[$k] = ['publicos' => 0, 'no_publicos' => 0];
        foreach (self::q($db, "SELECT DISTINCT TRIM(CAST(codigo AS CHAR)) AS codigo, estado FROM {$p}jet_cct_inmuebles
          WHERE LOWER(TRIM(COALESCE(`{$colInm}`, ''))) IN ('1', 'si', 'sí', 'yes', 'true', 'activo', 'activa', 'destacado', 'promocionado')") as $r) {
          $fichas[$k][OfertaCobertura::esPublico((string) $r['estado']) ? 'publicos' : 'no_publicos']++;
        }
      }
    }
    $pendientes = null;
    if (self::existe($db, "{$p}skc_destacado_solicitudes")) {
      $pendientes = array_fill_keys(array_keys(self::PRODUCTOS), 0);
      foreach (self::q($db, "SELECT portal, COUNT(*) AS n FROM {$p}skc_destacado_solicitudes WHERE estado = 'pendiente' GROUP BY portal") as $r) {
        if (isset($pendientes[$r['portal']])) $pendientes[$r['portal']] = (int) $r['n'];
      }
    }
    $hoy = date('Y-m-d');
    $desde = trim((string) param('desde', ''));
    $hasta = trim((string) param('hasta', '')) ?: $hoy;
    if ($desde !== '') {
      foreach ([$desde, $hasta] as $f) {
        $x = DateTime::createFromFormat('!Y-m-d', $f);
        if (!$x || $x->format('Y-m-d') !== $f) json(['success' => false, 'error' => true, 'message' => 'desde y hasta van como AAAA-MM-DD.'], 400);
      }
      if ($hasta < $desde) json(['success' => false, 'error' => true, 'message' => 'hasta no puede ser anterior a desde.'], 400);
      if (strtotime($hasta) - strtotime($desde) > 366 * 86400) json(['success' => false, 'error' => true, 'message' => 'Pida como máximo un año.'], 400);
    }
    $lecturas = self::lecturas($db, 'production');
    $contratos = self::contratos(self::existe($db, 'portal_contracts')
      ? self::q($db, 'SELECT * FROM portal_contracts WHERE archived_at IS NULL ORDER BY portal, starts_on DESC, id DESC') : null, $hoy);
    $dias = self::existe($db, 'portal_quota_days');
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['desde' => $desde ?: null, 'hasta' => $desde !== '' ? $hasta : null],
      'alertas' => self::alertas($contratos, $lecturas, $hoy, time()),
      'historial' => $desde === '' ? null : self::historialCupos($dias ? self::q($db, "SELECT * FROM portal_quota_days WHERE day BETWEEN '{$desde}' AND '{$hasta}' ORDER BY day, portal, product, contract_id") : null,
        $dias ? (self::q($db, 'SELECT MIN(day) AS d FROM portal_quota_days')[0]['d'] ?? null) : null, $desde, min($hasta, $hoy)),
      'productos' => self::conContrato(self::conSaldo(self::productos($limites, $asignados, $fichas, $pendientes), $lecturas['fincaraiz']['valida'] ?? null), $contratos),
      'contratos' => $contratos,
      'proveedores' => self::cuposProveedores($lecturas),
      'activacion_automatica' => self::activacionAutomatica($db),
      'meta' => [
        'limite_interno' => 'Límite general configurado en el panel de portales. No es el contrato: no sirve para calcular el uso de lo pagado.',
        'asignados' => 'Suma de los cupos repartidos a los funcionarios activos con cargo habilitado.',
        'marcados' => 'Inmuebles con el destacado marcado en su ficha. no_publicos: marcados que ya no están públicos (cupo por revisar). La ficha no prueba que el portal lo muestre destacado.',
        'pendiente' => 'contratados, consumidos y uso_pct salen null hasta registrar el contrato en el panel de portales (Contratos). saldo es el que informa Finca Raíz en su lectura diaria o, si no lo informa, contratados menos consumidos.',
        'contratos' => 'Lo pagado a cada portal, su vigencia y lo usado de cada producto. usado lo calcula cada hora el panel de portales: fuente portal (lo informa su lectura), visto (lo que alguien vio en su web más lo registrado después) o registrado (solo lo registrado aquí). null si no se sabe. sin_usar_proyectado: lo que quedaría sin usar al ritmo del periodo. contratos null: el panel aún no tiene esa tabla.',
        'alertas' => 'Lo que pide una decisión: exceso (se usa más de lo contratado), libres (cupos a la vez sin usar), por_perder (al ritmo del periodo no se alcanzarían a usar), por_vencer, vencido, sin_contrato, sin_valor y lectura_atrasada. No se deben llenar cupos con inmuebles que no están disponibles.',
        'historial' => 'Con desde y hasta (AAAA-MM-DD): la foto de cada día. ocupacion: en los cupos a la vez, cupos-día usados ÷ cupos-día contratados (la meta es 100 %); lo que pasa de lo contratado no compensa otro día. En los que se gastan, gastados suma lo activado entre un día y el siguiente. registra_desde: antes de esa fecha no hay datos y no se pueden reconstruir. dias_sin_dato no cuentan como cero.',
        'activacion_automatica' => 'Destacados que el panel de portales activó en Finca Raíz (portals:highlights). Uno está confirmado cuando el anuncio lo muestra; en revision no se sabe si el portal lo aplicó. null: el panel aún no guarda estos envíos.',
        'proveedores' => 'Cupo de avisos que informa la API del portal (Finca Raíz y Mercado Libre). Es otro producto: no se suma con los destacados.',
        'unidad' => 'No sumar productos distintos: cupo_simultaneo y ascenso_por_uso (dura 24 horas) son unidades diferentes. Finca Raíz Silver es «Asciende tu anuncio».',
        'renovacion' => 'Finca Raíz renueva sus cupos el 29 de cada mes y Ciencuadras da su plan por 3 meses: cada activación gasta uno aunque el destacado ya haya terminado. En Proppit son a la vez y no vencen.',
      ],
    ]);
  }

  /** GET reportes/portales/resultados */
  public static function resultados()
  {
    self::acceso();
    $db = db();
    $mes = date('Y-m');
    $desde = trim((string) param('desde', $mes)) ?: $mes;
    $hasta = trim((string) param('hasta', $desde)) ?: $desde;
    foreach ([$desde, $hasta] as $m) {
      if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m)) json(['success' => false, 'error' => true, 'message' => 'desde y hasta van como AAAA-MM.'], 400);
    }
    if ($hasta < $desde) json(['success' => false, 'error' => true, 'message' => 'hasta no puede ser anterior a desde.'], 400);
    $operacion = self::operacion((string) param('tema', ''));
    $listo = self::existe($db, 'portal_leads') && self::existe($db, 'portal_metrics');
    $cifras = $leads = $cargas = [];
    if ($listo) {
      $ini = "{$desde}-01 00:00:00";
      $fin = date('Y-m-d 00:00:00', strtotime("{$hasta}-01 +1 month"));
      $cifras = self::q($db, "SELECT portal, SUM(impressions) AS impresiones, SUM(visits) AS visitas, SUM(contacts) AS contactos, SUM(cost) AS costo
        FROM portal_metrics WHERE month BETWEEN '{$desde}' AND '{$hasta}' GROUP BY portal");
      // primero: portal y fecha del primer contacto de esa persona en toda la historia cargada.
      $leads = self::q($db, "SELECT l.portal, l.code, l.contact_hash AS persona,
          (SELECT CONCAT(p.portal, '|', p.occurred_at >= '{$ini}') FROM portal_leads p WHERE p.contact_hash = l.contact_hash ORDER BY p.occurred_at, p.id LIMIT 1) AS primero
        FROM portal_leads l WHERE l.occurred_at >= '{$ini}' AND l.occurred_at < '{$fin}'");
      $inmuebles = $leads ? self::inmuebles($db)['inmuebles'] : [];
      foreach ($leads as &$l) $l['operacion'] = self::operacionContacto($l['code'], $inmuebles);
      unset($l);
      foreach (self::q($db, "SELECT portal, month AS mes, 'cifras' AS que, MAX(updated_at) AS cuando, MAX(impressions IS NOT NULL OR visits IS NOT NULL OR contacts IS NOT NULL OR cost IS NOT NULL) AS hay FROM portal_metrics GROUP BY portal, month
        UNION ALL SELECT portal, DATE_FORMAT(occurred_at, '%Y-%m'), 'contactos', MAX(created_at), 1 FROM portal_leads GROUP BY portal, DATE_FORMAT(occurred_at, '%Y-%m')") as $r) {
        if ((int) $r['hay'] === 1) $cargas[] = ['portal' => $r['portal'], 'mes' => (string) $r['mes'], 'que' => $r['que'], 'cuando' => self::utc($r['cuando'])];
      }
    }
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['desde' => $desde, 'hasta' => $hasta, 'tema' => $operacion !== null ? ucfirst($operacion) : null],
      'estado' => $listo ? 'disponible' : 'sin_tablas',
    ] + self::conCarga(self::resumenResultados($cifras, $leads, $operacion), $cargas, $desde, $hasta, $mes) + [
      'meta' => [
        'fuente' => 'Cifras y archivos que cada portal permite descargar, cargados a mano en el panel de portales (Resultados). Ningún portal los entrega por API. Lo no cargado sale null, nunca cero.',
        'personas' => 'Teléfono o, si falta, correo; se compara una huella cifrada, el dato no se guarda. Quien usa un teléfono en un portal y solo el correo en otro cuenta dos veces.',
        'primer_origen' => 'Personas cuyo primer contacto cargado es de este periodo y de este portal. Depende de tener cargado el historial.',
        'costo_por_contacto' => 'Costo del mes sobre los contactos que informa el portal. El costo es de toda la empresa: no está repartido entre arriendo y venta (costo_distribuido = false), y no se debe sumar una vez por línea.',
        'por_operacion' => 'Cada contacto cargado va a la operación de su inmueble. Uno de un inmueble en arriendo y venta, sin inmueble o que no está en el inventario queda en sin_identificar. Las tres suman los contactos cargados.',
        'tema' => 'Con tema, contactos y personas son solo los identificables de esa operación, y las personas se cuentan de nuevo. Impresiones, visitas y costo salen null por operación y quedan en empresa; alcance dice de qué es cada cifra.',
        'carga' => 'Un mes está recibido si se cargaron sus cifras o su archivo de contactos; un cero cargado cuenta como recibido. Los meses que aún no empiezan no se piden. Con estado parcial los totales están incompletos. El mes en curso puede cambiar.',
      ],
    ]);
  }

  /** GET reportes/portales/origen */
  public static function origen()
  {
    self::acceso();
    $db = db();
    $mes = date('Y-m');
    $desde = trim((string) param('desde', date('Y') . '-01')) ?: date('Y') . '-01';
    $hasta = trim((string) param('hasta', $mes)) ?: $mes;
    foreach ([$desde, $hasta] as $m) {
      if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m)) json(['success' => false, 'error' => true, 'message' => 'desde y hasta van como AAAA-MM.'], 400);
    }
    if ($hasta < $desde) json(['success' => false, 'error' => true, 'message' => 'hasta no puede ser anterior a desde.'], 400);
    $tema = DemandaArriendo::clave((string) param('tema', 'Arriendo')) === 'venta' ? 'Venta' : 'Arriendo';
    $ini = "{$desde}-01";
    $fin = min(date('Y-m-t', strtotime("{$hasta}-01")), date('Y-m-d'));
    $listo = self::existe($db, 'portal_origins');
    $u = DemandaArriendo::tareasDelPeriodo($db, $tema, $ini, $fin);
    $origenes = [];
    if ($listo) {
      foreach (self::q($db, "SELECT ticket_id, ticket_channel, first_channel, assisting, status, reason, leads, updated_at FROM portal_origins WHERE topic = '{$tema}'") as $o) $origenes[(int) $o['ticket_id']] = $o;
    }
    $contratos = self::contratos(self::existe($db, 'portal_contracts') ? self::q($db, 'SELECT * FROM portal_contracts WHERE archived_at IS NULL') : null, date('Y-m-d'));
    json([
      'success' => true,
      'version' => self::VERSION,
      'generado' => DemandaArriendo::iso(time()),
      'filters' => ['tema' => $tema, 'desde' => $desde, 'hasta' => $hasta, 'corte' => $fin],
      'estado' => $listo ? ($origenes ? 'disponible' : 'sin_calcular') : 'sin_tablas',
    ] + self::resumenOrigen($u['filas'], $u['busquedas'], $origenes, self::costosPeriodo($contratos, $ini, $fin)) + [
      'meta' => [
        'unidad' => 'Búsquedas únicas creadas en el periodo: una tarea trasladada y la que la reemplaza son una. Sin captaciones ni duplicados. Las recientes todavía pueden tener estudio o entrega después.',
        'primero' => 'Canal del primer contacto conocido hasta 60 días antes de la tarea y después de la tarea anterior de esa persona. Sale de las llamadas de Comercial y de los contactos cargados de cada portal.',
        'canal_tarea' => 'Medio que quedó en la tarea. No se cambia.',
        'asiste' => 'Búsquedas donde el canal participó sin ser el primero. No se suman al total.',
        'sin_confirmar' => 'Dos canales el mismo día sin la hora, o un correo igual con otro teléfono que cambiaría el resultado. Cuentan aparte, sin repartirlas.',
        'sin_contacto' => 'Tareas sin un contacto registrado en esa ventana (por ejemplo, abiertas con una llamada de años atrás). Cuentan en el canal de la tarea.',
        'costo' => 'Contratos registrados en el panel de portales, por los días del periodo que cubren. null si no cubren todo el periodo: sin base. Es el costo de todo el portal; lo comparten arriendo y venta.',
        'contactos_cargados' => 'Búsquedas con algún contacto de los archivos de los portales. Si es 0, el primer canal sale solo de las llamadas, que casi siempre tienen un único registro por persona.',
      ],
    ]);
  }

  /** Destacados enviados por el panel, por producto y resultado; null si la tabla aún no existe. */
  private static function activacionAutomatica(mysqli $db): ?array
  {
    if (!self::existe($db, 'portal_highlight_orders')) return null;
    $estados = ['sending' => 'enviados', 'sent' => 'enviados', 'confirmed' => 'confirmados', 'failed' => 'rechazados', 'review' => 'en_revision'];
    $out = [];
    foreach (self::q($db, 'SELECT market, status, COUNT(*) AS n, MAX(updated_at) AS ultima FROM portal_highlight_orders GROUP BY market, status') as $r) {
      $k = $r['market'];
      $out[$k] = $out[$k] ?? ['clave' => $k, 'enviados' => 0, 'confirmados' => 0, 'rechazados' => 0, 'en_revision' => 0, 'ultima' => null];
      if (isset($estados[$r['status']])) $out[$k][$estados[$r['status']]] += (int) $r['n'];
      $out[$k]['ultima'] = max($out[$k]['ultima'] ?? 0, self::utc($r['ultima']) ?? 0) ?: null;
    }
    return array_values(array_map(fn($x) => ['ultima' => $x['ultima'] !== null ? DemandaArriendo::iso($x['ultima']) : null] + $x, $out));
  }

  // ======================================================================
  //  Reglas (sin base de datos; tests/ReportePortalesTest.php)
  // ======================================================================

  /** Resultados por portal. $leads: portal, code, persona (huella o null) y primero ('portal|1' si su primer contacto es del periodo). */
  public static function resumenResultados(array $cifras, array $leads, ?string $operacion = null): array
  {
    $n = fn($v) => $v !== null ? (int) $v : null;
    $cifras = array_column($cifras, null, 'portal');
    $todos = $leads;
    $separados = self::contactosPorOperacion($todos);
    if ($operacion !== null) $leads = array_values(array_filter($leads, fn($l) => ($l['operacion'] ?? null) === $operacion));
    $conArchivo = array_fill_keys(array_column($todos, 'portal'), true);
    $personas = [];
    $filas = [];
    foreach ($leads as $l) {
      $s = $l['portal'];
      $filas[$s]['cargados'] = ($filas[$s]['cargados'] ?? 0) + 1;
      if ($l['code'] === null) $filas[$s]['sin_inmueble'] = ($filas[$s]['sin_inmueble'] ?? 0) + 1;
      if ($l['persona'] !== null) $personas[$l['persona']][$s] = $l['primero'] === $s . '|1';
    }
    $out = [];
    foreach (self::PORTALES as $slug => $p) {
      $c = $cifras[$slug] ?? [];
      // Con archivo cargado y ningún contacto de esa operación es un cero medido; sin archivo, null.
      $f = $filas[$slug] ?? ($operacion !== null && isset($conArchivo[$slug]) ? ['cargados' => 0] : null);
      $mias = array_filter($personas, fn($x) => isset($x[$slug]));
      $contactos = $n($c['contactos'] ?? null) ?? ($f['cargados'] ?? null);
      $costo = $n($c['costo'] ?? null);
      $empresa = ['impresiones' => $n($c['impresiones'] ?? null), 'visitas' => $n($c['visitas'] ?? null), 'contactos' => $contactos, 'costo' => $costo];
      if ($operacion !== null) {
        $empresa['contactos'] = $n($c['contactos'] ?? null) ?? (isset($conArchivo[$slug]) ? array_sum($separados[$slug]) : null);
        $c = [];
        $contactos = $f['cargados'] ?? null;
        $costo = null;
      }
      $alcance = $operacion === null ? 'empresa' : 'operacion';
      $out[] = ['portal' => $slug, 'nombre' => $p['nombre'], 'impresiones' => $n($c['impresiones'] ?? null), 'visitas' => $n($c['visitas'] ?? null),
        'contactos' => $contactos, 'contactos_cargados' => $f['cargados'] ?? null, 'sin_inmueble' => $f ? $f['sin_inmueble'] ?? 0 : null,
        'personas' => $f ? count($mias) : null, 'personas_en_otro_portal' => $f ? count(array_filter($mias, fn($x) => count($x) > 1)) : null,
        'primer_origen' => $f ? count(array_filter($mias, fn($x) => $x[$slug])) : null,
        'costo' => $costo, 'costo_por_contacto' => $costo !== null && $contactos ? (int) round($costo / $contactos) : null, 'costo_distribuido' => false,
        'por_operacion' => $separados[$slug] ?? null, 'empresa' => $empresa, 'alcance' => ['impresiones' => 'empresa', 'visitas' => 'empresa', 'contactos' => $alcance, 'personas' => $alcance, 'costo' => 'empresa']];
    }
    $total = null;
    foreach ($separados as $s) foreach ($s as $k => $v) $total[$k] = ($total[$k] ?? 0) + $v;
    return ['portales' => $out, 'por_operacion' => $total, 'personas' => $leads ? count($personas) : null,
      'personas_en_varios_portales' => $leads ? count(array_filter($personas, fn($x) => count($x) > 1)) : null];
  }

  /** arriendo, venta o null (sin filtro). $sinIdentificar: también se puede pedir lo que no tiene operación. */
  private static function operacion(string $v, bool $sinIdentificar = false): ?string
  {
    $k = str_replace(' ', '_', DemandaArriendo::clave($v));
    if ($k === '') return null;
    $valen = $sinIdentificar ? ['arriendo', 'venta', 'sin_identificar'] : ['arriendo', 'venta'];
    if (!in_array($k, $valen, true)) json(['success' => false, 'error' => true, 'message' => 'La operación debe ser ' . implode(', ', $valen) . '.'], 400);
    return $k;
  }

  /** Anuncios de una operación. Uno con las dos sale en cada una; sin_identificar = los que no tienen ninguna. */
  public static function porOperacion(array $anuncios, ?string $operacion): array
  {
    if ($operacion === null) return $anuncios;
    return array_values(array_filter($anuncios, fn($a) => $operacion === 'sin_identificar' ? !$a['operaciones'] : in_array($operacion, array_column($a['operaciones'], 'operacion'), true)));
  }

  /** Cuántos anuncios hay en cada vista. arriendo + venta puede pasar de empresa: uno con las dos operaciones está en ambas. */
  public static function totalesPorOperacion(array $anuncios): array
  {
    $out = ['empresa' => count($anuncios)];
    foreach (['arriendo', 'venta', 'sin_identificar'] as $o) $out[$o] = count(self::porOperacion($anuncios, $o));
    return $out;
  }

  /** De qué operación es un contacto, según su inmueble: arriendo, venta o sin_identificar (mixto, sin código o desconocido). */
  public static function operacionContacto(?string $codigo, array $inmuebles): string
  {
    $m = $codigo !== null ? $inmuebles[$codigo]['modalidad'] ?? null : null;
    return in_array($m, ['arriendo', 'venta'], true) ? $m : 'sin_identificar';
  }

  /** portal => contactos cargados de cada operación. */
  public static function contactosPorOperacion(array $leads): array
  {
    $out = [];
    foreach ($leads as $l) {
      $out[$l['portal']] = $out[$l['portal']] ?? ['arriendo' => 0, 'venta' => 0, 'sin_identificar' => 0];
      $out[$l['portal']][$l['operacion'] ?? 'sin_identificar']++;
    }
    return $out;
  }

  /**
   * Qué meses se cargaron de cada portal.
   * @param array $cargas [['portal', 'mes' AAAA-MM, 'que' cifras|contactos, 'cuando' unix|null]]
   */
  public static function conCarga(array $resultado, array $cargas, string $desde, string $hasta, string $mesActual): array
  {
    $meses = [];
    for ($m = $desde; $m <= $hasta && $m <= $mesActual; $m = date('Y-m', strtotime($m . '-01 +1 month'))) $meses[] = $m;
    foreach ($resultado['portales'] as &$p) {
      $que = ['cifras' => [], 'contactos' => []];
      $ultima = null;
      foreach ($cargas as $c) {
        if ($c['portal'] !== $p['portal']) continue;
        if ($c['cuando'] !== null) $ultima = max($ultima ?? 0, $c['cuando']);
        if (in_array($c['mes'], $meses, true)) $que[$c['que']][] = $c['mes'];
      }
      $hay = array_values(array_intersect($meses, array_merge($que['cifras'], $que['contactos'])));
      $falta = array_values(array_diff($meses, $hay));
      $p['carga'] = ['estado' => !$hay ? 'sin_carga' : ($falta ? 'parcial' : 'completo'), 'solicitados' => $meses, 'recibidos' => $hay, 'pendientes' => $falta,
        'con_cifras' => array_values(array_intersect($meses, $que['cifras'])), 'con_contactos' => array_values(array_intersect($meses, $que['contactos'])),
        'mes_en_curso' => in_array($mesActual, $meses, true) ? $mesActual : null, 'ultima_carga' => $ultima !== null ? DemandaArriendo::iso($ultima) : null];
    }
    unset($p);
    return $resultado;
  }

  /** Saldo de destacados que informó Finca Raíz en su última lectura válida. No informa lo contratado: sigue null. */
  public static function conSaldo(array $productos, ?array $lectura): array
  {
    $ids = ['finca_raiz_silver' => '_DESTACADO_SILVER_', 'finca_raiz_gold' => '_DESTACADO_GOLD_', 'finca_raiz_black' => '_DESTACADO_BLACK_'];
    $saldos = array_column($lectura['cupo']['products'] ?? [], 'remaining', 'identifier');
    foreach ($productos as &$p) {
      $s = $saldos[$ids[$p['clave']] ?? ''] ?? null;
      if ($s !== null) $p = ['saldo' => (int) $s, 'estado' => 'saldo_del_proveedor'] + $p;
    }
    return $productos;
  }

  /** GET reportes/portales/visitas: citas y búsquedas con visita, por canal y mes de la búsqueda. Solo totales. */
  public static function visitas()
  {
    self::acceso();
    $db = db();
    $mes = date('Y-m');
    $desde = trim((string) param('desde', date('Y') . '-01')) ?: date('Y') . '-01';
    $hasta = trim((string) param('hasta', $mes)) ?: $mes;
    foreach ([$desde, $hasta] as $m) if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m)) json(['success' => false, 'error' => true, 'message' => 'desde y hasta van como AAAA-MM.'], 400);
    if ($hasta < $desde) json(['success' => false, 'error' => true, 'message' => 'hasta no puede ser anterior a desde.'], 400);
    $tema = DemandaArriendo::clave((string) param('tema', 'Arriendo')) === 'venta' ? 'Venta' : 'Arriendo';
    $fin = min(date('Y-m-t', strtotime("{$hasta}-01")), date('Y-m-d'));
    $u = DemandaArriendo::tareasDelPeriodo($db, $tema, "{$desde}-01", $fin);
    $origenes = [];
    if (self::existe($db, 'portal_origins')) foreach (self::q($db, "SELECT ticket_id, ticket_channel, first_channel, status FROM portal_origins WHERE topic = '{$tema}'") as $o) $origenes[(int) $o['ticket_id']] = $o;
    $hay = self::existe($db, 'calendario_actividades');
    $primera = $hay ? (self::q($db, "SELECT MIN(fecha_inicio) AS f FROM calendario_actividades WHERE id_ticket > 0 AND fecha_inicio > '2000-01-01'")[0]['f'] ?? null) : null;
    $citas = $hay ? self::citasDe($db, array_column($u['filas'], '_ID')) : null;
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()),
      'filters' => ['tema' => $tema, 'desde' => $desde, 'hasta' => $hasta, 'corte' => $fin], 'estado' => $hay ? 'disponible' : 'sin_tablas',
      'calendario_desde' => $primera !== null ? substr((string) $primera, 0, 10) : null] + self::resumenVisitas($u['filas'], $u['busquedas'], $origenes, $citas, time(), $primera !== null ? substr((string) $primera, 0, 7) : null) + [
      'meta' => [
        'unidad' => 'Búsquedas únicas creadas en el mes (una tarea trasladada y la que la reemplaza son una), con las citas de todas sus tareas, aunque la cita sea de otro mes.',
        'canal' => 'El del primer contacto conocido, como reportes/portales/origen; si no se puede confirmar, el medio de la tarea y canal_confirmado lo descuenta. No se suma con el conteo por medio de la tarea: una búsqueda puede cambiar de canal.',
        'realizadas' => 'Citas que el equipo marcó realizadas. No son visitas a la página del portal.',
        'sin_cerrar' => 'La hora ya pasó y nadie dijo si se hizo. No cuentan como realizadas ni como canceladas.',
        'ausencias' => 'null: el calendario no distingue si el cliente no llegó. Se registra como cancelada o queda sin cerrar.',
        'sin_informacion' => 'null = el calendario no cubre ese mes. 0 = lo cubre y no hay citas.',
        'cerraron' => 'Búsquedas con al menos una visita realizada que terminaron en Entregado (arriendo) o Vendido (venta).',
      ]]);
  }

  /** Citas con el cliente de unas tareas: ligadas a la tarea y en su historial, o marcadas como cita. Sin los trayectos. @return array<int,array[]> */
  private static function citasDe(mysqli $db, array $ids): array
  {
    $out = [];
    foreach (array_chunk(array_map('intval', $ids), 1000) as $lote) {
      $filas = self::q($db, 'SELECT id, id_ticket, fecha_inicio, fecha_fin, estado, meta_json, titulo FROM calendario_actividades WHERE id_ticket IN (' . implode(',', $lote) . ')');
      if (!$filas) continue;
      $en = array_fill_keys(array_column(self::q($db, 'SELECT DISTINCT CAST(id_evento AS UNSIGNED) AS e FROM ' . DB_PREFIX . 'jet_cct_historial_del_ticket WHERE CAST(id_evento AS UNSIGNED) IN (' . implode(',', array_map('intval', array_column($filas, 'id'))) . ')'), 'e'), true);
      foreach ($filas as $c) {
        if (preg_match('/\btra\w*porte/iu', (string) $c['titulo']) === 1 || (!isset($en[$c['id']]) && !ReporteCitas::metaEsCita($c['meta_json']))) continue;
        $out[(int) $c['id_ticket']][] = $c;
      }
    }
    return $out;
  }

  /** Visitas por canal y mes. $citas null: no hay calendario. $cubre: primer mes con calendario (AAAA-MM). */
  public static function resumenVisitas(array $filas, array $busquedas, array $origenes, ?array $citas, int $ahora, ?string $cubre): array
  {
    $zona = new DateTimeZone(DemandaArriendo::ZONA);
    $b = [];
    foreach ($filas as $t) {
      $id = (int) $t['_ID'];
      $k = (int) ($busquedas[$id]['origen'] ?? $id);
      if (!isset($b[$k]) || $id === $k) $b[$k] = ['tarea' => $t] + ($b[$k] ?? ['citas' => [], 'cerro' => false]);
      $b[$k]['cerro'] = $b[$k]['cerro'] || in_array($t['grupo'], ['entregada', 'vendida'], true);
      foreach ($citas[$id] ?? [] as $c) $b[$k]['citas'][] = $c;
    }
    $cero = ['busquedas' => 0, 'canal_confirmado' => 0, 'con_cita' => 0, 'realizadas' => 0, 'canceladas' => 0, 'sin_cerrar' => 0, 'programadas' => 0, 'busquedas_con_realizada' => 0, 'cerraron' => 0, 'cerraron_sin_visita_registrada' => 0, '_cubiertas' => 0];
    $total = $cero;
    $canales = $meses = [];
    foreach ($b as $x) {
      $ts = DemandaArriendo::ts($x['tarea']['fecha'] ?? null) ?? DemandaArriendo::ts($x['tarea']['cct_created'] ?? null);
      $mes = $ts !== null ? (new DateTimeImmutable('@' . $ts))->setTimezone($zona)->format('Y-m') : 'sin_fecha';
      $o = $origenes[(int) $x['tarea']['_ID']] ?? null;
      $confirmado = $o !== null && !in_array($o['status'], ['ambiguous', 'pending'], true);
      $canal = self::canalNombre($confirmado ? ($o['first_channel'] ?? null) : null) ?? self::canalNombre($o['ticket_channel'] ?? $x['tarea']['medio'] ?? null) ?? 'Sin medio';
      $n = ['busquedas' => 1, 'canal_confirmado' => (int) $confirmado, 'con_cita' => (int) (bool) $x['citas'], '_cubiertas' => (int) ($citas !== null && $cubre !== null && $mes >= $cubre)] + $cero;
      foreach ($x['citas'] as $c) {
        $e = ReporteCitas::estado($c['estado'] ?? null);
        $finCita = DemandaArriendo::ts($c['fecha_fin'] ?? null) ?? DemandaArriendo::ts($c['fecha_inicio'] ?? null);
        $n[$e === 'realizada' ? 'realizadas' : ($e === 'cancelada' ? 'canceladas' : ($finCita !== null && $ahora - $finCita > ReporteCitas::GRACIA_DIAS * 86400 ? 'sin_cerrar' : 'programadas'))]++;
      }
      $n['busquedas_con_realizada'] = (int) ($n['realizadas'] > 0);
      if ($x['cerro']) $n[$n['realizadas'] > 0 ? 'cerraron' : 'cerraron_sin_visita_registrada']++;
      $canales[$canal] = $canales[$canal] ?? $cero;
      $meses[$mes][$canal] = $meses[$mes][$canal] ?? $cero;
      foreach ($cero as $k => $_) { $total[$k] += $n[$k]; $canales[$canal][$k] += $n[$k]; $meses[$mes][$canal][$k] += $n[$k]; }
    }
    $sale = function (array $n) {
      $cubiertas = $n['_cubiertas'];
      unset($n['_cubiertas']);
      // Sin calendario para ese período no hay cero: no se sabe.
      if ($n['busquedas'] > 0 && $cubiertas === 0) foreach (['con_cita', 'realizadas', 'canceladas', 'sin_cerrar', 'programadas', 'busquedas_con_realizada', 'cerraron', 'cerraron_sin_visita_registrada'] as $k) $n[$k] = null;
      return $n + ['ausencias' => null, 'cobertura' => $n['busquedas'] === 0 ? 'sin_base' : ($cubiertas === $n['busquedas'] ? 'completa' : ($cubiertas > 0 ? 'parcial' : 'sin_informacion')),
        'busquedas_con_realizada_pct' => $n['busquedas_con_realizada'] !== null && $n['busquedas'] > 0 ? round(100 * $n['busquedas_con_realizada'] / $n['busquedas'], 2) : null,
        'cierre_con_visita_pct' => $n['busquedas_con_realizada'] ? round(100 * $n['cerraron'] / $n['busquedas_con_realizada'], 2) : null];
    };
    $lista = function (array $grupos) use ($sale) {
      $out = [];
      foreach ($grupos as $canal => $n) $out[] = ['canal' => (string) $canal, 'portal' => self::canalPortal((string) $canal)] + $sale($n);
      usort($out, fn($x, $y) => [$y['busquedas'], $x['canal']] <=> [$x['busquedas'], $y['canal']]);
      return $out;
    };
    ksort($meses);
    $porMes = [];
    foreach ($meses as $m => $g) $porMes[] = ['mes' => (string) $m, 'canales' => $lista($g)];
    return ['total' => $sale($total), 'canales' => $lista($canales), 'por_mes' => $porMes];
  }

  private static function canalNombre(?string $c): ?string
  {
    if ($c === null || trim($c) === '') return null;
    $k = str_replace(' ', '', DemandaArriendo::clave($c));
    return self::PORTALES[$k]['nombre'] ?? ($k === 'ciencuadras' ? 'Ciencuadras' : trim($c));
  }

  private static function canalPortal(string $canal): ?string
  {
    foreach (self::PORTALES as $s => $p) if ($p['nombre'] === $canal) return $s;
    return null;
  }

  /**
   * Búsquedas y resultados por canal. $origenes: [ticket_id => fila de portal_origins]; $costos: [portal => pesos o null].
   * Una búsqueda cuenta una vez, en el canal que llegó primero; su resultado es el mejor de sus tareas.
   */
  public static function resumenOrigen(array $filas, array $busquedas, array $origenes, array $costos): array
  {
    $nombre = function (?string $c) {
      if ($c === null || trim($c) === '') return null;
      $k = str_replace(' ', '', DemandaArriendo::clave($c));
      return self::PORTALES[$k]['nombre'] ?? ($k === 'ciencuadras' ? 'Ciencuadras' : trim($c));
    };
    $b = [];
    foreach ($filas as $t) {
      $id = (int) $t['_ID'];
      $k = $busquedas[$id]['origen'] ?? $id;
      $b[$k] = $b[$k] ?? ['tarea' => $t, 'id' => $id, 'estudio' => false, 'aprobada' => false, 'entrega' => false];
      // La primera tarea de la búsqueda dice por dónde llegó.
      if ($id === $k) { $b[$k]['tarea'] = $t; $b[$k]['id'] = $id; }
      $b[$k]['estudio'] = $b[$k]['estudio'] || (int) $t['estudios'] > 0;
      $b[$k]['aprobada'] = $b[$k]['aprobada'] || (int) $t['aprobado'] === 1;
      $b[$k]['entrega'] = $b[$k]['entrega'] || (int) $t['vinculado'] === 1;
    }
    $cero = ['por_tarea' => 0, 'entregas_por_tarea' => 0, 'primero' => 0, 'estudios' => 0, 'aprobadas' => 0, 'entregas' => 0, 'asiste' => 0, 'sin_confirmar' => 0, 'sin_contacto' => 0];
    $canales = [];
    $total = ['busquedas' => count($b), 'estudios' => 0, 'aprobadas' => 0, 'entregas' => 0, 'confirmadas' => 0, 'sin_confirmar' => 0, 'sin_contacto' => 0, 'sin_calcular' => 0, 'otro_canal_primero' => 0, 'con_contactos_cargados' => 0];
    foreach ($b as $x) {
      $o = $origenes[$x['id']] ?? null;
      $tarea = $nombre($o['ticket_channel'] ?? $x['tarea']['medio'] ?? null) ?? 'Sin medio';
      $canales[$tarea] = $canales[$tarea] ?? $cero;
      $canales[$tarea]['por_tarea']++;
      foreach (['estudio' => 'estudios', 'aprobada' => 'aprobadas', 'entrega' => 'entregas'] as $de => $a) if ($x[$de]) $total[$a]++;
      if ($x['entrega']) $canales[$tarea]['entregas_por_tarea']++;
      if ((int) ($o['leads'] ?? 0) > 0) $total['con_contactos_cargados']++;
      $primero = $nombre($o['first_channel'] ?? null) ?? $tarea;
      $canales[$primero] = $canales[$primero] ?? $cero;
      if (($o['status'] ?? null) === 'ambiguous') { $total['sin_confirmar']++; $canales[$tarea]['sin_confirmar']++; continue; }
      if ($o === null) $total['sin_calcular']++;
      elseif ($o['status'] === 'pending') { $total['sin_contacto']++; $canales[$primero]['sin_contacto']++; }
      else { $total['confirmadas']++; if ($primero !== $tarea) $total['otro_canal_primero']++; }
      $canales[$primero]['primero']++;
      foreach (['estudio' => 'estudios', 'aprobada' => 'aprobadas', 'entrega' => 'entregas'] as $de => $a) if ($x[$de]) $canales[$primero][$a]++;
      foreach (json_decode((string) ($o['assisting'] ?? ''), true) ?: [] as $c) {
        $c = $nombre($c);
        if ($c === null || $c === $primero) continue;
        $canales[$c] = $canales[$c] ?? $cero;
        $canales[$c]['asiste']++;
      }
    }
    $slug = [];
    foreach (self::PORTALES as $s => $p) $slug[$p['nombre']] = $s;
    $out = [];
    foreach ($canales as $canal => $c) {
      $s = $slug[$canal] ?? null;
      $costo = $s !== null ? $costos[$s] ?? null : null;
      $out[] = ['canal' => (string) $canal, 'portal' => $s] + $c + ['costo' => $costo,
        'costo_por_busqueda' => $costo !== null && $c['primero'] ? (int) round($costo / $c['primero']) : null,
        'costo_por_entrega' => $costo !== null && $c['entregas'] ? (int) round($costo / $c['entregas']) : null];
    }
    usort($out, fn($x, $y) => [$y['primero'], $y['por_tarea'], $x['canal']] <=> [$x['primero'], $x['por_tarea'], $y['canal']]);
    return ['total' => $total, 'canales' => $out];
  }

  /** Lo que costó cada portal entre dos fechas según sus contratos. null si no cubren todos los días o a alguno le falta el valor. */
  public static function costosPeriodo(?array $contratos, string $desde, string $hasta): array
  {
    $out = [];
    foreach (array_keys(self::PORTALES) as $slug) {
      $pesos = 0.0;
      $sinValor = false;
      $dias = [];
      foreach ($contratos ?? [] as $c) {
        if ($c['portal'] !== $slug || !$c['inicio']) continue;
        // El día en que vence ya es del contrato siguiente.
        $a = max($desde, $c['inicio']);
        $z = $c['fin'] ? min($hasta, date('Y-m-d', strtotime($c['fin'] . ' -1 day'))) : $hasta;
        if ($a > $z) continue;
        if ($c['costo_mensual'] === null) { $sinValor = true; continue; }
        for ($d = strtotime("{$a} 12:00"), $f = strtotime("{$z} 12:00"); $d <= $f; $d += 86400) {
          if (isset($dias[$d])) continue; // Dos contratos el mismo día: no se suma dos veces.
          $dias[$d] = true;
          $pesos += $c['costo_mensual'] * 12 / 365.25;
        }
      }
      $necesarios = (int) round((strtotime("{$hasta} 12:00") - strtotime("{$desde} 12:00")) / 86400) + 1;
      $out[$slug] = !$sinValor && count($dias) >= $necesarios ? (int) round($pesos) : null;
    }
    return $out;
  }

  /** Contratos registrados en el panel de portales (portal_contracts), con lo usado que ya calculó. null si aún no existe la tabla. */
  public static function contratos(?array $filas, string $hoy): ?array
  {
    if ($filas === null) return null;
    $fuentes = ['reading' => 'portal', 'seen' => 'visto', 'registered' => 'registrado'];
    $ciclos = ['month' => 'mes', 'contract' => 'contrato', 'simultaneous' => 'a_la_vez'];
    $n = fn($v) => $v !== null ? (int) $v : null;
    $out = [];
    foreach ($filas as $f) {
      $inicio = $f['starts_on'] ? substr((string) $f['starts_on'], 0, 10) : null;
      $fin = $f['ends_on'] ? substr((string) $f['ends_on'], 0, 10) : null;
      $dias = $fin ? (int) round((strtotime($fin) - strtotime($hoy)) / 86400) : null;
      $costo = $n($f['cost']);
      $mensual = $f['billing'] === 'month' ? $costo : null;
      if ($mensual === null && $costo !== null && $inicio && $fin) $mensual = (int) round($costo / max(1, (int) round((strtotime($fin) - strtotime($inicio)) / 86400 / 30.4375)));
      $productos = [];
      foreach (json_decode((string) ($f['usage'] ?? ''), true) ?: [] as $u) {
        $productos[] = ['clave' => $u['product'], 'producto' => $u['label'], 'ciclo' => $ciclos[$u['cycle']] ?? $u['cycle'], 'contratados' => $n($u['quantity']),
          'usados' => $n($u['used'] ?? null), 'libres' => $n($u['remaining'] ?? null), 'exceso' => $n($u['over'] ?? null), 'uso_pct' => $u['percent'] ?? null,
          'fuente' => $fuentes[$u['source'] ?? ''] ?? null, 'fecha' => ($t = strtotime((string) ($u['as_of'] ?? ''))) ? DemandaArriendo::iso($t) : null,
          'renueva' => $u['renews_on'] ?? null, 'sin_usar_proyectado' => $n($u['unused_projection'] ?? null)];
      }
      $out[] = ['portal' => $f['portal'], 'nombre' => self::PORTALES[$f['portal']]['nombre'] ?? $f['portal'], 'plan' => $f['name'], 'cuenta' => $f['account'] ?: null,
        'inicio' => $inicio, 'fin' => $fin, 'dias_restantes' => $dias,
        'estado' => $inicio && $inicio > $hoy ? 'por_empezar' : ($dias === null ? 'sin_fecha' : ($dias < 0 ? 'vencido' : ($dias <= 30 ? 'por_vencer' : 'vigente'))),
        'costo' => $costo, 'cobro' => $f['billing'] === 'month' ? 'mensual' : 'total', 'costo_mensual' => $mensual, 'comprobante' => $f['evidence'] ?: null, 'productos' => $productos];
    }
    return $out;
  }

  /**
   * Lo que pide una decisión sobre los portales, de lo más urgente a lo menos. $lecturas: self::lecturas().
   * @return list<array{nivel:string,tipo:string,portal:string,nombre:string,producto:?string,cantidad:?int,fecha:?string,texto:string}>
   */
  public static function alertas(?array $contratos, array $lecturas, string $hoy, int $ahora): array
  {
    $out = [];
    $n = fn(int $v) => number_format($v, 0, ',', '.');
    $faltan = fn(?string $f) => $f ? (int) round((strtotime($f) - strtotime($hoy)) / 86400) : null;
    $add = function (string $nivel, string $tipo, string $portal, string $texto, ?string $producto = null, ?int $cantidad = null, ?string $fecha = null) use (&$out) {
      $out[] = ['nivel' => $nivel, 'tipo' => $tipo, 'portal' => $portal, 'nombre' => self::PORTALES[$portal]['nombre'] ?? $portal, 'producto' => $producto, 'cantidad' => $cantidad, 'fecha' => $fecha, 'texto' => $texto];
    };
    $vigentes = [];
    foreach ($contratos ?? [] as $c) if (!in_array($c['estado'], ['vencido', 'por_empezar'], true)) $vigentes[$c['portal']] = true;
    $avisado = [];
    foreach ($contratos ?? [] as $c) {
      if ($c['estado'] === 'vencido') {
        // Uno viejo no avisa si ya hay otro que lo reemplaza; de varios vencidos, solo el último.
        if (!isset($vigentes[$c['portal']]) && !isset($avisado[$c['portal']])) $add('rojo', 'vencido', $c['portal'], 'El contrato ya venció y no hay otro registrado.', null, null, $c['fin']);
        $avisado[$c['portal']] = true;
        continue;
      }
      if ($c['estado'] === 'por_empezar') continue;
      if ($c['estado'] === 'por_vencer') $add('ambar', 'por_vencer', $c['portal'], "El contrato vence en {$c['dias_restantes']} " . ($c['dias_restantes'] === 1 ? 'día.' : 'días.'), null, null, $c['fin']);
      if ($c['costo'] === null) $add('gris', 'sin_valor', $c['portal'], 'Falta el valor del contrato: sin él no hay costo por entrega.');
      foreach ($c['productos'] as $p) {
        if (($p['exceso'] ?? 0) > 0) $add('rojo', 'exceso', $c['portal'], "Se usan {$n($p['exceso'])} más de los {$n($p['contratados'])} contratados.", $p['producto'], $p['exceso']);
        elseif ($p['ciclo'] === 'a_la_vez' && ($p['libres'] ?? 0) > 0) $add('ambar', 'libres', $c['portal'], "Hay {$n($p['libres'])} de {$n($p['contratados'])} sin usar.", $p['producto'], $p['libres']);
        elseif ($p['ciclo'] !== 'a_la_vez' && ($p['sin_usar_proyectado'] ?? 0) > 0) {
          $fin = $p['renueva'] ?? $c['fin'];
          $d = $faltan($fin);
          $add($d !== null && $d <= 7 ? 'rojo' : 'ambar', 'por_perder', $c['portal'], "A este ritmo se perderían {$n($p['sin_usar_proyectado'])}" . ($d === null ? '.' : ($d <= 0 ? ' hoy.' : " en {$d} " . ($d === 1 ? 'día.' : 'días.'))), $p['producto'], $p['sin_usar_proyectado'], $fin);
        }
      }
    }
    foreach ($lecturas as $slug => $l) {
      $v = $l['valida'] ?? null;
      if ($v === null) continue;
      if ($v['fecha'] !== null && $ahora - $v['fecha'] > self::HORAS_VIGENCIA * 3600) $add('ambar', 'lectura_atrasada', $slug, 'La última lectura válida del portal es de hace más de ' . self::HORAS_VIGENCIA . ' horas.', null, null, date('Y-m-d', $v['fecha']));
      if ($contratos !== null && ($v['anuncios'] ?? 0) > 0 && !isset($vigentes[$slug]) && !isset($avisado[$slug])) $add('ambar', 'sin_contrato', $slug, 'Tiene anuncios y no hay un contrato registrado.');
    }
    $orden = ['rojo' => 0, 'ambar' => 1, 'gris' => 2];
    usort($out, fn($a, $b) => [$orden[$a['nivel']], $a['fecha'] ?? '9999', $a['nombre'], $a['producto'] ?? ''] <=> [$orden[$b['nivel']], $b['fecha'] ?? '9999', $b['nombre'], $b['producto'] ?? '']);
    return $out;
  }

  /**
   * Lo usado día por día y la ocupación del periodo. $filas: portal_quota_days ordenadas por día; null si aún no existe la tabla.
   * Los productos con el mismo nombre en dos contratos seguidos son una sola serie.
   */
  public static function historialCupos(?array $filas, ?string $registraDesde, string $desde, string $hasta): ?array
  {
    if ($filas === null) return null;
    $fuentes = ['reading' => 'portal', 'seen' => 'visto', 'registered' => 'registrado'];
    $ciclos = ['month' => 'mes', 'contract' => 'contrato', 'simultaneous' => 'a_la_vez'];
    $i = fn($v) => $v !== null ? (int) $v : null;
    $dias = $series = [];
    foreach ($filas as $f) {
      $dia = substr((string) $f['day'], 0, 10);
      $con = (int) $f['quantity'];
      $uso = $i($f['used']);
      $dias[] = ['dia' => $dia, 'portal' => $f['portal'], 'id_contrato' => (int) $f['contract_id'], 'clave' => $f['product'], 'producto' => $f['label'], 'ciclo' => $ciclos[$f['cycle']] ?? $f['cycle'],
        'contratados' => $con, 'usados' => $uso, 'libres' => $uso === null ? null : max(0, $con - $uso), 'uso_pct' => $uso === null || $con === 0 ? null : round($uso * 100 / $con, 1),
        'rechazados' => $i($f['rejected']), 'pendientes' => $i($f['pending']), 'fuente' => $fuentes[$f['source'] ?? ''] ?? null, 'fecha' => ($t = self::utc($f['as_of'])) !== null ? DemandaArriendo::iso($t) : null];
      $k = $f['portal'] . '|' . $f['product'];
      $series[$k] = $series[$k] ?? ['portal' => $f['portal'], 'nombre' => self::PORTALES[$f['portal']]['nombre'] ?? $f['portal'], 'clave' => $f['product'], 'producto' => $f['label'], 'ciclo' => $ciclos[$f['cycle']] ?? $f['cycle'], '_d' => []];
      // Dos contratos el mismo día: sus cupos se suman.
      $d = $series[$k]['_d'][$dia] ?? ['con' => 0, 'uso' => null];
      $series[$k]['_d'][$dia] = ['con' => $d['con'] + $con, 'uso' => $uso === null ? $d['uso'] : ($d['uso'] ?? 0) + $uso];
    }
    $ini = $registraDesde !== null ? max($desde, substr($registraDesde, 0, 10)) : null;
    $posibles = $ini !== null && $ini <= $hasta ? (int) round((strtotime($hasta) - strtotime($ini)) / 86400) + 1 : 0;
    $ocupacion = [];
    foreach ($series as $s) {
      ksort($s['_d']);
      $con = $uso = $gastados = $exceso = $conDato = 0;
      $previo = null;
      foreach ($s['_d'] as $x) {
        if ($x['uso'] === null) continue;
        $conDato++;
        $con += $x['con'];
        $uso += min($x['uso'], $x['con']);
        if ($x['uso'] > $x['con']) $exceso++;
        // Al renovarse el cupo la cuenta vuelve a empezar: lo de ese día ya es del periodo nuevo.
        if ($previo !== null) $gastados += $x['uso'] >= $previo ? $x['uso'] - $previo : $x['uso'];
        $previo = $x['uso'];
      }
      $vez = $s['ciclo'] === 'a_la_vez';
      unset($s['_d']);
      $ocupacion[] = $s + ['dias_con_dato' => $conDato, 'dias_sin_dato' => max(0, $posibles - $conDato), 'dias_con_exceso' => $exceso,
        'cupos_dia_contratados' => $vez && $conDato ? $con : null, 'cupos_dia_usados' => $vez && $conDato ? $uso : null, 'ocupacion_pct' => $vez && $con > 0 ? round($uso * 100 / $con, 1) : null,
        'gastados' => !$vez && $conDato > 1 ? $gastados : null];
    }
    return ['desde' => $desde, 'hasta' => $hasta, 'registra_desde' => $registraDesde !== null ? substr($registraDesde, 0, 10) : null, 'ocupacion' => $ocupacion, 'dias' => $dias];
  }

  /** Lo contratado y lo usado de cada destacado, si hay un contrato vigente que lo traiga. */
  public static function conContrato(array $productos, ?array $contratos): array
  {
    $por = [];
    foreach ($contratos ?? [] as $c) {
      if (in_array($c['estado'], ['vencido', 'por_empezar'], true)) continue;
      foreach ($c['productos'] as $x) $por[$x['clave']] = $por[$x['clave']] ?? $x;
    }
    foreach ($productos as &$p) {
      $x = $por[$p['clave']] ?? null;
      if ($x) $p = ['contratados' => $x['contratados'], 'consumidos' => $x['usados'], 'saldo' => $p['saldo'] ?? $x['libres'], 'uso_pct' => $x['uso_pct'], 'estado' => 'contrato_registrado'] + $p;
    }
    return $productos;
  }

  /** Productos con lo que se sabe hoy; lo del contrato queda null. */
  public static function productos(array $limites, array $asignados, array $fichas, ?array $pendientes): array
  {
    $out = [];
    foreach (self::PRODUCTOS as $k => [$portal, $producto, $unidad]) {
      $lim = $limites[$k] ?? null;
      $asig = $asignados[$k] ?? null;
      $out[] = ['clave' => $k, 'portal' => $portal, 'producto' => $producto, 'unidad' => $unidad,
        'limite_interno' => $lim, 'asignados' => $asig,
        'sin_asignar' => $lim !== null && $asig !== null ? $lim - $asig : null,
        'marcados' => $fichas[$k] ?? null, 'solicitudes_pendientes' => $pendientes[$k] ?? null,
        'contratados' => null, 'consumidos' => null, 'saldo' => null, 'uso_pct' => null, 'estado' => 'pendiente_contrato'];
    }
    return $out;
  }

  /** Operaciones que hoy se pueden anunciar: público, con precio y, en arriendo, sin contrato entregado. [operacion => precio] */
  public static function elegibles(array $i): array
  {
    if (!$i['publico']) return [];
    $out = [];
    if ($i['modalidad'] !== 'venta' && $i['canon'] !== null && !$i['contrato_vigente']) $out['arriendo'] = $i['canon'];
    if ($i['modalidad'] !== 'arriendo' && $i['precio_venta'] !== null) $out['venta'] = $i['precio_venta'];
    return $out;
  }

  /** Lo último que respondió el portal: operaciones con precio, administración, fotos, destacado y si está activo. */
  public static function observado(string $slug, $respuesta): array
  {
    $vacio = ['operaciones' => [], 'administracion' => null, 'fotos' => null, 'destacado' => null, 'activo' => null];
    $j = is_array($respuesta) ? $respuesta : json_decode((string) $respuesta, true);
    if (!is_array($j)) return $vacio;
    $num = fn($v) => is_numeric($v) && (float) $v > 0 ? (int) round((float) $v) : null;
    $out = $vacio;
    if ($slug === 'fincaraiz') {
      $v = $j['listing_verification'] ?? null;
      if (!is_array($v) || !isset($v['offer'])) return $vacio;
      $out['operaciones'][$v['offer'] === 'sell' ? 'venta' : 'arriendo'] = $num($v['price'] ?? null);
      $out['administracion'] = $num($v['administration']['price'] ?? null);
      $out['fotos'] = is_array($v['photos'] ?? null) ? count($v['photos']) : null;
      $out['activo'] = isset($v['status']) ? (int) $v['status'] === 4 : null;
    } elseif ($slug === 'proppit') {
      $v = null;
      foreach ([$j['response']['data'] ?? null, $j['data'] ?? null, $j['response'] ?? null, $j] as $c) {
        if (is_array($c) && is_array($c['operations'] ?? null)) { $v = $c; break; }
      }
      if ($v === null) return $vacio;
      foreach ($v['operations'] as $o) {
        if (isset($o['type'])) $out['operaciones'][$o['type'] === 'sell' ? 'venta' : 'arriendo'] = $num($o['price']['value'] ?? null);
      }
      $out['administracion'] = $num($v['property']['communityFees']['value'] ?? $v['communityFees']['value'] ?? null);
      $out['fotos'] = is_array($v['multimedia']['pictures'] ?? null) ? count($v['multimedia']['pictures']) : null;
      $out['destacado'] = isset($v['isBoosted']) ? (bool) $v['isBoosted'] : null;
    } elseif ($slug === 'ciencuadras') {
      if (isset($j['portal_check']['active'])) $out['activo'] = (bool) $j['portal_check']['active'];
      $m = $j['property_check']['message'][0] ?? null;
      if (is_array($m) && isset($m['transactionTypeId'])) {
        $t = (int) $m['transactionTypeId'];
        if ($t === 1 || $t === 3) $out['operaciones']['venta'] = $num($m['sellingPrice'] ?? null);
        if ($t === 2 || $t === 3) $out['operaciones']['arriendo'] = $num($m['leasingFee'] ?? null);
        if ($out['activo'] === null && isset($m['active'])) $out['activo'] = DemandaArriendo::clave((string) $m['active']) === 'activo';
      }
    } elseif ($slug === 'mercadolibre') {
      foreach ([$j, $j['data'] ?? null, $j['item'] ?? null, $j['item']['data'] ?? null] as $c) {
        if (!is_array($c) || !isset($c['price'])) continue;
        $out['operaciones']['_'] = $num($c['price']); // la operación es la variante del registro
        $out['fotos'] = is_array($c['pictures'] ?? null) ? count($c['pictures']) : null;
        $out['activo'] = isset($c['status']) && is_string($c['status']) ? $c['status'] === 'active' : null;
        break;
      }
    }
    return $out;
  }

  /** Operaciones de un registro: [[operacion => precio|null], origen]. Origen: portal, variante o regla. */
  public static function operacionesRegistro(string $slug, array $r, ?array $i): array
  {
    $obs = $r['observado']['operaciones'];
    $variante = ['sale' => 'venta', 'rent' => 'arriendo'][$r['variante']] ?? null;
    if ($variante !== null) return [[$variante => $obs['_'] ?? $obs[$variante] ?? null], 'variante'];
    unset($obs['_']);
    if ($obs) return [$obs, 'portal'];
    if ($i === null) return [[], null];
    if ($i['modalidad'] !== 'mixta') return [[$i['modalidad'] => null], 'regla'];
    if ((self::PORTALES[$slug]['mixto'] ?? '') === 'una') return [[$i['canon'] !== null ? 'arriendo' : 'venta' => null], 'regla'];
    return [['arriendo' => null, 'venta' => null], 'regla'];
  }

  /**
   * Hallazgos de un inmueble en un portal: una fila por operación, con una sola clase. $i null: el registro no
   * corresponde a ningún inmueble. $regs: registros del portal para ese código.
   */
  public static function evaluar(string $slug, ?array $i, array $regs): array
  {
    $eleg = $i !== null ? self::elegibles($i) : [];
    $filas = [];
    $cubiertas = [];
    foreach ($regs as $r) {
      if (!in_array($r['estado'], ['synced', 'pending', 'syncing', 'error'], true)) continue; // pausado, cerrado o sin enviar
      [$ops, $origen] = self::operacionesRegistro($slug, $r, $i);
      if (!$ops) $ops = ['' => null];
      foreach ($ops as $op => $precio) {
        $op = $op === '' ? null : $op;
        $fila = ['portal' => $slug, 'inmueble' => $i, 'codigo' => $r['codigo'], 'registro' => $r, 'operacion' => $op, 'origen_operacion' => $origen,
          'precio_ficha' => $op !== null ? ($eleg[$op] ?? null) : null, 'precio_portal' => $precio, 'motivo' => null];
        $esElegible = $op !== null && isset($eleg[$op]);
        if ($i === null) {
          if ($r['estado'] === 'error' && !$r['external_id']) continue;
          $fila['clase'] = 'por_homologar';
        } elseif (in_array($r['estado'], ['pending', 'syncing'], true)) {
          $fila['clase'] = $esElegible ? 'en_proceso' : ($i['publico'] ? self::claseNoElegible($i, $op) : 'retiro_pendiente');
        } elseif ($r['estado'] === 'error') {
          if ($esElegible) { $fila['clase'] = 'rechazado'; $fila['motivo'] = self::causa($r['error']); }
          elseif ($r['external_id'] && !$i['publico']) { $fila['clase'] = 'retiro_pendiente'; $fila['motivo'] = self::causa($r['error']); }
          else continue;
        } elseif (!$esElegible) {
          if ($r['observado']['activo'] === false) continue; // el portal ya lo dio por inactivo
          $fila['clase'] = $i['publico'] ? self::claseNoElegible($i, $op) : 'retiro_pendiente';
          if (!$i['publico']) $fila['motivo'] = 'estado_' . str_replace(' ', '_', DemandaArriendo::clave((string) $i['estado']));
        } elseif ($r['observado']['activo'] === false) {
          $fila['clase'] = 'ausente';
          $fila['motivo'] = 'inactivo_en_portal';
        } else {
          $fila['clase'] = $precio !== null && $precio !== $eleg[$op] ? 'precio_distinto' : 'coincide';
        }
        if ($esElegible) $cubiertas[$op] = true;
        $filas[] = $fila;
      }
    }
    // Ausentes: en un portal de una sola operación por aviso basta con que una esté cubierta.
    $faltan = array_diff_key($eleg, $cubiertas);
    if (self::PORTALES[$slug]['mixto'] === 'una') $faltan = $cubiertas ? [] : array_slice($faltan, 0, 1, true);
    foreach ($faltan as $op => $precio) {
      $pausado = array_filter($regs, fn($r) => in_array($r['estado'], ['paused', 'closed'], true));
      $filas[] = ['portal' => $slug, 'inmueble' => $i, 'codigo' => $i['codigo'], 'registro' => $regs ? reset($regs) : null, 'operacion' => $op,
        'origen_operacion' => null, 'precio_ficha' => $precio, 'precio_portal' => null, 'clase' => 'ausente',
        'motivo' => $pausado ? 'pausado_en_el_panel' : ($regs ? 'sin_aviso_de_la_operacion' : 'nunca_enviado')];
    }
    return $filas;
  }

  private static function claseNoElegible(array $i, ?string $op): string
  {
    return $op === 'arriendo' && $i['contrato_vigente'] ? 'contrato_vigente' : 'operacion_no_elegible';
  }

  /** Todas las filas de un portal: inmuebles públicos y registros de cualquiera. */
  public static function conciliarPortal(string $slug, array $inmuebles, array $registros): array
  {
    $por = [];
    foreach ($registros as $r) $por[$r['codigo']][] = $r;
    $filas = [];
    foreach ($inmuebles as $codigo => $i) {
      if (!$i['publico'] && !isset($por[$codigo])) continue;
      array_push($filas, ...self::evaluar($slug, $i, $por[$codigo] ?? []));
      unset($por[$codigo]);
    }
    foreach ($por as $regs) array_push($filas, ...self::evaluar($slug, null, $regs));
    return $filas;
  }

  public static function resumenPortal(string $slug, array $regs, array $filas): array
  {
    $base = ['portal' => $slug, 'nombre' => self::PORTALES[$slug]['nombre'], 'publicacion_mixta' => self::PORTALES[$slug]['mixto']];
    if (!$regs) {
      return $base + ['estado' => 'sin_registros', 'registros' => null, 'clases' => null, 'por_operacion' => null, 'causas_rechazo' => null, 'precio_verificado' => null,
        'cambios_sin_enviar' => null, 'ultima_confirmacion' => null];
    }
    $clases = array_fill_keys(self::CLASES, 0);
    $ops = ['arriendo' => $clases, 'venta' => $clases];
    $causas = [];
    $conPrecio = $publicados = $sinEnviar = 0;
    foreach ($filas as $x) {
      $clases[$x['clase']]++;
      if ($x['operacion'] !== null) $ops[$x['operacion']][$x['clase']]++;
      if ($x['clase'] === 'rechazado') $causas[$x['motivo']] = ($causas[$x['motivo']] ?? 0) + 1;
      if (in_array($x['clase'], ['coincide', 'precio_distinto'], true)) {
        $publicados++;
        if ($x['precio_portal'] !== null) $conPrecio++;
        if (self::cambioSinEnviar($x['inmueble'], $x['registro'])) $sinEnviar++;
      }
    }
    arsort($causas);
    $estados = array_count_values(array_column($regs, 'estado'));
    $conf = array_filter(array_column($regs, 'confirmado'));
    return $base + ['estado' => 'segun_registro', 'registros' => ['total' => count($regs), 'por_estado' => $estados], 'clases' => $clases, 'por_operacion' => $ops,
      'causas_rechazo' => $causas ?: new stdClass(), 'precio_verificado' => ['publicados' => $publicados, 'con_precio_del_portal' => $conPrecio],
      'cambios_sin_enviar' => $sinEnviar, 'ultima_confirmacion' => $conf ? DemandaArriendo::iso(max($conf)) : null];
  }

  /** La ficha cambió después de la última confirmación del portal. null si falta una de las dos fechas. */
  public static function cambioSinEnviar(?array $i, ?array $r): ?bool
  {
    if (($i['modificado'] ?? null) === null || ($r['confirmado'] ?? null) === null) return null;
    return $i['modificado'] > $r['confirmado'];
  }

  /** Categoría de un error del portal. El texto crudo no sale: puede traer la petición completa. */
  public static function causa(?string $error): string
  {
    $e = DemandaArriendo::clave((string) $error);
    $reglas = [
      'sin_cupo' => '/no[ _]quota/', 'venta_y_arriendo_no_admitidos' => '/sellandrentnotsupported/', 'ya_existe' => '/already exists|duplicate entry/',
      'area' => '/requiere (totalarea|floorarea)|\barea\b[^"]{0,60}(mayor|debe)/', 'ubicacion' => '/(faltan?|requiere|debe)[^"]{0,40}(coordenadas|latitud|longitud)|no se encontro (la ciudad|el departamento)/',
      'fotos' => '/\bfotos?\b|"images":\[\{/', 'precio' => '/precio[^"]{0,30}(debe|mayor)|existir precio/', 'dato_invalido' => '/el campo \w+ debe/', 'tarea_sin_resultado' => '/task_expired|task id not found/',
      'identidad_desconocida' => '/remote_identity_unknown|referencias ambiguas/', 'fallo_del_portal' => '/server error|timeout|timed out|\b50[0-4]\b|\b429\b/',
    ];
    if ($e === '') return 'sin_detalle';
    foreach ($reglas as $causa => $re) if (preg_match($re, $e)) return $causa;
    return 'otra';
  }

  /**
   * Compara el inventario elegible con los anuncios que el portal mostró en su última lectura válida. Mismas reglas de
   * operación y precio que la conciliación contra el registro; aquí retirado_visible y no_visible sí son observados.
   * Con cobertura parcial no se afirma que algo falte.
   */
  public static function conciliarLectura(string $slug, array $inmuebles, array $activos, ?string $cobertura): array
  {
    $regs = [];
    foreach ($activos as $v) {
      $regs[] = ['codigo' => $v['codigo'] ?? '', 'variante' => in_array($v['operacion'], ['sale', 'rent'], true) ? $v['operacion'] : 'default', 'estado' => 'synced',
        'external_id' => $v['referencia'], 'url' => $v['url'], 'error' => null, 'confirmado' => $v['ultima_vista'], 'intento' => null, 'intentos' => 0,
        'copias' => $v['copias'],
        'observado' => ['operaciones' => array_filter(['venta' => $v['precio_venta'], 'arriendo' => $v['canon']], fn($p) => $p !== null),
          'administracion' => $v['administracion'], 'fotos' => $v['fotos'], 'destacado' => $v['destacado'], 'activo' => true]];
    }
    $cambio = ['retiro_pendiente' => 'retirado_visible', 'ausente' => 'no_visible'];
    $visto = [];
    $out = [];
    foreach (self::conciliarPortal($slug, $inmuebles, $regs) as $x) {
      if ($x['clase'] === 'ausente') {
        if ($cobertura === 'partial') continue;
        $x['motivo'] = 'no_aparece_en_la_lectura';
        $x['registro'] = null;
      }
      $x['clase'] = $cambio[$x['clase']] ?? $x['clase'];
      if (in_array($x['clase'], ['coincide', 'precio_distinto'], true)) {
        $k = $x['codigo'] . '|' . $x['operacion'];
        if (isset($visto[$k])) $x['clase'] = 'duplicado';
        $visto[$k] = true;
      }
      $out[] = $x;
    }
    return $out;
  }

  /** Copias de más: anuncios activos por encima del primero de cada inmueble (y operación, si el portal la separa). */
  public static function duplicados(array $activos): array
  {
    $grupos = [];
    foreach ($activos as $v) {
      if ($v['codigo'] === null) continue;
      $k = $v['codigo'] . '|' . ($v['operacion'] ?? '');
      $grupos[$k] = ($grupos[$k] ?? 0) + $v['copias'];
    }
    $rep = array_filter($grupos, fn($n) => $n > 1);
    return ['inmuebles' => count($rep), 'copias_adicionales' => array_sum($rep) - count($rep)];
  }

  /** Resumen de un portal según su última lectura válida. Sin lecturas, o la parte que no se pudo ver, null. */
  public static function resumenLectura(string $slug, ?array $l, array $activos, ?array $filas, int $ahora): array
  {
    $iso = fn(?int $t) => $t !== null ? DemandaArriendo::iso($t) : null;
    $v = $l['valida'] ?? null;
    $u = $l['ultima'] ?? null;
    $out = ['portal' => $slug, 'nombre' => self::PORTALES[$slug]['nombre'],
      'estado' => $l === null ? 'sin_lecturas' : ($v === null ? 'sin_lectura_valida' : ($ahora - $v['fecha'] > self::HORAS_VIGENCIA * 3600 ? 'desactualizada' : 'vigente')),
      'lectura_valida' => $v ? ['fecha' => $iso($v['fecha']), 'cobertura' => ['complete' => 'completa', 'partial' => 'parcial', 'references' => 'referencias_conocidas'][$v['cobertura']] ?? null,
        'anuncios' => $v['anuncios'], 'referencias' => $v['referencias'], 'sin_comprobar' => $v['fallidos']] : null,
      'ultimo_intento' => $u ? ['fecha' => $iso($u['fecha']), 'resultado' => ['ok' => 'correcta', 'partial' => 'parcial', 'error' => 'fallida'][$u['estado']] ?? $u['estado'], 'error' => $u['error']] : null,
      'clases' => null, 'duplicados' => null, 'precio_verificado' => null, 'cupo' => self::cupoProveedor($slug, $v['cupo'] ?? null, $iso($v['fecha'] ?? null))];
    if ($filas === null) return $out;
    $clases = array_fill_keys(self::CLASES_LECTURA, 0);
    $precio = $visibles = 0;
    foreach ($filas as $x) {
      $clases[$x['clase']]++;
      if (in_array($x['clase'], ['coincide', 'precio_distinto'], true)) { $visibles++; if ($x['precio_portal'] !== null) $precio++; }
    }
    if ($v['cobertura'] === 'partial') $clases['no_visible'] = null;
    $out['clases'] = $clases;
    $out['duplicados'] = self::duplicados($activos);
    $out['precio_verificado'] = ['visibles' => $visibles, 'con_precio_del_portal' => $precio];
    return $out;
  }

  /** Cupo que informa el proveedor. uso_pct solo si hay contratados; por encima de 100 se marca para revisar. */
  public static function cupoProveedor(string $slug, ?array $c, ?string $fecha): ?array
  {
    if (!$c) return null;
    $uso = function ($cont, $usado) { return $cont > 0 && $usado !== null ? round($usado / $cont * 100, 1) : null; };
    if (isset($c['packages'])) {
      $paq = [];
      foreach ($c['packages'] as $p) {
        foreach ($p['details'] ?: [['type' => null, 'contracted' => null, 'used' => null, 'remaining' => null]] as $d) {
          $pct = $uso($d['contracted'], $d['used']);
          $paq[] = ['paquete' => $p['name'], 'producto' => $d['type'], 'unidad' => 'cupo_simultaneo', 'inicio' => $p['starts_at'], 'fin' => $p['expires_at'],
            'contratados' => $d['contracted'], 'consumidos' => $d['used'], 'saldo' => $d['remaining'], 'uso_pct' => $pct, 'revisar_exceso' => $pct !== null && $pct > 100];
        }
      }
      return ['fecha' => $fecha, 'fuente' => 'api_del_proveedor', 'paquetes' => $paq];
    }
    $pct = $uso($c['contracted'] ?? null, $c['used'] ?? null);
    $paq = [];
    foreach ($c['products'] ?? [] as $p) {
      $paq[] = ['paquete' => $p['name'], 'producto' => $p['identifier'], 'unidad' => $p['type'] === 'TURBO' ? 'ascenso_por_uso' : 'cupo_simultaneo', 'inicio' => null, 'fin' => null,
        'contratados' => null, 'consumidos' => null, 'saldo' => $p['remaining'], 'uso_pct' => null, 'revisar_exceso' => false];
    }
    return ['fecha' => $fecha, 'fuente' => 'api_del_proveedor', 'paquetes' => [['paquete' => 'Avisos ' . self::PORTALES[$slug]['nombre'], 'producto' => null, 'unidad' => 'cupo_simultaneo',
      'inicio' => null, 'fin' => null, 'contratados' => $c['contracted'] ?? null, 'consumidos' => $c['used'] ?? null, 'saldo' => $c['remaining'] ?? null,
      'uso_pct' => $pct, 'revisar_exceso' => $pct !== null && $pct > 100], ...$paq]];
  }

  /** Cupo informado por cada proveedor en su última lectura válida; null si no lo informa. */
  public static function cuposProveedores(array $lecturas): array
  {
    $out = [];
    foreach (array_keys(self::PORTALES) as $slug) {
      $v = $lecturas[$slug]['valida'] ?? null;
      $out[] = ['portal' => $slug, 'cupo' => self::cupoProveedor($slug, $v['cupo'] ?? null, $v !== null ? DemandaArriendo::iso($v['fecha']) : null)];
    }
    return $out;
  }

  public static function metaLectura(): array
  {
    return [
      'fuente' => 'Tarea diaria del panel de portales (portals:read-catalog, 2:30 a. m.): consulta cada portal y guarda sus anuncios y sus cambios. No publica ni retira.',
      'cobertura' => [
        'completa' => 'El portal entregó todo su inventario: lo que no aparece ya no está.',
        'parcial' => 'El listado no cuadra con el cupo que el portal dice usar (pasa en Finca Raíz): no se afirma que algo falte y no_visible sale null.',
        'referencias_conocidas' => 'Se consultó el estado de cada anuncio uno por uno. Ciencuadras: todos los de su inventario, que también trae inactivos y eliminados (esos no cuentan). Proppit: solo las referencias que el panel conoce.',
      ],
      'clases' => [
        'coincide' => 'Visible en el portal. Si precio_portal es null, el portal no informó el precio.', 'precio_distinto' => 'Visible con un precio distinto al de la ficha.',
        'duplicado' => 'Otro anuncio visible del mismo inmueble y operación. Las copias con la misma referencia solo se cuentan en duplicados.copias_adicionales.',
        'no_visible' => 'Elegible y no aparece. Es un faltante solo si Mercadeo lo destinó a ese portal.', 'retirado_visible' => 'El inmueble ya no es Público y el anuncio sigue visible.',
        'contrato_vigente' => 'Visible en arriendo con un contrato entregado vigente.', 'operacion_no_elegible' => 'Visible en una operación que la ficha no tiene o sin precio.',
        'por_homologar' => 'Visible, sin un inmueble SKC que le corresponda.',
      ],
      'estado' => 'vigente: última lectura válida de menos de ' . self::HORAS_VIGENCIA . ' horas. Si una lectura falla se conserva la anterior y ultimo_intento dice por qué.',
      'uso' => 'Solo para revisión: no ejecuta altas, bajas ni compras.',
    ];
  }

  private static function anuncio(string $slug, array $r, ?array $i, bool $conCodigo, ?array $v = null): array
  {
    [$ops, $origen] = self::operacionesRegistro($slug, $r, $i);
    $iso = fn(?int $t) => $t !== null ? DemandaArriendo::iso($t) : null;
    $o = $r['observado'];
    $eleg = $i !== null ? self::elegibles($i) : [];
    $salida = ['portal' => $slug, 'ref' => OfertaCobertura::ref($r['codigo']), 'homologado' => $i !== null, 'variante' => $r['variante'],
      'operaciones' => array_map(fn($op, $p) => ['operacion' => $op, 'precio_portal' => $p, 'precio_ficha' => $eleg[$op] ?? null], array_keys($ops), $ops),
      'origen_operacion' => $origen,
      'estado_deseado' => $i === null ? null : ($eleg ? 'publicado' : 'retirado'),
      'estado_registrado' => $r['estado'],
      'estado_observado' => $o['activo'] === null ? null : ($o['activo'] ? 'activo' : 'inactivo'),
      'causa_rechazo' => $r['estado'] === 'error' ? self::causa($r['error']) : null,
      'intentos' => $r['intentos'], 'fecha_envio' => $iso($r['intento']), 'fecha_confirmacion' => $iso($r['confirmado']),
      'cambio_sin_enviar' => self::cambioSinEnviar($i, $r),
      'administracion_portal' => $o['administracion'], 'administracion_ficha' => $i['administracion'] ?? null,
      'fotos_portal' => $o['fotos'], 'destacado_portal' => $o['destacado'],
      'visible_en_lectura' => $v !== null ? $v['activo'] : null, 'primera_vista' => $iso($v['primera_vista'] ?? null), 'ultima_vista' => $iso($v['ultima_vista'] ?? null),
      'fecha_retiro' => $iso($v['retirado'] ?? null), 'copias' => $v['copias'] ?? null];
    if ($conCodigo) $salida += ['codigo' => $r['codigo'], 'id_externo' => $r['external_id'], 'url' => $r['url'],
      'error' => $r['estado'] === 'error' && (string) $r['error'] !== '' ? mb_substr((string) $r['error'], 0, 500) : null];
    return $salida;
  }

  private static function salidaConciliacion(array $x, bool $conCodigo): array
  {
    $r = $x['registro'];
    $i = $x['inmueble'];
    $salida = ['portal' => $x['portal'], 'ref' => $x['codigo'] !== '' ? OfertaCobertura::ref((string) $x['codigo']) : null, 'operacion' => $x['operacion'], 'clase' => $x['clase'], 'motivo' => $x['motivo'],
      'precio_ficha' => $x['precio_ficha'], 'precio_portal' => $x['precio_portal'], 'origen_operacion' => $x['origen_operacion'],
      'barrio' => $i['barrio'] ?? null, 'tipo' => $i['tipo'] ?? null, 'modalidad' => $i['modalidad'] ?? null, 'estado_ficha' => $i['estado'] ?? null,
      'estado_registrado' => $r['estado'] ?? null, 'fecha_confirmacion' => ($r['confirmado'] ?? null) !== null ? DemandaArriendo::iso($r['confirmado']) : null,
      'cambio_sin_enviar' => self::cambioSinEnviar($i, $r)];
    if ($conCodigo) $salida += ['codigo' => $x['codigo'], 'id_externo' => $r['external_id'] ?? null, 'url' => $r['url'] ?? null];
    return $salida;
  }

  public static function meta(): array
  {
    return [
      'alcance' => 'Compara la ficha SKC con el registro del panel de portales, no con el catálogo del portal: no prueba visibilidad pública ni detecta copias repetidas. Para eso use reportes/portales/lectura.',
      'elegible' => 'Inmueble Público, con precio de la operación y, en arriendo, sin contrato entregado vigente. Un mixto arrendado solo es elegible en venta. Que falte en un portal es un faltante solo si Mercadeo lo destinó a él.',
      'publicacion_mixta' => 'una: un aviso con una sola operación (arriendo si tiene canon); juntas: un aviso con las dos; separadas: un aviso por operación (dos cupos).',
      'clases' => [
        'coincide' => 'Publicado según el registro. Si precio_portal es null, el precio no está verificado.',
        'precio_distinto' => 'El precio de la última respuesta del portal no es el de la ficha (canon sin administración).',
        'ausente' => 'Elegible y sin aviso publicado (motivo: nunca_enviado, pausado_en_el_panel, sin_aviso_de_la_operacion o inactivo_en_portal).',
        'en_proceso' => 'Enviado, sin respuesta final.', 'rechazado' => 'El último envío falló (motivo = causa).',
        'contrato_vigente' => 'Anunciado en arriendo con un contrato entregado vigente.',
        'retiro_pendiente' => 'El inmueble ya no es Público y el registro no confirma su retiro: revisar si sigue visible.',
        'operacion_no_elegible' => 'Público, pero anunciado en una operación que la ficha no tiene o sin precio.',
        'por_homologar' => 'El registro no corresponde a ningún inmueble del inventario.',
      ],
      'pendiente' => [
        'contratos, facturas y vigencia de los paquetes (Ciencuadras, Proppit y destacados)', 'impresiones, visitas, contactos e inversión por anuncio y día',
      ],
      'uso' => 'Solo para revisión: no ejecuta altas, bajas ni compras.',
    ];
  }

  // ======================================================================
  //  Base de datos
  // ======================================================================

  /** Exige token o sesión de administrador. Devuelve si se pueden mostrar el código comercial y los enlaces. */
  private static function acceso(): bool
  {
    $a = DemandaArriendo::alcance();
    if ($a['rol'] !== 'gerencia') {
      json(['success' => false, 'error' => true, 'message' => 'La auditoría de portales es para gerencia y mercadeo (token con rol gerencia o sesión de administrador).'], 403);
    }
    return (string) param('incluir_codigo', '0') === '1';
  }

  private static function filtros(): array
  {
    $portal = DemandaArriendo::clave((string) param('portal', ''));
    if ($portal !== '' && !isset(self::PORTALES[$portal])) {
      json(['success' => false, 'error' => true, 'message' => 'portal: ' . implode(', ', array_keys(self::PORTALES)) . '.'], 400);
    }
    $limit = (int) param('limit', self::LIMITE);
    return ['portal' => $portal ?: null, 'ambiente' => trim((string) param('ambiente', 'production')) ?: 'production',
      'limit' => max(1, min(self::LIMITE, $limit ?: self::LIMITE)), 'cursor' => max(0, (int) param('cursor', 0))];
  }

  private static function pagina(array $filas, array $f): array
  {
    $pag = array_slice($filas, $f['cursor'], $f['limit']);
    $fin = $f['cursor'] + count($pag);
    return ['filas' => $pag, 'paginacion' => ['total' => count($filas), 'limit' => $f['limit'], 'cursor' => $f['cursor'],
      'siguiente_cursor' => $fin < count($filas) ? $fin : null]];
  }

  /** Última lectura válida y último intento por portal. Sin las tablas, vacío. */
  private static function lecturas(mysqli $db, string $ambiente): array
  {
    if (!self::existe($db, 'portal_catalog_readings')) return [];
    $amb = $db->real_escape_string($ambiente);
    $out = [];
    foreach (["1=1" => 'ultima', "status IN ('ok', 'partial')" => 'valida'] as $cond => $k) {
      foreach (self::q($db, "SELECT r.* FROM portal_catalog_readings r JOIN (SELECT MAX(id) AS id FROM portal_catalog_readings
        WHERE environment = '{$amb}' AND {$cond} GROUP BY portal) m ON m.id = r.id") as $r) {
        $out[$r['portal']] = $out[$r['portal']] ?? ['ultima' => null, 'valida' => null];
        $n = fn(string $c) => $r[$c] !== null ? (int) $r[$c] : null;
        $out[$r['portal']][$k] = ['fecha' => self::utc($r['finished_at']), 'estado' => $r['status'], 'cobertura' => $r['coverage'], 'anuncios' => $n('listings'),
          'referencias' => $n('unique_references'), 'fallidos' => $n('failed_checks'), 'cupo' => json_decode((string) $r['quota'], true) ?: null, 'error' => $r['error']];
      }
    }
    return $out;
  }

  /** Anuncios vistos en los portales: [portal => [fila]]. */
  private static function vistos(mysqli $db, string $ambiente): array
  {
    if (!self::existe($db, 'portal_catalog_listings')) return [];
    $n = fn($v) => $v !== null ? (int) $v : null;
    $out = [];
    foreach (self::q($db, "SELECT * FROM portal_catalog_listings WHERE environment = '" . $db->real_escape_string($ambiente) . "' ORDER BY id") as $r) {
      $out[$r['portal']][] = ['referencia' => (string) $r['reference'], 'codigo' => $r['code'] !== null ? (string) $r['code'] : null, 'operacion' => $r['operation'],
        'activo' => (int) $r['active'] === 1, 'copias' => (int) $r['copies'], 'precio_venta' => $n($r['sale_price']), 'canon' => $n($r['rent_price']),
        'administracion' => $n($r['admin_price']), 'fotos' => $n($r['photos']), 'destacado' => $r['boosted'] !== null ? (int) $r['boosted'] === 1 : null, 'url' => $r['url'],
        'primera_vista' => self::utc($r['first_seen_at']), 'ultima_vista' => self::utc($r['last_seen_at']), 'retirado' => self::utc($r['removed_at'])];
    }
    return $out;
  }

  /** Cambios de los últimos días, del más reciente al más antiguo (2.000 como máximo). */
  private static function cambios(mysqli $db, array $slugs, string $ambiente, int $dias, bool $conCodigo): ?array
  {
    if (!self::existe($db, 'portal_catalog_changes')) return null;
    $campos = ['active' => 'visible', 'code' => 'codigo', 'operation' => 'operacion', 'copies' => 'copias', 'sale_price' => 'precio_venta', 'rent_price' => 'canon',
      'admin_price' => 'administracion', 'photos' => 'fotos', 'boosted' => 'destacado'];
    $out = [];
    foreach (self::q($db, "SELECT c.field, c.old_value, c.new_value, c.changed_at, l.portal, l.code, l.reference FROM portal_catalog_changes c
      JOIN portal_catalog_listings l ON l.id = c.listing_id
      WHERE l.environment = '" . $db->real_escape_string($ambiente) . "' AND l.portal IN ('" . implode("','", $slugs) . "')
        AND c.changed_at >= '" . gmdate('Y-m-d H:i:s', time() - $dias * 86400) . "' ORDER BY c.id DESC LIMIT 2000") as $r) {
      if ($r['field'] === 'code' && !$conCodigo) continue;
      $x = ['portal' => $r['portal'], 'ref' => $r['code'] !== null ? OfertaCobertura::ref((string) $r['code']) : null, 'fecha' => DemandaArriendo::iso((int) self::utc($r['changed_at'])),
        'campo' => $campos[$r['field']] ?? $r['field'], 'antes' => $r['old_value'], 'despues' => $r['new_value']];
      $out[] = $conCodigo ? $x + ['codigo' => $r['code'], 'id_externo' => $r['reference']] : $x;
    }
    return $out;
  }

  /** Registros del panel de portales por portal. */
  private static function base(mysqli $db, array $f): array
  {
    foreach (['property_sync_statuses', 'properties', 'integrations'] as $t) {
      if (!self::existe($db, $t)) {
        json(['success' => false, 'error' => true, 'message' => "No está la tabla {$t} del panel de portales en esta base."], 503);
      }
    }
    $slugs = $f['portal'] ? [$f['portal']] : array_keys(self::PORTALES);
    $out = [];
    foreach (self::q($db, "SELECT i.slug, TRIM(p.code) AS codigo, s.portal_variant, s.sync_status, s.external_id, s.external_url, s.last_response, s.last_error,
        s.last_synced_at, s.last_attempt_at, s.attempts
      FROM property_sync_statuses s JOIN integrations i ON i.id = s.integration_id JOIN properties p ON p.id = s.property_id
      WHERE i.slug IN ('" . implode("','", $slugs) . "') AND s.environment = '" . $db->real_escape_string($f['ambiente']) . "' ORDER BY s.id") as $r) {
      $out[$r['slug']][] = ['codigo' => (string) $r['codigo'], 'variante' => (string) $r['portal_variant'], 'estado' => (string) $r['sync_status'],
        'external_id' => $r['external_id'] ?: null, 'url' => $r['external_url'] ?: null, 'error' => $r['last_error'],
        'observado' => self::observado($r['slug'], $r['last_response']), 'confirmado' => self::utc($r['last_synced_at']),
        'intento' => self::utc($r['last_attempt_at']), 'intentos' => (int) $r['attempts']];
    }
    return ['portales' => $slugs, 'registros' => $out];
  }

  /** Inmuebles por código (si un código está repetido, gana la ficha pública). */
  private static function inmuebles(mysqli $db): array
  {
    $p = DB_PREFIX;
    $contratos = [];
    if (self::existe($db, "{$p}jet_cct_contratos_arrendamiento")) {
      foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha_entrega, fecha_recibo, estado FROM {$p}jet_cct_contratos_arrendamiento
        WHERE TRIM(COALESCE(id_inmueble, '')) <> ''") as $r) {
        $contratos[$r['codigo']][] = ['entrega' => DemandaArriendo::ts($r['fecha_entrega']), 'recibo' => DemandaArriendo::ts($r['fecha_recibo']), 'estado' => (string) $r['estado']];
      }
    }
    $ahora = time();
    $out = [];
    $repetidos = [];
    foreach (self::q($db, "SELECT TRIM(CAST(codigo AS CHAR)) AS codigo, estado, tipo_inmueble, tipo_negocio, barrio, precio_arriendo, precio_venta, precio_admin,
        fecha_actualizacion, cct_modified FROM {$p}jet_cct_inmuebles WHERE TRIM(COALESCE(codigo, '')) <> '' ORDER BY _ID") as $r) {
      $c = (string) $r['codigo'];
      $publico = OfertaCobertura::esPublico((string) $r['estado']);
      if (isset($out[$c])) {
        $repetidos[$c] = true;
        if ($out[$c]['publico'] || !$publico) continue;
      }
      $mod = array_filter([DemandaArriendo::ts($r['fecha_actualizacion']), DemandaArriendo::ts($r['cct_modified'])]);
      $out[$c] = ['codigo' => $c, 'estado' => trim((string) $r['estado']) ?: null, 'publico' => $publico, 'modalidad' => OfertaCobertura::modalidad($r['tipo_negocio']),
        'tipo' => trim((string) $r['tipo_inmueble']) ?: null, 'barrio' => trim((string) $r['barrio']) ?: null,
        'canon' => OfertaCobertura::numero($r['precio_arriendo']), 'precio_venta' => OfertaCobertura::numero($r['precio_venta']),
        'administracion' => OfertaCobertura::numero($r['precio_admin']), 'modificado' => $mod ? max($mod) : null,
        'contrato_vigente' => OfertaCobertura::contratoAlCorte($contratos[$c] ?? [], $ahora) !== null];
    }
    $sinModalidad = 0;
    $res = ['publicos' => 0, 'operaciones_elegibles' => ['arriendo' => 0, 'venta' => 0], 'mixtos' => 0, 'publicos_sin_operacion_elegible' => 0];
    foreach ($out as $c => $i) {
      if ($i['modalidad'] === null) {
        if ($i['publico']) $sinModalidad++;
        $out[$c]['modalidad'] = 'venta'; // sin tipo de negocio válido: queda sin precio elegible
        $out[$c]['precio_venta'] = null;
        $i = $out[$c];
      }
      if (!$i['publico']) continue;
      $res['publicos']++;
      if ($i['modalidad'] === 'mixta') $res['mixtos']++;
      $e = self::elegibles($i);
      foreach ($e as $op => $x) $res['operaciones_elegibles'][$op]++;
      if (!$e) $res['publicos_sin_operacion_elegible']++;
    }
    return ['inmuebles' => $out, 'resumen' => $res + ['publicos_sin_tipo_de_negocio' => $sinModalidad, 'codigos_repetidos_en_la_ficha' => count($repetidos)]];
  }

  /** Fecha del panel de portales (Laravel guarda en UTC). */
  private static function utc($v): ?int
  {
    if ($v === null || $v === '' || strpos((string) $v, '0000') === 0) return null;
    try { return (new DateTimeImmutable((string) $v, new DateTimeZone('UTC')))->getTimestamp(); } catch (Exception $e) { return null; }
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando los portales', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $out = [];
    $r = $db->query("SHOW COLUMNS FROM `{$tabla}`");
    if ($r) while ($c = $r->fetch_assoc()) $out[$c['Field']] = true;
    return $out;
  }
}
