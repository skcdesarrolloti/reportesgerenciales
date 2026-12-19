<?php
/**
 * Motivos de los estudios de aseguradora, agrupados en categorias comparables.
 *
 * El estudio guarda el motivo en texto libre y en dos campos distintos:
 *   faltante          lo que pide la aseguradora cuando APLAZA (lleno en el 100 % de los aplazados)
 *   razon_desistido   por que se cayo un estudio desistido o un aprobado que no se entrego
 *                     (desde 2026 empieza con una opcion de lista: «Arrendatario desistio · ...»)
 * El RECHAZO no tiene motivo en ningun campo: la aseguradora no lo informa y el mensaje al cliente
 * es una plantilla. Si algun dia se crea el campo `motivo_rechazo` en el estudio, el reporte lo lee
 * (ReporteEstudiosAseguradoras busca ese campo); mientras tanto, la unica pista es el ultimo
 * aplazamiento antes del rechazo (historial de la tarea).
 *
 * Las categorias salen de palabras clave: el texto completo se conserva en el detalle.
 */
class MotivosEstudio
{
  const SIN_MOTIVO = 'Sin motivo registrado';

  /** Opciones de lista de razon_desistido (normalizadas) => categoria. */
  const OPCIONES_DESISTIDO = [
    'arrendatario desistio' => 'Arrendatario desistió',
    'propietario desistio' => 'Propietario desistió o inmueble no disponible',
    'demora operativa' => 'Demora operativa',
    'motivo personal del cliente' => 'Motivo personal del cliente',
    'no hubo acuerdo economico' => 'No hubo acuerdo económico',
    'falta de acuerdo en reparaciones' => 'Falta de acuerdo en reparaciones',
    'documentacion incompleta' => 'Documentación incompleta',
  ];

  public static function normalizar(?string $v): string
  {
    $v = html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $v = mb_strtolower(trim($v), 'UTF-8');
    $v = strtr($v, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ò' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return preg_replace('/\s+/u', ' ', $v);
  }

  /** Lo que pidio la aseguradora al aplazar (campo faltante). */
  public static function aplazamiento(?string $texto): string
  {
    $t = self::normalizar($texto);
    if ($t === '') return self::SIN_MOTIVO;
    if (preg_match('/biometr/', $t)) return 'Validación biométrica pendiente';
    if (preg_match('/codeudor|deudor|fiducia|garante/', $t)) return 'Pide deudor solidario o codeudor';
    if (preg_match('/extracto|ingreso|declaracion de renta|soporte|desprendible|certificado laboral/', $t)) return 'Soportes de ingresos';
    if (preg_match('/camara de comercio|acta |acta$|estados financieros|existencia y representacion|\brut\b/', $t)) return 'Documentos de la empresa';
    if (preg_match('/mora|paz y salvo|centrales|reportad/', $t)) return 'Moras o reportes en centrales';
    if (preg_match('/validacion|entrevista|confirmar|verificar/', $t)) return 'Validación de información pendiente';
    return 'Otro requisito';
  }

  /** Por que se cayo un estudio desistido o un aprobado que no se entrego (campo razon_desistido). */
  public static function desistimiento(?string $texto): string
  {
    $t = self::normalizar($texto);
    if ($t === '') return self::SIN_MOTIVO;
    foreach (self::OPCIONES_DESISTIDO as $opcion => $categoria) {
      if (strpos($t, $opcion) === 0) return $categoria;
    }
    if (preg_match('/codeudor|deudor/', $t)) return 'No consiguió deudor solidario';
    if (preg_match('/centrales|reporte|moras|asegurarlo/', $t)) return 'Reportes o moras del cliente';
    if (preg_match('/no contest|no respond|no culmino|no completo|no siguio|no recibio respuesta/', $t)) return 'El cliente dejó de responder';
    if (preg_match('/otro inmueble|otro apartamento|otra opcion|directo|se quedo|encontr|ya no esta interesado|consiguio/', $t)) return 'Encontró otro inmueble';
    if (preg_match('/no (esta |se encuentra )?disponible|se arrendo|propietario|en proceso de contrato/', $t)) return 'Propietario desistió o inmueble no disponible';
    if (preg_match('/desis/', $t)) return 'Arrendatario desistió'; // también «desisitió» mal escrito
    return 'Otro motivo';
  }

  /**
   * Por que una tarea de arriendo no llego a estudio. Si sigue abierta, se dice; si se cerro, se lee
   * el ultimo mensaje que el consultor le envio al cliente (historial de la tarea): los cierres usan
   * plantillas («no hemos recibido respuesta...», «despues de ofrecer varios inmuebles y recomendar
   * subir el presupuesto...», «usted desistio del proceso...»).
   */
  public static function cierreTarea(?string $estado, ?string $estadoComercial, ?string $ultimoMensaje): string
  {
    $e = self::normalizar($estado);
    $ec = self::normalizar($estadoComercial);
    if ($e !== 'cerrado') {
      return ($e === 'postergado' || $ec === 'postergado') ? 'Postergada (puede retomarse)' : 'Sigue abierta';
    }
    $t = self::normalizar($ultimoMensaje);
    if (preg_match('/no (hemos )?recibido (mas |ninguna )?(respuesta|notificacion)|no (me )?contesta|no responde|falta de (comunicacion|respuesta)|no se ha vuelto a comunicar|no volvio a (contactar|comunicar)|no hubo respuesta|no he recibido respuesta|sin respuesta|falta de contacto|no ha sido posible (comunicar|establecer contacto)|no contesto/', $t)) return 'El cliente dejó de responder';
    if (preg_match('/no cumple (con )?(los )?requisitos/', $t)) return 'No cumple los requisitos';
    if (preg_match('/presupuest|no hay disponibilidad/', $t)) return 'No se encontró inmueble para su presupuesto';
    if (preg_match('/consigui|otro inmueble|se decidio por otro|encontro|ya tiene inmueble/', $t)) return 'Encontró otro inmueble';
    if (preg_match('/desist|ya no requiere/', $t)) return 'El cliente desistió (sin detalle)';
    if ($ec === 'captado') return 'Se volvió captación';
    if ($ec === 'duplicado') return 'Tarea duplicada';
    return 'Cerrada sin motivo registrado';
  }

  /**
   * De donde sale una categoria de cierreTarea: abierta (no es causa), declarada (la dice el estado comercial),
   * inferida (palabras del ultimo mensaje al cliente) o desconocida (sin respaldo).
   */
  public static function tipoCierreTarea(string $categoria): string
  {
    if (in_array($categoria, ['Sigue abierta', 'Postergada (puede retomarse)'], true)) return 'abierta';
    if (in_array($categoria, ['Se volvió captación', 'Tarea duplicada'], true)) return 'declarada';
    if ($categoria === 'Cerrada sin motivo registrado') return 'desconocida';
    return 'inferida';
  }

  /**
   * «No se encontró inmueble para su presupuesto» junta dos plantillas: la del presupuesto y la de «no hay
   * disponibilidad». Dice cuál fue (presupuesto, disponibilidad) o null para las demás categorías.
   */
  public static function submotivoCierre(?string $ultimoMensaje): ?string
  {
    $t = self::normalizar($ultimoMensaje);
    if ($t === '') return null;
    if (preg_match('/presupuest/', $t)) return 'presupuesto';
    if (preg_match('/no hay disponibilidad/', $t)) return 'disponibilidad';
    return null;
  }

  /**
   * Texto del ultimo aplazamiento en el historial de la tarea: lo que va en <b>...</b> despues de
   * «ha aplazado su solicitud, debido a que le falta completar:».
   */
  public static function textoAplazamientoHistorial(?string $respuesta): string
  {
    $r = (string) $respuesta;
    $pos = stripos($r, 'aplazado su solicitud');
    if ($pos === false) return '';
    $resto = substr($r, $pos);
    if (preg_match('~<b>(.*?)</b>~is', $resto, $m)) {
      return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_ireplace(['<br />', '<br>', '</br>'], ' ', $m[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
    return '';
  }

  /**
   * Cuenta filas por categoria: [{categoria, total}] de mayor a menor (SIN_MOTIVO al final).
   * @param string[] $categorias
   */
  public static function contar(array $categorias): array
  {
    $c = [];
    foreach ($categorias as $cat) $c[$cat] = ($c[$cat] ?? 0) + 1;
    $out = [];
    foreach ($c as $cat => $n) $out[] = ['categoria' => $cat, 'total' => $n];
    usort($out, function ($a, $b) {
      $sa = $a['categoria'] === self::SIN_MOTIVO ? 1 : 0;
      $sb = $b['categoria'] === self::SIN_MOTIVO ? 1 : 0;
      return $sa <=> $sb ?: $b['total'] <=> $a['total'] ?: strcmp($a['categoria'], $b['categoria']);
    });
    return $out;
  }
}
