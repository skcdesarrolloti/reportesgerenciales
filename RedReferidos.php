<?php
// RedReferidos.php - Cuántas personas distintas conoce la empresa, en qué papel, en qué barrio y a cuántas se les puede escribir
// (SKC Red 01 y 02, fase 30). Solo gerencia, solo lectura y solo totales.
//
//   GET reportes/mercadeo/red-referidos/resumen
//
// Quién es la misma persona:
//   - Dos fichas (propietario, arrendatario, codeudor, aliado) son una sola si tienen el mismo documento. Una empresa se reconoce
//     por su NIT y su representante no suma otra.
//   - Un contacto es un celular en Llamadas y tareas (o un correo, si no hay celular). Se sabe quién es solo si un registro lo une
//     por ID a una ficha (la tarea del contrato, la tarea con que se captó el inmueble) y además coincide su celular o su correo.
//   - Con el mismo celular o el mismo nombre, nada más, no se une a nadie: va en por_verificar, y posibles_repetidos dice cuántos
//     sobrarían si fueran los mismos.
//
// Vínculos (vigente, anterior o sin confirmar):
//   - Contrato de arrendamiento: manda la entrega y el recibo. Desistido no cuenta; por entregar todavía no es vigente.
//   - Ficha del inmueble: publicado o en cierre es un vínculo vigente del propietario; vendido o desistido, uno anterior. Arrendado sin
//     un contrato nuestro vigente, en borrador, vetado… no permiten saberlo: sin confirmar. Una venta no dice quién es el nuevo dueño.
//   - Una llamada no es un contrato: deja a la persona como interesada, no como arrendataria ni autorizada.
//
// Lo que ninguna fuente guarda sale null con su motivo (convenios de copropiedad, asesores frecuentes), nunca cero.

require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/PermisosContacto.php';
require_once __DIR__ . '/ClubPphFicha.php';
require_once __DIR__ . '/ClubPphPiloto.php';

class RedReferidos
{
  const VERSION = 1;
  const RUTA = 'reportes/mercadeo/red-referidos/resumen';
  const UNIVERSOS = ['inmuebles' => 'Red inmobiliaria', 'llamadas' => 'Llamadas y tareas', 'aliados' => 'Club PPH', 'voluntarios' => 'Usuarios voluntarios'];
  const ROLES = ['propietario' => 'Propietarios', 'arrendatario' => 'Arrendatarios', 'codeudor' => 'Codeudores', 'interesado' => 'Interesados en arrendar o comprar', 'propietario_potencial' => 'Ofrecieron un inmueble', 'sin_clasificar' => 'Llamadas sin motivo anotado', 'aliado' => 'Aliados del Club PPH', 'voluntario' => 'Usuarios voluntarios'];
  const VIGENCIAS = ['vigente', 'anterior', 'sin_confirmar'];
  const RELACIONES = ['inmueble' => 'Su inmueble o su contrato', 'anuncio' => 'El anuncio por el que preguntó', 'copropiedad' => 'El conjunto donde trabaja'];
  const LINEAS = ['arriendo', 'venta', 'mixta', 'captacion'];
  const TITULARES = 8;
  const FICHA_VIGENTE = ['publico', 'publicado', 'en cierre', 'en proceso de cierre'];
  const FICHA_ANTERIOR = ['vendido' => 'venta', 'desistido' => 'retiro'];
  /** Documentos de relleno: no identifican a nadie. */
  const RELLENO = '/^(\d)\1+$|^(0?123456789?0?|1234567\d*|987654321?0?)$/';

  // ======================================================================
  //  Datos comparables
  // ======================================================================

  public static function cedula($v): string
  {
    $d = PermisosContacto::documento($v);
    return $d === '' || strlen($d) > 12 || preg_match(self::RELLENO, $d) ? '' : $d;
  }

  /** NIT sin dígito de verificación: 900123456-7 y 900123456 son la misma empresa. */
  public static function nit($v): string
  {
    $d = self::cedula($v);
    return strlen($d) === 10 && in_array($d[0], ['8', '9'], true) ? substr($d, 0, 9) : $d;
  }

  /** Celular de Colombia, o de otro país si trae su indicativo. '' si no sirve para escribirle. */
  public static function celular($v, $indicativo = ''): string
  {
    $d = (string) preg_replace('/\D+/', '', (string) $v);
    $pais = (string) preg_replace('/\D+/', '', (string) $indicativo);
    if ($pais !== '' && $pais !== '57') return strlen($d) >= 7 && strlen($d) <= 15 ? substr($d, -10) : '';
    if (strlen($d) === 12 && strpos($d, '57') === 0) $d = substr($d, 2);
    return preg_match('/^3\d{9}$/D', $d) ? $d : '';
  }

  /** La primera fecha que sirve. Una anterior a 2000 es un error de digitación. */
  private static function fecha(...$valores): ?int
  {
    foreach ($valores as $v) { $ts = DemandaArriendo::ts($v); if ($ts !== null && $ts >= 946702800) return $ts; }
    return null;
  }

  /** Lo que se puede pedir de un inmueble en un segmento (RedSegmentos). Lo que no está anotado queda null. */
  private static function ficha(array $f): array
  {
    $negocio = OfertaCobertura::modalidad($f['tipo_negocio'] ?? '');
    $estrato = BarriosMapa::normalizar((string) ($f['estrato'] ?? ''));
    return ['tipo' => trim((string) ($f['tipo_inmueble'] ?? '')) ?: null, 'destinacion' => BarriosMapa::normalizar((string) ($f['destinacion'] ?? '')) ?: null, 'estrato' => preg_match('/^([1-6]|comercial|rural|suburbano)$/D', $estrato) ? $estrato : null,
      'area' => OfertaCobertura::area($f['area_privada'] ?? null) ?? OfertaCobertura::area($f['area_construida'] ?? null), 'linea' => $negocio ?? '', 'conjunto' => BarriosMapa::normalizar((string) ($f['copropiedad'] ?? '')),
      'canon' => $negocio !== 'venta' ? OfertaCobertura::numero($f['precio_arriendo'] ?? null) : null, 'venta' => $negocio !== 'arriendo' ? OfertaCobertura::numero($f['precio_venta'] ?? null) : null];
  }

  private static function entero($v): int
  {
    $v = trim((string) $v);
    return ctype_digit($v) ? (int) $v : 0;
  }

  private static function linea($tema): string
  {
    return ['arriendo' => 'arriendo', 'venta' => 'venta', 'arriendo o venta' => 'mixta', 'captacion' => 'captacion', 'recaptacion' => 'captacion'][BarriosMapa::normalizar((string) $tema)] ?? '';
  }

  /** [vigencia, motivo] de un contrato al corte, o null si no cuenta. */
  public static function contrato(array $c, int $corte): ?array
  {
    $estado = BarriosMapa::normalizar((string) $c['estado']);
    foreach (OfertaCobertura::CONTRATO_SIN_EFECTO as $x) if (strpos($estado, $x) === 0) return null;
    $entrega = self::fecha($c['fecha_entrega']);
    $recibo = self::fecha($c['fecha_recibo']);
    if ($entrega !== null && $entrega > $corte) return null;
    if (strpos($estado, 'por entregar') === 0) return null;
    $termino = strpos($estado, 'recibido') === 0;
    if ($termino) return $recibo === null ? ['sin_confirmar', 'terminado sin fecha', $entrega, null] : ($recibo > $corte ? ['vigente', 'administracion', $entrega, null] : ['anterior', 'salida_administracion', $entrega, $recibo]);
    // Un contrato que sigue abierto con fecha de recibo no permite saberlo.
    if ($recibo !== null && $recibo <= $corte) return ['sin_confirmar', 'abierto con fecha de recibo', $entrega, null];
    return ['vigente', 'administracion', $entrega, null];
  }

  // ======================================================================
  //  Personas y vínculos (sin base de datos; tests/RedReferidosTest.php)
  // ======================================================================

  /**
   * @param array $t filas de cada tabla: propietarios, arrendatarios, codeudores, contratos, mandatos, inmuebles, retiros (código =>
   *   marca de tiempo), llamadas, tareas, precaptaciones, aliados, revisiones (del piloto), voluntarios, funcionarios, barrios y decisiones
   * @return array{personas:array, vinculos:array, inmuebles:array, llamadas:array, control:array, barrios:array}
   */
  public static function armar(array $t, int $corte): array
  {
    $dir = ClubPphFicha::directorio($t['barrios']);
    $barrioDe = fn($v) => $dir[BarriosMapa::normalizar((string) $v)]['id'] ?? null;
    $personas = $vinculos = [];
    $control = ['documentos_de_relleno' => 0, 'fichas_sin_documento' => 0, 'contratos_con_otro_documento' => 0, 'contactos_en_conflicto' => 0];
    // El celular o el correo de un funcionario, o uno de la empresa, no es de la persona.
    $interno = [];
    foreach ($t['funcionarios'] as $f) foreach ([PermisosContacto::telefono($f['celular']), PermisosContacto::correo($f['correo'])] as $v) if ($v !== '') $interno[$v] = true;
    $propio = fn(string $v): bool => $v === '' || isset($interno[$v]) || (strpos($v, '@') !== false && strpos($v, 'sucasa') !== false);
    $datos = function (string $k, string $tipo, bool $resuelta, array $cel, array $mail, array $doc, array $tel = []) use (&$personas, $propio): string {
      if (!isset($personas[$k])) $personas[$k] = ['tipo' => $tipo, 'resuelta' => $resuelta, 'cel' => [], 'mail' => [], 'doc' => [], 'tel' => []];
      foreach (['cel' => $cel, 'mail' => $mail, 'doc' => $doc, 'tel' => array_merge($cel, $tel)] as $c => $vs) foreach ($vs as $v) if ($c === 'doc' ? $v !== '' : !$propio($v)) $personas[$k][$c][$v] = (string) $v;
      return $k;
    };
    $une = function (string $k, string $universo, string $rol, ?string $vigencia, ?string $motivo, ?int $desde, ?int $hasta, ?int $barrio, string $relacion, string $linea, string $fuente, ?int $inmueble = null, string $cargo = '', string $conjunto = '', ?int $presupuesto = null) use (&$vinculos): void {
      $vinculos[] = compact('k', 'universo', 'rol', 'vigencia', 'motivo', 'desde', 'hasta', 'barrio', 'relacion', 'linea', 'fuente', 'inmueble', 'cargo', 'conjunto', 'presupuesto');
    };

    // ---- Fichas maestras
    $clave = ['p' => [], 'a' => []];
    $representantes = [];
    foreach (['p' => $t['propietarios'], 'a' => $t['arrendatarios']] as $de => $filas) foreach ($filas as $f) {
      $id = (int) $f['_ID'];
      $empresa = strpos(BarriosMapa::normalizar((string) $f['tipo_persona']), 'juridic') === 0;
      $doc = $empresa ? (self::nit($f['documento_juridico']) ?: self::nit($f['documento'])) : self::cedula($f['documento']);
      if ($doc === '') $control[trim((string) $f['documento'] . $f['documento_juridico']) === '' ? 'fichas_sin_documento' : 'documentos_de_relleno']++;
      $k = $doc !== '' ? ($empresa ? 'n:' : 'd:') . $doc : $de . ':' . $id;
      $clave[$de][$id] = $k;
      $datos($k, $empresa ? 'organizacion' : 'persona', $doc !== '', [self::celular($f['celular'], $f['indicativo'] ?? '')], [PermisosContacto::correo($f['correo'])], [$doc], [PermisosContacto::telefono($f['celular'])]);
      if ($empresa && self::cedula($f['documento']) !== '' && self::nit($f['documento']) !== $doc) $representantes[$k][self::cedula($f['documento'])] = true;
    }
    // La ficha del titular; si no está, su documento en el contrato; si tampoco, queda por verificar.
    $titular = function (string $de, $id, $doc, $nombre, $cel, $mail, string $origen) use (&$clave, &$control, $datos): ?string {
      $k = $clave[$de][self::entero($id)] ?? null;
      $d = self::cedula($doc);
      if ($k === null) {
        if ($d === '' && trim((string) $nombre) === '') return null;
        $k = $datos($d !== '' ? 'd:' . $d : $origen, 'persona', $d !== '', [], [], [$d]);
      } elseif ($d !== '' && strlen($k) > 2 && !in_array($d, [substr($k, 2)], true) && self::nit($d) !== substr($k, 2) && $k[0] === 'd') $control['contratos_con_otro_documento']++;
      return $datos($k, 'persona', true, [self::celular($cel)], [PermisosContacto::correo($mail)], []);
    };

    // ---- Inmuebles
    $inm = $porCodigo = [];
    foreach ($t['inmuebles'] as $f) {
      $id = (int) $f['_ID'];
      $inm[$id] = ['codigo' => trim((string) $f['codigo']), 'estado' => trim((string) $f['estado']) ?: 'Sin estado', 'barrio' => $barrioDe($f['barrio']), 'propietario' => $clave['p'][self::entero($f['id_propietario'])] ?? null, 'captado' => self::fecha($f['fecha_captacion']), 'tarea' => self::entero($f['id_ticket']), 'administrado' => false, 'vinculo' => false] + self::ficha($f);
      if ($inm[$id]['codigo'] !== '') $porCodigo[$inm[$id]['codigo']] = $id;
    }
    $duenos = $inquilinos = [];

    // ---- Contratos: propietarios, arrendatarios y codeudores
    $codeudores = [];
    foreach ($t['codeudores'] as $f) $codeudores[self::entero($f['id_contrato'])][] = $f;
    $copropiedades = [];
    foreach ($t['contratos'] as $c) {
      $v = self::contrato($c, $corte);
      if ($v === null) continue;
      [$vigencia, $motivo, $desde, $hasta] = $v;
      $id = isset($inm[self::entero($c['id_inmueble_data'])]) ? self::entero($c['id_inmueble_data']) : ($porCodigo[trim((string) $c['id_inmueble'])] ?? null);
      $barrio = $id !== null ? $inm[$id]['barrio'] : $barrioDe($c['barrio']);
      if ($id !== null && $vigencia === 'vigente') $inm[$id]['administrado'] = true;
      if ($id !== null) $inm[$id]['vinculo'] = true;
      $partes = [];
      for ($n = 1; $n <= self::TITULARES; $n++) {
        $s = $n === 1 ? '' : "_{$n}";
        $k = $titular('p', $c['id_propietario' . $s] ?? '', $c['documento_propietario' . $s] ?? '', $c['propietario' . $s] ?? '', $c['celular_propietario' . $s] ?? '', $c['correo_propietario' . $s] ?? '', "k:{$c['_ID']}:p{$n}");
        if ($k !== null) $partes['propietario'][$k] = true;
      }
      $k = $titular('a', $c['id_arrendatario'], $c['documento_arrendatario'], $c['arrendatario'], $c['celular_arrendatario'], $c['correo_arrendatario'], "k:{$c['_ID']}:a");
      if ($k !== null) $partes['arrendatario'][$k] = true;
      for ($n = 1; $n <= 4; $n++) {
        $k = $titular('x', '', $c["documento_codeudor_{$n}"] ?? '', $c["codeudor_{$n}"] ?? '', $c["celular_codeudor_{$n}"] ?? '', $c["correo_codeudor_{$n}"] ?? '', "k:{$c['_ID']}:c{$n}");
        if ($k !== null) $partes['codeudor'][$k] = true;
      }
      foreach ($codeudores[(int) $c['_ID']] ?? [] as $x) {
        $d = self::cedula($x['documento']);
        // Sin documento y con otros codeudores ya escritos en el contrato, no se sabe si es uno de ellos.
        if ($d === '' && !empty($partes['codeudor'])) continue;
        $partes['codeudor'][$datos($d !== '' ? 'd:' . $d : 'k:' . $c['_ID'] . ':x' . $x['_ID'], 'persona', $d !== '', [self::celular($x['celular'], $x['indicativo'] ?? '')], [PermisosContacto::correo($x['correo'])], [$d])] = true;
      }
      foreach ($partes as $rol => $ks) foreach (array_keys($ks) as $k) $une((string) $k, 'inmuebles', $rol, $vigencia, $motivo, $desde, $hasta, $barrio, 'inmueble', 'arriendo', 'contratos', $id);
      if (self::entero($c['id_ticket_cliente']) > 0) foreach (array_keys($partes['arrendatario'] ?? []) as $k) $inquilinos[self::entero($c['id_ticket_cliente'])][$k] = true;
      $nit = self::nit($c['nit_copropiedad'] ?? '');
      if ($nit !== '') $copropiedades[$vigencia][$nit] = true;
    }

    // ---- Fichas de inmuebles y mandatos: el propietario
    $deFicha = function (int $id) use (&$inm, $t, $corte): ?array {
      if ($inm[$id]['administrado']) return ['vigente', 'administracion', null];
      $e = BarriosMapa::normalizar($inm[$id]['estado']);
      if (in_array($e, self::FICHA_VIGENTE, true)) return ['vigente', 'publicado', null];
      if (isset(self::FICHA_ANTERIOR[$e])) { $r = $t['retiros'][$inm[$id]['codigo']] ?? null; return ['anterior', self::FICHA_ANTERIOR[$e], $r !== null && $r <= $corte ? $r : null]; }
      return ['sin_confirmar', $e === 'arrendado' ? 'arrendado sin contrato nuestro' : 'estado ' . $e, null];
    };
    foreach ($inm as $id => $i) {
      if ($i['propietario'] === null || ($i['captado'] !== null && $i['captado'] > $corte)) continue;
      [$vigencia, $motivo, $hasta] = $deFicha($id);
      $inm[$id]['vinculo'] = true;
      $une($i['propietario'], 'inmuebles', 'propietario', $vigencia, $motivo, $i['captado'], $hasta, $i['barrio'], 'inmueble', $i['linea'], 'inmuebles', $id);
      if ($i['tarea'] > 0) $duenos[$i['tarea']][$i['propietario']] = true;
    }
    foreach ($t['mandatos'] as $m) {
      $id = $porCodigo[trim((string) $m['id_inmueble'])] ?? $porCodigo[trim((string) $m['codigo_inmueble'])] ?? null;
      $desde = self::fecha($m['fecha']);
      if ($id === null || BarriosMapa::normalizar((string) $m['estado']) !== 'enviado' || ($desde !== null && $desde > $corte)) continue;
      [$vigencia, $motivo, $hasta] = $deFicha($id);
      for ($n = 1; $n <= 6; $n++) {
        // Un usufructuario, un tenedor o un poseedor firma, pero no es el propietario.
        $calidad = BarriosMapa::normalizar((string) ($m["calidad_{$n}"] ?? ''));
        if ($calidad !== '' && strpos($calidad, 'propietario') !== 0) continue;
        $nit = self::nit($m["nit_{$n}"] ?? '');
        $d = $nit !== '' ? $nit : self::cedula($m["documento_{$n}"] ?? '');
        if ($d === '') continue;
        $k = $datos(($nit !== '' ? 'n:' : 'd:') . $d, $nit !== '' ? 'organizacion' : 'persona', true, [self::celular($m["celular_{$n}"] ?? '')], [PermisosContacto::correo($m["correo_{$n}"] ?? '')], [$d]);
        $inm[$id]['vinculo'] = true;
        $une($k, 'inmuebles', 'propietario', $vigencia, $motivo, $desde, $hasta, $inm[$id]['barrio'], 'inmueble', $inm[$id]['linea'], 'mandatos', $id);
      }
    }

    // ---- Contactos: llamadas, tareas comerciales y precaptaciones
    $contacto = function (array $cel, string $mail) use ($datos, $propio): ?string {
      [$c, $tel] = $cel;
      if (!$propio($tel)) return $datos('c:' . $tel, 'persona', false, [$c], [$mail], [], [$tel]);
      return !$propio($mail) ? $datos('e:' . $mail, 'persona', false, [], [$mail], []) : null;
    };
    $numero = function (array $f, array $campos): array {
      foreach ($campos as $c) if (PermisosContacto::telefono($f[$c] ?? '') !== '') return [self::celular($f[$c], $f['indicativo'] ?? ''), PermisosContacto::telefono($f[$c])];
      return ['', ''];
    };
    $quien = [];
    $tarea = $crudos = [];
    foreach ($t['tareas'] as $f) {
      $ts = self::fecha($f['fecha'], $f['cct_created']);
      if ($ts !== null && $ts > $corte) continue;
      $k = $contacto($numero($f, ['celular_solicitante', 'celular_wsp']), PermisosContacto::correo($f['correo_solicitante']));
      $id = (int) $f['_ID'];
      $tarea[$id] = $k;
      if ($k === null) continue;
      // Un vínculo por ID y, además, el mismo celular o correo: es la misma persona.
      foreach (array_keys(($inquilinos[$id] ?? []) + ($duenos[$id] ?? [])) as $p) if (array_intersect_key($personas[$k]['tel'], $personas[$p]['tel']) || array_intersect_key($personas[$k]['mail'], $personas[$p]['mail'])) $quien[$k][$p] = true;
      $crudos[] = [$k, self::linea($f['tema_ayuda']), $ts, $porCodigo[trim((string) $f['id_inmueble'])] ?? null, 'tareas', null, OfertaCobertura::numero($f['presupuesto'])];
    }
    $n = ['unicas' => 0, 'con_tarea' => 0, 'sin_tarea' => 0, 'sin_destino' => 0, 'referidas_por_un_aliado' => 0, 'por_tema' => [], 'desde' => null, 'por_anio' => []];
    foreach ($t['llamadas'] as $f) {
      $ts = self::fecha($f['fecha'], $f['cct_created']);
      if ($ts !== null && $ts > $corte) continue;
      $n['unicas']++;
      $n[self::entero($f['id_ticket']) > 0 ? 'con_tarea' : 'sin_tarea']++;
      if (self::entero($f['id_pph']) > 0) $n['referidas_por_un_aliado']++;
      $linea = self::linea($f['tema_ayuda']);
      $tema = trim((string) $f['tema_ayuda']) ?: 'Sin motivo anotado';
      $n['por_tema'][$tema] = ($n['por_tema'][$tema] ?? 0) + 1;
      if ($ts !== null) { $n['desde'] = min($n['desde'] ?? $ts, $ts); $a = date('Y', $ts); $n['por_anio'][$a] = ($n['por_anio'][$a] ?? 0) + 1; }
      $k = $contacto($numero($f, ['celular', 'celular_wsp']), PermisosContacto::correo($f['email']));
      if ($k === null) { $n['sin_destino']++; continue; }
      $crudos[] = [$k, $linea, $ts, $porCodigo[trim((string) $f['id_inmueble'])] ?? null, 'llamadas', null, OfertaCobertura::numero($f['presupuesto'])];
    }
    foreach ($t['precaptaciones'] as $f) {
      $ts = self::fecha($f['fecha'], $f['cct_created']);
      if (($ts !== null && $ts > $corte) || BarriosMapa::normalizar((string) $f['tipo_contacto']) !== 'propietario') continue;
      $k = $contacto($numero($f, ['celular', 'telefono']), PermisosContacto::correo($f['correo']));
      if ($k !== null) $crudos[] = [$k, 'captacion', $ts, null, 'precaptaciones', $barrioDe($f['barrio'])];
    }
    foreach ($crudos as $x) {
      [$k, $linea, $ts, $id, $fuente] = $x;
      // Con dos fichas distintas posibles queda por verificar.
      if (isset($quien[$k])) { if (count($quien[$k]) === 1) $k = (string) array_key_first($quien[$k]); }
      $rol = $linea === 'captacion' ? 'propietario_potencial' : ($linea === '' ? 'sin_clasificar' : 'interesado');
      $une($k, 'llamadas', $rol, null, null, $ts, null, $id !== null ? $inm[$id]['barrio'] : ($x[5] ?? null), $fuente === 'precaptaciones' ? 'inmueble' : 'anuncio', $linea, $fuente, $id, '', '', $x[6] ?? null);
    }
    foreach ($quien as $ps) if (count($ps) > 1) $control['contactos_en_conflicto']++;
    ksort($n['por_anio']);
    arsort($n['por_tema']);

    // ---- Aliados del Club PPH: el barrio es el del conjunto donde trabajan
    $ubicados = ClubPphFicha::vigentes($t['decisiones']);
    $igual = [];
    foreach (ClubPphPiloto::revisiones($t['revisiones']) as $r) { unset($igual[(int) $r['id_aliado']]); if ($r['resultado'] === 'repetida') $igual[(int) $r['id_aliado']] = (int) $r['repetida_de']; }
    $claveAliado = $refirio = [];
    foreach ($t['aliados'] as $f) $claveAliado[(int) $f['_ID']] = self::cedula($f['documento']) !== '' ? 'd:' . self::cedula($f['documento']) : 'l:' . (int) $f['_ID'];
    foreach ($t['aliados'] as $f) {
      $ts = self::fecha($f['fecha']);
      if ($ts !== null && $ts > $corte) continue;
      $id = (int) $f['_ID'];
      $k = $claveAliado[$igual[$id] ?? 0] ?? $claveAliado[$id];
      $datos($k, 'persona', $k[0] === 'd', [self::celular($f['telefono'], $f['indicativo'])], [PermisosContacto::correo($f['correo'])], [self::cedula($f['documento'])], [PermisosContacto::telefono($f['telefono'])]);
      $trabaja = !in_array(trim((string) $f['cargo']), ClubPphFicha::vigente()['sin_copropiedad'], true);
      $barrio = $trabaja ? ($ubicados[BarriosMapa::normalizar((string) $f['nombre_copropiedad'])] ?? $barrioDe($f['barrio_copropiedad'])) : null;
      $une($k, 'aliados', 'aliado', BarriosMapa::normalizar((string) $f['activo']) === 'si' ? 'vigente' : 'anterior', null, $ts, null, $barrio, 'copropiedad', '', 'club_pph', null, BarriosMapa::normalizar((string) $f['cargo']), $trabaja ? BarriosMapa::normalizar((string) $f['nombre_copropiedad']) : '');
      if ((int) ($f['total_referidos'] ?? 0) > 0) $refirio[$k] = true;
    }

    // ---- Usuarios voluntarios: se inscribieron y aceptaron la política
    foreach ($t['voluntarios'] as $f) {
      $ts = self::fecha($f['fecha'], $f['cct_created']);
      if (BarriosMapa::normalizar((string) $f['tipo_actor']) !== 'usuario voluntario' || ($ts !== null && $ts > $corte)) continue;
      $k = $datos('v:' . (int) $f['_ID'], 'persona', false, [self::celular($f['celular'], $f['indicativo'] ?? '')], [PermisosContacto::correo($f['correo'])], [], [PermisosContacto::telefono($f['celular'])]);
      $si = fn($c) => BarriosMapa::normalizar((string) $f[$c]) === 'si';
      $une($k, 'voluntarios', 'voluntario', !$si('suscrito') ? 'anterior' : ($si('politica') ? 'vigente' : 'sin_confirmar'), $si('suscrito') && !$si('politica') ? 'no acepto la politica' : null, $ts, null, null, 'inmueble', '', 'suscriptores');
    }
    // Fichas de propietarios y arrendatarios sin un inmueble ni un contrato que las respalde.
    $enUso = array_flip(self::claves($vinculos));
    foreach (['p' => 'propietarios_sin_vinculo', 'a' => 'arrendatarios_sin_vinculo'] as $de => $c) $control[$c] = count(array_filter(array_unique($clave[$de]), fn($k) => !isset($enUso[$k])));
    // Un contacto que ya se sabe de quién es no es otra persona: si se dejara, su propio celular parecería compartido.
    $n['contactos'] = count(array_filter(array_keys($personas), fn($k) => in_array(((string) $k)[0], ['c', 'e'], true)));
    $personas = array_intersect_key($personas, $enUso);
    return ['personas' => $personas, 'vinculos' => $vinculos, 'inmuebles' => $inm, 'llamadas' => $n, 'barrios' => array_column($dir, 'barrio', 'id'), 'control' => $control, 'refirio' => $refirio, 'duenos' => array_flip(self::claves(array_filter($vinculos, fn($a) => $a['rol'] === 'propietario'))),
      'representantes' => array_sum(array_map('count', $representantes)), 'copropiedades' => array_map('count', $copropiedades)];
  }

  // ======================================================================
  //  Medidas
  // ======================================================================

  /**
   * Cuántas identidades hay en una selección, con qué se les encuentra y a cuántas se les puede escribir.
   * @param array $ks claves de personas @param callable $permiso clave => [canales habilitados, motivo si no hay ninguno]
   */
  public static function medir(array $ks, array $personas, callable $permiso, bool $exacto): array
  {
    $n = array_fill_keys(['identidades', 'personas_resueltas', 'organizaciones', 'por_verificar', 'con_celular', 'con_correo', 'con_ambos', 'con_algun_canal', 'sin_canal'], 0);
    $cel = $mail = $motivos = [];
    $canales = array_fill_keys(PermisosContacto::CANALES, 0);
    $habilitados = $desconocidos = $excluidos = 0;
    foreach ($ks as $k) {
      $p = $personas[$k];
      $n['identidades']++;
      $n[!$p['resuelta'] ? 'por_verificar' : ($p['tipo'] === 'organizacion' ? 'organizaciones' : 'personas_resueltas')]++;
      $c = (bool) $p['cel'];
      $m = (bool) $p['mail'];
      if ($c) $n['con_celular']++;
      if ($m) $n['con_correo']++;
      if ($c && $m) $n['con_ambos']++;
      $n[$c || $m ? 'con_algun_canal' : 'sin_canal']++;
      foreach ($p['cel'] as $v) $cel[$v] = ($cel[$v] ?? 0) + 1;
      foreach ($p['mail'] as $v) $mail[$v] = ($mail[$v] ?? 0) + 1;
      [$por, $motivo] = $permiso((string) $k);
      foreach ($por as $x) $canales[$x]++;
      if ($por) $habilitados++;
      else {
        $motivos[$motivo] = ($motivos[$motivo] ?? 0) + 1;
        if ($motivo === 'sin_autorizacion_probada') $desconocidos++; elseif ($motivo !== 'sin_canal') $excluidos++;
      }
    }
    $repetidos = self::repetidos($ks, $personas);
    $ver = fn(int $x) => !$exacto && $x > 0 && $x < ClubPphFicha::MINIMO ? null : $x;
    if ($ver($n['identidades']) === null) return ['identidades' => null, 'motivo' => 'Menos de ' . ClubPphFicha::MINIMO . ': no se muestra.'];
    arsort($motivos);
    return array_map($ver, $n) + [
      'posibles_repetidos' => $ver($repetidos),
      'destinos' => array_map($ver, ['celulares_unicos' => count($cel), 'celulares_compartidos' => count(array_filter($cel, fn($x) => $x > 1)), 'correos_unicos' => count($mail), 'correos_compartidos' => count(array_filter($mail, fn($x) => $x > 1))]),
      'habilitados_por_canal' => array_map($ver, $canales), 'habilitados_unicos' => $ver($habilitados), 'permisos_desconocidos' => $ver($desconocidos), 'excluidos' => $ver($excluidos), 'motivos' => array_map($ver, $motivos),
    ];
  }

  /** Cuántas identidades sobrarían si las que comparten un celular o un correo fueran la misma persona. */
  public static function repetidos(array $ks, array $personas): int
  {
    $padre = $visto = [];
    $raiz = function ($k) use (&$padre) { while (isset($padre[$k])) $k = $padre[$k]; return $k; };
    $uniones = 0;
    foreach ($ks as $k) {
      foreach (['tel', 'mail'] as $c) foreach ($personas[$k][$c] as $v) {
        $d = $c . $v;
        if (!isset($visto[$d])) { $visto[$d] = $k; continue; }
        $a = $raiz($visto[$d]);
        $b = $raiz($k);
        if ($a !== $b) { $padre[$b] = $a; $uniones++; }
      }
    }
    return $uniones;
  }

  /** Para cada clave: por dónde se le puede escribir y, si por ninguno, por qué. */
  public static function permisos(array $personas, array $contacto, string $finalidad): callable
  {
    $permisos = PermisosContacto::permisos($contacto['permisos']);
    $frenos = PermisosContacto::frenos($contacto['restricciones']);
    $veces = [];
    foreach ($personas as $p) foreach (array_merge(array_values($p['cel']), array_values($p['mail'])) as $v) $veces[$v] = ($veces[$v] ?? 0) + 1;
    $sabe = [];
    return function (string $k) use ($personas, $permisos, $frenos, $contacto, $finalidad, $veces, &$sabe): array {
      if (isset($sabe[$k])) return $sabe[$k];
      $p = $personas[$k];
      $cel = array_values($p['cel']);
      $mail = array_values($p['mail']);
      if (!$cel && !$mail) return $sabe[$k] = [[], 'sin_canal'];
      $r = PermisosContacto::deLaPersona(array_values($p['tel']), $mail, array_values($p['doc']), $frenos);
      $si = PermisosContacto::acepto($cel, $mail, $finalidad, $permisos, $contacto['pruebas'])['enviable'];
      $por = [];
      $motivo = $si ? 'destino_compartido' : 'sin_autorizacion_probada';
      foreach (PermisosContacto::CANALES as $canal) {
        $destinos = $canal === 'email' ? $mail : $cel;
        if (!$destinos) continue;
        $x = PermisosContacto::freno($r, $canal, $finalidad);
        if ($x !== null) { $motivo = $x['clase'] === 'pausa' ? 'en_pausa' : ($x['clase'] === 'publicidad' || $x['motivo'] === 'supresion' ? 'dijo_que_no' : 'dato_por_revisar'); continue; }
        // Un celular de dos identidades queda en revisión: no se sabe de quién es el permiso.
        if (isset($si[$canal]) && array_filter($destinos, fn($v) => $veces[$v] === 1)) $por[] = $canal;
      }
      return $sabe[$k] = [$por, $por ? '' : $motivo];
    };
  }

  public static function claves(array $vinculos): array
  {
    return array_map('strval', array_keys(array_column($vinculos, null, 'k')));
  }

  /**
   * Los 17 segmentos. Los nuevos son los que tienen su primera alta observada dentro del período; si ya la tenían, es un retorno.
   * @param array $v vínculos ya filtrados @param array|null $crudos queda con los vínculos de cada segmento (null si está pendiente)
   */
  public static function segmentos(array $v, int $desde, int $hasta, array $x, callable $mide, ?array &$crudos = null): array
  {
    $de = fn(callable $f) => array_values(array_filter($v, $f));
    $rol = fn(string $r, ?string $vig = null) => $de(fn($a) => $a['rol'] === $r && ($vig === null || $a['vigencia'] === $vig));
    $enPeriodo = fn(array $a) => $a['desde'] !== null && $a['desde'] >= $desde && $a['desde'] <= $hasta;
    $out = [];
    $pon = function (int $n, string $clave, string $nombre, string $regla, ?array $vs, array $mas = []) use (&$out, $mide, &$crudos): void {
      $crudos[$n] = $vs;
      $out[] = ['numero' => $n, 'clave' => $clave, 'nombre' => $nombre, 'estado' => $vs === null ? 'pendiente' : ($mas['estado'] ?? 'calculado'), 'regla' => $regla] + ($vs === null ? ['identidades' => null] : $mide(self::claves($vs))) + $mas;
    };
    // Un vínculo anterior solo define a quien ya no tiene ninguno vigente en ese papel; los demás van en tambien_vigentes.
    $ex = function (string $r) use ($rol): array {
      $hoy = array_flip(self::claves($rol($r, 'vigente')));
      $antes = $rol($r, 'anterior');
      return [array_values(array_filter($antes, fn($a) => !isset($hoy[$a['k']]))), count(array_intersect_key(array_flip(self::claves($antes)), $hoy))];
    };
    $nuevos = function (string $r) use ($rol, $desde, $hasta, $enPeriodo): array {
      $primera = [];
      foreach ($rol($r) as $a) if ($a['desde'] !== null) $primera[$a['k']] = min($primera[$a['k']] ?? $a['desde'], $a['desde']);
      $altas = array_filter($rol($r), $enPeriodo);
      $nuevas = array_values(array_filter($altas, fn($a) => $primera[$a['k']] >= $desde));
      return [$nuevas, count(array_diff(self::claves($altas), self::claves($nuevas)))];
    };
    $cuenta = fn(array $vs) => count(self::claves($vs));

    $i = $rol('interesado');
    $f = $rol('propietario_potencial');
    $pon(1, 'clientes', 'Clientes de venta o arriendo', 'Llamadas y tareas en que alguien buscaba un inmueble, no lo ofrecía.', $i, ['en_el_periodo' => $cuenta(array_filter($i, $enPeriodo)), 'por_linea' => array_map(fn($l) => $cuenta(array_filter($i, fn($a) => $a['linea'] === $l)), ['arriendo' => 'arriendo', 'venta' => 'venta', 'mixta' => 'mixta'])]);
    $yaEsta = $x['duenos'];
    $futuros = array_values(array_filter($f, fn($a) => !isset($yaEsta[$a['k']])));
    $pon(2, 'futuros_propietarios', 'Futuros propietarios', 'Ofrecieron su inmueble (captación, recaptación o precaptación) y no aparecen como propietarios de ninguno. Son un contacto, no un propietario comprobado.', $futuros, ['ya_son_propietarios' => $cuenta($f) - $cuenta($futuros), 'en_el_periodo' => $cuenta(array_filter($futuros, $enPeriodo)), 'falta' => 'Quien está por comprar no se distingue: la venta no guarda al nuevo dueño.']);
    $w = $rol('voluntario', 'vigente');
    $pon(3, 'usuarios_voluntarios', 'Usuarios voluntarios', 'Se inscribieron y aceptaron la política de datos.', $w, ['dados_de_baja' => $cuenta($rol('voluntario', 'anterior')), 'sin_aceptar_la_politica' => $cuenta($rol('voluntario', 'sin_confirmar'))]);
    $dudas = fn(string $r) => count(array_diff(self::claves($rol($r, 'sin_confirmar')), self::claves($rol($r, 'vigente'))));
    $p = $rol('propietario', 'vigente');
    $pon(4, 'propietarios_activos', 'Propietarios activos', 'Tienen hoy un inmueble en administración, publicado o en cierre.', $p, ['en_administracion' => $cuenta(array_filter($p, fn($a) => $a['motivo'] === 'administracion')), 'con_inmueble_publicado' => $cuenta(array_filter($p, fn($a) => $a['motivo'] === 'publicado')), 'sin_confirmar' => $dudas('propietario')]);
    $pon(5, 'arrendatarios_activos', 'Arrendatarios activos', 'Titular de un contrato entregado y sin recibir.', $rol('arrendatario', 'vigente'), ['sin_confirmar' => $dudas('arrendatario')]);
    $pon(6, 'codeudores_activos', 'Codeudores activos', 'Respaldan un contrato vigente. Su autorización es aparte: el contrato no la da.', $rol('codeudor', 'vigente'), ['sin_confirmar' => $dudas('codeudor')]);
    $convenio = 'Ninguna fuente guarda el convenio con la copropiedad ni sus fechas.';
    $pon(7, 'copropiedades_activas', 'Copropiedades activas', 'Convenio vigente con la copropiedad.', null, ['falta' => $convenio, 'referencia' => ['con_un_contrato_de_arriendo_vigente' => $x['copropiedades']['vigente'] ?? 0]]);
    [$a, $ambos] = $ex('propietario');
    $pon(8, 'expropietarios', 'Expropietarios', 'Terminó su administración, vendió o retiró el inmueble, y no tiene otro vigente.', $a, ['tambien_vigentes' => $ambos, 'por_salida' => ['salida_administracion' => $cuenta(array_filter($a, fn($b) => $b['motivo'] === 'salida_administracion')), 'venta' => $cuenta(array_filter($a, fn($b) => $b['motivo'] === 'venta')), 'retiro' => $cuenta(array_filter($a, fn($b) => $b['motivo'] === 'retiro'))]]);
    [$a, $ambos] = $ex('arrendatario');
    $pon(9, 'exarrendatarios', 'Exarrendatarios', 'Su contrato se recibió en una fecha comprobada.', $a, ['tambien_vigentes' => $ambos]);
    [$a, $ambos] = $ex('codeudor');
    $pon(10, 'excodeudores', 'Excodeudores', 'Respaldaron un contrato que ya se recibió.', $a, ['tambien_vigentes' => $ambos]);
    $pon(11, 'excopropiedades', 'Excopropiedades', 'Convenio terminado con la copropiedad.', null, ['falta' => $convenio]);
    foreach ([[12, 'nuevos_propietarios', 'Nuevos propietarios', 'propietario'], [13, 'nuevos_arrendatarios', 'Nuevos arrendatarios', 'arrendatario'], [14, 'nuevos_codeudores', 'Nuevos codeudores', 'codeudor']] as [$n, $clave, $nombre, $r]) {
      [$a, $vuelven] = $nuevos($r);
      $pon($n, $clave, $nombre, 'Su primera alta observada está dentro del período.', $a, ['estado' => 'parcial', 'retornos' => $vuelven, 'falta' => 'Es la primera alta registrada: lo anterior al historial no se ve.']);
    }
    $pon(15, 'nuevas_copropiedades', 'Nuevas copropiedades', 'Primer convenio dentro del período.', null, ['falta' => $convenio]);
    $porteros = $de(fn($a) => $a['rol'] === 'aliado' && $a['cargo'] === 'portero');
    $activos = array_values(array_filter($porteros, fn($a) => $a['vigencia'] === 'vigente'));
    $otros = $de(fn($a) => $a['rol'] === 'aliado' && $a['cargo'] !== 'portero' && $a['vigencia'] === 'vigente');
    $pon(16, 'porteros', 'Porteros', 'Aliados activos del Club PPH con cargo Portero.', $activos, ['fichas' => count($porteros), 'fichas_activas' => count($activos), 'otros_cargos_activos' => count($otros)]);
    $pon(17, 'asesores_frecuentes', 'Asesores frecuentes', 'Asesor externo comprobado con varias oportunidades en el período.', null, ['falta' => 'Falta definir quién lo es y desde cuántas oportunidades. La marca de comisionista no basta.']);
    return $out;
  }

  /**
   * @param array $x armar() @param array $f barrios (ids), universo, rol, vigencia, relacion, linea, canal, finalidad, desde y hasta (marcas de tiempo)
   * @param array $contacto PermisosContacto::leer()
   */
  public static function resumen(array $x, array $f, array $contacto, bool $exacto): array
  {
    $personas = $x['personas'];
    $permiso = self::permisos($personas, $contacto, $f['finalidad']);
    $mide = fn(array $ks) => self::medir($ks, $personas, $permiso, $exacto);
    $ver = fn(?int $n) => $n !== null && !$exacto && $n > 0 && $n < ClubPphFicha::MINIMO ? null : $n;
    $barrios = array_flip($f['barrios']);
    $canal = ['celular' => 'cel', 'correo' => 'mail'][$f['canal']] ?? null;
    $v = array_values(array_filter($x['vinculos'], fn($a) => (!$barrios || ($a['barrio'] !== null && isset($barrios[$a['barrio']]))) && ($f['universo'] === '' || $a['universo'] === $f['universo']) && ($f['rol'] === '' || $a['rol'] === $f['rol'])
      && ($f['vigencia'] === '' || $a['vigencia'] === $f['vigencia']) && ($f['relacion'] === '' || $a['relacion'] === $f['relacion']) && ($f['linea'] === '' || $a['linea'] === $f['linea']) && ($canal === null || $personas[$a['k']][$canal])));

    // Inventario: todos los inmuebles, también los que ya no se publican.
    $inm = array_filter($x['inmuebles'], fn($i) => !$barrios || ($i['barrio'] !== null && isset($barrios[$i['barrio']])));
    $estados = array_count_values(array_column($inm, 'estado'));
    arsort($estados);
    $con = count(array_filter($inm, fn($i) => $i['vinculo']));

    $porUniverso = [];
    foreach (self::UNIVERSOS as $u => $_) $porUniverso[$u] = array_flip(self::claves(array_filter($v, fn($a) => $a['universo'] === $u)));
    $todas = [];
    foreach ($porUniverso as $u => $ks) foreach ($ks as $k => $_) $todas[$k][] = $u;
    $cruces = [];
    foreach ($todas as $us) $cruces[implode('+', $us)] = ($cruces[implode('+', $us)] ?? 0) + 1;
    arsort($cruces);

    $porRol = [];
    foreach (self::ROLES as $r => $nombre) {
      $suyos = array_filter($v, fn($a) => $a['rol'] === $r);
      if (!$suyos) continue;
      $vig = [];
      foreach (self::VIGENCIAS as $e) $vig[$e] = $ver(count(self::claves(array_filter($suyos, fn($a) => $a['vigencia'] === $e))));
      $porRol[] = ['rol' => $r, 'nombre' => $nombre, 'universo' => reset($suyos)['universo']] + (in_array($r, ['interesado', 'propietario_potencial', 'sin_clasificar'], true) ? [] : ['por_vigencia' => $vig]) + $mide(self::claves($suyos));
    }

    $g = [];
    foreach ($v as $a) $g[$a['barrio'] ?? 0][] = $a;
    $nInm = array_count_values(array_map(fn($i) => $i['barrio'] ?? 0, $inm));
    $porBarrio = [];
    foreach (array_unique(array_merge(array_keys($g), array_keys($nInm), $f['barrios'])) as $b) {
      if ($b === 0) continue;
      $vs = $g[$b] ?? [];
      $rel = [];
      foreach (self::RELACIONES as $r => $_) $rel[$r] = $ver(count(self::claves(array_filter($vs, fn($a) => $a['relacion'] === $r))));
      $m = $mide(self::claves($vs));
      $porBarrio[] = ['barrio_id' => $b, 'nombre' => $x['barrios'][$b] ?? null, 'inmuebles' => $nInm[$b] ?? 0, 'por_relacion' => $rel] + array_intersect_key($m, array_flip(['identidades', 'personas_resueltas', 'organizaciones', 'por_verificar', 'con_algun_canal', 'habilitados_unicos', 'motivo']));
    }
    usort($porBarrio, fn($a, $b) => [$b['inmuebles'], $b['identidades'] ?? 0, (string) $a['nombre']] <=> [$a['inmuebles'], $a['identidades'] ?? 0, (string) $b['nombre']]);

    $sin = array_filter($v, fn($a) => $a['barrio'] === null);
    $segmentos = array_map(function ($s) use ($ver) {
      foreach (['en_el_periodo', 'ya_son_propietarios', 'dados_de_baja', 'sin_aceptar_la_politica', 'en_administracion', 'con_inmueble_publicado', 'sin_confirmar', 'tambien_vigentes', 'retornos', 'fichas', 'fichas_activas', 'otros_cargos_activos'] as $c) if (isset($s[$c])) $s[$c] = $ver($s[$c]);
      foreach (['por_linea', 'por_salida', 'referencia'] as $c) if (isset($s[$c])) $s[$c] = array_map($ver, $s[$c]);
      return $s;
    }, self::segmentos($v, $f['desde'], $f['hasta'], $x, $mide));

    $universos = [];
    foreach (self::UNIVERSOS as $u => $nombre) $universos[] = ['universo' => $u, 'nombre' => $nombre, 'solo_aqui' => $ver($cruces[$u] ?? 0)] + $mide(array_map('strval', array_keys($porUniverso[$u])));
    return [
      'inventario' => ['inmuebles_unicos' => count($inm), 'inmuebles_con_vinculo' => $con, 'inmuebles_sin_vinculo' => count($inm) - $con, 'por_estado' => $estados, 'sin_barrio_oficial' => count(array_filter($x['inmuebles'], fn($i) => $i['barrio'] === null))],
      'red_inmobiliaria' => $mide(array_map('strval', array_keys($porUniverso['inmuebles']))),
      'union' => $mide(array_map('strval', array_keys($todas))) + ['representantes_de_empresas' => $ver($x['representantes'])],
      'universos' => $universos,
      'intersecciones' => array_map(fn($k, $n) => ['universos' => explode('+', $k), 'identidades' => $ver($n)], array_keys($cruces), array_values($cruces)),
      'por_rol' => $porRol, 'segmentos' => $segmentos, 'por_barrio' => $porBarrio, 'sin_ubicar' => $ver(count(self::claves($sin))),
      'llamadas' => $barrios ? null : $x['llamadas'],
      'control' => $x['control'],
    ];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/mercadeo/red-referidos/resumen */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    if ($alcance['rol'] !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'La red de referidos solo la ve gerencia.'], 403);
    $exacto = AccesoReportes::perfilDelPedido() !== null;
    $z = new DateTimeZone('America/Bogota');
    $ahora = time();
    $mal = fn(string $m) => json(['success' => false, 'error' => true, 'message' => $m], 400);
    $dia = function (string $k, string $por, string $hora) use ($z, $mal): int {
      $v = trim((string) param($k, '')) ?: $por;
      if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) $mal("{$k} debe ser una fecha AAAA-MM-DD.");
      return (new DateTimeImmutable("{$v} {$hora}", $z))->getTimestamp();
    };
    $hoy = (new DateTimeImmutable('now', $z))->format('Y-m-d');
    $corte = min($ahora, $dia('corte', $hoy, '23:59:59'));
    $fin = (new DateTimeImmutable('@' . $corte))->setTimezone($z)->format('Y-m-d');
    $desde = $dia('desde', substr($fin, 0, 4) . '-01-01', '00:00:00');
    $hasta = min($corte, $dia('hasta', $fin, '23:59:59'));
    if ($desde > $hasta) $mal('desde debe ser antes de hasta y del corte.');
    $opcion = function (string $k, array $valen, string $por = '') use ($mal): string {
      $v = strtolower(trim((string) param($k, '')));
      if ($v === '' || $v === 'union' || $v === 'todos') return $por;
      if (!in_array($v, $valen, true)) $mal("{$k} debe ser " . implode(', ', $valen) . '.');
      return $v;
    };
    $f = ['universo' => $opcion('universo', array_keys(self::UNIVERSOS)), 'rol_en_la_red' => $opcion('papel', array_keys(self::ROLES)), 'vigencia' => $opcion('vigencia', self::VIGENCIAS), 'relacion' => $opcion('relacion', array_keys(self::RELACIONES)),
      'linea' => $opcion('linea', self::LINEAS), 'canal' => $opcion('canal', ['celular', 'correo']), 'finalidad' => $opcion('finalidad', array_keys(PermisosContacto::FINALIDADES), 'referidos')];
    $ids = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) param('barrios', ''))), 'strlen')));
    foreach ($ids as $b) if (!ctype_digit($b)) $mal('barrios son los id de barrios/listar, separados por comas.');
    RespuestaCache::servir(self::RUTA . ($exacto ? '|sesion' : ''), false);

    // Cruza todas las llamadas con todas las fichas: pide más memoria que un informe por período.
    if (preg_match('/^(\d+)M$/i', (string) ini_get('memory_limit'), $m) && (int) $m[1] < 512) @ini_set('memory_limit', '512M');
    $db = db();
    $t = self::cargar($db);
    $x = self::armar($t, $corte);
    $ids = array_map('intval', $ids);
    foreach ($ids as $b) if (!isset($x['barrios'][$b])) json(['success' => false, 'error' => true, 'message' => "El barrio {$b} no está en barrios/listar."], 404);
    $contacto = PermisosContacto::leer($db);
    $filtros = ['barrios' => $ids, 'rol' => $f['rol_en_la_red'], 'desde' => $desde, 'hasta' => $hasta] + $f;
    $r = self::resumen($x, $filtros, $contacto, $exacto);
    $fecha = fn(?int $ts) => $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone($z)->format('Y-m-d');
    if ($r['llamadas'] !== null) $r['llamadas']['desde'] = $fecha($r['llamadas']['desde']);
    json(['success' => true, 'error' => false, 'version' => self::VERSION, 'empresa' => 'SKC SuCasa Inmobiliaria', 'generado_en' => DemandaArriendo::iso($ahora), 'corte' => $fecha($corte), 'parcial' => $corte < $ahora - 86400 || !$contacto['disponible'],
      'filtros' => ['barrios' => array_map(fn($b) => ['barrio_id' => $b, 'nombre' => $x['barrios'][$b]], $ids), 'universo' => $f['universo'] ?: 'union', 'papel' => $f['rol_en_la_red'] ?: null, 'vigencia' => $f['vigencia'] ?: null, 'relacion' => $f['relacion'] ?: null, 'linea' => $f['linea'] ?: null, 'canal' => $f['canal'] ?: null, 'finalidad' => $f['finalidad'], 'desde' => $fecha($desde), 'hasta' => $fecha($hasta)],
    ] + $r + ['cobertura_por_fuente' => self::cobertura($t, $x, $contacto, $corte, $fecha), 'notas' => self::notas($corte < $ahora - 86400)]);
  }

  /** De dónde sale cada cosa, desde cuándo y qué le falta. */
  public static function cobertura(array $t, array $x, array $contacto, int $corte, callable $fecha): array
  {
    $lleno = fn(array $fs, callable $c) => count(array_filter($fs, $c));
    $min = function (array $fs, array $campos) use ($corte, $fecha) {
      $m = null;
      foreach ($fs as $f) foreach ($campos as $c) { $ts = self::fecha($f[$c] ?? null); if ($ts !== null && $ts <= $corte) { $m = min($m ?? $ts, $ts); break; } }
      return $fecha($m);
    };
    $sin = fn(string $c) => fn($f) => in_array(trim((string) ($f[$c] ?? '')), ['', '0'], true);
    $mudas = $lleno($t['llamadas'], $sin('tema_ayuda'));
    return [
      ['fuente' => 'inmuebles', 'nombre' => 'Inmuebles', 'registros' => count($t['inmuebles']), 'desde' => $min($t['inmuebles'], ['fecha_captacion']), 'faltan' => ['fecha_captacion' => $lleno($t['inmuebles'], $sin('fecha_captacion')), 'propietario' => $lleno($x['inmuebles'], fn($i) => $i['propietario'] === null)], 'nota' => 'El estado de la ficha es el de hoy: no hay uno por fecha.'],
      ['fuente' => 'contratos_arrendamiento', 'nombre' => 'Contratos de arrendamiento', 'registros' => count($t['contratos']), 'desde' => $min($t['contratos'], ['fecha_entrega']), 'faltan' => ['fecha_entrega' => $lleno($t['contratos'], $sin('fecha_entrega')), 'documento_propietario' => $lleno($t['contratos'], $sin('documento_propietario')), 'documento_arrendatario' => $lleno($t['contratos'], $sin('documento_arrendatario'))], 'nota' => 'Los inmuebles arrendados sin contrato registrado aquí quedan sin confirmar.'],
      ['fuente' => 'mandatos', 'nombre' => 'Mandatos', 'registros' => count($t['mandatos']), 'desde' => $min($t['mandatos'], ['fecha']), 'faltan' => ['fecha_firma' => $lleno($t['mandatos'], $sin('fecha_firma'))], 'nota' => 'No guarda cuándo se firmó: se usa la fecha en que se hizo.'],
      ['fuente' => 'llamadas', 'nombre' => 'Llamadas', 'registros' => count($t['llamadas']), 'desde' => $min($t['llamadas'], ['fecha', 'cct_created']), 'faltan' => ['motivo' => $mudas, 'fecha_real' => $lleno($t['llamadas'], $sin('fecha'))], 'nota' => 'No guardan documento.' . ($mudas > 0 ? ' ' . number_format($mudas, 0, ',', '.') . ' no tienen el motivo anotado' . ($mudas > 5000 ? ', casi todas de una carga de contactos de junio de 2022.' : '.') : '')],
      ['fuente' => 'club_pph', 'nombre' => 'Club PPH', 'registros' => count($t['aliados']), 'desde' => $min($t['aliados'], ['fecha']), 'faltan' => ['documento' => $lleno($t['aliados'], fn($f) => self::cedula($f['documento']) === '')], 'nota' => 'Sin documento no se sabe si un aliado también es cliente.'],
      ['fuente' => 'usuarios_voluntarios', 'nombre' => 'Usuarios voluntarios', 'registros' => count(array_filter($t['voluntarios'], fn($f) => BarriosMapa::normalizar((string) $f['tipo_actor']) === 'usuario voluntario')), 'desde' => $min($t['voluntarios'], ['fecha', 'cct_created']), 'faltan' => ['documento' => count($t['voluntarios'])], 'nota' => null],
      ['fuente' => 'permisos_de_contacto', 'nombre' => 'Permisos de contacto', 'registros' => $contacto['disponible'] ? count($contacto['permisos']) : null, 'desde' => null, 'faltan' => [], 'nota' => $contacto['disponible'] ? 'Solo cuenta una autorización con prueba. Los permisos que traen las listas nacen en sí y no prueban nada.' : 'El panel comercial todavía no los registra: nadie está habilitado.'],
      ['fuente' => 'convenios_de_copropiedad', 'nombre' => 'Convenios de copropiedad', 'registros' => null, 'desde' => null, 'faltan' => [], 'nota' => 'No hay una fuente. Un conjunto en el Club PPH o en un contrato no prueba un convenio.'],
    ];
  }

  private static function notas(bool $antes): array
  {
    return array_values(array_filter([
      'identidades = personas_resueltas + organizaciones + por_verificar. Una persona con varios papeles o barrios cuenta una vez en el total: las filas no se suman.',
      'por_verificar no tiene documento: es un celular, un correo o una ficha. posibles_repetidos dice cuántas sobrarían si las que comparten celular o correo fueran la misma persona.',
      'habilitados: autorización con prueba para esa finalidad y ese medio, sin bajas ni pausas y con un dato que no comparte nadie más. No incluye el Registro de Números Excluidos, que se consulta antes de enviar.',
      'El barrio que pidió cada cliente está en reportes/demanda/territorio. Aquí, relacion anuncio es el barrio del inmueble por el que preguntó: no dice dónde vive.',
      'null quiere decir que no se puede saber o que son menos de ' . ClubPphFicha::MINIMO . ' (con sesión de Reportes salen todas).',
      $antes ? 'El corte es anterior a hoy: los contratos, las llamadas y las altas se reconstruyen por fecha, pero el estado de cada inmueble, los permisos y los aliados activos son los de hoy.' : null,
    ]));
  }

  public static function cargar(mysqli $db): array
  {
    $lee = function (string $tabla, array $campos, string $donde = '') use ($db): array {
      $t = DB_PREFIX . $tabla;
      // Las tablas del panel nacen al usarse: sin ella, no hay nada anotado.
      $hay = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
      if (!$hay || $hay->num_rows === 0) return [];
      $cols = array_column(fetch_all_assoc($db->query("SHOW COLUMNS FROM `{$t}`")), 'Field');
      $sel = array_map(fn($c) => in_array($c, $cols, true) ? "`{$c}`" : "NULL AS `{$c}`", $campos);
      $w = array_filter([in_array('cct_status', $cols, true) ? "COALESCE(cct_status, '') <> 'trash'" : '', $donde]);
      $r = $db->query('SELECT ' . implode(', ', $sel) . " FROM `{$t}`" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY ' . (in_array('_ID', $cols, true) ? '_ID' : 'id'));
      if (!$r) json(['success' => false, 'error' => true, 'message' => 'Error consultando la red de referidos.'], 500);
      return fetch_all_assoc($r);
    };
    $varios = function (array $bases, int $n, bool $primeroSinNumero): array {
      $out = [];
      for ($i = 1; $i <= $n; $i++) foreach ($bases as $b) $out[] = $i === 1 && $primeroSinNumero ? $b : "{$b}_{$i}";
      return $out;
    };
    $retiros = [];
    foreach ($lee('jet_cct_despublicaciones', ['id_inmueble', 'fecha', 'cct_created']) as $r) {
      $ts = self::fecha($r['fecha'], $r['cct_created']);
      if ($ts !== null) $retiros[trim((string) $r['id_inmueble'])] = max($retiros[trim((string) $r['id_inmueble'])] ?? 0, $ts);
    }
    return [
      'propietarios' => $lee('jet_cct_propietarios', ['_ID', 'tipo_persona', 'documento', 'documento_juridico', 'indicativo', 'celular', 'correo']),
      'arrendatarios' => $lee('jet_cct_arrendatarios', ['_ID', 'tipo_persona', 'documento', 'documento_juridico', 'indicativo', 'celular', 'correo']),
      'codeudores' => $lee('jet_cct_codeudores', ['_ID', 'id_contrato', 'documento', 'indicativo', 'celular', 'correo']),
      'contratos' => $lee('jet_cct_contratos_arrendamiento', array_merge(['_ID', 'estado', 'fecha_entrega', 'fecha_recibo', 'id_inmueble', 'id_inmueble_data', 'barrio', 'id_ticket_cliente', 'nit_copropiedad', 'id_arrendatario', 'arrendatario', 'documento_arrendatario', 'celular_arrendatario', 'correo_arrendatario'],
        $varios(['id_propietario', 'propietario', 'documento_propietario', 'celular_propietario', 'correo_propietario'], self::TITULARES, true), $varios(['codeudor', 'documento_codeudor', 'celular_codeudor', 'correo_codeudor'], 4, false))),
      'mandatos' => $lee('jet_cct_contrato_mandato', array_merge(['_ID', 'estado', 'fecha', 'fecha_firma', 'id_inmueble', 'codigo_inmueble'], $varios(['calidad', 'documento', 'nit', 'celular', 'correo'], 6, false))),
      'inmuebles' => $lee('jet_cct_inmuebles', ['_ID', 'codigo', 'estado', 'barrio', 'id_propietario', 'fecha_captacion', 'id_ticket', 'tipo_negocio', 'tipo_inmueble', 'destinacion', 'estrato', 'area_construida', 'area_privada', 'precio_arriendo', 'precio_venta', 'copropiedad']),
      'retiros' => $retiros,
      'llamadas' => $lee('jet_cct_cct_llamadas', ['_ID', 'fecha', 'cct_created', 'id_ticket', 'id_inmueble', 'id_pph', 'indicativo', 'celular', 'celular_wsp', 'email', 'tema_ayuda', 'presupuesto']),
      'tareas' => $lee('jet_cct_tickets', ['_ID', 'fecha', 'cct_created', 'tema_ayuda', 'id_inmueble', 'indicativo', 'celular_solicitante', 'celular_wsp', 'correo_solicitante', 'presupuesto'], "tema_ayuda IN ('Arriendo', 'Venta', 'Arriendo o venta', 'Captacion', 'Recaptacion')"),
      'precaptaciones' => $lee('jet_cct_precaptaciones', ['_ID', 'fecha', 'cct_created', 'tipo_contacto', 'indicativo', 'celular', 'telefono', 'correo', 'barrio']),
      'aliados' => $lee('jet_cct_club_pph', ['_ID', 'fecha', 'cargo', 'documento', 'indicativo', 'telefono', 'correo', 'nombre_copropiedad', 'barrio_copropiedad', 'activo', 'total_referidos']),
      'revisiones' => $lee('scm_pph_reviews', ['id', 'id_aliado', 'resultado', 'id_revision', 'repetida_de']),
      'voluntarios' => $lee('jet_cct_newsletter', ['_ID', 'fecha', 'cct_created', 'tipo_actor', 'suscrito', 'politica', 'indicativo', 'celular', 'correo']),
      'funcionarios' => $lee('jet_cct_funcionarios', ['_ID', 'celular', 'correo']),
      'barrios' => array_map(fn($f) => ['id' => $f['_ID'], 'barrio' => $f['barrio']], $lee('jet_cct_barrios', ['_ID', 'barrio'], "TRIM(COALESCE(barrio, '')) <> ''")),
      'decisiones' => $lee('scm_pph_buildings', ['id', 'clave', 'decision', 'id_barrio']),
    ];
  }
}
