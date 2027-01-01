<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * Lines of text that form rows with common columns.
 */
final class TextTable
{
    /**
     * @param list<array<int, non-empty-list<PositionedText>>> $rows Text by zero-based
     *     column; empty cells are left out
     */
    public function __construct(
        private readonly array $rows,
        private readonly int $columnCount,
    ) {}

    public function getRowCount(): int
    {
        return count($this->rows);
    }

    public function getColumnCount(): int
    {
        return $this->columnCount;
    }

    /**
     * Get the text of a cell with its positions and fonts.
     *
     * @param int $row Zero-based row
     * @param int $column Zero-based column
     * @return list<PositionedText> Empty for a cell without text
     */
    public function getCell(int $row, int $column): array
    {
        return $this->rows[$row][$column] ?? [];
    }

    public function getCellText(int $row, int $column): string
    {
        return TextLine::join($this->getCell($row, $column));
    }

    /**
     * @return list<list<string>> Cell texts by row
     */
    public function toArray(): array
    {
        $table = [];
        for ($row = 0; $row < count($this->rows); $row++) {
            $cells = [];
            for ($column = 0; $column < $this->columnCount; $column++) {
                $cells[] = $this->getCellText($row, $column);
            }
            $table[] = $cells;
        }

        return $table;
    }
}
