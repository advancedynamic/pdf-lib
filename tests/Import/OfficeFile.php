<?php

declare(strict_types=1);

namespace PdfLib\Tests\Import;

use PdfLib\Tests\Support\TestOutput;

/**
 * Writes small Office files from XML fragments.
 */
final class OfficeFile
{
    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    private const S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    private const P = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"';
    private const R = 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private static int $count = 0;

    /**
     * @param array<string, string> $parts Content by part name
     */
    public static function write(array $parts): string
    {
        $path = TestOutput::directory('office') . '/file' . ++self::$count . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    /**
     * @param array<string, string> $parts
     */
    public static function docx(string $body, array $parts = [], string $styles = ''): string
    {
        return self::write([
            'word/document.xml' => '<w:document ' . self::W . ' ' . self::R . "><w:body>$body</w:body></w:document>",
            'word/styles.xml' => '<w:styles ' . self::W . ">$styles</w:styles>",
            ...$parts,
        ]);
    }

    public static function numbering(string $content): string
    {
        return '<w:numbering ' . self::W . ">$content</w:numbering>";
    }

    /**
     * @param string $rows Rows of the only sheet
     * @param array<string, string> $parts
     */
    public static function xlsx(string $rows, array $parts = []): string
    {
        return self::write([
            'xl/workbook.xml' => self::workbook('<sheet name="Sheet" sheetId="1" r:id="rId1"/>'),
            'xl/_rels/workbook.xml.rels' => self::relationships(['rId1' => 'worksheet|worksheets/sheet1.xml']),
            'xl/worksheets/sheet1.xml' => self::sheet($rows),
            ...$parts,
        ]);
    }

    public static function workbook(string $sheets): string
    {
        return '<workbook ' . self::S . ' ' . self::R . "><sheets>$sheets</sheets></workbook>";
    }

    /**
     * @param string $formats Elements numFmts and cellXfs
     */
    public static function xlsxStyles(string $formats): string
    {
        return '<styleSheet ' . self::S . ">$formats</styleSheet>";
    }

    public static function sheet(string $rows): string
    {
        return '<worksheet ' . self::S . "><sheetData>$rows</sheetData></worksheet>";
    }

    public static function sharedStrings(string $items): string
    {
        return '<sst ' . self::S . ">$items</sst>";
    }

    /**
     * @param list<string> $slides Content of the spTree elements
     * @param array<string, string> $parts
     */
    public static function pptx(array $slides, array $parts = [], string $size = '<p:sldSz cx="9144000" cy="6858000"/>'): string
    {
        $files = $targets = [];
        $list = '';
        foreach ($slides as $index => $shapes) {
            // Names in reversed order, so only the relationships are right
            $name = 'slides/slide' . (count($slides) - $index) . '.xml';
            $files["ppt/$name"] = self::slide($shapes);
            $targets["rId$index"] = $name;
            $list .= '<p:sldId id="' . (256 + $index) . "\" r:id=\"rId$index\"/>";
        }

        return self::write([
            'ppt/presentation.xml' => '<p:presentation ' . self::P . ' ' . self::R . "><p:sldIdLst>$list</p:sldIdLst>$size</p:presentation>",
            'ppt/_rels/presentation.xml.rels' => self::relationships($targets),
            ...$files,
            ...$parts,
        ]);
    }

    /**
     * @param string $root "sld", "sldLayout" or "sldMaster"
     */
    public static function slide(string $shapes, string $root = 'sld', string $background = '', string $after = ''): string
    {
        return "<p:$root " . self::P . ' ' . self::R . "><p:cSld>$background<p:spTree>$shapes</p:spTree></p:cSld>$after</p:$root>";
    }

    /**
     * @param array<string, string> $targets Targets by id, with an optional "type|" in front
     */
    public static function relationships(array $targets): string
    {
        $xml = '';
        foreach ($targets as $id => $target) {
            $parts = explode('|', $target);
            $type = count($parts) === 2 ? $parts[0] : 'other';
            $xml .= "<Relationship Id=\"$id\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/$type\""
                . ' Target="' . $parts[count($parts) - 1] . '"/>';
        }

        return "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">$xml</Relationships>";
    }
}
