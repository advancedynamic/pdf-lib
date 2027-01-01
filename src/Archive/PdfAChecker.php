<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use PdfLib\Extraction\ContentTokenizer;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\StreamParser;
use PdfLib\Writer\PdfWriter;

/**
 * Checks a finished document for everything that PDF/A forbids and that can get
 * into it with the methods of this library.
 *
 * It looks at the objects to be written, so it also covers raw content streams
 * and resource dictionaries. Where a feature would need checks of its own, such
 * as further colour spaces, it is refused. This is no replacement for a
 * validator: the font programs themselves, for example, are not examined.
 *
 * @internal
 */
final class PdfAChecker
{
    private const MAX_INTEGER = 2147483647;
    private const MAX_REAL = 3.403e38;
    private const MAX_STRING_LENGTH = 32767;
    private const MAX_NAME_LENGTH = 127;
    private const MAX_STATE_NESTING = 28;
    private const MAX_NESTING = 100;

    private const OPERATORS = [
        'b', 'B', 'b*', 'B*', 'BDC', 'BMC', 'BT', 'BX', 'c', 'cm', 'CS', 'cs', 'd', 'd0', 'd1', 'Do', 'DP', 'EMC',
        'ET', 'EX', 'f', 'F', 'f*', 'G', 'g', 'gs', 'h', 'i', 'j', 'J', 'k', 'K', 'l', 'm', 'M', 'MP', 'n', 'q', 'Q', 're',
        'RG', 'rg', 'ri', 's', 'S', 'SC', 'sc', 'SCN', 'scn', 'sh', 'T*', 'Tc', 'Td', 'TD', 'Tf', 'Tj', 'TJ', 'TL',
        'Tm', 'Tr', 'Ts', 'Tw', 'Tz', 'v', 'w', 'W', 'W*', 'y', "'", '"',
    ];

    private const INTENTS = ['RelativeColorimetric', 'AbsoluteColorimetric', 'Perceptual', 'Saturation'];

    private const BLEND_MODES = [
        'Normal', 'Compatible', 'Multiply', 'Screen', 'Overlay', 'Darken', 'Lighten', 'ColorDodge', 'ColorBurn',
        'HardLight', 'SoftLight', 'Difference', 'Exclusion', 'Hue', 'Saturation', 'Color', 'Luminosity',
    ];

    /** Resource category of the name operand, by operator. */
    private const RESOURCE_OPERATORS = [
        'Tf' => 'Font', 'Do' => 'XObject', 'gs' => 'ExtGState', 'sh' => 'Shading', 'cs' => 'ColorSpace',
        'CS' => 'ColorSpace',
    ];

    /** @var array<string, true> Resources that have been checked */
    private array $checked = [];

    /** @var array<string, true> */
    private readonly array $operators;

    private readonly StreamParser $decoder;

    public function __construct(
        private readonly PdfWriter $writer,
    ) {
        $this->operators = array_fill_keys(self::OPERATORS, true);
        $this->decoder = new StreamParser();
    }

    /**
     * @throws PdfAException if the document would not conform
     */
    public function check(): void
    {
        if ($this->writer->isEncrypted()) {
            throw new PdfAException('PDF/A documents cannot be encrypted');
        }
        if (preg_match('/^1\.[0-7]$/D', $this->writer->getVersion()) !== 1) {
            throw new PdfAException('PDF/A-2 and PDF/A-3 need a PDF version from 1.0 to 1.7');
        }

        for ($number = 1, $end = $this->writer->getNextObjectNumber(); $number < $end; $number++) {
            // One at a time, because large streams may be created on demand.
            $object = $this->writer->getObject($number);
            if ($object === null) {
                continue;
            }
            $this->checkLimits($object, 0);
            if ($object instanceof PdfStream) {
                $this->checkStream($object);
            }
            if ($object instanceof PdfDictionary && $object->getType() === 'Page') {
                $this->checkPage($object);
            }
        }
    }

    private function checkLimits(PdfObject $object, int $depth): void
    {
        if ($depth > self::MAX_NESTING) {
            throw new PdfAException('Objects are nested too deeply');
        }

        if ($object instanceof PdfStream) {
            $object = $object->getDictionary();
        }
        if ($object instanceof PdfDictionary) {
            foreach ($object->getValue() as $key => $value) {
                $this->checkName((string) $key);
                $this->checkLimits($value, $depth + 1);
            }
        } elseif ($object instanceof PdfArray) {
            foreach ($object->getValue() as $value) {
                $this->checkLimits($value, $depth + 1);
            }
        } elseif ($object instanceof PdfName) {
            $this->checkName($object->getValue());
        } elseif ($object instanceof PdfString) {
            $this->checkString($object->getValue());
        } elseif ($object instanceof PdfNumber) {
            $this->checkNumber($object->getValue());
        }
    }

    private function checkName(string $name): void
    {
        if (strlen($name) > self::MAX_NAME_LENGTH) {
            throw new PdfAException('PDF/A limits names to ' . self::MAX_NAME_LENGTH . ' bytes');
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new PdfAException('PDF/A needs names in UTF-8');
        }
    }

    private function checkString(string $string): void
    {
        if (strlen($string) > self::MAX_STRING_LENGTH) {
            throw new PdfAException('PDF/A limits strings to ' . self::MAX_STRING_LENGTH . ' bytes');
        }
    }

    private function checkNumber(int|float $number): void
    {
        if (abs($number) > (is_int($number) ? self::MAX_INTEGER : self::MAX_REAL)) {
            throw new PdfAException('Number is too large for PDF/A');
        }
    }

    private function checkStream(PdfStream $stream): void
    {
        $dictionary = $stream->getDictionary();
        foreach (['F', 'FFilter', 'FDecodeParms'] as $key) {
            if ($dictionary->has($key)) {
                throw new PdfAException('PDF/A does not allow streams in external files');
            }
        }
        $filters = $this->resolve($dictionary->get('Filter'));
        foreach ($filters instanceof PdfArray ? $filters->getValue() : [$filters] as $filter) {
            $filter = $this->resolve($filter);
            if ($filter instanceof PdfName && in_array($filter->getValue(), ['LZWDecode', 'Crypt'], true)) {
                throw new PdfAException("PDF/A does not allow the filter {$filter->getValue()}");
            }
        }
    }

    private function checkPage(PdfDictionary $page): void
    {
        foreach (['MediaBox', 'CropBox', 'BleedBox', 'TrimBox', 'ArtBox'] as $name) {
            $box = $page->get($name);
            if (!$box instanceof PdfArray) {
                continue;
            }
            $numbers = array_map(
                static fn(PdfObject $item): float => $item instanceof PdfNumber ? (float) $item->getValue() : 0.0,
                array_values($box->getValue()),
            );
            $sides = [abs(($numbers[2] ?? 0) - ($numbers[0] ?? 0)), abs(($numbers[3] ?? 0) - ($numbers[1] ?? 0))];
            if (min($sides) < 3 || max($sides) > 14400) {
                throw new PdfAException("PDF/A needs a $name of 3 to 14400 units on each side");
            }
        }

        $resources = $this->resolve($page->get('Resources'));
        $contents = $this->resolve($page->get('Contents'));
        $data = '';
        foreach ($contents instanceof PdfArray ? $contents->getValue() : [$contents] as $stream) {
            $stream = $this->resolve($stream);
            if ($stream instanceof PdfStream) {
                $data .= $this->decode($stream) . "\n";
            }
        }
        $this->checkContent($data, $resources instanceof PdfDictionary ? $resources : new PdfDictionary(), 0);
    }

    private function decode(PdfStream $stream): string
    {
        try {
            // What counts is how a reader of the file decodes it, not how the object was made.
            return $this->decoder->decode(PdfStream::fromEncoded($stream->getDictionary(), $stream->getData()));
        } catch (\Exception $exception) {
            throw new PdfAException('A content stream cannot be decoded', 0, $exception);
        }
    }

    private function checkContent(string $data, PdfDictionary $resources, int $depth): void
    {
        if ($depth > self::MAX_NESTING) {
            throw new PdfAException('Objects are nested too deeply');
        }
        $this->checkResources($resources, $depth);

        $tokenizer = new ContentTokenizer($data);
        $states = 0;
        $fontStack = [];
        /** @var array{string, PdfDictionary}|null $font Name and dictionary */
        $font = null;

        while (($operator = $tokenizer->next()) !== null) {
            if ($operator === 'BI') {
                throw new PdfAException('Inline images are not supported in PDF/A; use Page::drawImage()');
            }
            if (!isset($this->operators[$operator])) {
                throw new PdfAException('Page content has an unknown operator: ' . mb_scrub(substr($operator, 0, 20)));
            }

            if ($tokenizer->hasMalformedNumbers()) {
                throw new PdfAException('Page content has a malformed number');
            }

            $operands = $tokenizer->getOperands();
            foreach ($operands as $operand) {
                $this->checkOperand($operand);
            }
            $last = $operands === [] ? null : $operands[count($operands) - 1];

            if (isset(self::RESOURCE_OPERATORS[$operator])) {
                $name = $operator === 'Tf' ? ($operands[0] ?? null) : $last;
                $resource = $this->findResource($resources, self::RESOURCE_OPERATORS[$operator], $name);
                if ($operator === 'Tf' && is_string($name) && $resource instanceof PdfDictionary) {
                    $font = [$name, $resource];
                }
            }

            switch ($operator) {
                case 'q':
                    if (++$states > self::MAX_STATE_NESTING) {
                        throw new PdfAException('PDF/A limits q operators to ' . self::MAX_STATE_NESTING . ' levels');
                    }
                    $fontStack[] = $font;
                    break;
                case 'Q':
                    $states = max(0, $states - 1);
                    $font = array_pop($fontStack);
                    break;
                case 'k':
                case 'K':
                    throw self::createCmykException();
                case 'ri':
                    if (!is_string($last) || !in_array(substr($last, 1), self::INTENTS, true)) {
                        throw new PdfAException('Page content has an unknown rendering intent');
                    }
                    break;
                case 'Tj':
                case "'":
                case '"':
                    $this->checkText([$last], $font);
                    break;
                case 'TJ':
                    $this->checkText(is_array($last) ? $last : [], $font);
                    break;
            }
        }
    }

    private function checkOperand(mixed $operand): void
    {
        if (is_array($operand)) {
            foreach ($operand as $item) {
                $this->checkOperand($item);
            }
        } elseif (is_int($operand) || is_float($operand)) {
            $this->checkNumber($operand);
        } elseif (is_string($operand)) {
            $this->checkName(substr($operand, 1));
        } elseif ($operand instanceof PdfString) {
            $this->checkString($operand->getValue());
        }
    }

    /**
     * Find the resource that an operator refers to.
     */
    private function findResource(PdfDictionary $resources, string $category, mixed $operand): ?PdfObject
    {
        $name = is_string($operand) ? substr($operand, 1) : '';
        if ($category === 'ColorSpace') {
            if ($name === 'DeviceCMYK') {
                throw self::createCmykException();
            }
            if (in_array($name, ['DeviceGray', 'DeviceRGB', 'Pattern'], true)) {
                return null;
            }
        }

        $entries = $this->resolve($resources->get($category));
        $resource = $entries instanceof PdfDictionary ? $this->resolve($entries->get($name)) : null;
        if ($resource === null) {
            throw new PdfAException('Page content uses a resource that is not defined: ' . mb_scrub("$category $name"));
        }

        return $resource;
    }

    /**
     * @param array<mixed> $items
     * @param array{string, PdfDictionary}|null $font
     */
    private function checkText(array $items, ?array $font): void
    {
        if ($font === null) {
            throw new PdfAException('Page content shows text without a font');
        }
        [$name, $dictionary] = $font;
        if ($dictionary->getSubtype() !== 'Type0') {
            return;
        }

        foreach ($items as $item) {
            if ($item instanceof PdfString && in_array("\0\0", str_split($item->getValue(), 2), true)) {
                throw new PdfAException(
                    'Text contains a character that is missing from its font ('
                    . $this->describeFont($dictionary, substr($name, 1)) . ')',
                );
            }
        }
    }

    private function checkResources(PdfDictionary $resources, int $depth): void
    {
        $checks = [
            'Font' => $this->checkFont(...),
            'XObject' => fn(PdfObject $object, string $name) => $this->checkXObject($object, $depth),
            'ExtGState' => fn(PdfObject $object, string $name) => $this->checkGraphicsState($object, $depth),
            'ColorSpace' => fn(PdfObject $object, string $name) => $this->checkColorSpace($object, $depth),
            'Shading' => fn(PdfObject $object, string $name) => $this->checkShading($object, $depth),
            'Pattern' => fn(PdfObject $object, string $name) => $this->checkPattern($object, $depth),
        ];

        foreach ($checks as $category => $check) {
            $entries = $this->resolve($resources->get($category));
            foreach ($entries instanceof PdfDictionary ? $entries->getValue() : [] as $name => $entry) {
                // Checked once, which also ends at resources that contain themselves.
                $object = $this->isNew($entry) ? $this->resolve($entry) : null;
                if ($object !== null) {
                    $check($object, (string) $name);
                }
            }
        }
    }

    /**
     * Check if a resource is seen for the first time.
     */
    private function isNew(PdfObject $object): bool
    {
        // The object behind a reference may be a temporary one, whose id is used again.
        $key = $object instanceof PdfReference ? $object->getKey() : 'direct ' . spl_object_id($object);
        $isNew = !isset($this->checked[$key]);
        $this->checked[$key] = true;

        return $isNew;
    }

    private function checkFont(PdfObject $font, string $name): void
    {
        $subtype = $font instanceof PdfDictionary ? $font->getSubtype() : null;
        if (!$font instanceof PdfDictionary || !in_array($subtype, ['Type0', 'Type1', 'MMType1', 'TrueType'], true)) {
            throw new PdfAException("Font $name has a type that is not supported in PDF/A");
        }

        $described = $font;
        if ($subtype === 'Type0') {
            $encoding = $this->resolve($font->get('Encoding'));
            if (!$encoding instanceof PdfName || $encoding->getValue() !== 'Identity-H') {
                throw new PdfAException("Font $name has an encoding that is not supported in PDF/A");
            }
            $descendants = $this->resolve($font->get('DescendantFonts'));
            $described = $descendants instanceof PdfArray ? $this->resolve($descendants->get(0)) : null;
        }

        $descriptor = $described instanceof PdfDictionary ? $this->resolve($described->get('FontDescriptor')) : null;
        foreach (['FontFile', 'FontFile2', 'FontFile3'] as $key) {
            if ($descriptor instanceof PdfDictionary && $this->resolve($descriptor->get($key)) instanceof PdfStream) {
                return;
            }
        }

        throw new PdfAException(
            'Font ' . $this->describeFont($font, $name) . ' is not embedded, which PDF/A requires.'
            . ' Load a font with FontFactory::fromFile() and use it for all text',
        );
    }

    private function describeFont(PdfDictionary $font, string $name): string
    {
        $baseFont = $this->resolve($font->get('BaseFont'));

        return $baseFont instanceof PdfName ? $baseFont->getValue() : $name;
    }

    private function checkXObject(PdfObject $object, int $depth): void
    {
        $subtype = $object instanceof PdfStream ? $object->getDictionary()->getSubtype() : null;
        if (!$object instanceof PdfStream || !in_array($subtype, ['Image', 'Form'], true)) {
            throw new PdfAException('XObject has a type that PDF/A does not allow');
        }

        $dictionary = $object->getDictionary();
        foreach (['OPI', 'Alternates', 'PS', 'Subtype2', 'Ref'] as $key) {
            if ($dictionary->has($key)) {
                throw new PdfAException("PDF/A does not allow the entry $key in an XObject");
            }
        }

        if ($subtype === 'Form') {
            $this->checkGroup($dictionary, $depth);
            $resources = $this->resolve($dictionary->get('Resources'));
            $this->checkContent(
                $this->decode($object),
                $resources instanceof PdfDictionary ? $resources : new PdfDictionary(),
                $depth + 1,
            );
            return;
        }

        $interpolate = $this->resolve($dictionary->get('Interpolate'));
        if ($interpolate instanceof PdfBoolean && $interpolate->getValue()) {
            throw new PdfAException('PDF/A does not allow interpolated images');
        }
        $filter = $this->resolve($dictionary->get('Filter'));
        if (($filter instanceof PdfName ? [$filter->getValue()] : $object->getFilters()) === ['JPXDecode']) {
            throw new PdfAException('JPEG 2000 images are not supported in PDF/A');
        }
        $colorSpace = $this->resolve($dictionary->get('ColorSpace'));
        if ($colorSpace !== null) {
            $this->checkColorSpace($colorSpace, $depth);
        }
        $mask = $this->resolve($dictionary->get('SMask'));
        if ($mask instanceof PdfStream && $mask !== $object && $depth < self::MAX_NESTING) {
            $this->checkXObject($mask, $depth + 1);
        }
    }

    private function checkGroup(PdfDictionary $dictionary, int $depth): void
    {
        $group = $this->resolve($dictionary->get('Group'));
        $colorSpace = $group instanceof PdfDictionary ? $this->resolve($group->get('CS')) : null;
        if ($colorSpace !== null) {
            $this->checkColorSpace($colorSpace, $depth);
        }
    }

    private function checkGraphicsState(PdfObject $state, int $depth): void
    {
        if (!$state instanceof PdfDictionary) {
            throw new PdfAException('A graphics state is not a dictionary');
        }
        foreach (['TR', 'TR2', 'HT', 'HTP', 'Font'] as $key) {
            if ($state->has($key)) {
                throw new PdfAException("The entry $key of a graphics state is not supported in PDF/A");
            }
        }

        $modes = $this->resolve($state->get('BM'));
        foreach ($modes instanceof PdfArray ? $modes->getValue() : [$modes] as $mode) {
            $mode = $this->resolve($mode);
            if ($mode !== null
                && (!$mode instanceof PdfName || !in_array($mode->getValue(), self::BLEND_MODES, true))) {
                throw new PdfAException('PDF/A does not allow unknown blend modes');
            }
        }

        $mask = $this->resolve($state->get('SMask'));
        $reference = $mask instanceof PdfDictionary ? $mask->get('G') : null;
        $group = $this->resolve($reference);
        if ($reference !== null && $group !== null && $this->isNew($reference)) {
            $this->checkXObject($group, $depth + 1);
        }
    }

    private function checkColorSpace(PdfObject $space, int $depth): void
    {
        $base = null;
        if ($space instanceof PdfArray) {
            $base = $this->resolve($space->get(1));
            $space = $this->resolve($space->get(0));
        }
        $family = $space instanceof PdfName ? $space->getValue() : '';

        if ($family === 'DeviceCMYK') {
            throw self::createCmykException();
        }
        if (!in_array($family, ['DeviceGray', 'DeviceRGB', 'CalGray', 'CalRGB', 'Lab', 'Indexed', 'Pattern'], true)) {
            throw new PdfAException("Color space $family is not supported in PDF/A");
        }
        if ($base !== null && ($family === 'Indexed' || $family === 'Pattern')) {
            if ($depth > self::MAX_NESTING) {
                throw new PdfAException('Objects are nested too deeply');
            }
            $this->checkColorSpace($base, $depth + 1);
        }
    }

    private function checkShading(PdfObject $shading, int $depth): void
    {
        $dictionary = $shading instanceof PdfStream ? $shading->getDictionary() : $shading;
        $colorSpace = $dictionary instanceof PdfDictionary ? $this->resolve($dictionary->get('ColorSpace')) : null;
        if ($colorSpace === null) {
            throw new PdfAException('A shading has no color space');
        }
        $this->checkColorSpace($colorSpace, $depth);
    }

    private function checkPattern(PdfObject $pattern, int $depth): void
    {
        if ($pattern instanceof PdfStream) {
            $resources = $this->resolve($pattern->getDictionary()->get('Resources'));
            $this->checkContent(
                $this->decode($pattern),
                $resources instanceof PdfDictionary ? $resources : new PdfDictionary(),
                $depth + 1,
            );
            return;
        }

        $shading = $pattern instanceof PdfDictionary ? $this->resolve($pattern->get('Shading')) : null;
        if ($shading === null || ($pattern instanceof PdfDictionary && $pattern->has('ExtGState'))) {
            throw new PdfAException('A pattern has a form that is not supported in PDF/A');
        }
        $this->checkShading($shading, $depth);
    }

    private static function createCmykException(): PdfAException
    {
        return new PdfAException(
            'PDF/A output uses an sRGB output intent, which does not allow CMYK colors and images. Convert them to RGB',
        );
    }

    private function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference && $i < 32; $i++) {
            $object = $this->writer->getObject($object->getObjectNumber());
        }

        return $object;
    }
}
