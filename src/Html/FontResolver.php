<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Font\Font;
use PdfLib\Font\FontFactory;

/**
 * Maps font family names from documents to fonts that can be written.
 *
 * Registered fonts win. Everything else is mapped to the closest of Helvetica,
 * Times and Courier, because these need no font file.
 */
final class FontResolver
{
    private const MONOSPACE = '/courier|mono|consolas|menlo|monaco|lucida console|typewriter/';
    private const SERIF = '/times|georgia|garamond|cambria|palatino|antiqua|century|minion|bookman|baskerville|(?<!sans-)(?<!sans )\bserif/';
    private const SANS = '/arial|helvetica|sans|calibri|carlito|verdana|tahoma|trebuchet|segoe|roboto|aptos|geneva|system-ui/';

    /** @var array<string, array{Font, Font, Font, Font}> Regular, bold, italic, bold italic */
    private array $registered = [];

    /** @var array<string, Font> */
    private array $cache = [];

    /**
     * Register the fonts of a family. Missing styles use the regular font.
     */
    public function register(
        string $family,
        Font $regular,
        ?Font $bold = null,
        ?Font $italic = null,
        ?Font $boldItalic = null,
    ): self {
        $this->registered[self::normalize($family)] = [
            $regular,
            $bold ?? $regular,
            $italic ?? $regular,
            $boldItalic ?? $bold ?? $italic ?? $regular,
        ];
        $this->cache = [];

        return $this;
    }

    /**
     * Get the font for a comma separated list of families.
     */
    public function resolve(string $families, bool $bold = false, bool $italic = false): Font
    {
        $style = ($bold ? 1 : 0) + ($italic ? 2 : 0);
        $key = $style . $families;

        if (!isset($this->cache[$key])) {
            if (count($this->cache) >= 1000) {
                $this->cache = [];
            }
            $this->cache[$key] = $this->find($families, $style);
        }

        return $this->cache[$key];
    }

    /**
     * Describe missing characters for getWarnings() of the converters.
     *
     * @param list<string> $characters
     * @return list<string>
     */
    public static function describeMissing(array $characters): array
    {
        if ($characters === []) {
            return [];
        }

        return [sprintf(
            '%d characters are not in the font, register one that has them: %s',
            count($characters),
            implode(' ', array_slice($characters, 0, 20)),
        )];
    }

    private function find(string $families, int $style): Font
    {
        foreach (explode(',', $families) as $family) {
            $family = self::normalize($family);
            if (isset($this->registered[$family])) {
                return $this->registered[$family][$style];
            }

            $group = match (true) {
                preg_match(self::MONOSPACE, $family) === 1 => 0,
                preg_match(self::SERIF, $family) === 1 => 1,
                preg_match(self::SANS, $family) === 1 => 2,
                default => null,
            };
            if ($group !== null) {
                return self::standard($group, $style);
            }
        }

        return self::standard(2, $style);
    }

    private static function standard(int $group, int $style): Font
    {
        return match ([$group, $style]) {
            [0, 0] => FontFactory::courier(),
            [0, 1] => FontFactory::courierBold(),
            [0, 2] => FontFactory::courierOblique(),
            [0, 3] => FontFactory::courierBoldOblique(),
            [1, 0] => FontFactory::timesRoman(),
            [1, 1] => FontFactory::timesBold(),
            [1, 2] => FontFactory::timesItalic(),
            [1, 3] => FontFactory::timesBoldItalic(),
            [2, 1] => FontFactory::helveticaBold(),
            [2, 2] => FontFactory::helveticaOblique(),
            [2, 3] => FontFactory::helveticaBoldOblique(),
            default => FontFactory::helvetica(),
        };
    }

    private static function normalize(string $family): string
    {
        return strtolower(trim($family, " \t\r\n\"'"));
    }
}
