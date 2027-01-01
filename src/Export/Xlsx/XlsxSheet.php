<?php

declare(strict_types=1);

namespace PdfLib\Export\Xlsx;

use PdfLib\Export\Xml;

/**
 * Represents a worksheet in an XLSX file.
 */
class XlsxSheet
{
    public const STYLE_BOLD = 1;

    /** Number shown with two decimals. */
    public const STYLE_TWO_DECIMALS = 2;

    /** Text that stays text when the cell is edited, even if it starts with "=". */
    public const STYLE_TEXT = 3;

    private const MAX_ROW = 1048576;
    private const MAX_COLUMN = 16384;
    private const MAX_TEXT_LENGTH = 32767;

    private string $name;
    private XlsxWriter $writer;

    /** @var array<int, array<int, array{value: mixed, type: string, style: int}>> */
    private array $cells = [];

    /** @var array<int, float> Column widths */
    private array $columnWidths = [];

    /** @var array<int, float> Row heights */
    private array $rowHeights = [];

    private int $maxRow = 0;
    private int $maxCol = 0;

    public function __construct(string $name, XlsxWriter $writer)
    {
        $this->name = $name;
        $this->writer = $writer;
    }

    /**
     * Get sheet name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Set cell value.
     *
     * A string that starts with "=" becomes a formula. Use setText() for text
     * from an untrusted source. A string is stored as a number only if the
     * number looks the same, so "00123" and long identifiers stay text.
     *
     * @param int $row Row number (1-based)
     * @param int $col Column number (1-based)
     * @param mixed $value Cell value
     * @throws \InvalidArgumentException If Excel cannot store the value or has no such cell
     */
    public function setCell(int $row, int $col, mixed $value, int $style = 0): self
    {
        return $this->store($row, $col, $value, $this->getCellType($value), $style);
    }

    /**
     * Set a cell to text that is never read as a formula or a number.
     *
     * @param int $row Row number (1-based)
     * @param int $col Column number (1-based)
     * @throws \InvalidArgumentException If the text is too long or there is no such cell
     */
    public function setText(int $row, int $col, string $text, int $style = 0): self
    {
        if ($style === 0 && preg_match('/^[=+\-@]/', $text) === 1) {
            $style = self::STYLE_TEXT;
        }

        return $this->store($row, $col, $text, $text === '' ? 'empty' : 'string', $style);
    }

    private function store(int $row, int $col, mixed $value, string $type, int $style): self
    {
        if ($row < 1 || $row > self::MAX_ROW || $col < 1 || $col > self::MAX_COLUMN) {
            throw new \InvalidArgumentException("Cell does not exist: row $row, column $col");
        }
        if ($type === 'string' && is_string($value) && strlen($value) > self::MAX_TEXT_LENGTH
            && (int) preg_match_all('/./su', $value) > self::MAX_TEXT_LENGTH) {
            throw new \InvalidArgumentException(
                'A cell cannot hold more than ' . self::MAX_TEXT_LENGTH . ' characters',
            );
        }

        $this->cells[$row][$col] = [
            'value' => $value,
            'type' => $type,
            'style' => $style,
        ];

        $this->maxRow = max($this->maxRow, $row);
        $this->maxCol = max($this->maxCol, $col);

        return $this;
    }

    /**
     * Set cell by address (e.g., "A1", "B2").
     */
    public function setCellByAddress(string $address, mixed $value, int $style = 0): self
    {
        [$col, $row] = $this->parseAddress($address);

        return $this->setCell($row, $col, $value, $style);
    }

    /**
     * Set a row of data.
     *
     * @param int $row Row number (1-based)
     * @param array<mixed> $data Array of values
     */
    public function setRow(int $row, array $data, int $style = 0): self
    {
        $col = 1;
        foreach ($data as $value) {
            $this->setCell($row, $col, $value, $style);
            $col++;
        }

        return $this;
    }

    /**
     * Add a row of data at the next available row.
     *
     * @param array<mixed> $data Array of values
     */
    public function addRow(array $data, int $style = 0): self
    {
        return $this->setRow($this->maxRow + 1, $data, $style);
    }

    /**
     * Set column width.
     *
     * @param int $col Column number (1-based)
     * @param float $width Width in characters
     */
    public function setColumnWidth(int $col, float $width): self
    {
        $this->columnWidths[$col] = $width;

        return $this;
    }

    /**
     * Fit the column widths to the content of all rows with more than one cell.
     *
     * Widths are estimated from the number of characters.
     */
    public function autoSizeColumns(float $maximum = 60.0): self
    {
        $lengths = [];
        foreach ($this->cells as $cells) {
            if (count($cells) < 2) {
                continue;
            }
            foreach ($cells as $column => $cell) {
                $text = is_scalar($cell['value']) ? (string) $cell['value'] : '';
                $length = (int) preg_match_all('/./su', $text);
                $lengths[$column] = max($lengths[$column] ?? 0, $length);
            }
        }

        foreach ($lengths as $column => $length) {
            $this->columnWidths[$column] = max(9.0, min($maximum, $length + 2.0));
        }

        return $this;
    }

    /**
     * Set row height.
     *
     * @param int $row Row number (1-based)
     * @param float $height Height in points
     */
    public function setRowHeight(int $row, float $height): self
    {
        $this->rowHeights[$row] = $height;

        return $this;
    }

    /**
     * Convert sheet to XML.
     *
     * @param bool $selected Whether this is the sheet shown first
     */
    public function toXml(bool $selected = true): string
    {
        $tabSelected = $selected ? ' tabSelected="1"' : '';
        $dimension = $this->getDimensionRef();
        $cols = $this->getColumnsXml();
        $rows = $this->getRowsXml();

        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <dimension ref="{$dimension}"/>
    <sheetViews>
        <sheetView{$tabSelected} workbookViewId="0"/>
    </sheetViews>
    <sheetFormatPr defaultRowHeight="15"/>
{$cols}    <sheetData>
{$rows}    </sheetData>
</worksheet>
XML;

        return $xml;
    }

    /**
     * Get dimension reference (e.g., "A1:D10").
     */
    private function getDimensionRef(): string
    {
        if ($this->maxRow === 0 || $this->maxCol === 0) {
            return 'A1';
        }

        return 'A1:' . $this->columnToLetter($this->maxCol) . $this->maxRow;
    }

    /**
     * Get columns XML.
     */
    private function getColumnsXml(): string
    {
        if (empty($this->columnWidths)) {
            return '';
        }

        $cols = "    <cols>\n";

        ksort($this->columnWidths);
        foreach ($this->columnWidths as $col => $width) {
            $cols .= "        <col min=\"{$col}\" max=\"{$col}\" width=\"{$width}\" customWidth=\"1\"/>\n";
        }

        $cols .= "    </cols>\n";

        return $cols;
    }

    /**
     * Get rows XML.
     */
    private function getRowsXml(): string
    {
        $xml = '';

        ksort($this->cells);
        foreach ($this->cells as $row => $cells) {
            $rowHeight = isset($this->rowHeights[$row])
                ? ' ht="' . $this->rowHeights[$row] . '" customHeight="1"'
                : '';

            $xml .= "        <row r=\"{$row}\"{$rowHeight}>\n";

            ksort($cells);
            foreach ($cells as $col => $cell) {
                $xml .= $this->getCellXml($row, $col, $cell);
            }

            $xml .= "        </row>\n";
        }

        return $xml;
    }

    /**
     * Get cell XML.
     *
     * @param array{value: mixed, type: string, style: int} $cell
     */
    private function getCellXml(int $row, int $col, array $cell): string
    {
        $ref = $this->columnToLetter($col) . $row;
        $style = $cell['style'] > 0 ? ' s="' . $cell['style'] . '"' : '';
        $value = $cell['value'];
        $type = $cell['type'];

        switch ($type) {
            case 'string':
                $stringIndex = $this->writer->getSharedStringIndex(is_scalar($value) || $value instanceof \Stringable
                    ? (string) $value
                    : '');
                return "            <c r=\"{$ref}\" t=\"s\"{$style}><v>{$stringIndex}</v></c>\n";

            case 'number':
                // json_encode() writes floats with all digits that matter.
                $number = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
                return "            <c r=\"{$ref}\"{$style}><v>{$number}</v></c>\n";

            case 'boolean':
                $val = $value === true ? '1' : '0';
                return "            <c r=\"{$ref}\" t=\"b\"{$style}><v>{$val}</v></c>\n";

            case 'formula':
                $formula = Xml::escape(is_string($value) ? substr($value, 1) : '');
                return "            <c r=\"{$ref}\"{$style}><f>{$formula}</f></c>\n";

            default:
                return "            <c r=\"{$ref}\"{$style}/>\n";
        }
    }

    /**
     * Determine cell type from value.
     */
    private function getCellType(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'empty';
        }

        if (is_bool($value)) {
            return 'boolean';
        }

        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value)
                ? 'number'
                : throw new \InvalidArgumentException('A cell cannot hold an infinite or undefined number');
        }

        if (is_string($value)) {
            return match (true) {
                strlen($value) > 1 && $value[0] === '=' => 'formula',
                self::isPlainNumber($value) => 'number',
                default => 'string',
            };
        }

        return $value instanceof \Stringable
            ? 'string'
            : throw new \InvalidArgumentException('Unsupported cell value: ' . get_debug_type($value));
    }

    /**
     * Check if text is a number that Excel shows in the same way.
     *
     * Excel keeps 15 digits. Leading zeros, a plus sign, an exponent and
     * trailing zeros would be lost.
     */
    public static function isPlainNumber(string $text): bool
    {
        return preg_match('/^(?!-0$)-?(0|[1-9]\d*)(\.\d*[1-9])?$/D', $text) === 1
            && strlen(str_replace(['-', '.'], '', $text)) <= 15;
    }

    /**
     * Convert column number to letter (1 = A, 26 = Z, 27 = AA).
     */
    private function columnToLetter(int $col): string
    {
        $letter = '';

        while ($col > 0) {
            $col--;
            $letter = chr(($col % 26) + 65) . $letter;
            $col = (int) ($col / 26);
        }

        return $letter;
    }

    /**
     * Parse cell address (e.g., "A1") to [col, row].
     *
     * @return array{int, int}
     */
    private function parseAddress(string $address): array
    {
        if (!preg_match('/^([A-Z]{1,3})(\d{1,7})$/D', strtoupper($address), $matches)) {
            throw new \InvalidArgumentException("Invalid cell address: $address");
        }

        $col = 0;
        $letters = $matches[1];
        $len = strlen($letters);

        for ($i = 0; $i < $len; $i++) {
            $col = $col * 26 + (ord($letters[$i]) - 64);
        }

        return [$col, (int) $matches[2]];
    }
}
