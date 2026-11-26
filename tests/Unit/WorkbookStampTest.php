<?php

namespace Tests\Unit;

use App\Support\Spreadsheets\WorkbookStamp;
use App\Support\Spreadsheets\XlsxWriter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** ADR-054: AUDIRA ids written to custom document properties of the copy sent to Excel. */
class WorkbookStampTest extends TestCase
{
    private function workbook(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wb').'.xlsx';
        (new XlsxWriter)->write($path, 'Lead', ['Account', 'Balance'], [['Cash', '10.00']]);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    public function test_stamps_and_overwrites_properties_without_touching_cells(): void
    {
        $stamp = new WorkbookStamp;
        $once = $stamp->stamp($this->workbook(), ['AudiraDocument' => 'doc-1', 'AudiraVersion' => 'v-1']);
        $twice = $stamp->stamp($once, ['AudiraVersion' => 'v-2']);

        $this->assertSame(['AudiraDocument' => 'doc-1', 'AudiraVersion' => 'v-2'], $stamp->read($twice));

        $path = tempnam(sys_get_temp_dir(), 'wb');
        file_put_contents($path, $twice);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertStringContainsString('/docProps/custom.xml', (string) $zip->getFromName('[Content_Types].xml'));
        $this->assertSame(1, substr_count((string) $zip->getFromName('_rels/.rels'), 'custom-properties'));
        $this->assertStringContainsString('Cash', (string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        @unlink($path);
    }

    public function test_values_are_xml_escaped(): void
    {
        $stamp = new WorkbookStamp;
        $out = $stamp->stamp($this->workbook(), ['AudiraTitle' => 'A&B <Ltd> "quoted"']);
        $this->assertSame('A&B <Ltd> "quoted"', $stamp->read($out)['AudiraTitle']);
    }

    public function test_non_packages_and_hostile_xml_are_returned_unchanged(): void
    {
        $stamp = new WorkbookStamp;
        $this->assertSame('plain text', $stamp->stamp('plain text', ['AudiraDocument' => 'x']));

        // A package whose custom part declares a DOCTYPE (XXE attempt) is left alone.
        $path = tempnam(sys_get_temp_dir(), 'wb');
        file_put_contents($path, $this->workbook());
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('docProps/custom.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><Properties>&e;</Properties>');
        $rels = (string) $zip->getFromName('_rels/.rels');
        $zip->addFromString('_rels/.rels', str_replace('</Relationships>', '<Relationship Id="rX" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/custom-properties" Target="docProps/custom.xml"/></Relationships>', $rels));
        $zip->close();
        $hostile = (string) file_get_contents($path);
        @unlink($path);

        $this->assertSame($hostile, $stamp->stamp($hostile, ['AudiraDocument' => 'x']));
        $this->assertSame([], $stamp->read($hostile));
    }
}
