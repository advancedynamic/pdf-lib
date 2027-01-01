<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\PdfParser;

/**
 * Extracts text from the pages of a PDF document.
 *
 * Text is found by running the content streams, including Form XObjects, and is
 * decoded with the character maps and encodings of the fonts. Lines, words and
 * columns are rebuilt from the positions of the characters.
 *
 * Characters that the document does not identify, for example in a subset font
 * without a ToUnicode map, are returned as U+FFFD.
 *
 * Invisible text, such as the text layer of a scan, is included. The permissions
 * of encrypted documents are not enforced; see PdfParser::getPermissions().
 *
 * @example
 * ```php
 * $extractor = TextExtractor::fromFile('document.pdf');
 * echo $extractor->extractText(0);
 *
 * foreach ($extractor->extractPositionedText(0) as $text) {
 *     printf("%.1f %.1f %s\n", $text->x, $text->y, $text->text);
 * }
 * ```
 */
final class TextExtractor
{
    private const MAX_PAGE_TREE_DEPTH = 100;

    private ObjectResolver $resolver;

    /** @var \SplObjectStorage<PdfDictionary, TextFont> */
    private \SplObjectStorage $fonts;

    /**
     * @throws ParseException If the document is encrypted and the parser has no password for it
     */
    public function __construct(
        private readonly PdfParser $parser,
    ) {
        if ($parser->isEncrypted() && !$parser->isDecrypted()) {
            throw ParseException::unsupportedFeature('Text extraction from a document that is not decrypted');
        }
        $this->resolver = new ObjectResolver($parser);
        $this->fonts = new \SplObjectStorage();
    }

    /**
     * Open a file.
     *
     * @param string|null $password User or owner password of an encrypted file
     * @throws ParseException If the file cannot be read or the password is wrong
     */
    public static function fromFile(string $path, #[\SensitiveParameter] ?string $password = null): self
    {
        return new self(PdfParser::parseFile($path, $password));
    }

    /**
     * Open a document from its bytes.
     *
     * @param string|null $password User or owner password of an encrypted file
     * @throws ParseException If the document is damaged or the password is wrong
     */
    public static function fromString(string $content, #[\SensitiveParameter] ?string $password = null): self
    {
        return new self(PdfParser::parseString($content, $password));
    }

    /**
     * Get the number of pages the document declares.
     */
    public function getPageCount(): int
    {
        return max(0, $this->parser->getPageCount());
    }

    /**
     * Check if a page exists.
     *
     * @param int $page Zero-based page index
     */
    public function hasPage(int $page): bool
    {
        return $page >= 0 && $this->parser->getPage($page) !== null;
    }

    /**
     * Get the text of a page in reading order, one line of text per line.
     *
     * @param int $page Zero-based page index
     * @throws \OutOfRangeException If the page does not exist
     * @throws ParseException If the content is damaged or uses an unsupported feature
     */
    public function extractText(int $page): string
    {
        return implode("\n", array_map(
            static fn(TextLine $line): string => $line->getText(),
            $this->extractLines($page),
        ));
    }

    /**
     * Get the stretches of text of a page with position, width and font.
     *
     * A stretch ends where the font or size changes and at wide gaps, for
     * example between the cells of a table.
     *
     * @param int $page Zero-based page index
     * @return list<PositionedText> In reading order
     * @throws \OutOfRangeException If the page does not exist
     * @throws ParseException If the content is damaged or uses an unsupported feature
     */
    public function extractPositionedText(int $page): array
    {
        return array_merge(...array_map(
            static fn(TextLine $line): array => $line->runs,
            $this->extractLines($page),
        ));
    }

    /**
     * Get the lines of a page.
     *
     * @param int $page Zero-based page index
     * @param float|null $rowTolerance Largest difference in height within a line in points;
     *     by default a part of the font size
     * @return list<TextLine> In reading order
     * @throws \OutOfRangeException If the page does not exist
     * @throws ParseException If the content is damaged or uses an unsupported feature
     */
    public function extractLines(int $page, ?float $rowTolerance = null): array
    {
        return array_merge(...TextLayout::arrange($this->extractPieces($page), $rowTolerance));
    }

    /**
     * Get the lines of a page, with tables recognized from common columns.
     *
     * @param int $page Zero-based page index
     * @param float|null $cellGap Distance in points that separates two cells of a row;
     *     by default the font size
     * @param float|null $rowTolerance Largest difference in height within a row in points;
     *     by default a part of the font size
     * @return list<TextLine|TextTable> In reading order
     * @throws \OutOfRangeException If the page does not exist
     * @throws ParseException If the content is damaged or uses an unsupported feature
     */
    public function extractBlocks(int $page, ?float $cellGap = null, ?float $rowTolerance = null): array
    {
        $blocks = [];
        foreach (TextLayout::arrange($this->extractPieces($page), $rowTolerance) as $lines) {
            array_push($blocks, ...TableDetector::detect($lines, $cellGap));
        }

        return $blocks;
    }

    /**
     * @return list<TextPiece>
     */
    private function extractPieces(int $page): array
    {
        $dictionary = $page < 0 ? null : $this->parser->getPage($page);
        if ($dictionary === null) {
            throw new \OutOfRangeException("Page index $page does not exist");
        }

        $interpreter = new ContentInterpreter(
            $this->resolver,
            $this->loadFont(...),
            $this->pageMatrix($dictionary),
        );

        return $interpreter->run(
            $this->parser->getPageContent($page),
            $this->resolver->dictionary($this->findInherited($dictionary, 'Resources'), 'Resources'),
        );
    }

    private function loadFont(PdfDictionary $dictionary): TextFont
    {
        if (!isset($this->fonts[$dictionary])) {
            $this->fonts[$dictionary] = TextFont::fromDictionary($this->resolver, $dictionary);
        }

        return $this->fonts[$dictionary];
    }

    /**
     * Find the page tree node that defines an attribute of a page.
     */
    private function findInherited(PdfDictionary $page, string $key): ?PdfDictionary
    {
        $node = $page;
        for ($depth = 0; $node !== null && $depth < self::MAX_PAGE_TREE_DEPTH; $depth++) {
            if ($this->resolver->resolve($node->get($key)) !== null) {
                return $node;
            }
            $node = $this->resolver->dictionary($node, 'Parent');
        }

        return null;
    }

    /**
     * Get the transformation that turns a page as /Rotate asks.
     *
     * @return array{float, float, float, float, float, float}
     */
    private function pageMatrix(PdfDictionary $page): array
    {
        $rotation = (int) ($this->resolver->number($this->findInherited($page, 'Rotate'), 'Rotate') ?? 0);
        $rotation = (($rotation % 360) + 360) % 360;
        $box = $this->resolver->numbers($this->findInherited($page, 'CropBox'), 'CropBox', 4)
            ?? $this->resolver->numbers($this->findInherited($page, 'MediaBox'), 'MediaBox', 4)
            ?? [0.0, 0.0, 612.0, 792.0];

        return match ($rotation) {
            90 => [0.0, -1.0, 1.0, 0.0, -min($box[1], $box[3]), max($box[0], $box[2])],
            180 => [-1.0, 0.0, 0.0, -1.0, max($box[0], $box[2]), max($box[1], $box[3])],
            270 => [0.0, 1.0, -1.0, 0.0, max($box[1], $box[3]), -min($box[0], $box[2])],
            default => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
        };
    }
}
