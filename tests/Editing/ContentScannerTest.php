<?php

declare(strict_types=1);

namespace PdfLib\Tests\Editing;

use PdfLib\Page\ContentScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentScannerTest extends TestCase
{
    /**
     * @return array<string, array{string, int, int}>
     */
    public static function provideContents(): array
    {
        return [
            'empty' => ['', 1, 1],
            'balanced' => ['q 1 0 0 1 0 0 cm Q', 1, 1],
            'not restored' => ['q q', 1, 3],
            'restored too often' => ['Q Q q', 3, 2],
            'in a string' => ['(q \) q (q) q) Tj', 1, 1],
            'in a comment' => ["% q q\r1 w", 1, 1],
            'in a name or number' => ['/q gs /Q Do 1q', 1, 1],
            'in image data' => ["BI /W 1 ID q q EIq \xFF EI q", 1, 2],
            'unterminated string' => ['(q q', 1, 1],
            'unterminated image' => ['ID q q', 1, 1],
        ];
    }

    #[DataProvider('provideContents')]
    public function testBalancesGraphicsStates(string $content, int $before, int $after): void
    {
        $operators = ContentScanner::isolation($content);

        self::assertSame($before, substr_count($operators[0], 'q'));
        self::assertSame($after, substr_count($operators[1], 'Q'));
    }

    public function testEndsOpenTextObjects(): void
    {
        self::assertSame("q\nBT (a) Tj\nET\nQ\n", ContentScanner::isolate('BT (a) Tj'));
    }

    public function testRenamesOnlyNamesOfTheRightOperators(): void
    {
        $content = "/F1 12 Tf (/F1 12 Tf) Tj /F1 Do /F1 gs % /F1 1 Tf\n/F10 9 Tf[/F1]/F1 9 Tf";

        self::assertSame(
            "/N 12 Tf (/F1 12 Tf) Tj /M Do /F1 gs % /F1 1 Tf\n/F10 9 Tf[/F1]/N 9 Tf",
            ContentScanner::renameResources($content, ['Font' => ['F1' => 'N'], 'XObject' => ['F1' => 'M']]),
        );
    }
}
