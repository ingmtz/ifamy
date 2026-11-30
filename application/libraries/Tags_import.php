<?php
 defined('BASEPATH') OR exit('No direct script access allowed');
require_once APPPATH.'third_party/Spout/Autoloader/autoload.php';
use Box\Spout\Reader\ReaderFactory;
use Box\Spout\Common\Type;
/** Existing Weidmann positional XLSX contracts, validated completely BEFORE any writes. */
class Tags_import {
    private function columnName($index) {
        $name = '';
        do {
            $name = chr(65 + $index % 26).$name;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);
        return $name;
    }

    private function cellError($source, $column, $message) {
        return new DomainException('Hoja '.$source[0].', celda '.$this->columnName($column).$source[1].'. '.$message);
    }

    private function missingValue($row, $source, $column, $field) {
        if (array_key_exists($column, $row) && $row[$column] === null) {
            return $this->cellError($source, $column, 'Valor inválido para '.$field.'. Corrige el error en Excel.');
        }
        return $this->cellError($source, $column, 'Falta '.$field.'.');
    }

    private function text($row, $source, $column, $field, $limit = 200) {
        $value = $row[$column] ?? '';
        if (!is_scalar($value)) {
            throw $this->cellError($source, $column, 'Valor inválido para '.$field.'. Usa texto o un número según el campo.');
        }
        $value = trim((string)$value);
        if (mb_strlen($value) > $limit) {
            throw $this->cellError($source, $column, 'Valor demasiado largo para '.$field.'. Máximo '.$limit.' caracteres.');
        }
        if (preg_match('/[\x00-\x1f]/', $value)) {
            throw $this->cellError($source, $column, 'Valor inválido para '.$field.'. Quita los saltos de línea y los caracteres de control.');
        }
        return $value;
    }

    private function numeric($row, $source, $column, $field) {
        $value = $this->text($row, $source, $column, $field, 50);
        if ($value === '') {
            throw $this->missingValue($row, $source, $column, $field);
        }
        if (!is_numeric($value) || !is_finite((float)$value)) {
            throw $this->cellError($source, $column, 'Valor inválido para '.$field.'. Usa un número sin símbolos ni separadores de miles.');
        }
        if (abs((float)$value) > 1e14) {
            throw $this->cellError($source, $column, 'Valor fuera de rango para '.$field.'. El valor absoluto máximo es 100 000 000 000 000.');
        }
        return $value;
    }

    private function validateInventoryHeader($row, $source) {
        foreach ($row as $column => $value) {
            if ($value !== null && !is_scalar($value)) {
                throw $this->cellError($source, $column, 'Encabezado inválido. Usa texto en la fila de encabezados.');
            }
        }
        $labels=array_map(function($value){
            $value=strtr(mb_strtolower(trim((string)$value)),array('á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u'));
            return trim(preg_replace('/[^a-z0-9]+/',' ',$value));
        },$row);
        $expected=array(
            2=>array('material','mat number','item code','part number','numero de parte','material number'),
            3=>array('description','material description','descripcion'),
            5=>array('qty','quantity','packed quantity','cantidad'),
            6=>array('um','u m','uom','u o m','uni medida','unidad de medida'),
            15=>array('warehouse','storage location','almacen'),
            16=>array('location','location sotorage bin','location storage bin','locacion','storage bin'),
            18=>array('cost price','unit price','unit cost','unit price usd','costo','precio unitario usd')
        );
        $headings = [2=>'Material', 3=>'Description', 5=>'Qty', 6=>'UM', 15=>'Storage Location', 16=>'Location', 18=>'Cost Price'];
        foreach($labels as $column => $label) {
            if(in_array($label,array('hu','hu number','handling unit','handling unit number','exidv'),true))
                throw $this->cellError($source, $column, 'Encabezado de HU inválido para Inventario. Usa la plantilla TAGS sin columna HU.');
        }
        foreach($expected as $column=>$allowed) {
            if (in_array($labels[$column] ?? '', $allowed, true)) continue;
            $heading = $row[$column] ?? '';
            $message = is_scalar($heading) && trim((string)$heading) === '' &&
                (!array_key_exists($column, $row) || $row[$column] !== null)
                ? 'Falta el encabezado '.$headings[$column].'.'
                : 'Encabezado inválido. Usa '.$headings[$column].'.';
            throw $this->cellError($source, $column, $message);
        }
    }
    public function parse($file,$kind,&$locationSummary=null) {
        $zip=new ZipArchive();if($zip->open($file)!==true)throw new DomainException('El archivo no es un XLSX válido.');
        $size=0;for($i=0;$i<$zip->numFiles;$i++)$size+=$zip->statIndex($i)['size'];$zip->close();
        if($size>150*1024*1024)throw new DomainException('El archivo XLSX descomprimido supera el límite de 150 MB.');
        $reader=ReaderFactory::create(Type::XLSX)->setShouldPreserveEmptyRows(true);
        $rows=array();$master=array();$warehouses=array();$locationSummary=array();
        $summaryRows = [];
        $headerColumns=0;$hasAreaSummary=false;$readingAreaSummary=false;
        try {
            $reader->open($file);
            foreach($reader->getSheetIterator() as $sheet) if($sheet->isActive()) foreach($sheet->getRowIterator() as $n=>$row) {
                $source = [$sheet->getName(), $n];
                if($n===1) {
                    if($kind==='inventory')$this->validateInventoryHeader($row, $source);
                    $headerColumns=count($row);
                    $hasAreaSummary=$kind==='locations' && ($row[2]??null)==='WAREHOUSE'
                        && ($row[3]??null)==='LOCATION' && ($row[5]??null)==='AREA';
                    continue;
                }
                $populated=array_filter($row,function($v){return $v!==null && (!is_string($v) || trim($v)!=='');});
                if(!$populated)continue;
                if(count($rows)+count($locationSummary)>=100000)throw new DomainException('Hoja '.$source[0].', fila '.$n.'. El archivo supera el máximo de 100 000 registros por importación.');
                if($kind==='inventory') {
                    if (count($row) < 19) {
                        throw $this->missingValue($row, $source, 18, 'el costo unitario');
                    }
                    $r = [
                        'material' => $this->text($row, $source, 2, 'el material', 50),
                        'material_description' => $this->text($row, $source, 3, 'la descripción'),
                        'batch' => $this->text($row, $source, 4, 'el lote', 100),
                        'qty' => $this->numeric($row, $source, 5, 'la cantidad'),
                        'um' => $this->text($row, $source, 6, 'la unidad de medida', 5),
                        'location' => $this->text($row, $source, 16, 'la locación', 50),
                        'wh' => $this->text($row, $source, 15, 'el almacén', 50),
                        'cost_price' => $this->numeric($row, $source, 18, 'el costo unitario'),
                        'area' => $this->text($row, $source, 20, 'el área'),
                        'area_description' => $this->text($row, $source, 21, 'la descripción de área'),
                    ];
                    if ($r['material'] === '') throw $this->missingValue($row, $source, 2, 'el material');
                    $values = [$r['material_description'], (float)$r['cost_price'], $r['um']];
                    $signature = json_encode($values);
                    $previous = $master[$r['material']] ?? null;
                    if ($previous && $previous['signature'] !== $signature) {
                        $fields = [3 => 'La descripción', 18 => 'El costo unitario', 6 => 'La unidad de medida'];
                        foreach (array_keys($fields) as $index => $column) {
                            if (json_encode($values[$index]) !== json_encode($previous['values'][$index])) {
                                $reference = $this->columnName($column).$previous['row'];
                                throw $this->cellError($source, $column, $fields[$column].' difiere de '.$reference.' para el mismo material.');
                            }
                        }
                    }
                    if (!$previous) {
                        $master[$r['material']] = ['signature' => $signature, 'values' => $values, 'row' => $n];
                    }
                } elseif($kind==='locations') {
                    // The client workbook ends with warehouse/area summary rows in C and F.
                    if($hasAreaSummary && $rows && array_keys($populated)===array(2,5)) {
                        $wh=$this->text($row, $source, 2, 'el almacén del resumen');
                        $key=mb_strtolower($wh);
                        if(isset($warehouses[$key]))throw $this->cellError($source, 2, 'El almacén del resumen ya tiene filas de locaciones. Quita su entrada del resumen.');
                        $description=$this->text($row, $source, 5, 'la descripción de área del resumen');
                        if(isset($locationSummary[$key]) && $locationSummary[$key]['area_description']!==$description)
                            throw $this->cellError($source, 5, 'La descripción de área difiere de F'.$summaryRows[$key].' para el mismo almacén.');
                        $summaryRows[$key] = $summaryRows[$key] ?? $n;
                        $locationSummary[$key]=array('wh'=>$wh,'area_description'=>$description);
                        $readingAreaSummary=true;
                        continue;
                    }
                    if($readingAreaSummary)throw new DomainException('Hoja '.$source[0].', fila '.$n.'. Mueve esta fila de locaciones antes del resumen de áreas.');
                    if(max($headerColumns,count($row))<5)throw new DomainException('Hoja '.$source[0].', columna E. Falta la columna AbsEntry en el formato de Locaciones.');
                    $r = [
                        'plant' => $this->text($row, $source, 0, 'la planta'),
                        'area' => $this->text($row, $source, 1, 'el área'),
                        'wh' => $this->text($row, $source, 2, 'el almacén'),
                        'location' => $this->text($row, $source, 3, 'la locación'),
                        'plataforma' => $this->text($row, $source, 4, 'AbsEntry', 20),
                        'area_description' => $this->text($row, $source, 5, 'la descripción de área'),
                    ];
                    if ($r['wh'] === '') throw $this->missingValue($row, $source, 2, 'el almacén');
                    if ($r['location'] === '') throw $this->missingValue($row, $source, 3, 'la locación');
                    $warehouses[mb_strtolower($r['wh'])]=true;
                } elseif($kind==='rawtype') {
                    if(count($row)<4)throw $this->cellError($source, 3, 'Falta la columna GENERAL en esta fila de Type Raw.');
                    $r = [
                        'material' => $this->text($row, $source, 0, 'el material'),
                        'material2' => $this->text($row, $source, 1, 'Material2'),
                        'type_raw' => $this->text($row, $source, 2, 'Type Raw'),
                        'general' => $this->text($row, $source, 3, 'General'),
                    ];
                    if ($r['material'] === '') throw $this->missingValue($row, $source, 0, 'el material');
                } else throw new DomainException('Tipo de importación desconocido.');
                $rows[]=$r;
            }
        } catch(DomainException $e) { throw $e; }
        catch(Throwable $e) { throw new DomainException('No se pudo leer el XLSX. Revisa que el archivo abra en Excel y conserve el formato de la plantilla.'); }
        finally { $reader->close(); }
        if(!$rows)throw new DomainException('La hoja activa no contiene registros para importar.');
        return $rows;
    }
}
