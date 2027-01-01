<?php

declare(strict_types=1);

namespace PdfLib\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;

/**
 * Parses PDF objects from a lexer stream.
 */
final class ObjectParser
{
    /**
     * Maximum nesting of arrays and dictionaries, the same as in the writer.
     */
    private const MAX_DEPTH = 500;

    /**
     * Maximum number of array items and dictionary entries in one object.
     *
     * A few bytes of compressed data can expand to millions of items, each of
     * which takes much more memory than its source text.
     */
    private const MAX_ITEMS = 1000000;

    private int $depth = 0;

    private int $itemCount = 0;

    /**
     * @param (\Closure(PdfReference): ?int)|null $lengthResolver Finds the value of an
     *        indirect stream /Length. It must leave the position of the lexer unchanged.
     */
    public function __construct(
        private readonly Lexer $lexer,
        private readonly ?\Closure $lengthResolver = null,
    ) {}

    /**
     * Parse the next object from the stream.
     */
    public function parse(): PdfObject
    {
        $this->lexer->skipWhitespace();

        if ($this->lexer->isEof()) {
            throw ParseException::unexpectedEndOfFile($this->lexer->getPosition());
        }

        $char = $this->lexer->peek();

        // Dictionary or hex string
        if ($char === '<') {
            if ($this->lexer->peekAt(1) === '<') {
                return $this->parseDictionary();
            }
            return $this->parseHexString();
        }

        // Literal string
        if ($char === '(') {
            return $this->parseLiteralString();
        }

        // Array
        if ($char === '[') {
            return $this->parseArray();
        }

        // Name
        if ($char === '/') {
            return $this->parseName();
        }

        // Number or reference
        if ($char === '+' || $char === '-' || $char === '.' || ctype_digit($char)) {
            return $this->parseNumberOrReference();
        }

        // Keywords (true, false, null)
        return $this->parseKeyword();
    }

    /**
     * Parse a dictionary object.
     */
    public function parseDictionary(): PdfDictionary
    {
        $this->lexer->skipWhitespace();

        if ($this->lexer->peek() !== '<' || $this->lexer->peekAt(1) !== '<') {
            throw ParseException::unexpectedToken('<<', 'unknown', $this->lexer->getPosition());
        }
        $this->lexer->setPosition($this->lexer->getPosition() + 2);

        $this->enter();
        $entries = [];
        $isAmbiguous = false;

        while (true) {
            $this->lexer->skipWhitespace();

            // Check for end of dictionary
            if ($this->lexer->peek() === '>' && $this->lexer->peekAt(1) === '>') {
                $this->lexer->read();
                $this->lexer->read();
                break;
            }

            // Parse key (must be a name)
            if ($this->lexer->peek() !== '/') {
                throw ParseException::invalidObject('Dictionary key must be a name', $this->lexer->getPosition());
            }

            $key = $this->parseName();
            $this->lexer->skipWhitespace();

            // Parse value
            $this->countItem();
            $value = $this->parse();

            $isAmbiguous = $isAmbiguous || isset($entries[$key->getValue()]);
            $entries[$key->getValue()] = $value;
        }

        $this->depth--;
        $dictionary = new PdfDictionary($entries);

        return $isAmbiguous ? $dictionary->markAmbiguous() : $dictionary;
    }

    /**
     * Parse an array object.
     */
    public function parseArray(): PdfArray
    {
        $this->lexer->skipWhitespace();

        if ($this->lexer->read() !== '[') {
            throw ParseException::unexpectedToken('[', 'unknown', $this->lexer->getPosition());
        }

        $this->enter();
        $items = [];

        while (true) {
            $this->lexer->skipWhitespace();

            if ($this->lexer->peek() === ']') {
                $this->lexer->read();
                break;
            }

            $this->countItem();
            $items[] = $this->parse();
        }

        $this->depth--;

        return new PdfArray($items);
    }

    /**
     * Enter an array or dictionary.
     */
    private function enter(): void
    {
        if ($this->depth === 0) {
            $this->itemCount = 0;
        }

        if (++$this->depth > self::MAX_DEPTH) {
            // The parser may be used again after the exception.
            $this->depth = 0;
            throw ParseException::invalidObject(
                'Objects nested deeper than ' . self::MAX_DEPTH . ' levels',
                $this->lexer->getPosition(),
            );
        }
    }

    private function countItem(): void
    {
        if (++$this->itemCount > self::MAX_ITEMS) {
            $this->depth = 0;
            throw ParseException::invalidObject(
                'Object with more than ' . self::MAX_ITEMS . ' items',
                $this->lexer->getPosition(),
            );
        }
    }

    /**
     * Parse a name object.
     */
    public function parseName(): PdfName
    {
        $encoded = $this->lexer->readName();
        return PdfName::fromEncoded($encoded);
    }

    /**
     * Parse a literal string object.
     */
    public function parseLiteralString(): PdfString
    {
        $literal = $this->lexer->readLiteralString();
        return PdfString::fromLiteral($literal);
    }

    /**
     * Parse a hexadecimal string object.
     */
    public function parseHexString(): PdfString
    {
        $hex = $this->lexer->readHexString();
        return PdfString::fromHex($hex);
    }

    /**
     * Parse a number or indirect reference.
     */
    public function parseNumberOrReference(): PdfNumber|PdfReference
    {
        $num1 = $this->lexer->readNumber();

        // Check if this might be a reference (integer followed by integer followed by R)
        if (is_int($num1) && $num1 >= 0) {
            $this->lexer->skipWhitespace();
            $posAfterNum1 = $this->lexer->getPosition();

            $char = $this->lexer->peek();
            if ($char !== null && ctype_digit($char)) {
                $num2 = $this->lexer->readNumber();

                if (is_int($num2)) {
                    $this->lexer->skipWhitespace();

                    if ($this->lexer->matchKeyword('R')) {
                        $this->lexer->skipKeyword('R');
                        return PdfReference::create($num1, $num2);
                    }
                }

                // Not a reference, backtrack
                $this->lexer->setPosition($posAfterNum1);
            }
        }

        return PdfNumber::create($num1);
    }

    /**
     * Parse a keyword (true, false, null).
     */
    public function parseKeyword(): PdfObject
    {
        $this->lexer->skipWhitespace();

        if ($this->lexer->skipKeyword('true')) {
            return PdfBoolean::true();
        }

        if ($this->lexer->skipKeyword('false')) {
            return PdfBoolean::false();
        }

        if ($this->lexer->skipKeyword('null')) {
            return PdfNull::instance();
        }

        // Read the unknown token for error message
        $token = $this->lexer->readToken();
        throw ParseException::invalidObject("Unknown keyword: $token", $this->lexer->getPosition());
    }

    /**
     * Parse an indirect object definition (obj ... endobj).
     *
     * A missing "endobj" is accepted, because the object itself is complete.
     *
     * @return array{object: PdfObject, objectNumber: int, generationNumber: int}
     */
    public function parseIndirectObject(): array
    {
        // An earlier object may have failed halfway.
        $this->depth = 0;

        $objectNumber = $this->lexer->readNumber();
        if (!is_int($objectNumber)) {
            throw ParseException::invalidObject('Object number must be an integer', $this->lexer->getPosition());
        }

        $generationNumber = $this->lexer->readNumber();
        if (!is_int($generationNumber)) {
            throw ParseException::invalidObject('Generation number must be an integer', $this->lexer->getPosition());
        }

        $this->lexer->skipWhitespace();

        // Expect 'obj' keyword
        if (!$this->lexer->skipKeyword('obj')) {
            throw ParseException::unexpectedToken('obj', 'unknown', $this->lexer->getPosition());
        }

        $this->lexer->skipWhitespace();

        // An empty object is the null object.
        $object = $this->lexer->matchKeyword('endobj') ? PdfNull::instance() : $this->parse();

        $this->lexer->skipWhitespace();

        // Check for stream
        if ($object instanceof PdfDictionary && $this->lexer->matchKeyword('stream')) {
            $object = $this->parseStream($object);
            $this->lexer->skipWhitespace();
        }

        $this->lexer->skipKeyword('endobj');

        if ($object instanceof PdfName || $object instanceof PdfNull || $object instanceof PdfBoolean) {
            // These are shared instances, which must not get a number.
            $object = clone $object;
        }
        $object->setIndirect($objectNumber, $generationNumber);

        return [
            'object' => $object,
            'objectNumber' => $objectNumber,
            'generationNumber' => $generationNumber,
        ];
    }

    /**
     * Parse a stream following a dictionary.
     *
     * If /Length is missing or wrong, the data ends at the next "endstream".
     */
    public function parseStream(PdfDictionary $dictionary): PdfStream
    {
        $this->lexer->skipKeyword('stream');

        // The keyword is followed by CR LF or LF. Some files have a lone CR or
        // blanks in front of the line ending.
        $start = $this->lexer->getPosition();
        $blanks = strspn($this->lexer->getSubstring($start, 32), " \t");
        $next = $this->lexer->getSubstring($start + $blanks, 2);
        if ($next === "\r\n") {
            $start += $blanks + 2;
        } elseif ($next !== '' && ($next[0] === "\n" || $next[0] === "\r")) {
            $start += $blanks + 1;
        }

        $length = $dictionary->get(PdfName::LENGTH);
        if ($length instanceof PdfReference) {
            $length = $this->lengthResolver === null ? null : ($this->lengthResolver)($length);
        } else {
            $length = $length instanceof PdfNumber ? $length->toInt() : null;
        }

        $end = $length === null ? null : $this->findStreamEnd($start, $length);
        if ($end === null) {
            $this->lexer->setPosition($start);
            $end = $this->lexer->searchForward('endstream');
            if ($end === -1) {
                throw ParseException::invalidObject('Could not find endstream', $start);
            }

            // The line ending before "endstream" is not part of the data.
            $length = $end - $start;
            $tail = $this->lexer->getSubstring(max($start, $end - 2), min(2, $length));
            $length -= str_ends_with($tail, "\r\n") ? 2 : (strpbrk(substr($tail, -1), "\r\n") !== false ? 1 : 0);
        }

        $data = $this->lexer->getSubstring($start, (int) $length);
        $this->lexer->setPosition($end + strlen('endstream'));

        return PdfStream::fromEncoded($dictionary, $data);
    }

    /**
     * Check that a stream of the given length is followed by "endstream".
     *
     * @return int|null Offset of the keyword, or null if the length is wrong
     */
    private function findStreamEnd(int $start, int $length): ?int
    {
        if ($length < 0 || $length > $this->lexer->getLength() - $start) {
            return null;
        }

        $tail = $this->lexer->getSubstring($start + $length, 32);
        $blanks = strspn($tail, "\x00\t\n\x0C\r ");

        return substr($tail, $blanks, 9) === 'endstream' ? $start + $length + $blanks : null;
    }
}
