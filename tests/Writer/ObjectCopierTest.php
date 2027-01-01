<?php

declare(strict_types=1);

namespace PdfLib\Tests\Writer;

use PHPUnit\Framework\TestCase;
use PdfLib\Exception\PdfException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Writer\ObjectCopier;
use PdfLib\Writer\PdfWriter;

final class ObjectCopierTest extends TestCase
{
    use QpdfAssertions;

    public function testSharedObjectsStaySharedAndCyclesEnd(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable([
            10 => '<< /Self 10 0 R /Next 11 0 R /Font 12 0 R /Missing 99 0 R >>',
            11 => '<< /Back 10 0 R /Font 12 0 R /List [12 0 R 13 0 R] >>',
            12 => '<< /Type /Font >>',
            13 => PdfBuilder::stream('data', '/Foo#20Bar 12 0 R'),
        ] + PdfBuilder::onePage()));
        $writer = new PdfWriter();
        $writer->addObject(PdfNumber::int(1));
        $copier = new ObjectCopier($parser, $writer);

        $root = $copier->copyReference(PdfReference::create(10));

        $this->assertCount(5, $writer->getObjects());
        $copy = $this->dictionary($writer, $root);
        $next = $this->dictionary($writer, $copy->get('Next'));
        $this->assertEquals($root, $copy->get('Self'));
        $this->assertEquals($root, $next->get('Back'));
        $this->assertEquals($copy->get('Font'), $next->get('Font'));
        $this->assertInstanceOf(PdfNull::class, $copy->get('Missing'));

        $list = $next->get('List');
        $this->assertInstanceOf(PdfArray::class, $list);
        $streamRef = $list->get(1);
        $this->assertInstanceOf(PdfReference::class, $streamRef);
        $stream = $writer->getObject($streamRef->getObjectNumber());
        $this->assertInstanceOf(PdfStream::class, $stream);
        $this->assertSame('data', $stream->getData());
        $this->assertEquals($copy->get('Font'), $stream->get('Foo Bar'));

        // A second call reuses what is there, and the source is unchanged.
        $this->assertEquals($copy->get('Font'), $copier->copyReference(PdfReference::create(12)));
        $this->assertCount(5, $writer->getObjects());
        $this->assertSame(10, $parser->getObject(10)?->getObjectNumber());
    }

    public function testLongChainDoesNotRecurse(): void
    {
        $objects = PdfBuilder::onePage();
        $count = 20000;
        for ($i = 10; $i < 10 + $count; $i++) {
            $objects[$i] = '<< /Next ' . ($i + 1) . ' 0 R >>';
        }
        $objects[10 + $count] = '[10 0 R]';
        $writer = new PdfWriter();

        (new ObjectCopier(PdfParser::parseString(PdfBuilder::withTable($objects)), $writer))
            ->copyReference(PdfReference::create(10));

        $this->assertCount($count + 1, $writer->getObjects());
    }

    public function testReferenceLoopsAreCut(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable(
            [10 => '11 0 R', 11 => '10 0 R', 12 => '13 0 R', 13 => '(end)'] + PdfBuilder::onePage(),
        ));
        $writer = new PdfWriter();
        $copier = new ObjectCopier($parser, $writer);

        $this->assertInstanceOf(PdfNull::class, $copier->copyObject(PdfReference::create(10)));
        $end = $copier->copyReference(PdfReference::create(12));
        $this->assertSame('(end)', $writer->getObject($end->getObjectNumber())?->toPdfString());

        $this->expectException(PdfException::class);
        $copier->copyReference(PdfReference::create(99));
    }

    public function testInheritedPageAttributesAreMaterialized(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 3 /MediaBox [0 0 200 100] /Rotate 90'
                . ' /Resources << /Font << /F1 7 0 R >> >> >>',
            3 => '<< /Type /Pages /Parent 2 0 R /Kids [5 0 R 6 0 R] /Count 2 /CropBox 8 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R /Rotate 0 /Resources << >> >>',
            5 => '<< /Type /Page /Parent 3 0 R >>',
            6 => '<< /Type /Page /Parent 3 0 R /MediaBox [0 0 50 50] >>',
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            8 => '[10 10 90 90]',
        ]));

        [$writer, $pages] = $this->copyPages($parser, [0, 1, 2]);

        $this->assertSame([0, 0, 200, 100], $this->numbers($pages[0]->get('MediaBox')));
        $this->assertSame([0, 0, 50, 50], $this->numbers($pages[1]->get('MediaBox')));
        $this->assertSame([0, 0, 200, 100], $this->numbers($pages[2]->get('MediaBox')));
        $this->assertSame([90, 90, 0], array_map(
            static fn(PdfDictionary $page): mixed => $page->get('Rotate')?->getValue(),
            $pages,
        ));
        $this->assertInstanceOf(PdfReference::class, $pages[0]->get('CropBox'));
        $this->assertFalse($pages[2]->has('CropBox'));

        // The inherited dictionary is written once.
        $this->assertInstanceOf(PdfReference::class, $pages[0]->get('Resources'));
        $this->assertEquals($pages[0]->get('Resources'), $pages[1]->get('Resources'));
        $resources = $this->dictionary($writer, $pages[0]->get('Resources'));
        $this->assertTrue($resources->has('Font'));

        self::assertQpdfAccepts($writer->write());
    }

    public function testOtherPagesAreNotDraggedIn(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [20 0 R] >> >>',
            2 => '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 /MediaBox [0 0 9 9] >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Annots [10 0 R 11 0 R 21 0 R] >>',
            4 => PdfBuilder::stream('(public) Tj'),
            5 => '<< /Type /Page /Parent 2 0 R /Contents 6 0 R /Annots [22 0 R] >>',
            6 => PdfBuilder::stream('(SECRET CONTENT) Tj'),
            10 => '<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] /Dest [5 0 R /Fit] >>',
            11 => '<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] /Dest [3 0 R /Fit] /P 3 0 R >>',
            20 => '<< /T (form) /FT /Tx /Kids [21 0 R 23 0 R] >>',
            21 => '<< /Type /Annot /Subtype /Widget /T (a) /Parent 20 0 R /Rect [0 0 1 1] /P 3 0 R >>',
            22 => '<< /Type /Annot /Subtype /Widget /Parent 23 0 R /Rect [0 0 1 1] /P 5 0 R >>',
            23 => '<< /T (b) /V (SECRET VALUE) /Parent 20 0 R /Kids [22 0 R] >>',
        ]));

        [$writer, $pages, $copier] = $this->copyPages($parser, [0]);
        $pdf = $writer->write();

        $this->assertStringNotContainsString('SECRET', $pdf);
        $this->assertStringContainsString('(public)', $pdf);

        $annotations = $pages[0]->get('Annots');
        $this->assertInstanceOf(PdfArray::class, $annotations);
        $this->assertCount(3, $annotations);
        $own = $this->dictionary($writer, $annotations->get(1));
        $destination = $own->get('Dest');
        $this->assertInstanceOf(PdfArray::class, $destination);
        $this->assertEquals($own->get('P'), $destination->get(0));

        $field = $copier->getCopiedReference(PdfReference::create(20));
        $this->assertNotNull($field);
        $kids = $this->dictionary($writer, $field)->get('Kids');
        $this->assertInstanceOf(PdfArray::class, $kids);
        $this->assertEquals([$annotations->get(2)], $kids->getValue());
        self::assertQpdfAccepts($pdf);
    }

    public function testLinksBetweenSelectedPagesAreKept(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 /MediaBox [0 0 9 9] >>',
            3 => '<< /Type /Page /Parent 2 0 R /Annots 5 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R >>',
            5 => '[<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] /Dest [4 0 R /Fit] >>]',
        ]));

        // The first page is selected twice and becomes two page objects.
        [$writer, $pages, $copier] = $this->copyPages($parser, [1, 0, 0]);

        $this->assertCount(3, $pages);
        $this->assertNotSame($pages[1], $pages[2]);
        foreach ([1, 2] as $index) {
            $annotations = $pages[$index]->get('Annots');
            $this->assertInstanceOf(PdfArray::class, $annotations);
            $link = $annotations->get(0);
            $link = $link instanceof PdfReference ? $writer->getObject($link->getObjectNumber()) : $link;
            $this->assertInstanceOf(PdfDictionary::class, $link);
            $destination = $link->get('Dest');
            $this->assertInstanceOf(PdfArray::class, $destination);
            $this->assertEquals($copier->getCopiedReference(PdfReference::create(4)), $destination->get(0));
        }
        self::assertQpdfAccepts($writer->write());
    }

    public function testCyclicPageTreeEnds(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[2] = '<< /Type /Pages /Kids [2 0 R 3 0 R 5 0 R] /Count 1 >>';
        $objects[5] = '<< /Type /Pages /Parent 2 0 R /Kids [2 0 R 5 0 R] /Count 1 >>';
        $copier = new ObjectCopier(PdfParser::parseString(PdfBuilder::withTable($objects)), new PdfWriter());

        $this->assertSame(1, $copier->getPageCount());

        $this->expectException(\OutOfRangeException::class);
        $copier->copyPage(1, PdfReference::create(1));
    }

    /**
     * @param list<int> $indexes
     * @return array{PdfWriter, list<PdfDictionary>, ObjectCopier}
     */
    private function copyPages(PdfParser $parser, array $indexes): array
    {
        $writer = new PdfWriter();
        $parent = $writer->reserveObject();
        $copier = new ObjectCopier($parser, $writer);
        $references = $copier->copyPages($indexes, $parent);
        $writer->setObject($parent, new PdfDictionary([
            'Type' => PdfName::create('Pages'),
            'Kids' => new PdfArray($references),
            'Count' => PdfNumber::int(count($references)),
        ]));
        $writer->setCatalog(new PdfDictionary(['Pages' => $parent]));

        $pages = [];
        foreach ($references as $reference) {
            $pages[] = $page = $this->dictionary($writer, $reference);
            $this->assertSame($parent, $page->get('Parent'));
        }

        return [$writer, $pages, $copier];
    }

    private function dictionary(PdfWriter $writer, ?PdfObject $reference): PdfDictionary
    {
        $this->assertInstanceOf(PdfReference::class, $reference);
        $object = $writer->getObject($reference->getObjectNumber());
        $this->assertInstanceOf(PdfDictionary::class, $object);

        return $object;
    }

    /**
     * @return array<int, mixed>
     */
    private function numbers(?PdfObject $array): array
    {
        $this->assertInstanceOf(PdfArray::class, $array);

        return $array->toArray();
    }
}
