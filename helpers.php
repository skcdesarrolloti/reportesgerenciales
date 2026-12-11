<?php
// helpers.php

/**
 * Envía una respuesta JSON y termina la ejecución.
 */
function json($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $flags = JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }

    $encoded = json_encode($data, $flags);
    if ($encoded === false) {
        $fallback = [
            "error" => true,
            "message" => "No se pudo serializar la respuesta JSON",
            "json_error" => json_last_error_msg(),
        ];
        $encoded = json_encode($fallback, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            $encoded = '{"error":true,"message":"Error serializando JSON"}';
        }
    }

    echo $encoded;
    exit;
}

/**
 * Devuelve el cuerpo JSON decodificado (si existe).
 */
function json_body()
{
    static $body = null;

    if ($body !== null) {
        return $body;
    }

    $raw = file_get_contents('php://input');
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $body = $decoded;
        } else {
            $body = [];
        }
    } else {
        $body = [];
    }

    return $body;
}

/**
 * Obtiene un parámetro desde POST, GET o JSON body (en ese orden).
 */
function param($key, $default = null)
{
    if (isset($_POST[$key])) {
        return $_POST[$key];
    }
    if (isset($_GET[$key])) {
        return $_GET[$key];
    }
    $body = json_body();
    if (isset($body[$key])) {
        return $body[$key];
    }
    return $default;
}

/**
 * Limpia un texto simple.
 */
function clean_text($value)
{
    if ($value === null) {
        return null;
    }
    $value = (string) $value;
    $value = trim($value);
    // Sanitiza básico, sin romper acentos ni caracteres especiales comunes
    $value = filter_var($value, FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW);
    return $value;
}

function to_int($value)
{
    if ($value === null || $value === '') return null;
    return (int) $value;
}

function to_float($value)
{
    if ($value === null || $value === '') return null;
    if (is_numeric($value)) return (float) $value;
    $value = str_replace(',', '.', (string) $value);
    return (float) $value;
}

/**
 * Convierte un mysqli_result a array asociativo.
 */
function fetch_all_assoc($result)
{
    $rows = [];
    if ($result instanceof mysqli_result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * Helper para método no permitido.
 */
function method_not_allowed($allowed)
{
    if (is_string($allowed)) {
        $allowed = [$allowed];
    }
    header('Allow: ' . implode(', ', $allowed));
    json([
        "error"   => true,
        "message" => "Método no permitido",
        "allowed" => $allowed,
    ], 405);
}

/**
 * Inserción genérica basada en un array de datos.
 * No incluye la columna _ID (auto_increment) si está presente.
 */
function db_insert_array($table, $data)
{
    $db = db();

    if (isset($data['_ID'])) {
        unset($data['_ID']);
    }

    if (empty($data)) {
        json([
            "error"   => true,
            "message" => "No hay datos para insertar",
        ], 400);
    }

    $cols   = [];
    $values = [];
    foreach ($data as $k => $v) {
        $cols[]   = "`" . $db->real_escape_string($k) . "`";
        $values[] = "'" . $db->real_escape_string((string) $v) . "'";
    }

    $sql = "INSERT INTO {$table} (" . implode(',', $cols) . ") VALUES (" . implode(',', $values) . ")";
    $ok  = $db->query($sql);

    if (!$ok) {
        json([
            "error"   => true,
            "message" => "Error al insertar en la base de datos",
            "detail"  => $db->error,
        ], 500);
    }

    return $db->insert_id;
}

/**
 * Update genérico basado en _ID y un array de datos.
 */
function db_update_array($table, $id, $data)
{
    $db = db();
    $id = (int) $id;

    if ($id <= 0) {
        json([
            "error"   => true,
            "message" => "ID inválido para actualizar",
        ], 400);
    }

    if (isset($data['_ID'])) {
        unset($data['_ID']);
    }

    if (empty($data)) {
        json([
            "error"   => true,
            "message" => "No hay datos para actualizar",
        ], 400);
    }

    $sets = [];
    foreach ($data as $k => $v) {
        $col   = "`" . $db->real_escape_string($k) . "`";
        $value = "'" . $db->real_escape_string((string) $v) . "'";
        $sets[] = "{$col} = {$value}";
    }

    $sql = "UPDATE {$table} SET " . implode(', ', $sets) . " WHERE `_ID` = {$id}";
    $ok  = $db->query($sql);

    if (!$ok) {
        json([
            "error"   => true,
            "message" => "Error al actualizar en la base de datos",
            "detail"  => $db->error,
        ], 500);
    }

    return true;
}

/**
 * Nombre de mes corto (1..12 → Ene, Feb, ...)
 */
function month_name_short($month)
{
    $map = [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ];
    $m = (int)$month;
    return $map[$m] ?? (string)$month;
}
