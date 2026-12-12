<?php

use Illuminate\Support\Facades\Storage;
use Umutcangungormus\LaravelImportExport\Services\FileReaderService;

/**
 * Cells written as inline strings (t="inlineStr", text in <is><t>) used to be read as null: the
 * header row of a file produced by openpyxl, Google Sheets or many exporters matched no column
 * until the file was re-saved in Excel (which converts them to shared strings).
 */
function inlineStringXlsx(string $sheetData): string
{
    $path = tempnam(sys_get_temp_dir(), 'inl').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1"><si><t>Paylaşılan</t></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetData.'</sheetData></worksheet>');
    $zip->close();

    return $path;
}

function putInlineFixture(string $sheetData): void
{
    $path = inlineStringXlsx($sheetData);
    Storage::disk('local')->put('imports/inline.xlsx', file_get_contents($path));
    @unlink($path);
}

beforeEach(function () {
    Storage::fake('local');
});

it('reads inline string headers', function () {
    putInlineFixture(
        '<row r="1"><c r="A1" t="inlineStr"><is><t>Ad Soyad</t></is></c><c r="B1" t="inlineStr"><is><t>E-Posta</t></is></c><c r="C1" t="s"><v>0</v></c></row>'
    );

    expect((new FileReaderService)->readHeaders('imports/inline.xlsx', 'local', headerRow: 1))
        ->toBe(['Ad Soyad', 'E-Posta', 'Paylaşılan']);
});

it('reads inline string data with rich text runs, preserved spaces and numbers', function () {
    putInlineFixture(
        '<row r="1"><c r="A1" t="inlineStr"><is><t>ad</t></is></c><c r="B1" t="inlineStr"><is><t>not</t></is></c><c r="C1" t="inlineStr"><is><t>adet</t></is></c><c r="D1" t="inlineStr"><is><t>bos</t></is></c></row>'
        .'<row r="2"><c r="A2" t="inlineStr"><is><r><t>Şule </t></r><r><rPr><b/></rPr><t>Yılmaz</t></r><rPh sb="0" eb="1"><t>ignored</t></rPh></is></c>'
        .'<c r="B2" t="inlineStr"><is><t xml:space="preserve">  iki boşluk</t></is></c><c r="C2"><v>42</v></c><c r="D2" t="inlineStr"><is><t/></is></c></row>'
    );

    $rows = [];
    (new FileReaderService)->readChunks(
        filePath: 'imports/inline.xlsx',
        disk: 'local',
        headers: ['ad', 'not', 'adet', 'bos'],
        headerRow: 1,
        chunkSize: 10,
        callback: function (array $chunk) use (&$rows) {
            foreach ($chunk as $row) {
                $rows[] = $row['data'];
            }
        },
    );

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['ad'])->toBe('Şule Yılmaz')
        ->and($rows[0]['not'])->toBe('  iki boşluk')
        ->and((string) $rows[0]['adet'])->toBe('42')
        ->and($rows[0]['bos'])->toBeNull();
});
