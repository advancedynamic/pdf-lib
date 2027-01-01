<?php

declare(strict_types=1);

namespace PdfLib\Archive;

/**
 * Builds an ICC profile (version 2.1) of the sRGB colour space.
 *
 * The profile is computed from the definition of sRGB in IEC 61966-2-1, so no
 * third-party file has to be shipped.
 *
 * @internal
 */
final class SrgbProfile
{
    public const NAME = 'sRGB IEC61966-2.1';

    /** Standard illuminant D50, as given in the ICC specification. */
    private const D50 = [0.9642, 1.0, 0.8249];

    /**
     * XYZ values of the primaries, adapted from D65 to D50 (Bradford).
     */
    private const PRIMARIES = [
        'rXYZ' => [0.4360747, 0.2225045, 0.0139322],
        'gXYZ' => [0.3850649, 0.7168786, 0.0971045],
        'bXYZ' => [0.1430804, 0.0606169, 0.7141733],
    ];

    /**
     * Bradford adaptation from D65 to D50.
     */
    private const ADAPTATION = [
        1.0478112, 0.0228866, -0.0501270,
        0.0295424, 0.9904844, -0.0170491,
        -0.0092345, 0.0150436, 0.7521316,
    ];

    private const CURVE_SIZE = 1024;

    public static function create(): string
    {
        $tags = [
            'desc' => self::createDescription(self::NAME),
            'cprt' => "text\0\0\0\0No copyright, use freely\0",
            'wtpt' => self::createXyz(self::D50),
            'chad' => "sf32\0\0\0\0" . self::encodeFixed(self::ADAPTATION),
        ];
        foreach (self::PRIMARIES as $tag => $xyz) {
            $tags[$tag] = self::createXyz($xyz);
        }
        $tags['rTRC'] = $tags['gTRC'] = $tags['bTRC'] = self::createCurve();

        $table = pack('N', count($tags));
        $position = 128 + 4 + 12 * count($tags);
        $data = '';
        $offsets = [];
        foreach ($tags as $signature => $content) {
            // The three curves are equal and share their data.
            if (!isset($offsets[$content])) {
                $offsets[$content] = $position + strlen($data);
                $data .= $content . str_repeat("\0", -strlen($content) & 3);
            }
            $table .= $signature . pack('NN', $offsets[$content], strlen($content));
        }

        $header = pack('NNN', $position + strlen($data), 0, 0x02100000)
            . 'mntrRGB XYZ '
            . pack('n6', 2000, 1, 1, 0, 0, 0)
            . 'acsp'
            . str_repeat("\0", 28)          // platform, flags, device, attributes, intent
            . self::encodeFixed(self::D50)
            . str_repeat("\0", 48);         // creator and reserved bytes

        return $header . $table . $data;
    }

    private static function createDescription(string $text): string
    {
        return "desc\0\0\0\0" . pack('N', strlen($text) + 1) . $text . "\0"
            . str_repeat("\0", 4 + 4 + 2 + 1 + 67); // empty Unicode and script parts
    }

    /**
     * @param array{float, float, float} $xyz
     */
    private static function createXyz(array $xyz): string
    {
        return "XYZ \0\0\0\0" . self::encodeFixed($xyz);
    }

    private static function createCurve(): string
    {
        $curve = "curv\0\0\0\0" . pack('N', self::CURVE_SIZE);
        for ($i = 0; $i < self::CURVE_SIZE; $i++) {
            $value = $i / (self::CURVE_SIZE - 1);
            $linear = $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            $curve .= pack('n', (int) round($linear * 65535));
        }

        return $curve;
    }

    /**
     * Encode numbers as s15Fixed16Number.
     *
     * @param array<int, float> $values
     */
    private static function encodeFixed(array $values): string
    {
        $encoded = '';
        foreach ($values as $value) {
            $encoded .= pack('N', (int) round($value * 65536) & 0xFFFFFFFF);
        }

        return $encoded;
    }
}
