<?php

declare(strict_types=1);

namespace PdfLib\Import\Xlsx;

use DOMElement;
use PdfLib\Html\ConversionException;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;
use XMLReader;

/**
 * Reads the values of the sheets in an XLSX file.
 *
 * Only cells with content are stored, so a far cell costs nothing.
 *
 * @internal
 */
final class XlsxReader
{
    private const MAX_ROW = 1_048_576;
    private const MAX_COLUMN = 16_384;

    private string $part;

    /** @var list<string>|null */
    private ?array $sharedStrings = null;

    /** @var array<int, string> Kind of number by style index: "date", "time", "datetime", "percent0" or "percent2" */
    private ?array $formats = null;

    private bool $uses1904 = false;
    private int $cells = 0;
    private int $textBytes = 0;

    public function __construct(
        private readonly OfficePackage $package,
        private readonly OfficeLimits $limits,
    ) {
        $this->part = $package->findTarget('', 'officeDocument') ?? 'xl/workbook.xml';
    }

    /**
     * Read sheets in the order of the workbook.
     *
     * @param array<int> $numbers Sheets to read, starting at 1, empty for all
     * @return list<array{name: string, rows: array<int, array<int, array{text: string, number: bool}>>}>
     */
    public function read(array $numbers): array
    {
        $workbook = $this->package->getDocument($this->part);
        if ($workbook === null) {
            throw new ConversionException('Invalid XLSX file: missing workbook.xml');
        }
        foreach ($workbook->getElementsByTagNameNS('*', 'workbookPr') as $properties) {
            $this->uses1904 = in_array($properties->getAttribute('date1904'), ['1', 'true'], true);
        }

        $sheets = [];
        $number = 0;
        foreach ($workbook->getElementsByTagNameNS('*', 'sheet') as $sheet) {
            $number++;
            if ($numbers !== [] && !in_array($number, $numbers, true)) {
                continue;
            }

            $part = $this->getSheetPart($sheet, $number);
            if ($part === null) {
                // Chart sheets have no cells
                continue;
            }
            $sheets[] = ['name' => $sheet->getAttribute('name'), 'rows' => $this->readSheet($part)];
        }

        return $sheets;
    }

    /**
     * Get the path of a sheet. Only its relationship tells which file it is.
     */
    private function getSheetPart(DOMElement $sheet, int $number): ?string
    {
        $id = $sheet->getAttributeNS(OfficePackage::RELATIONSHIPS, 'id');
        if ($id === '') {
            return dirname($this->part) . "/worksheets/sheet$number.xml";
        }

        $relationship = $this->package->getRelationships($this->part)[$id] ?? null;
        if ($relationship === null || !$this->package->has($relationship['target'])) {
            throw new ConversionException('Sheet not found in the file: ' . $sheet->getAttribute('name'));
        }

        return in_array($relationship['type'], ['worksheet', ''], true) ? $relationship['target'] : null;
    }

    /**
     * @return array<int, array<int, array{text: string, number: bool}>> Cells with content by row and column
     */
    private function readSheet(string $part): array
    {
        $rows = [];
        $row = $column = 0;
        $type = $style = $value = $formula = $inline = '';
        $element = '';
        $inCell = $isPhonetic = false;

        foreach ($this->package->stream($part) ?? [] as $reader) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $reference = $reader->getAttribute('r') ?? '';
                        $row = $reference === '' ? $row + 1 : self::parseNumber($reference, self::MAX_ROW);
                        $column = 0;
                        break;

                    case 'c':
                        $reference = $reader->getAttribute('r') ?? '';
                        if ($reference === '') {
                            $column++;
                        } else {
                            [$column, $row] = self::parseReference($reference);
                        }
                        if ($column > self::MAX_COLUMN || $row > self::MAX_ROW) {
                            throw new ConversionException("Invalid cell position in $part");
                        }
                        $row = max($row, 1);
                        $type = $reader->getAttribute('t') ?? 'n';
                        $style = $reader->getAttribute('s') ?? '';
                        $value = $formula = $inline = $element = '';
                        $inCell = !$reader->isEmptyElement;
                        break;

                    case 'v':
                    case 'f':
                    case 't':
                        $element = $inCell && !$isPhonetic && !$reader->isEmptyElement ? $reader->localName : '';
                        break;

                    case 'rPh':
                        $isPhonetic = !$reader->isEmptyElement;
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $element = '';
                if ($reader->localName === 'rPh') {
                    $isPhonetic = false;
                } elseif ($reader->localName === 'c' && $inCell) {
                    $inCell = false;
                    $cell = $this->getCell($type, $style, $value, $formula, $inline);
                    if ($cell['text'] !== '') {
                        $rows[$row][$column] = $cell;
                        $this->count($cell['text']);
                    }
                } elseif ($reader->localName === 'sheetData') {
                    break;
                }
            } elseif ($element !== '' && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE], true)) {
                switch ($element) {
                    case 'v':
                        $value .= $reader->value;
                        break;
                    case 'f':
                        $formula .= $reader->value;
                        break;
                    case 't':
                        $inline .= $reader->value;
                        break;
                }
            }
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array{text: string, number: bool}
     */
    private function getCell(string $type, string $style, string $value, string $formula, string $inline): array
    {
        $isNumber = false;
        $text = match ($type) {
            's' => $this->getSharedString($value),
            'b' => $value === '' ? '' : (in_array(trim($value), ['1', 'true'], true) ? 'TRUE' : 'FALSE'),
            'inlineStr' => $inline,
            'str', 'e', 'd' => $value,
            default => null,
        };
        if ($text === null) {
            $isNumber = is_numeric(trim($value));
            $text = $isNumber ? $this->formatNumber(trim($value), $style) : $value;
        }
        if ($text === '' && $formula !== '') {
            // Never calculated, so show what it is
            $text = '=' . $formula;
        }

        return ['text' => $text, 'number' => $isNumber];
    }

    private function getSharedString(string $index): string
    {
        $this->sharedStrings ??= $this->readSharedStrings();

        return $this->sharedStrings[(int) $index] ?? '';
    }

    /**
     * @return list<string>
     */
    private function readSharedStrings(): array
    {
        $part = $this->package->findTarget($this->part, 'sharedStrings') ?? dirname($this->part) . '/sharedStrings.xml';
        $strings = [];
        $text = '';
        $inText = $isPhonetic = false;

        foreach ($this->package->stream($part) ?? [] as $reader) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $text = '';
                    if ($reader->isEmptyElement) {
                        $strings[] = '';
                    }
                } elseif ($reader->localName === 't') {
                    $inText = !$isPhonetic && !$reader->isEmptyElement;
                } elseif ($reader->localName === 'rPh') {
                    $isPhonetic = !$reader->isEmptyElement;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si') {
                    $strings[] = $text;
                    if (count($strings) > $this->limits->maxXmlNodes) {
                        throw new ConversionException('The file has too many texts, see OfficeLimits');
                    }
                } elseif ($reader->localName === 't') {
                    $inText = false;
                } elseif ($reader->localName === 'rPh') {
                    $isPhonetic = false;
                }
            } elseif ($inText) {
                $text .= $reader->value;
            }
        }

        return $strings;
    }

    /**
     * Show a number like a spreadsheet does, for dates, times and percentages.
     * Other formats are not applied.
     */
    private function formatNumber(string $value, string $style): string
    {
        $this->formats ??= $this->readFormats();
        $number = (float) $value;
        if (!is_finite($number)) {
            return $value;
        }
        $format = $style === '' ? '' : $this->formats[(int) $style] ?? '';

        if (str_starts_with($format, 'percent')) {
            return number_format($number * 100, (int) substr($format, 7), '.', '') . '%';
        }
        // The last day is 9999-12-31
        if ($format !== '' && $number >= 0 && $number < 2_958_466 - ($this->uses1904 ? 1462 : 0)) {
            return $this->formatDate($number, $format);
        }

        // Binary fractions like 0.30000000000000004 are written in full
        return preg_match('/^-?\d+$/D', $value) === 1
            ? $value
            : str_replace([localeconv()['decimal_point'], '.0E'], ['.', 'E'], sprintf('%.15G', $number));
    }

    private function formatDate(float $number, string $format): string
    {
        $days = (int) floor($number);
        $seconds = (int) round(($number - $days) * 86400);
        if ($seconds === 86400) {
            $days++;
            $seconds = 0;
        }
        $time = sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60)
            . ($seconds % 60 > 0 ? sprintf(':%02d', $seconds % 60) : '');
        if ($format === 'time' && $days === 0) {
            return $time;
        }

        if ($this->uses1904) {
            $days += 1462;
        } elseif ($days < 60) {
            // Excel counts a day that did not exist, 1900-02-29
            $days++;
        }
        $date = (new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC')))->modify("+$days days")->format('Y-m-d');

        return $format === 'date' && $seconds === 0 ? $date : "$date $time";
    }

    /**
     * @return array<int, string>
     */
    private function readFormats(): array
    {
        $part = $this->package->findTarget($this->part, 'styles') ?? dirname($this->part) . '/styles.xml';
        $document = $this->package->getDocument($part);
        if ($document === null) {
            return [];
        }

        $custom = [];
        foreach ($document->getElementsByTagNameNS('*', 'numFmt') as $node) {
            $custom[(int) $node->getAttribute('numFmtId')] = self::classifyFormat($node->getAttribute('formatCode'));
        }

        $formats = [];
        $cellFormats = $document->getElementsByTagNameNS('*', 'cellXfs')->item(0);
        foreach ($cellFormats?->childNodes ?? [] as $node) {
            if (!$node instanceof DOMElement || $node->localName !== 'xf') {
                continue;
            }
            $id = (int) $node->getAttribute('numFmtId');
            $formats[] = match (true) {
                $id === 9 => 'percent0',
                $id === 10 => 'percent2',
                $id >= 14 && $id <= 17 => 'date',
                $id === 22 => 'datetime',
                ($id >= 18 && $id <= 21) || ($id >= 45 && $id <= 47) => 'time',
                default => $custom[$id] ?? '',
            };
        }

        return $formats;
    }

    private static function classifyFormat(string $code): string
    {
        // Only the first section, without quoted text, escapes, colors and currencies
        $code = preg_replace('/"[^"]*"|\\\\.|_.|\*.|\[(?!h+\]|m+\]|s+\])[^\]]*\]/i', '', $code) ?? '';
        $code = strtolower(explode(';', $code)[0]);
        if (str_contains($code, 'general')) {
            return '';
        }

        $hasDate = preg_match('/[yd]/', $code) === 1 || (str_contains($code, 'm') && preg_match('/[hs:]/', $code) !== 1);
        $hasTime = preg_match('/[hs]/', $code) === 1;
        if ($hasDate || $hasTime) {
            return match (true) {
                $hasDate && $hasTime => 'datetime',
                $hasDate => 'date',
                default => 'time',
            };
        }
        if (str_contains($code, '%')) {
            preg_match('/\.([0#?]+)/', $code, $match);

            return 'percent' . min(10, strlen($match[1] ?? ''));
        }

        return '';
    }

    private function count(string $text): void
    {
        $this->textBytes += strlen($text);
        if (++$this->cells > $this->limits->maxCells) {
            throw new ConversionException("The workbook has more than {$this->limits->maxCells} cells");
        }
        if ($this->textBytes > $this->limits->maxTextBytes) {
            throw new ConversionException('The workbook has too much text, see OfficeLimits');
        }
    }

    /**
     * @return array{int, int} Column and row
     */
    private static function parseReference(string $reference): array
    {
        if (preg_match('/^\$?([A-Z]{1,3})\$?([1-9]\d{0,6})$/D', strtoupper($reference), $match) !== 1) {
            throw new ConversionException('Invalid cell reference: ' . substr($reference, 0, 50));
        }

        $column = 0;
        foreach (str_split($match[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }

        return [$column, (int) $match[2]];
    }

    private static function parseNumber(string $value, int $maximum): int
    {
        if (preg_match('/^[1-9]\d{0,6}$/D', $value) !== 1 || (int) $value > $maximum) {
            throw new ConversionException('Invalid row number: ' . substr($value, 0, 50));
        }

        return (int) $value;
    }
}
