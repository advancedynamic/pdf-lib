<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * Character tables for simple fonts: predefined encodings and glyph names.
 *
 * @internal
 */
final class Encodings
{
    /**
     * Runs of characters by first character code.
     */
    private const STANDARD = [
        32 => ' !"#$%&’()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_‘abcdefghijklmnopqrstuvwxyz{|}~',
        161 => '¡¢£⁄¥ƒ§¤\'“«‹›ﬁﬂ',
        177 => '–†‡·',
        182 => '¶•‚„”»…‰',
        191 => '¿',
        193 => '`´ˆ˜¯˘˙¨',
        202 => '˚¸',
        205 => '˝˛ˇ—',
        225 => 'Æ',
        227 => 'ª',
        232 => 'ŁØŒº',
        241 => 'æ',
        245 => 'ı',
        248 => 'łøœß',
    ];

    private const MAC_ROMAN = [
        32 => ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~',
        128 => 'ÄÅÇÉÑÖÜáàâäãåçéèêëíìîïñóòôöõúùûü†°¢£§•¶ß®©™´¨≠ÆØ∞±≤≥¥µ∂∑∏π∫ªºΩæø¿¡¬√ƒ≈∆«»… ÀÃÕŒœ–—“”‘’÷◊ÿŸ⁄¤‹›ﬁﬂ‡·‚„‰ÂÊÁËÈÍÎÏÌÓÔÒÚÛÙıˆ˜¯˘˙˚¸˝˛ˇ',
    ];

    private const WIN_ANSI = [
        32 => ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~',
        128 => '€•‚ƒ„…†‡ˆ‰Š‹Œ•Ž••‘’“”•–—˜™š›œ•žŸ ¡¢£¤¥¦§¨©ª«¬-®¯°±²³´µ¶·¸¹º»¼½¾¿ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖ×ØÙÚÛÜÝÞßàáâãäåæçèéêëìíîïðñòóôõö÷øùúûüýþÿ',
    ];

    private const SYMBOL = [
        32 => ' !∀#∃%&∋()∗+,−./0123456789:;<=>?≅ΑΒΧ∆ΕΦΓΗΙϑΚΛΜΝΟΠΘΡΣΤΥςΩΞΨΖ[∴]⊥_αβχδεφγηιϕκλµνοπθρστυϖωξψζ{|}∼',
        160 => '€ϒ′≤⁄∞ƒ♣♦♥♠↔←↑→↓°±″≥×∝∂•÷≠≡≈…↵ℵℑℜ℘⊗⊕∅∩∪⊃⊇⊄⊂⊆∈∉∠∇∏√⋅¬∧∨⇔⇐⇑⇒⇓◊〈∑',
        241 => '〉∫⌠⌡',
    ];

    private const ZAPF_DINGBATS = [
        32 => ' ✁✂✃✄☎✆✇✈✉☛☞✌✍✎✏✐✑✒✓✔✕✖✗✘✙✚✛✜✝✞✟✠✡✢✣✤✥✦✧★✩✪✫✬✭✮✯✰✱✲✳✴✵✶✷✸✹✺✻✼✽✾✿❀❁❂❃❄❅❆❇❈❉❊❋●❍■❏❐❑❒▲▼◆❖◗❘❙❚❛❜❝❞',
        161 => '❡❢❣❤❥❦❧♣♦♥♠①②③④⑤⑥⑦⑧⑨⑩❶❷❸❹❺❻❼❽❾❿➀➁➂➃➄➅➆➇➈➉➊➋➌➍➎➏➐➑➒➓➔→↔↕➘➙➚➛➜➝➞➟➠➡➢➣➤➥➦➧➨➩➪➫➬➭➮➯',
        241 => '➱➲➳➴➵➶➷➸➹➺➻➼➽➾',
    ];

    /**
     * Glyph names and code points. Names that are a single letter are not listed.
     */
    private const GLYPHS = <<<'NAMES'
        nbspace:20 nonbreakingspace:20 space:20 exclam:21 quotedbl:22 numbersign:23 dollar:24 percent:25
        ampersand:26 quotesingle:27 parenleft:28 parenright:29 asterisk:2A plus:2B comma:2C hyphen:2D
        period:2E slash:2F zero:30 one:31 two:32 three:33 four:34 five:35 six:36 seven:37 eight:38 nine:39
        colon:3A semicolon:3B less:3C equal:3D greater:3E question:3F at:40 bracketleft:5B backslash:5C
        bracketright:5D asciicircum:5E underscore:5F grave:60 braceleft:7B bar:7C braceright:7D
        asciitilde:7E exclamdown:A1 cent:A2 sterling:A3 currency:A4 yen:A5 brokenbar:A6 section:A7
        dieresis:A8 copyright:A9 ordfeminine:AA guillemotleft:AB logicalnot:AC registered:AE macron:AF
        overscore:AF degree:B0 plusminus:B1 twosuperior:B2 threesuperior:B3 acute:B4 mu:B5 paragraph:B6
        middot:B7 periodcentered:B7 cedilla:B8 onesuperior:B9 ordmasculine:BA guillemotright:BB
        onequarter:BC onehalf:BD threequarters:BE questiondown:BF Agrave:C0 Aacute:C1 Acircumflex:C2
        Atilde:C3 Adieresis:C4 Aring:C5 AE:C6 Ccedilla:C7 Egrave:C8 Eacute:C9 Ecircumflex:CA Edieresis:CB
        Igrave:CC Iacute:CD Icircumflex:CE Idieresis:CF Eth:D0 Ntilde:D1 Ograve:D2 Oacute:D3 Ocircumflex:D4
        Otilde:D5 Odieresis:D6 multiply:D7 Oslash:D8 Ugrave:D9 Uacute:DA Ucircumflex:DB Udieresis:DC
        Yacute:DD Thorn:DE germandbls:DF agrave:E0 aacute:E1 acircumflex:E2 atilde:E3 adieresis:E4 aring:E5
        ae:E6 ccedilla:E7 egrave:E8 eacute:E9 ecircumflex:EA edieresis:EB igrave:EC iacute:ED icircumflex:EE
        idieresis:EF eth:F0 ntilde:F1 ograve:F2 oacute:F3 ocircumflex:F4 otilde:F5 odieresis:F6 divide:F7
        oslash:F8 ugrave:F9 uacute:FA ucircumflex:FB udieresis:FC yacute:FD thorn:FE ydieresis:FF
        Amacron:100 amacron:101 Abreve:102 abreve:103 Aogonek:104 aogonek:105 Cacute:106 cacute:107
        Ccircumflex:108 ccircumflex:109 Cdotaccent:10A cdotaccent:10B Ccaron:10C ccaron:10D Dcaron:10E
        dcaron:10F Dcroat:110 dcroat:111 Emacron:112 emacron:113 Ebreve:114 ebreve:115 Edotaccent:116
        edotaccent:117 Eogonek:118 eogonek:119 Ecaron:11A ecaron:11B Gcircumflex:11C gcircumflex:11D
        Gbreve:11E gbreve:11F Gdotaccent:120 gdotaccent:121 Gcedilla:122 Gcommaaccent:122 gcedilla:123
        gcommaaccent:123 Hcircumflex:124 hcircumflex:125 Hbar:126 hbar:127 Itilde:128 itilde:129 Imacron:12A
        imacron:12B Ibreve:12C ibreve:12D Iogonek:12E iogonek:12F Idotaccent:130 dotlessi:131 IJ:132 ij:133
        Jcircumflex:134 jcircumflex:135 Kcedilla:136 Kcommaaccent:136 kcedilla:137 kcommaaccent:137
        kgreenlandic:138 Lacute:139 lacute:13A Lcedilla:13B Lcommaaccent:13B lcedilla:13C lcommaaccent:13C
        Lcaron:13D lcaron:13E Ldot:13F ldot:140 Lslash:141 lslash:142 Nacute:143 nacute:144 Ncedilla:145
        Ncommaaccent:145 ncedilla:146 ncommaaccent:146 Ncaron:147 ncaron:148 napostrophe:149 Eng:14A eng:14B
        Omacron:14C omacron:14D Obreve:14E obreve:14F Ohungarumlaut:150 ohungarumlaut:151 OE:152 oe:153
        Racute:154 racute:155 Rcedilla:156 Rcommaaccent:156 rcedilla:157 rcommaaccent:157 Rcaron:158
        rcaron:159 Sacute:15A sacute:15B Scircumflex:15C scircumflex:15D Scedilla:15E scedilla:15F
        Scaron:160 scaron:161 Tcedilla:162 Tcommaaccent:162 tcedilla:163 tcommaaccent:163 Tcaron:164
        tcaron:165 Tbar:166 tbar:167 Utilde:168 utilde:169 Umacron:16A umacron:16B Ubreve:16C ubreve:16D
        Uring:16E uring:16F Uhungarumlaut:170 uhungarumlaut:171 Uogonek:172 uogonek:173 Wcircumflex:174
        wcircumflex:175 Ycircumflex:176 ycircumflex:177 Ydieresis:178 Zacute:179 zacute:17A Zdotaccent:17B
        zdotaccent:17C Zcaron:17D zcaron:17E longs:17F Schwa:18F florin:192 Ohorn:1A0 ohorn:1A1 Uhorn:1AF
        uhorn:1B0 Acaron:1CD acaron:1CE Icaron:1CF icaron:1D0 Ocaron:1D1 ocaron:1D2 Ucaron:1D3 ucaron:1D4
        Gcaron:1E6 gcaron:1E7 Kcaron:1E8 kcaron:1E9 Oogonek:1EA oogonek:1EB jcaron:1F0 Gacute:1F4 gacute:1F5
        Aringacute:1FA aringacute:1FB AEacute:1FC aeacute:1FD Oslashacute:1FE oslashacute:1FF
        Scommaaccent:218 scommaaccent:219 schwa:259 apostrophemod:2BC circumflex:2C6 caron:2C7
        firsttonechinese:2C9 breve:2D8 dotaccent:2D9 ring:2DA ogonek:2DB tilde:2DC hungarumlaut:2DD
        tonos:384 dieresistonos:385 Alphatonos:386 Epsilontonos:388 Etatonos:389 Iotatonos:38A
        Omicrontonos:38C Upsilontonos:38E Omegatonos:38F iotadieresistonos:390 Alpha:391 Beta:392 Gamma:393
        Epsilon:395 Zeta:396 Eta:397 Theta:398 Iota:399 Kappa:39A Lambda:39B Mu:39C Nu:39D Xi:39E
        Omicron:39F Pi:3A0 Rho:3A1 Sigma:3A3 Tau:3A4 Upsilon:3A5 Phi:3A6 Chi:3A7 Psi:3A8 alphatonos:3AC
        epsilontonos:3AD etatonos:3AE iotatonos:3AF upsilondieresistonos:3B0 alpha:3B1 beta:3B2 gamma:3B3
        delta:3B4 epsilon:3B5 zeta:3B6 eta:3B7 theta:3B8 iota:3B9 kappa:3BA lambda:3BB nu:3BD xi:3BE
        omicron:3BF pi:3C0 rho:3C1 sigma1:3C2 sigma:3C3 tau:3C4 upsilon:3C5 phi:3C6 chi:3C7 psi:3C8
        omega:3C9 iotadieresis:3CA upsilondieresis:3CB omicrontonos:3CC upsilontonos:3CD omegatonos:3CE
        theta1:3D1 Upsilon1:3D2 phi1:3D5 omega1:3D6 afii10023:401 afii10051:402 afii10052:403 afii10053:404
        afii10054:405 afii10055:406 afii10056:407 afii10057:408 afii10058:409 afii10059:40A afii10060:40B
        afii10061:40C afii10062:40E afii10145:40F afii10017:410 afii10018:411 afii10019:412 afii10020:413
        afii10021:414 afii10022:415 afii10024:416 afii10025:417 afii10026:418 afii10027:419 afii10028:41A
        afii10029:41B afii10030:41C afii10031:41D afii10032:41E afii10033:41F afii10034:420 afii10035:421
        afii10036:422 afii10037:423 afii10038:424 afii10039:425 afii10040:426 afii10041:427 afii10042:428
        afii10043:429 afii10044:42A afii10045:42B afii10046:42C afii10047:42D afii10048:42E afii10049:42F
        afii10065:430 afii10066:431 afii10067:432 afii10068:433 afii10069:434 afii10070:435 afii10072:436
        afii10073:437 afii10074:438 afii10075:439 afii10076:43A afii10077:43B afii10078:43C afii10079:43D
        afii10080:43E afii10081:43F afii10082:440 afii10083:441 afii10084:442 afii10085:443 afii10086:444
        afii10087:445 afii10088:446 afii10089:447 afii10090:448 afii10091:449 afii10092:44A afii10093:44B
        afii10094:44C afii10095:44D afii10096:44E afii10097:44F afii10071:451 afii10099:452 afii10100:453
        afii10101:454 afii10102:455 afii10103:456 afii10104:457 afii10105:458 afii10106:459 afii10107:45A
        afii10108:45B afii10109:45C afii10110:45E afii10193:45F afii10146:462 afii10194:463 afii10147:472
        afii10195:473 afii10148:474 afii10196:475 afii10050:490 afii10098:491 Bdotaccent:1E02
        bdotaccent:1E03 Bdotbelow:1E04 bdotbelow:1E05 Ddotaccent:1E0A ddotaccent:1E0B Ddotbelow:1E0C
        ddotbelow:1E0D Dcedilla:1E10 dcedilla:1E11 Fdotaccent:1E1E fdotaccent:1E1F Gmacron:1E20 gmacron:1E21
        Hdotaccent:1E22 hdotaccent:1E23 Hdotbelow:1E24 hdotbelow:1E25 Hdieresis:1E26 hdieresis:1E27
        Hcedilla:1E28 hcedilla:1E29 Kacute:1E30 kacute:1E31 Kdotbelow:1E32 kdotbelow:1E33 Ldotbelow:1E36
        ldotbelow:1E37 Macute:1E3E macute:1E3F Mdotaccent:1E40 mdotaccent:1E41 Mdotbelow:1E42 mdotbelow:1E43
        Ndotaccent:1E44 ndotaccent:1E45 Ndotbelow:1E46 ndotbelow:1E47 Pacute:1E54 pacute:1E55
        Pdotaccent:1E56 pdotaccent:1E57 Rdotaccent:1E58 rdotaccent:1E59 Rdotbelow:1E5A rdotbelow:1E5B
        Sdotaccent:1E60 sdotaccent:1E61 Sdotbelow:1E62 sdotbelow:1E63 Tdotaccent:1E6A tdotaccent:1E6B
        Tdotbelow:1E6C tdotbelow:1E6D Vtilde:1E7C vtilde:1E7D Vdotbelow:1E7E vdotbelow:1E7F Wgrave:1E80
        wgrave:1E81 Wacute:1E82 wacute:1E83 Wdieresis:1E84 wdieresis:1E85 Wdotaccent:1E86 wdotaccent:1E87
        Wdotbelow:1E88 wdotbelow:1E89 Xdotaccent:1E8A xdotaccent:1E8B Xdieresis:1E8C xdieresis:1E8D
        Ydotaccent:1E8E ydotaccent:1E8F Zcircumflex:1E90 zcircumflex:1E91 Zdotbelow:1E92 zdotbelow:1E93
        tdieresis:1E97 wring:1E98 yring:1E99 Adotbelow:1EA0 adotbelow:1EA1 Edotbelow:1EB8 edotbelow:1EB9
        Etilde:1EBC etilde:1EBD Idotbelow:1ECA idotbelow:1ECB Odotbelow:1ECC odotbelow:1ECD Udotbelow:1EE4
        udotbelow:1EE5 Ygrave:1EF2 ygrave:1EF3 Ydotbelow:1EF4 ydotbelow:1EF5 Ytilde:1EF8 ytilde:1EF9
        enspace:2002 figuredash:2012 endash:2013 emdash:2014 afii00208:2015 underscoredbl:2017
        quoteleft:2018 quoteright:2019 quotesinglbase:201A quotereversed:201B quotedblleft:201C
        quotedblright:201D quotedblbase:201E dagger:2020 daggerdbl:2021 bullet:2022 ellipsis:2026
        perthousand:2030 minute:2032 second:2033 guilsinglleft:2039 guilsinglright:203A exclamdbl:203C
        fraction:2044 zerosuperior:2070 foursuperior:2074 fivesuperior:2075 sixsuperior:2076
        sevensuperior:2077 eightsuperior:2078 ninesuperior:2079 parenleftsuperior:207D
        parenrightsuperior:207E nsuperior:207F zeroinferior:2080 oneinferior:2081 twoinferior:2082
        threeinferior:2083 fourinferior:2084 fiveinferior:2085 sixinferior:2086 seveninferior:2087
        eightinferior:2088 nineinferior:2089 parenleftinferior:208D parenrightinferior:208E
        colonmonetary:20A1 franc:20A3 lira:20A4 peseta:20A7 dong:20AB Euro:20AC afii61248:2105 Ifraktur:2111
        afii61289:2113 afii61352:2116 weierstrass:2118 Rfraktur:211C trademark:2122 Omega:2126
        estimated:212E aleph:2135 onethird:2153 twothirds:2154 oneeighth:215B threeeighths:215C
        fiveeighths:215D seveneighths:215E arrowleft:2190 arrowup:2191 arrowright:2192 arrowdown:2193
        arrowboth:2194 carriagereturn:21B5 arrowdblleft:21D0 arrowdblup:21D1 arrowdblright:21D2
        arrowdbldown:21D3 arrowdblboth:21D4 universal:2200 partialdiff:2202 existential:2203 emptyset:2205
        Delta:2206 gradient:2207 element:2208 notelement:2209 suchthat:220B product:220F summation:2211
        minus:2212 asteriskmath:2217 radical:221A proportional:221D infinity:221E orthogonal:221F angle:2220
        logicaland:2227 logicalor:2228 intersection:2229 union:222A integral:222B therefore:2234 ratio:2236
        similar:223C congruent:2245 approxequal:2248 notequal:2260 equivalence:2261 lessequal:2264
        greaterequal:2265 propersubset:2282 propersuperset:2283 notsubset:2284 reflexsubset:2286
        reflexsuperset:2287 circleplus:2295 circlemultiply:2297 perpendicular:22A5 dotmath:22C5 house:2302
        revlogicalnot:2310 integraltop:2320 integraltp:2320 integralbt:2321 angleleft:2329 angleright:232A
        upblock:2580 dnblock:2584 block:2588 lfblock:258C rtblock:2590 ltshade:2591 shade:2592 dkshade:2593
        filledbox:25A0 H22073:25A1 H18543:25AA H18551:25AB triagup:25B2 triagrt:25BA triagdn:25BC
        triaglf:25C4 lozenge:25CA circle:25CB H18533:25CF invbullet:25D8 invcircle:25D9 openbullet:25E6
        smileface:263A invsmileface:263B sun:263C female:2640 male:2642 spade:2660 club:2663 heart:2665
        diamond:2666 musicalnote:266A musicalnotedbl:266B checkmark:2713 ff:FB00 fi:FB01 fl:FB02 ffi:FB03
        ffl:FB04
        NAMES;

    /** @var array<string, array<int, string>> */
    private static array $tables = [];

    /** @var array<string, string>|null */
    private static ?array $glyphs = null;

    /**
     * Get a predefined encoding, or the built-in encoding of Symbol or ZapfDingbats.
     *
     * @return array<int, string>|null UTF-8 text by character code, null for an unknown name
     */
    public static function get(string $name): ?array
    {
        $segments = match ($name) {
            'StandardEncoding' => self::STANDARD,
            'MacRomanEncoding' => self::MAC_ROMAN,
            'WinAnsiEncoding' => self::WIN_ANSI,
            'Symbol' => self::SYMBOL,
            'ZapfDingbats' => self::ZAPF_DINGBATS,
            default => null,
        };
        if ($segments === null) {
            return null;
        }

        if (!isset(self::$tables[$name])) {
            $table = [];
            foreach ($segments as $code => $characters) {
                foreach (self::split($characters) as $character) {
                    $table[$code++] = $character;
                }
            }
            self::$tables[$name] = $table;
        }

        return self::$tables[$name];
    }

    /**
     * Get the text of a glyph name, following the rules of the Adobe Glyph List.
     */
    public static function glyph(string $name): ?string
    {
        // A suffix selects a variant of the same character, as in "a.sc".
        $name = explode('.', $name, 2)[0];
        if ($name === '') {
            return null;
        }

        $text = '';
        foreach (explode('_', $name) as $component) {
            $part = self::component($component);
            if ($part === null) {
                return null;
            }
            $text .= $part;
        }

        return $text;
    }

    /**
     * Encode a code point as UTF-8; null for surrogates and values out of range.
     */
    public static function chr(int $codePoint): ?string
    {
        return match (true) {
            $codePoint < 0, $codePoint > 0x10FFFF => null,
            $codePoint < 0x80 => chr($codePoint),
            $codePoint < 0x800 => chr(0xC0 | $codePoint >> 6) . chr(0x80 | $codePoint & 0x3F),
            $codePoint >= 0xD800 && $codePoint < 0xE000 => null,
            $codePoint < 0x10000 => chr(0xE0 | $codePoint >> 12) . chr(0x80 | $codePoint >> 6 & 0x3F)
                . chr(0x80 | $codePoint & 0x3F),
            default => chr(0xF0 | $codePoint >> 18) . chr(0x80 | $codePoint >> 12 & 0x3F)
                . chr(0x80 | $codePoint >> 6 & 0x3F) . chr(0x80 | $codePoint & 0x3F),
        };
    }

    /**
     * Convert UTF-16BE to UTF-8. Unpaired surrogates become U+FFFD.
     */
    public static function fromUtf16(string $bytes): string
    {
        // Some producers write a single byte for characters below U+0100.
        if (strlen($bytes) === 1) {
            return self::chr(ord($bytes)) ?? '';
        }

        $text = '';
        for ($i = 0, $length = strlen($bytes) - 1; $i < $length; $i += 2) {
            $unit = ord($bytes[$i]) << 8 | ord($bytes[$i + 1]);
            if ($unit >= 0xD800 && $unit < 0xDC00 && $i + 3 <= $length) {
                $low = ord($bytes[$i + 2]) << 8 | ord($bytes[$i + 3]);
                if ($low >= 0xDC00 && $low < 0xE000) {
                    $unit = 0x10000 + (($unit - 0xD800) << 10) + $low - 0xDC00;
                    $i += 2;
                }
            }
            $text .= self::chr($unit) ?? "\u{FFFD}";
        }

        return $text;
    }

    private static function component(string $name): ?string
    {
        if (strlen($name) === 1) {
            return ctype_alpha($name) ? $name : null;
        }

        if (self::$glyphs === null) {
            self::$glyphs = [];
            foreach (preg_split('/\s+/', self::GLYPHS, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
                [$key, $codePoint] = explode(':', $entry);
                self::$glyphs[$key] = (string) self::chr((int) hexdec($codePoint));
            }
        }

        if (isset(self::$glyphs[$name])) {
            return self::$glyphs[$name];
        }

        if (preg_match('/^uni((?:[0-9A-F]{4})+)$/', $name, $match) === 1) {
            return self::fromUtf16((string) hex2bin($match[1]));
        }

        return preg_match('/^u([0-9A-F]{4,6})$/', $name, $match) === 1
            ? self::chr((int) hexdec($match[1]))
            : null;
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        return preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
