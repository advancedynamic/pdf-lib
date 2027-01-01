<?php

declare(strict_types=1);

namespace PdfLib\Font;

use PdfLib\Parser\Object\PdfReference;
use PdfLib\Writer\PdfWriter;

/**
 * A font whose program is embedded in the document.
 *
 * Contract between the font and the code that renders a document:
 *
 * 1. While page content is built, every piece of text drawn with the font goes
 *    through encodeText(). The implementation records which glyphs were used so
 *    that it can subset the font and build /W and /ToUnicode later.
 * 2. After ALL page content has been built, writeTo() is called exactly once per
 *    PdfWriter and the returned reference is stored in the /Font resources of
 *    every page that uses the font. Text encoded after writeTo() is not covered
 *    by the objects already written.
 * 3. Renderers must use writeTo() for instances of this interface. The inherited
 *    Font::toDictionary() cannot describe an embedded font, because its
 *    descriptor, font program and CMap are separate indirect objects.
 *
 * All $text arguments of the inherited measuring methods are UTF-8 and must
 * agree with what encodeText() produces: getTextWidth() is the advance of the
 * glyphs that encodeText() selects for the same string.
 */
interface EmbeddableFont extends Font
{
    /**
     * Encode text for a Tj (or TJ) operand and record the glyphs it uses.
     *
     * The result is the raw sequence of character codes, for example two bytes
     * per glyph with Identity-H. It is not escaped and has no delimiters: the
     * caller must write it as a PDF string, preferably as a hex string
     * ("<" . bin2hex($bytes) . "> Tj"). It may contain any byte, including NUL,
     * parentheses and backslashes. An empty string yields an empty string.
     *
     * Character codes must stay stable: encoding the same character again, also
     * in a later call, gives the same bytes.
     *
     * A character without a glyph is encoded as .notdef (glyph 0) and never
     * silently dropped. Callers that need to react test hasCharacter() first.
     *
     * @throws \InvalidArgumentException if $utf8 is not valid UTF-8
     */
    public function encodeText(string $utf8): string;

    /**
     * Write all objects of this font to $writer.
     *
     * This covers the font dictionary, descendant font, descriptor, (subset)
     * font program and ToUnicode CMap. Each call writes a complete new set of
     * objects, so call it once per writer. It does not clear the recorded
     * glyphs; the same font instance can be written to another writer.
     *
     * It must also work when encodeText() was never called, in which case only
     * .notdef is included.
     *
     * @return PdfReference reference to the font dictionary, ready to be used
     *                      as a value in a /Font resource dictionary
     */
    public function writeTo(PdfWriter $writer): PdfReference;
}
