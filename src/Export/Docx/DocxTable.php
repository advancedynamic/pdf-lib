<?php

declare(strict_types=1);

namespace PdfLib\Export\Docx;

/**
 * Represents a table in a DOCX document.
 */
final class DocxTable
{
    /** @var list<list<DocxParagraph>> */
    private array $rows = [];

    /**
     * Add a row.
     *
     * @param array<DocxParagraph> $cells One paragraph per cell
     */
    public function addRow(array $cells): self
    {
        $this->rows[] = array_values($cells);

        return $this;
    }

    /**
     * Convert to OOXML.
     */
    public function toXml(): string
    {
        $columnCount = max([0, ...array_map('count', $this->rows)]);
        if ($columnCount === 0) {
            return '';
        }

        $xml = '        <w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $xml .= "<w:{$side} w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"auto\"/>";
        }
        $width = intdiv(9000, $columnCount);
        $xml .= '</w:tblBorders></w:tblPr><w:tblGrid>'
            . str_repeat("<w:gridCol w:w=\"{$width}\"/>", $columnCount) . "</w:tblGrid>\n";

        foreach ($this->rows as $row) {
            $xml .= '        <w:tr>';
            for ($column = 0; $column < $columnCount; $column++) {
                // Every cell has to contain a paragraph.
                $xml .= "<w:tc><w:tcPr><w:tcW w:w=\"{$width}\" w:type=\"dxa\"/></w:tcPr>\n"
                    . ($row[$column] ?? new DocxParagraph())->toXml() . '        </w:tc>';
            }
            $xml .= "</w:tr>\n";
        }

        // Without a paragraph between them, two tables would become one.
        return $xml . "        </w:tbl>\n" . (new DocxParagraph())->setSpacingAfter(0)->toXml();
    }
}
