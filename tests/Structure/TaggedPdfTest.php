<?php

declare(strict_types=1);

namespace PdfLib\Tests\Structure;

use PdfLib\Content\Image\Image;
use PdfLib\Content\Table\Table;
use PdfLib\Content\Table\TableCell;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\WriteException;
use PdfLib\Page\ContentScanner;
use PdfLib\Page\Page;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Editing\EditingTestCase;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;

final class TaggedPdfTest extends EditingTestCase
{
    use QpdfAssertions;

    private static function pageOf(PdfDocument $document, int $index = 0): Page
    {
        return $document->getPage($index) ?? throw new \LogicException('No page');
    }

    private static function content(PdfParser $parser, int $index = 0): string
    {
        $page = $parser->getPage($index);
        self::assertNotNull($page);

        return implode("\n", array_map($parser->decodeStream(...), \PdfLib\Page\PageTree::contentStreams($parser, $page)));
    }

    /**
     * Describe the structure as nested lists: type, then the kids, with the text
     * of marked content as strings. Checks all links between the objects.
     *
     * @return list<mixed>
     */
    private static function readStructure(PdfParser $parser): array
    {
        $root = $parser->getCatalog()?->get('StructTreeRoot');
        self::assertInstanceOf(PdfReference::class, $root);
        self::assertTrue(self::catalog($parser, 'MarkInfo/Marked'));

        // Text by page object and marked-content identifier
        $texts = [];
        $parents = [];
        $pages = self::find($parser, $parser->getCatalog(), 'Pages/Kids');
        self::assertInstanceOf(PdfArray::class, $pages);
        foreach (array_values($pages->getValue()) as $index => $reference) {
            $number = self::number($reference);
            preg_match_all('/<<\/MCID (\d+)>> BDC(.*?)EMC/s', self::content($parser, $index), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $id, $content]) {
                preg_match_all('/\(([^)]*)\) Tj/', $content, $strings);
                self::assertArrayNotHasKey($id, $texts[$number] ?? [], 'Identifier used twice');
                $texts[$number][(int) $id] = implode('', $strings[1]);
            }

            $key = self::page($parser, $index, 'StructParents');
            $numbers = self::find($parser, $parser->getCatalog(), 'StructTreeRoot/ParentTree/Nums');
            self::assertInstanceOf(PdfArray::class, $numbers);
            foreach (array_chunk($numbers->getValue(), 2) as $pair) {
                $elements = self::find($parser, $pair[1] ?? null, '');
                if ($key !== null && self::look($parser, $pair[0]) === $key && $elements instanceof PdfArray) {
                    $parents[$number] = array_map(
                        static fn(PdfObject $item): ?int => $item instanceof PdfReference ? $item->getObjectNumber() : null,
                        $elements->getValue(),
                    );
                }
            }
        }

        $used = [];
        $read = static function (PdfObject $item, PdfReference $parent, ?int $page) use (
            &$read,
            &$used,
            $parser,
            $texts,
            $parents
        ): mixed {
            self::assertIsCallable($read);
            $dictionary = self::find($parser, $item, '');
            if ($item instanceof PdfNumber || self::look($parser, $item, 'Type') === 'MCR') {
                $id = $item instanceof PdfNumber ? $item->toInt() : self::look($parser, $item, 'MCID');
                self::assertIsInt($id);
                if ($dictionary instanceof PdfDictionary) {
                    $page = self::number($dictionary->get('Pg'));
                }
                self::assertNotNull($page);
                self::assertSame($parent->getObjectNumber(), $parents[$page][$id] ?? null);
                self::assertNotContains("$page $id", $used);
                $used[] = "$page $id";

                return $texts[$page][$id] ?? self::fail("No content $id on page $page");
            }

            self::assertInstanceOf(PdfReference::class, $item);
            self::assertInstanceOf(PdfDictionary::class, $dictionary);
            self::assertSame($parent->getObjectNumber(), self::number($dictionary->get('P')));
            $page = $dictionary->has('Pg') ? self::number($dictionary->get('Pg')) : null;
            $kids = $dictionary->get('K');
            $kids = $kids instanceof PdfArray ? $kids->getValue() : array_filter([$kids]);

            return [
                self::look($parser, $dictionary, 'S'),
                ...array_map(static fn(PdfObject $kid): mixed => $read($kid, $item, $page), array_values($kids)),
            ];
        };

        $kids = self::find($parser, $root, 'K');
        self::assertInstanceOf(PdfArray::class, $kids);
        $structure = array_map(
            static fn(PdfObject $kid): mixed => $read($kid, $root, null),
            array_values($kids->getValue()),
        );
        self::assertCount(array_sum(array_map(count(...), $texts)), $used, 'Marked content without an element');

        return $structure;
    }

    private static function createReport(): PdfDocument
    {
        $document = PdfDocument::create()->setTitle('Report')->addPage()->addPage();
        [$first, $second] = [self::pageOf($document), self::pageOf($document, 1)];

        $content = $document->enableTagging('en-GB');
        $content->addHeading($first, 1, 'Title', 50, 780);
        $section = $content->addElement('Sect')->setTitle('First section');
        $section->addParagraph($first, "One two\nthree", 50, 740, 200);
        $split = $section->addElement('P');
        $split->addContent($first, static fn(Page $page) => $page->addText('start', 50, 50));
        $split->addContent($second, static fn(Page $page) => $page->addText('end', 50, 780));
        $section->addFigure($second, Image::fromRawData('abc', 1, 1), 'Ж dot', 50, 600, 40, 30);

        return $document;
    }

    public function testStructureLeadsToTheContent(): void
    {
        $pdf = self::createReport()->render();
        self::assertQpdfAccepts($pdf);
        $parser = PdfParser::parseString($pdf);

        self::assertSame([['Document',
            ['H1', 'Title'],
            ['Sect', ['P', 'One two three'], ['P', 'start', 'end'], ['Figure', '']],
        ]], self::readStructure($parser));
        self::assertSame('en-GB', self::catalog($parser, 'Lang'));
        self::assertTrue(self::catalog($parser, 'ViewerPreferences/DisplayDocTitle'));
        $section = 'StructTreeRoot/K/0/K/1/';
        self::assertSame('First section', self::catalog($parser, $section . 'T'));
        self::assertSame("\xFE\xFF\x04\x16\x00 \x00d\x00o\x00t", self::catalog($parser, $section . 'K/2/Alt'));
        self::assertSame([50, 600, 90, 630], self::catalog($parser, $section . 'K/2/A/BBox'));
    }

    public function testTableCellsAreTagged(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = self::pageOf($document);
        $wide = (new TableCell('wide cell'))->setColspan(2);
        $tall = (new TableCell('tall'))->setRowspan(5)->setIsHeader(true);
        $table = Table::create()->setPosition(50, 700)->setWidth(90)
            ->addHeaderRow(['a', 'b', 'c'])->addRow([$tall, $wide])->addRow(['long text in cell', '']);
        $expected = (function (Table $table): string {
            $plain = new Page();
            $table->render($plain);
            preg_match_all('/Tm\n(.*) Tj/', (string) $plain->getRenderedContent(), $matches);
            return implode("\n", array_filter($matches[1], static fn(string $text): bool => $text !== '( )'));
        })($table);
        $document->enableTagging('en')->addTable($page, $table);

        $pdf = $document->render();
        self::assertQpdfAccepts($pdf);
        $parser = PdfParser::parseString($pdf);
        self::assertSame([['Document', ['Table',
            ['TR', ['TH', 'a'], ['TH', 'b'], ['TH', 'c']],
            ['TR', ['TH', 'tall'], ['TD', 'wide cell']],
            ['TR', ['TD', 'long text in cell'], ['TD']],
        ]]], self::readStructure($parser));

        $rows = 'StructTreeRoot/K/0/K/K/';
        self::assertSame('Column', self::catalog($parser, $rows . '0/K/0/A/Scope'));
        self::assertSame('Row', self::catalog($parser, $rows . '1/K/0/A/Scope'));
        self::assertSame(2, self::catalog($parser, $rows . '1/K/0/A/RowSpan'));
        self::assertSame(2, self::catalog($parser, $rows . '1/K/1/A/ColSpan'));

        // The same text is drawn, apart from the spaces between lines, and the caller's cells stay as they are.
        preg_match_all('/Tm\n(.*) Tj/', self::content($parser), $matches);
        $drawn = array_filter($matches[1], static fn(string $text): bool => $text !== '( )');
        self::assertSame($expected, implode("\n", $drawn));
        self::assertSame('wide cell', $wide->getContent());
        self::assertTrue($wide->hasBorderTop());
        self::assertSame('a', $table->getCell(0, 0)?->getContent());
    }

    public function testSpacesAtWrappedLinesAreKept(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = self::pageOf($document);
        $content = $document->enableTagging('en');
        $content->addParagraph($page, "first second  Supercalifragilistic\r\n\r\nend ", 50, 700, 40);

        self::assertSame(
            [['Document', ['P', 'first second Supercalifragilistic end']]],
            self::readStructure(PdfParser::parseString($document->render())),
        );

        // Outside tagged content nothing is added.
        $plain = (new Page())->addParagraph('first second', 50, 700, 40);
        self::assertStringNotContainsString('( )', (string) $plain->getRenderedContent());
    }

    public function testEverythingElseIsAnArtifact(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = self::pageOf($document);
        $page->addText('before', 0, 0);
        $content = $document->enableTagging('en');
        $content->addHeading($page, 2, 'heading', 0, 0);
        $page->addLine(0, 0, 1, 1);
        $page->drawArtifact(static fn(Page $page) => $page->addText('number', 0, 0));
        $page->drawBehind(static fn(Page $page) => $page->addText('behind', 0, 0));
        $canvas = $page->getCanvas();
        $canvas->text('canvas', 0, 0);
        $page->applyCanvas($canvas);

        $parser = PdfParser::parseString($document->render());
        $stream = self::content($parser);
        $outside = (string) preg_replace('/(\/Artifact BMC|BDC).*?EMC/s', '', $stream);
        self::assertDoesNotMatchRegularExpression('/Tj|\bS\b|\bBT\b/', $outside);
        foreach (['before', 'number', 'behind', 'canvas'] as $text) {
            self::assertMatchesRegularExpression("/Artifact BMC(?:(?!EMC).)*\\($text\\)/s", $stream);
        }
        self::assertSame([['Document', ['H2', 'heading']]], self::readStructure($parser));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideContent(): array
    {
        return [
            'nothing' => ['', ''],
            'state only' => ["q\n1 w\nQ", "q\n1 w\nQ"],
            'all' => ["q 0 0 1 1 re f Q\n", "/Artifact BMC\nq 0 0 1 1 re f Q\nEMC\n\n"],
            'around' => [
                "f /P <</MCID 0 /X (EMC)>> BDC S EMC (BDC) Tj",
                "/Artifact BMC\nf\nEMC\n /P <</MCID 0 /X (EMC)>> BDC S EMC/Artifact BMC\n(BDC) Tj\nEMC\n",
            ],
            'nested' => ['/A BMC /B BMC f EMC f EMC', '/A BMC /B BMC f EMC f EMC'],
            'inside a text object' => ['BT (a) Tj /P BMC (b) Tj EMC (c) Tj ET', 'BT (a) Tj /P BMC (b) Tj EMC (c) Tj ET'],
            'not closed' => ['f /P BMC S', "/Artifact BMC\nf\nEMC\n /P BMC S"],
            'stray end' => ['f EMC f', "/Artifact BMC\nf EMC f\nEMC\n"],
        ];
    }

    #[DataProvider('provideContent')]
    public function testMarkArtifacts(string $content, string $expected): void
    {
        self::assertSame($expected, ContentScanner::markArtifacts($content));
    }

    public function testStructureFollowsThePages(): void
    {
        $report = self::createReport();

        // Pages in another order
        $moved = self::createReport()->movePage(0, 1);
        self::assertSame([['Document',
            ['H1', 'Title'],
            ['Sect', ['P', 'One two three'], ['P', 'start', 'end'], ['Figure', '']],
        ]], self::readStructure(PdfParser::parseString($moved->render())));

        // Without the first page
        $extracted = $report->extractPages([1]);
        self::assertSame(
            [['Document', ['Sect', ['P', 'end'], ['Figure', '']]]],
            self::readStructure(PdfParser::parseString($extracted->render())),
        );
        $extracted->enableTagging('id');
        self::assertSame('en-GB', $report->getStructure()?->getLanguage());

        // Together with another document
        $other = PdfDocument::create()->addPage();
        $other->enableTagging('id')->addHeading(self::pageOf($other), 1, 'Judul', 0, 0);
        $parser = PdfParser::parseString($report->merge($other)->render());
        $structure = self::readStructure($parser);
        self::assertCount(2, $structure);
        self::assertSame(['Document', ['H1', 'Judul']], $structure[1]);
        self::assertSame('id', self::catalog($parser, 'StructTreeRoot/K/1/Lang'));
    }

    public function testPageThatIsUsedTwiceHasItsStructureOnce(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = self::pageOf($document);
        $document->enableTagging('en')->addHeading($page, 1, 'Title', 0, 0);
        $parser = PdfParser::parseString($document->addPageObject($page)->render());

        self::assertSame(0, self::page($parser, 0, 'StructParents'));
        self::assertNull(self::page($parser, 1, 'StructParents'));
        self::assertSame(0, self::catalog($parser, 'StructTreeRoot/K/0/K/K'));
    }

    public function testDocumentsAreNotTaggedByDefault(): void
    {
        $document = PdfDocument::create()->setTitle('T')->addPage();
        self::pageOf($document)->addText('text', 0, 0);
        $parser = PdfParser::parseString($document->render());

        self::assertSame(['Pages', 'Type'], self::catalog($parser));
        self::assertNull(self::page($parser, 0, 'StructParents'));
        self::assertStringNotContainsString('BMC', self::content($parser));
    }

    public function testLoadedDocumentsAreRefused(): void
    {
        $loaded = PdfDocument::loadFromString(self::document(['q Q']));
        $loaded->enableTagging('en');
        $mixed = self::createReport()->merge(PdfDocument::loadFromString(self::document(['q Q'])));

        foreach ([$loaded, $mixed] as $document) {
            try {
                $document->render();
                self::fail('Nothing was thrown');
            } catch (WriteException $exception) {
                self::assertStringContainsString('can be tagged', $exception->getMessage());
            }
        }
    }

    public function testContentCannotBeNested(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = self::pageOf($document);
        $content = $document->enableTagging('en');

        foreach ([
            static fn() => $content->addHeading($page, 1, 'x', 0, 0),
            static fn() => $page->drawArtifact(static fn() => null),
            static fn() => $page->drawBehind(static fn() => null),
        ] as $draw) {
            try {
                $content->addContent($page, $draw);
                self::fail('Nothing was thrown');
            } catch (\LogicException $exception) {
                self::assertStringContainsString('cannot be', $exception->getMessage());
            }
        }

        // The page can be used after an error.
        $content->addHeading($page, 1, 'fine', 0, 0);
        $stream = self::content(PdfParser::parseString($document->render()));
        self::assertSame(substr_count($stream, 'BDC'), substr_count($stream, 'EMC'));
    }

    /**
     * @return list<array{\Closure(PdfDocument, Page): mixed}>
     */
    public static function provideInvalidCalls(): array
    {
        $image = Image::fromRawData('abc', 1, 1);

        return [
            [static fn(PdfDocument $document, Page $page) => $page->drawTagged('P BMC', static fn() => null)],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('')],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('en US')],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('en')->addElement('Nonsense')],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('en')->addHeading($page, 7, 'x', 0, 0)],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('en')->addFigure($page, $image, ' ', 0, 0)],
            [static fn(PdfDocument $document, Page $page) => $document->enableTagging('en')->setTitle("\xFF")],
        ];
    }

    /**
     * @param \Closure(PdfDocument, Page): mixed $call
     */
    #[DataProvider('provideInvalidCalls')]
    public function testInvalidArgumentsAreRefused(\Closure $call): void
    {
        $document = PdfDocument::create()->addPage();

        $this->expectException(\InvalidArgumentException::class);
        $call($document, self::pageOf($document));
    }
}
