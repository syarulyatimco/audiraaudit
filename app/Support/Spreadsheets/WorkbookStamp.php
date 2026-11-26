<?php

namespace App\Support\Spreadsheets;

use ZipArchive;

/**
 * Writes AUDIRA identifiers into the custom document properties (docProps/custom.xml) of an .xlsx
 * copy handed to Excel (ADR-054). The add-in reads them back with workbook.properties.custom so a
 * workbook opened in a new Excel window still knows which AUDIRA document and version it came from.
 *
 * Only the copy sent to Excel is stamped; the stored evidence version is never modified. If the file
 * is not a readable Open XML package the original bytes are returned unchanged and the add-in falls
 * back to asking the user which document to save to.
 */
class WorkbookStamp
{
    private const NS_CUSTOM = 'http://schemas.openxmlformats.org/officeDocument/2006/custom-properties';

    private const NS_VT = 'http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes';

    private const REL_CUSTOM = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/custom-properties';

    private const CT_CUSTOM = 'application/vnd.openxmlformats-officedocument.custom-properties+xml';

    private const FMTID = '{D5CDD505-2E9C-101B-9397-08002B2CF9AE}';

    /**
     * @param  array<string, string>  $properties  name => value (names prefixed "Audira")
     */
    public function stamp(string $bytes, array $properties): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'awb');
        file_put_contents($tmp, $bytes);

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp) !== true) {
                return $bytes;
            }
            $types = $zip->getFromName('[Content_Types].xml');
            $rels = $zip->getFromName('_rels/.rels');
            if ($types === false || $rels === false || $zip->locateName('xl/workbook.xml') === false) {
                $zip->close();

                return $bytes;
            }

            $customPath = $this->customPartPath($rels) ?? 'docProps/custom.xml';
            $existing = $zip->getFromName($customPath);
            $custom = $this->mergeProperties($existing === false ? null : $existing, $properties);
            if ($custom === null) {
                $zip->close();

                return $bytes;
            }

            $zip->addFromString($customPath, $custom);
            $zip->addFromString('[Content_Types].xml', $this->ensureContentType($types, '/'.$customPath));
            $zip->addFromString('_rels/.rels', $this->ensureRelationship($rels, $customPath));
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string, string> custom properties of a workbook (used by tests and diagnostics) */
    public function read(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'awb');
        file_put_contents($tmp, $bytes);
        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp) !== true) {
                return [];
            }
            $rels = $zip->getFromName('_rels/.rels');
            $xml = $zip->getFromName(($rels !== false ? $this->customPartPath($rels) : null) ?? 'docProps/custom.xml');
            $zip->close();
            if ($xml === false) {
                return [];
            }
            $doc = $this->load($xml);
            $out = [];
            foreach ($doc?->getElementsByTagNameNS(self::NS_CUSTOM, 'property') ?? [] as $p) {
                $out[$p->getAttribute('name')] = trim($p->textContent);
            }

            return $out;
        } finally {
            @unlink($tmp);
        }
    }

    private function customPartPath(string $relsXml): ?string
    {
        $doc = $this->load($relsXml);
        foreach ($doc?->getElementsByTagName('Relationship') ?? [] as $rel) {
            if ($rel->getAttribute('Type') === self::REL_CUSTOM) {
                return ltrim($rel->getAttribute('Target'), '/');
            }
        }

        return null;
    }

    /** @param  array<string, string>  $properties */
    private function mergeProperties(?string $existing, array $properties): ?string
    {
        $doc = $existing !== null ? $this->load($existing) : null;
        if ($existing !== null && $doc === null) {
            return null; // unreadable part: leave the workbook alone
        }
        if ($doc === null) {
            $doc = new \DOMDocument('1.0', 'UTF-8');
            $root = $doc->createElementNS(self::NS_CUSTOM, 'Properties');
            $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:vt', self::NS_VT);
            $doc->appendChild($root);
        }
        $root = $doc->documentElement;

        $maxPid = 1;
        $byName = [];
        foreach (iterator_to_array($root->getElementsByTagNameNS(self::NS_CUSTOM, 'property')) as $p) {
            $maxPid = max($maxPid, (int) $p->getAttribute('pid'));
            $byName[$p->getAttribute('name')] = $p;
        }

        foreach ($properties as $name => $value) {
            if (isset($byName[$name])) {
                $root->removeChild($byName[$name]);
            }
            $p = $doc->createElementNS(self::NS_CUSTOM, 'property');
            $p->setAttribute('fmtid', self::FMTID);
            $p->setAttribute('pid', (string) ++$maxPid); // pids start at 2
            $p->setAttribute('name', $name);
            $v = $doc->createElementNS(self::NS_VT, 'vt:lpwstr');
            $v->appendChild($doc->createTextNode($value));
            $p->appendChild($v);
            $root->appendChild($p);
        }

        return $doc->saveXML();
    }

    private function ensureContentType(string $typesXml, string $partName): string
    {
        $doc = $this->load($typesXml);
        if (! $doc) {
            return $typesXml;
        }
        foreach ($doc->getElementsByTagName('Override') as $o) {
            if (strcasecmp($o->getAttribute('PartName'), $partName) === 0) {
                return $typesXml;
            }
        }
        $o = $doc->createElementNS($doc->documentElement->namespaceURI, 'Override');
        $o->setAttribute('PartName', $partName);
        $o->setAttribute('ContentType', self::CT_CUSTOM);
        $doc->documentElement->appendChild($o);

        return $doc->saveXML();
    }

    private function ensureRelationship(string $relsXml, string $target): string
    {
        $doc = $this->load($relsXml);
        if (! $doc) {
            return $relsXml;
        }
        $ids = [];
        foreach ($doc->getElementsByTagName('Relationship') as $rel) {
            if ($rel->getAttribute('Type') === self::REL_CUSTOM) {
                return $relsXml;
            }
            $ids[] = $rel->getAttribute('Id');
        }
        $n = 1;
        while (in_array('rIdAudira'.$n, $ids, true)) {
            $n++;
        }
        $rel = $doc->createElementNS($doc->documentElement->namespaceURI, 'Relationship');
        $rel->setAttribute('Id', 'rIdAudira'.$n);
        $rel->setAttribute('Type', self::REL_CUSTOM);
        $rel->setAttribute('Target', $target);
        $doc->documentElement->appendChild($rel);

        return $doc->saveXML();
    }

    /** Parse untrusted package XML without network access or entity expansion. */
    private function load(string $xml): ?\DOMDocument
    {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $doc = new \DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $ok ? $doc : null;
    }
}
