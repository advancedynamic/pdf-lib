<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * Finds tables: lines below each other whose cells share the same columns.
 *
 * A column is the horizontal extent of all its cells, so cells may be aligned
 * to the left, to the right or to the center.
 *
 * @internal
 */
final class TableDetector
{
    /** Largest distance between two rows, in parts of the font size. */
    private const ROW_DISTANCE = 3.5;

    /** Overlap of two cells in different columns that is tolerated, in parts of the font size. */
    private const OVERLAP = 0.1;

    /** Largest distance between two parts of one column, in parts of the font size. */
    private const COLUMN_DISTANCE = 4.0;

    private const MAX_COLUMNS = 500;
    private const MAX_ROWS = 2000;

    /** @var list<TextLine|TextTable> */
    private array $blocks = [];

    /** @var list<array{TextLine, list<non-empty-list<PositionedText>>}> */
    private array $rows = [];

    /** @var list<array{float, float, array<int, true>}> Start, end and rows of each column */
    private array $columns = [];

    private function __construct() {}

    /**
     * Replace the lines that form tables.
     *
     * @param list<TextLine> $lines Lines from top to bottom
     * @param float|null $cellGap Distance in points that separates two cells; by default
     *     the font size
     * @return list<TextLine|TextTable>
     */
    public static function detect(array $lines, ?float $cellGap = null): array
    {
        $detector = new self();
        $cells = array_map(
            static fn(TextLine $line): array => self::splitCells($line, $cellGap),
            $lines,
        );

        foreach ($lines as $i => $line) {
            $detector->add($line, $cells[$i], $cells[$i + 1] ?? []);
        }
        $detector->finish();

        return $detector->blocks;
    }

    /**
     * Split a line at its wide gaps.
     *
     * @param float|null $cellGap Distance in points; by default the font size
     * @return non-empty-list<non-empty-list<PositionedText>>
     */
    public static function splitCells(TextLine $line, ?float $cellGap = null): array
    {
        $cells = [];
        $cell = [];
        $end = -INF;
        foreach ($line->runs as $run) {
            if ($cell !== [] && $run->x - $end >= ($cellGap ?? TextLayout::WIDE_GAP * $run->fontSize)) {
                $cells[] = $cell;
                $cell = [];
            }
            $cell[] = $run;
            $end = max($end, $run->x + $run->width);
        }
        $cells[] = $cell;

        return $cells;
    }

    /**
     * @param list<non-empty-list<PositionedText>> $cells
     * @param list<non-empty-list<PositionedText>> $nextCells
     */
    private function add(TextLine $line, array $cells, array $nextCells): void
    {
        if ($line->angle !== 0.0) {
            $this->finish();
            $this->blocks[] = $line;

            return;
        }

        if ($this->rows !== []) {
            $previous = $this->rows[count($this->rows) - 1][0];
            $distance = $previous->y - $line->y;
            $limit = self::ROW_DISTANCE * max($line->fontSize, $previous->fontSize);
            if ($distance < 0 || $distance > $limit || count($this->rows) >= self::MAX_ROWS) {
                $this->finish();
            }
        }

        $tolerance = self::OVERLAP * $line->fontSize;
        $columns = $this->fit($cells, $tolerance);
        if ($columns !== null && ($this->rows !== [] || count($cells) > 1)) {
            $this->columns = $columns;
            $this->rows[] = [$line, $cells];

            return;
        }

        // One row may reach over several columns, if the table goes on below it.
        if (count($cells) > 1 && count($this->rows) > 1 && count($nextCells) > 1
            && $this->fit($nextCells, $tolerance) !== null) {
            $this->rows[] = [$line, $cells];

            return;
        }

        if ($this->rows === []) {
            $this->blocks[] = $line;

            return;
        }
        $this->finish();
        $this->add($line, $cells, $nextCells);
    }

    /**
     * Put the cells of the next row into the columns found so far.
     *
     * @param list<non-empty-list<PositionedText>> $cells
     * @return list<array{float, float, array<int, true>}>|null The extended columns, or
     *     null if the row does not belong to them
     */
    private function fit(array $cells, float $tolerance): ?array
    {
        if (count($cells) > self::MAX_COLUMNS || count($this->columns) > self::MAX_COLUMNS) {
            return null;
        }

        $row = count($this->rows);
        $columns = $this->columns;
        foreach ($cells as $cell) {
            [$start, $end] = self::extent($cell);
            $merged = [$start, $end, [$row => true]];
            $result = [];
            foreach ($columns as $column) {
                if (min($end, $column[1]) - max($start, $column[0]) <= $tolerance) {
                    $result[] = $column;
                    continue;
                }
                // Columns with text in the same row are different columns.
                if (array_intersect_key($merged[2], $column[2]) !== []) {
                    return null;
                }
                $merged = self::union($merged, $column);
            }
            $result[] = $merged;
            $columns = $result;
        }
        usort($columns, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $columns;
    }

    /**
     * Emit the collected rows, as a table if at least two of them have several cells.
     */
    private function finish(): void
    {
        $rows = $this->rows;
        $columns = $this->columns;
        $this->rows = $this->columns = [];

        // Text below the table that happens to fit into a column is not a row.
        $after = [];
        while ($rows !== [] && count($rows[count($rows) - 1][1]) < 2) {
            array_unshift($after, array_pop($rows)[0]);
        }

        $full = count(array_filter($rows, static fn(array $row): bool => count($row[1]) > 1));
        if ($full < 2) {
            array_push($this->blocks, ...array_column($rows, 0), ...$after);

            return;
        }

        $columns = self::joinParts($columns, self::COLUMN_DISTANCE * $rows[0][0]->fontSize);
        $table = [];
        foreach ($rows as [, $cells]) {
            $row = [];
            foreach ($cells as $cell) {
                $column = self::findColumn($cell, $columns);
                $row[$column] = [...($row[$column] ?? []), ...$cell];
            }
            $table[] = $row;
        }

        $this->blocks[] = new TextTable($table, count($columns));
        array_push($this->blocks, ...$after);
    }

    /**
     * Join neighbours that never have text in the same row, such as a heading
     * and the numbers below it with another alignment.
     *
     * @param list<array{float, float, array<int, true>}> $columns
     * @return list<array{float, float, array<int, true>}>
     */
    private static function joinParts(array $columns, float $distance): array
    {
        $result = [];
        foreach ($columns as $column) {
            $last = $result[count($result) - 1] ?? null;
            if ($last !== null && $column[0] - $last[1] < $distance
                && array_intersect_key($last[2], $column[2]) === []) {
                array_pop($result);
                $column = self::union($last, $column);
            }
            $result[] = $column;
        }

        return $result;
    }

    /**
     * Find the column that a cell starts in.
     *
     * @param non-empty-list<PositionedText> $cell
     * @param list<array{float, float, array<int, true>}> $columns
     */
    private static function findColumn(array $cell, array $columns): int
    {
        [$start, $end] = self::extent($cell);
        $point = min($end, $start + $cell[0]->fontSize / 2);
        foreach ($columns as $index => $column) {
            if ($point <= $column[1]) {
                return $index;
            }
        }

        return max(0, count($columns) - 1);
    }

    /**
     * @param array{float, float, array<int, true>} $a
     * @param array{float, float, array<int, true>} $b
     * @return array{float, float, array<int, true>}
     */
    private static function union(array $a, array $b): array
    {
        return [min($a[0], $b[0]), max($a[1], $b[1]), $a[2] + $b[2]];
    }

    /**
     * @param non-empty-list<PositionedText> $cell
     * @return array{float, float}
     */
    private static function extent(array $cell): array
    {
        $end = -INF;
        foreach ($cell as $run) {
            $end = max($end, $run->x + $run->width);
        }

        return [$cell[0]->x, $end];
    }
}
