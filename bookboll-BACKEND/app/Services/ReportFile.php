<?php

namespace App\Services;

/** The same ordered rows feed both formats. Only declared numeric fields are numbers. */
final class ReportFile
{
    public static function download(string $name, string $format, array $labels, array $numbers, iterable $rows)
    {
        $file = $name.'-'.now()->format('Y-m-d').'.'.$format;
        $numeric = array_map(fn($key)=>in_array($key,$numbers,true), array_keys($labels));
        $private = ['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];
        if ($format === 'csv') {
            return response()->streamDownload(function() use ($labels,$rows,$numeric) {
                $out = fopen('php://output','wb');
                fwrite($out,"\xEF\xBB\xBF");
                fputcsv($out,array_values($labels),',','"','');
                foreach ($rows as $row) {
                    foreach ($row as $i=>$value) {
                        if ($numeric[$i] && is_numeric($value)) continue;
                        // Some spreadsheet readers discard whitespace and invisible prefixes.
                        if (preg_match('/^[\s\p{Z}\p{C}]*[=+@＝＋＠\-－]/u',(string)$value)) $row[$i] = "'".$value;
                    }
                    fputcsv($out,$row,',','"','');
                }
                fclose($out);
            },$file,$private + ['Content-Type'=>'text/csv; charset=UTF-8']);
        }

        // Inline strings preserve IDs, phone prefixes and Unicode, and cannot execute as formulas.
        // Keep memory bounded even for reports that exceed the spreadsheet library's in-memory limit.
        $sheet = tmpfile();
        $ns = 'http://schemas.openxmlformats.org/';
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $write = function($s) use ($sheet) {
            if (fwrite($sheet,$s)!==strlen($s)) throw new \RuntimeException('Could not write workbook.');
        };
        $write('<worksheet xmlns="'.$ns.'spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="'.count($labels).'" width="24" customWidth="1"/></cols><sheetData>');
        $line = function($row,$header=false) use ($write,$numeric) {
            $write('<row>');
            foreach ($row as $i=>$cell) {
                if (!$header && $numeric[$i] && is_numeric($cell)) {
                    $write('<c t="n"><v>'.$cell.'</v></c>');
                } else {
                    $text = htmlspecialchars((string)$cell,ENT_XML1|ENT_DISALLOWED|ENT_SUBSTITUTE,'UTF-8');
                    $write('<c t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>');
                }
            }
            $write('</row>');
        };
        $line(array_values($labels),true);
        foreach ($rows as $row) $line($row);
        $write('</sheetData></worksheet>');
        fflush($sheet);
        $path = tempnam(sys_get_temp_dir(),'bb-report-');
        try {
            $zip = new \ZipArchive;
            abort_unless($zip->open($path,\ZipArchive::OVERWRITE)===true,500);
            $zip->addFromString('[Content_Types].xml','<Types xmlns="'.$ns.'package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="'.$mime.'sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="'.$mime.'worksheet+xml"/></Types>');
            $rels = fn($type,$target)=>'<Relationships xmlns="'.$ns.'package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'officeDocument/2006/relationships/'.$type.'" Target="'.$target.'"/></Relationships>';
            $zip->addFromString('_rels/.rels',$rels('officeDocument','xl/workbook.xml'));
            $zip->addFromString('xl/workbook.xml','<workbook xmlns="'.$ns.'spreadsheetml/2006/main" xmlns:r="'.$ns.'officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels',$rels('worksheet','worksheets/sheet1.xml'));
            $zip->addFile(stream_get_meta_data($sheet)['uri'],'xl/worksheets/sheet1.xml');
            abort_unless($zip->close(),500);
        } catch (\Throwable $e) {
            if (is_file($path)) unlink($path);
            throw $e;
        }
        return response()->streamDownload(function() use ($path) {
            try { readfile($path); } finally { unlink($path); }
        },$file,$private+['Content-Type'=>$mime.'sheet']);
    }
}
