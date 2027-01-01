<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Parses CSS colors.
 *
 * @internal
 */
final class CssColor
{
    private const NAMES = [
        'aliceblue' => 'f0f8ff', 'antiquewhite' => 'faebd7', 'aqua' => '00ffff', 'aquamarine' => '7fffd4',
        'azure' => 'f0ffff', 'beige' => 'f5f5dc', 'bisque' => 'ffe4c4', 'black' => '000000',
        'blanchedalmond' => 'ffebcd', 'blue' => '0000ff', 'blueviolet' => '8a2be2', 'brown' => 'a52a2a',
        'burlywood' => 'deb887', 'cadetblue' => '5f9ea0', 'chartreuse' => '7fff00', 'chocolate' => 'd2691e',
        'coral' => 'ff7f50', 'cornflowerblue' => '6495ed', 'cornsilk' => 'fff8dc', 'crimson' => 'dc143c',
        'cyan' => '00ffff', 'darkblue' => '00008b', 'darkcyan' => '008b8b', 'darkgoldenrod' => 'b8860b',
        'darkgray' => 'a9a9a9', 'darkgreen' => '006400', 'darkgrey' => 'a9a9a9', 'darkkhaki' => 'bdb76b',
        'darkmagenta' => '8b008b', 'darkolivegreen' => '556b2f', 'darkorange' => 'ff8c00', 'darkorchid' => '9932cc',
        'darkred' => '8b0000', 'darksalmon' => 'e9967a', 'darkseagreen' => '8fbc8f', 'darkslateblue' => '483d8b',
        'darkslategray' => '2f4f4f', 'darkslategrey' => '2f4f4f', 'darkturquoise' => '00ced1', 'darkviolet' => '9400d3',
        'deeppink' => 'ff1493', 'deepskyblue' => '00bfff', 'dimgray' => '696969', 'dimgrey' => '696969',
        'dodgerblue' => '1e90ff', 'firebrick' => 'b22222', 'floralwhite' => 'fffaf0', 'forestgreen' => '228b22',
        'fuchsia' => 'ff00ff', 'gainsboro' => 'dcdcdc', 'ghostwhite' => 'f8f8ff', 'gold' => 'ffd700',
        'goldenrod' => 'daa520', 'gray' => '808080', 'green' => '008000', 'greenyellow' => 'adff2f',
        'grey' => '808080', 'honeydew' => 'f0fff0', 'hotpink' => 'ff69b4', 'indianred' => 'cd5c5c',
        'indigo' => '4b0082', 'ivory' => 'fffff0', 'khaki' => 'f0e68c', 'lavender' => 'e6e6fa',
        'lavenderblush' => 'fff0f5', 'lawngreen' => '7cfc00', 'lemonchiffon' => 'fffacd', 'lightblue' => 'add8e6',
        'lightcoral' => 'f08080', 'lightcyan' => 'e0ffff', 'lightgoldenrodyellow' => 'fafad2', 'lightgray' => 'd3d3d3',
        'lightgreen' => '90ee90', 'lightgrey' => 'd3d3d3', 'lightpink' => 'ffb6c1', 'lightsalmon' => 'ffa07a',
        'lightseagreen' => '20b2aa', 'lightskyblue' => '87cefa', 'lightslategray' => '778899', 'lightslategrey' => '778899',
        'lightsteelblue' => 'b0c4de', 'lightyellow' => 'ffffe0', 'lime' => '00ff00', 'limegreen' => '32cd32',
        'linen' => 'faf0e6', 'magenta' => 'ff00ff', 'maroon' => '800000', 'mediumaquamarine' => '66cdaa',
        'mediumblue' => '0000cd', 'mediumorchid' => 'ba55d3', 'mediumpurple' => '9370db', 'mediumseagreen' => '3cb371',
        'mediumslateblue' => '7b68ee', 'mediumspringgreen' => '00fa9a', 'mediumturquoise' => '48d1cc', 'mediumvioletred' => 'c71585',
        'midnightblue' => '191970', 'mintcream' => 'f5fffa', 'mistyrose' => 'ffe4e1', 'moccasin' => 'ffe4b5',
        'navajowhite' => 'ffdead', 'navy' => '000080', 'oldlace' => 'fdf5e6', 'olive' => '808000',
        'olivedrab' => '6b8e23', 'orange' => 'ffa500', 'orangered' => 'ff4500', 'orchid' => 'da70d6',
        'palegoldenrod' => 'eee8aa', 'palegreen' => '98fb98', 'paleturquoise' => 'afeeee', 'palevioletred' => 'db7093',
        'papayawhip' => 'ffefd5', 'peachpuff' => 'ffdab9', 'peru' => 'cd853f', 'pink' => 'ffc0cb',
        'plum' => 'dda0dd', 'powderblue' => 'b0e0e6', 'purple' => '800080', 'rebeccapurple' => '663399',
        'red' => 'ff0000', 'rosybrown' => 'bc8f8f', 'royalblue' => '4169e1', 'saddlebrown' => '8b4513',
        'salmon' => 'fa8072', 'sandybrown' => 'f4a460', 'seagreen' => '2e8b57', 'seashell' => 'fff5ee',
        'sienna' => 'a0522d', 'silver' => 'c0c0c0', 'skyblue' => '87ceeb', 'slateblue' => '6a5acd',
        'slategray' => '708090', 'slategrey' => '708090', 'snow' => 'fffafa', 'springgreen' => '00ff7f',
        'steelblue' => '4682b4', 'tan' => 'd2b48c', 'teal' => '008080', 'thistle' => 'd8bfd8',
        'tomato' => 'ff6347', 'turquoise' => '40e0d0', 'violet' => 'ee82ee', 'wheat' => 'f5deb3',
        'white' => 'ffffff', 'whitesmoke' => 'f5f5f5', 'yellow' => 'ffff00', 'yellowgreen' => '9acd32',
    ];

    /**
     * Get the components from 0 to 1, or null if the value is not a visible color.
     *
     * @return array{0: float, 1: float, 2: float, 3?: float}|null Red, green and blue, and the opacity if it is below 1
     */
    public static function parse(string $value): ?array
    {
        $value = strtolower(trim($value));
        $value = self::NAMES[$value] ?? $value;

        if (preg_match('/^#?([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/D', $value, $match) === 1) {
            $hex = $match[1];
            if (strlen($hex) < 6) {
                $hex = implode('', array_map(static fn(string $digit): string => $digit . $digit, str_split($hex)));
            }
            $parts = array_map(static fn(string $pair): float => hexdec($pair) / 255, str_split($hex, 2));

            return self::create($parts[0], $parts[1], $parts[2], $parts[3] ?? 1.0);
        }

        $number = '([\d.]+)(%?)';
        $pattern = "/^rgba?\\(\\s*$number\\s*[,\\s]\\s*$number\\s*[,\\s]\\s*$number\\s*(?:[,\\/]\\s*$number\\s*)?\\)$/D";
        if (preg_match($pattern, $value, $match) === 1) {
            $alpha = isset($match[7]) ? (float) $match[7] / (($match[8] ?? '') === '%' ? 100 : 1) : 1.0;

            return self::create(
                (float) $match[1] / ($match[2] === '%' ? 100 : 255),
                (float) $match[3] / ($match[4] === '%' ? 100 : 255),
                (float) $match[5] / ($match[6] === '%' ? 100 : 255),
                $alpha,
            );
        }

        return null;
    }

    /**
     * Get a color on a white background.
     *
     * @return array{float, float, float}|null
     */
    public static function parseOpaque(string $value): ?array
    {
        $color = self::parse($value);

        return $color === null ? null : array_slice(self::over($color, [1.0, 1.0, 1.0]), 0, 3);
    }

    /**
     * Lay a color over another one that covers the same area.
     *
     * @param array{0: float, 1: float, 2: float, 3?: float}|null $top
     * @param array{0: float, 1: float, 2: float, 3?: float}|null $bottom
     * @return ($top is null ? array{0: float, 1: float, 2: float, 3?: float}|null : array{0: float, 1: float, 2: float, 3?: float})
     */
    public static function over(?array $top, ?array $bottom): ?array
    {
        if ($top === null || $bottom === null || !isset($top[3])) {
            return $top ?? $bottom;
        }

        $rest = ($bottom[3] ?? 1.0) * (1 - $top[3]);
        $alpha = $top[3] + $rest;
        $mix = static fn(float $a, float $b): float => ($a * $top[3] + $b * $rest) / $alpha;

        return self::create($mix($top[0], $bottom[0]), $mix($top[1], $bottom[1]), $mix($top[2], $bottom[2]), $alpha);
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3?: float}|null
     */
    private static function create(float $red, float $green, float $blue, float $alpha): ?array
    {
        $alpha = max(0.0, min(1.0, $alpha));
        if ($alpha === 0.0) {
            return null;
        }

        $color = [min(1.0, $red), min(1.0, $green), min(1.0, $blue)];

        return $alpha > 0.999 ? $color : [...$color, $alpha];
    }
}
