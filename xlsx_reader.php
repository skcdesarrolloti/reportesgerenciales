<?php
declare(strict_types=1);

if (!defined('MACRO_XLSX_READER_ALLOW_INCLUDE')) {
    http_response_code(403);
    exit;
}

if (!function_exists('xlsxColToIndex')) {
    function xlsxColToIndex(string $cellRef): int
    {
        if (!preg_match('/^([A-Z]+)\d*$/i', $cellRef, $matches)) return 0;

        $letters = strtoupper((string)$matches[1]);
        $index = 0;
        for ($i = 0, $length = strlen($letters); $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return $index;
    }
}

if (!function_exists('xlsxCellToText')) {
    function xlsxCellToText(SimpleXMLElement $cell, array $sharedStrings): string
    {
        $cell->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $type = (string)$cell['t'];

        if ($type === 's') {
            $values = $cell->xpath('x:v');
            $index = isset($values[0]) ? (int)((string)$values[0]) : -1;
            return $index >= 0 ? (string)($sharedStrings[$index] ?? '') : '';
        }

        if ($type === 'inlineStr') {
            $parts = $cell->xpath('x:is//x:t');
            $text = '';
            foreach ($parts as $part) $text .= (string)$part;
            return trim($text);
        }

        $values = $cell->xpath('x:v');
        return isset($values[0]) ? trim((string)$values[0]) : '';
    }
}

if (!function_exists('xlsxReadSheets')) {
    function xlsxReadSheets(string $filePath): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('El servidor no tiene ZipArchive para leer archivos XLSX.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('No fue posible abrir el archivo XLSX.');
        }

        try {
            $workbookRaw = $zip->getFromName('xl/workbook.xml');
            $relationshipsRaw = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($workbookRaw === false || $relationshipsRaw === false) {
                throw new RuntimeException('El archivo no contiene la estructura interna esperada.');
            }

            $workbook = simplexml_load_string($workbookRaw);
            $relationships = simplexml_load_string($relationshipsRaw);
            if ($workbook === false || $relationships === false) {
                throw new RuntimeException('No se pudo leer el XML interno del archivo.');
            }

            $sharedStrings = [];
            $sharedRaw = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedRaw !== false) {
                $sharedXml = simplexml_load_string($sharedRaw);
                if ($sharedXml !== false) {
                    $sharedXml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    foreach ($sharedXml->xpath('//x:si') as $sharedItem) {
                        $sharedItem->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                        $parts = $sharedItem->xpath('.//x:t');
                        $text = '';
                        foreach ($parts as $part) $text .= (string)$part;
                        $sharedStrings[] = $text;
                    }
                }
            }

            $relationships->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');
            $targetById = [];
            foreach ($relationships->xpath('//r:Relationship') as $relationship) {
                $id = (string)$relationship['Id'];
                $target = str_replace('\\', '/', (string)$relationship['Target']);
                while (str_starts_with($target, '../')) $target = substr($target, 3);
                if (str_starts_with($target, '/')) $target = substr($target, 1);
                if (!str_starts_with($target, 'xl/')) $target = 'xl/' . $target;
                $targetById[$id] = $target;
            }

            $workbook->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = [];
            foreach ($workbook->xpath('//x:sheets/x:sheet') as $sheet) {
                $name = trim((string)$sheet['name']);
                $relationshipId = (string)$sheet
                    ->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                if ($name === '' || $relationshipId === '' || !isset($targetById[$relationshipId])) continue;

                $sheetRaw = $zip->getFromName($targetById[$relationshipId]);
                if ($sheetRaw === false) continue;

                $sheetXml = simplexml_load_string($sheetRaw);
                if ($sheetXml === false) continue;
                $sheetXml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

                $rows = [];
                foreach ($sheetXml->xpath('//x:sheetData/x:row') as $row) {
                    $row->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    $rowNumber = (int)$row['r'];
                    if ($rowNumber <= 0) continue;

                    $cells = [];
                    foreach ($row->xpath('x:c') as $cell) {
                        $column = xlsxColToIndex((string)$cell['r']);
                        if ($column <= 0) continue;
                        $cells[$column] = xlsxCellToText($cell, $sharedStrings);
                    }

                    if ($cells !== []) $rows[$rowNumber] = $cells;
                }

                if ($rows !== []) $sheets[$name] = $rows;
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }
}
