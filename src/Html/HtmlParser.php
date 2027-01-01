<?php

declare(strict_types=1);

namespace PdfLib\Html;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Parses HTML into a structured element tree.
 *
 * Nothing is loaded while parsing. External style sheets and scripts are ignored.
 */
class HtmlParser
{
    private const MAX_BYTES = 10_000_000;
    private const MAX_TEXT_BYTES = 5_000_000;
    private const MAX_ELEMENTS = 100_000;
    private const MAX_ATTRIBUTES = 500_000;
    private const MAX_ATTRIBUTES_PER_TAG = 256;

    private const SKIPPED = [
        'script', 'style', 'head', 'meta', 'link', 'title', 'base', 'template', 'iframe', 'object',
        'embed', 'applet', 'svg', 'math', 'canvas', 'video', 'audio', 'select', 'input', 'datalist',
    ];

    private const ATTRIBUTES = [
        'href', 'src', 'width', 'height', 'alt', 'colspan', 'rowspan', 'start', 'value', 'border', 'cellpadding',
    ];

    private string $html;
    private string $encoding;
    private StyleSheet $styleSheet;
    private int $count = 0;
    private int $textBytes = 0;

    /** Properties that have no effect, with the values that do not need one */
    private const UNSUPPORTED = [
        'float' => ['none', 'left', 'right'],
        'position' => ['static', 'relative', 'absolute', 'fixed'],
        'display' => [
            'none', 'inline', 'block', 'list-item', 'flow-root', 'inline-block', 'table', 'inline-table', 'table-row', 'table-cell',
            'table-caption', 'table-header-group', 'table-row-group', 'table-footer-group', 'table-column', 'table-column-group',
            'inherit', 'initial',
        ],
        'transform' => ['none'],
        'word-spacing' => ['normal', '0', '0px'],
        'box-shadow' => ['none'],
        'background-image' => ['none'],
        'column-count' => ['auto', '1'],
        'writing-mode' => ['horizontal-tb'],
        'min-width' => ['auto', '0', '0px'],
        'max-width' => ['none', '100%'],
        'min-height' => ['auto', '0', '0px'],
        'max-height' => ['none', '100%'],
        'border-top-style' => self::BORDER_STYLES,
        'border-right-style' => self::BORDER_STYLES,
        'border-bottom-style' => self::BORDER_STYLES,
        'border-left-style' => self::BORDER_STYLES,
    ];

    /** Other styles are drawn as solid lines */
    private const BORDER_STYLES = ['none', 'hidden', 'solid', 'dashed', 'dotted', 'inherit', 'initial'];

    /** Tag name of a page number. HTML can not contain it. */
    public const COUNTER = '::counter';

    /** @var array<string, string> */
    private array $rootStyles = [];

    /** @var array<string, string> */
    private array $pageStyles = [];

    /** @var array<string, true> Declarations without effect */
    private array $unsupported = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param string $encoding Encoding for HTML that has no byte order mark or charset declaration
     * @param string $media Media type for "@media" rules
     */
    public function __construct(string $html, string $encoding = 'UTF-8', private readonly string $media = 'print')
    {
        $this->html = $html;
        $this->encoding = $encoding;
        $this->styleSheet = new StyleSheet($this->media);
    }

    /**
     * Parse HTML and return element tree.
     *
     * @return array<HtmlElement>
     * @throws ConversionException If the HTML is too large or nested too deeply
     */
    public function parse(): array
    {
        if (strlen($this->html) > self::MAX_BYTES) {
            throw new ConversionException('The HTML is larger than ' . self::MAX_BYTES . ' bytes');
        }

        $this->styleSheet = new StyleSheet($this->media);
        $this->count = $this->textBytes = 0;
        $this->rootStyles = $this->pageStyles = $this->unsupported = $this->warnings = [];

        $html = $this->prepareHtml();
        $dom = new DOMDocument();
        // Collected errors need far more memory than the HTML they are about
        $previous = libxml_use_internal_errors(false);
        try {
            libxml_clear_errors();
            $dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $error = libxml_get_last_error();
            // libxml stops after a fatal error and drops the rest of the document
            if ($error !== false && $error->level === LIBXML_ERR_FATAL) {
                throw new ConversionException('The HTML cannot be parsed: ' . trim($error->message));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        foreach ($dom->getElementsByTagName('style') as $style) {
            $css = mb_decode_numericentity($style->textContent, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
            $this->findFunctions($css);
            $this->styleSheet->add($css, $style->getAttribute('media'));
        }

        $root = $dom->documentElement;
        if ($root === null) {
            return [];
        }
        $body = $dom->getElementsByTagName('body')->item(0) ?? $root;

        $this->rootStyles = $this->getStyles($root);
        if ($body !== $root) {
            $this->rootStyles = array_replace($this->rootStyles, $this->getStyles($body));
        }

        $elements = $this->parseNode($body, true);
        $this->pageStyles = $this->styleSheet->getPageStyles();
        if ($this->unsupported !== []) {
            $this->warnings[] = 'CSS without effect: ' . implode(', ', array_keys($this->unsupported));
        }
        if ($this->styleSheet->getIgnored() !== []) {
            $this->warnings[] = 'CSS rules without effect: ' . implode(', ', $this->styleSheet->getIgnored());
        }
        $this->styleSheet = new StyleSheet($this->media);

        return $elements;
    }

    /**
     * Get the declarations of "@page". Available after parse().
     *
     * @return array<string, string>
     */
    public function getPageStyles(): array
    {
        return $this->pageStyles;
    }

    /**
     * Get messages about styles that are not supported. Available after parse().
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    private function findFunctions(string $css): void
    {
        foreach (['var', 'calc'] as $function) {
            if (stripos($css, "$function(") !== false) {
                $this->unsupported["$function()"] = true;
            }
        }
    }

    /**
     * Get the styles of the html and body elements. Available after parse().
     *
     * @return array<string, string>
     */
    public function getRootStyles(): array
    {
        return $this->rootStyles;
    }

    /**
     * Prepare HTML for parsing.
     *
     * The result is pure ASCII, so libxml can not guess a wrong encoding.
     */
    private function prepareHtml(): string
    {
        [$html, $hasHtml, $hasBody] = self::scan(str_replace("\0", '', $this->toUtf8()));
        if (preg_match('/[\x80-\xFF]/', $html) === 1) {
            $html = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        }

        if (!$hasHtml) {
            return $hasBody ? '<html>' . $html . '</html>' : '<html><body>' . $html . '</body></html>';
        }

        return $html;
    }

    /**
     * Remove comments, declarations, scripts and meta elements, and check limits.
     *
     * libxml needs quadratic time for the attributes of a tag and about 100 bytes
     * for each element, so this has to be limited before it gets the HTML.
     *
     * @return array{string, bool, bool} HTML, and whether it has html and body elements
     */
    private static function scan(string $html): array
    {
        $result = '';
        $length = strlen($html);
        $position = $copied = 0;
        $elements = $endTags = $attributes = 0;
        $hasHtml = $hasBody = false;

        while ($position < $length && ($position = strpos($html, '<', $position)) !== false) {
            $start = $position;
            $next = $html[$start + 1] ?? '';

            if ($next === '!' || $next === '?') {
                $isComment = substr($html, $start, 4) === '<!--';
                $end = strpos($html, $isComment ? '-->' : '>', $start + 2);
                $end = $end === false ? $length : $end + ($isComment ? 3 : 1);
            } elseif ($next === '/') {
                $position++;
                // An end tag without start tag can create an element too
                if (++$endTags > self::MAX_ELEMENTS) {
                    throw new ConversionException('The HTML has more than ' . self::MAX_ELEMENTS . ' end tags');
                }
                continue;
            } elseif (!ctype_alpha($next)) {
                // Text like "3 < 4", which libxml would drop
                $result .= substr($html, $copied, $start - $copied) . '&lt;';
                $position = $copied = $start + 1;
                continue;
            } else {
                $nameLength = strcspn($html, " \t\r\n\f/><", $start + 1);
                $name = strtolower(substr($html, $start + 1, min($nameLength, 20)));
                [$position, $count] = self::skipAttributes($html, $start + 1 + $nameLength);
                $attributes += $count;
                if ($attributes > self::MAX_ATTRIBUTES) {
                    throw new ConversionException('The HTML has more than ' . self::MAX_ATTRIBUTES . ' attributes');
                }
                if (++$elements > self::MAX_ELEMENTS) {
                    throw new ConversionException('The HTML has more than ' . self::MAX_ELEMENTS . ' elements');
                }

                $hasHtml = $hasHtml || $name === 'html';
                $hasBody = $hasBody || $name === 'body';
                if ($name === 'style') {
                    $position = self::findEndTag($html, $name, $position);
                }
                if ($name !== 'script' && $name !== 'meta') {
                    continue;
                }
                $end = $position;
                if ($name === 'script' && $html[$end - 2] !== '/') {
                    $end = self::findEndTag($html, $name, $end);
                    $end = $end < $length ? strpos($html, '>', $end) : false;
                    $end = $end === false ? $length : $end + 1;
                }
            }

            $result .= substr($html, $copied, $start - $copied);
            $position = $copied = $end;
        }

        return [$result . substr($html, $copied), $hasHtml, $hasBody];
    }

    /**
     * @return array{int, int} Position after the tag, and the number of attributes
     */
    private static function skipAttributes(string $html, int $position): array
    {
        $length = strlen($html);
        $space = " \t\r\n\f";

        for ($count = 0; $count <= self::MAX_ATTRIBUTES_PER_TAG; $count++) {
            $position += strspn($html, $space . '/', $position);
            if ($position >= $length) {
                return [$length, $count];
            }
            if ($html[$position] === '>') {
                return [$position + 1, $count];
            }

            // A name can start with "="
            $position++;
            $position += strcspn($html, $space . '/>=', $position);
            $value = $position + strspn($html, $space, $position);
            if (($html[$value] ?? '') !== '=') {
                continue;
            }
            $value++;
            $value += strspn($html, $space, $value);
            $quote = $html[$value] ?? '';
            if ($quote === '"' || $quote === "'") {
                $end = strpos($html, $quote, $value + 1);
                $position = $end === false ? $length : $end + 1;
            } else {
                $position = $value + strcspn($html, $space . '>', $value);
            }
        }

        throw new ConversionException('A tag has more than ' . self::MAX_ATTRIBUTES_PER_TAG . ' attributes');
    }

    /**
     * Find the end tag of an element whose content is not markup.
     */
    private static function findEndTag(string $html, string $name, int $position): int
    {
        return preg_match("~</$name~i", $html, $match, PREG_OFFSET_CAPTURE, $position) === 1 ? $match[0][1] : strlen($html);
    }

    /**
     * Convert the HTML to UTF-8. Invalid sequences become question marks.
     */
    private function toUtf8(): string
    {
        $html = $this->html;
        foreach (["\xEF\xBB\xBF" => 'UTF-8', "\xFE\xFF" => 'UTF-16BE', "\xFF\xFE" => 'UTF-16LE'] as $mark => $encoding) {
            if (str_starts_with($html, $mark)) {
                return self::decode(substr($html, strlen($mark)), $encoding) ?? '';
            }
        }

        $start = substr($html, 0, 4096);
        if (preg_match('/<meta\b[^>]*?\bcharset\s*=\s*["\']?\s*([\w.:-]+)/i', $start, $match) === 1) {
            // A document in UTF-16 could not have been searched
            if (stripos($match[1], 'utf-16') === 0) {
                return mb_scrub($html, 'UTF-8');
            }
            // If it is unknown, use the configured encoding, as browsers do
            $result = self::decode($html, $match[1]);
            if ($result !== null) {
                return $result;
            }
        }

        return self::decode($html, $this->encoding)
            ?? throw new \InvalidArgumentException("Unknown encoding: {$this->encoding}");
    }

    /**
     * Convert text to UTF-8. Returns null if the encoding is not known.
     */
    public static function decode(string $text, string $encoding): ?string
    {
        $encoding = match (strtolower($encoding)) {
            'utf8', 'utf-8' => 'UTF-8',
            // Browsers treat these the same
            'iso-8859-1', 'iso8859-1', 'latin1', 'us-ascii', 'ascii', 'windows-1252', 'cp1252' => 'Windows-1252',
            default => $encoding,
        };
        if ($encoding === 'UTF-8') {
            return mb_scrub($text, 'UTF-8');
        }

        try {
            $result = mb_convert_encoding($text, 'UTF-8', $encoding);
        } catch (\ValueError) {
            return null;
        }

        return is_string($result) ? $result : '';
    }

    /**
     * Parse the children of a DOM node.
     *
     * @param bool $isBlock Whether spaces next to block elements can be dropped
     * @return list<HtmlElement>
     */
    private function parseNode(DOMNode $node, bool $isBlock): array
    {
        $elements = [];
        $space = null;

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $this->textBytes += strlen($child->data);
                if ($this->textBytes > self::MAX_TEXT_BYTES) {
                    throw new ConversionException('The HTML has more than ' . self::MAX_TEXT_BYTES . ' bytes of text');
                }
                $element = new HtmlElement('text', $child->data);
                if (!$isBlock || trim($child->data, " \t\r\n\f") !== '') {
                    if ($space !== null) {
                        $elements[] = $space;
                    }
                    $elements[] = $element;
                    $space = null;
                } elseif ($elements !== [] && !self::isOnOwnLine(end($elements))) {
                    // Kept if another inline element follows
                    $space = $element;
                }
                continue;
            }

            $element = $child instanceof DOMElement ? $this->parseElement($child) : null;
            if ($element === null) {
                continue;
            }
            if ($space !== null && !self::isOnOwnLine($element)) {
                $elements[] = $space;
            }
            $space = null;
            $elements[] = $element;
        }

        return $elements;
    }

    /**
     * Check if spaces next to an element have no effect.
     */
    private static function isOnOwnLine(HtmlElement $element): bool
    {
        return $element->isBlock() && !str_starts_with(strtolower($element->getStyle('display') ?? ''), 'inline');
    }

    private function parseElement(DOMElement $node): ?HtmlElement
    {
        $tagName = strtolower($node->tagName);
        if (in_array($tagName, self::SKIPPED, true)) {
            return null;
        }
        if (++$this->count > self::MAX_ELEMENTS) {
            throw new ConversionException('The HTML has more than ' . self::MAX_ELEMENTS . ' elements');
        }

        $element = new HtmlElement($tagName);

        if ($node->hasAttribute('id')) {
            $element->setId($node->getAttribute('id'));
        }
        if ($node->hasAttribute('class')) {
            $element->setClasses(explode(' ', $node->getAttribute('class')));
        }
        foreach (self::ATTRIBUTES as $name) {
            if ($node->hasAttribute($name)) {
                $element->setAttribute($name, $node->getAttribute($name));
            }
        }
        $styles = $this->getStyles($node);
        foreach ($styles as $property => $value) {
            $element->setStyle($property, $value);
        }
        $this->findUnsupported($styles, $tagName);

        if ($tagName === 'br') {
            $element->setContent("\n");
        } elseif ($tagName === 'img') {
            $element->setContent($node->getAttribute('src'));
        } else {
            $isBlock = $tagName !== 'pre' && ($element->isBlock() || in_array($tagName, ['td', 'th', 'thead', 'tbody', 'tfoot'], true));
            $hasPseudoElements = $this->styleSheet->hasPseudoElements();
            $before = $hasPseudoElements ? $this->createPseudoElement($node, 'before') : null;
            if ($before !== null) {
                $element->addChild($before);
            }
            foreach ($this->parseNode($node, $isBlock) as $child) {
                $element->addChild($child);
            }
            $after = $hasPseudoElements ? $this->createPseudoElement($node, 'after') : null;
            if ($after !== null) {
                $element->addChild($after);
            }
        }

        return $element;
    }

    /**
     * @param array<string, string> $styles
     */
    private function findUnsupported(array $styles, string $tagName): void
    {
        foreach (array_intersect_key($styles, self::UNSUPPORTED) as $property => $value) {
            $value = strtolower(trim($value));
            if (in_array($value, self::UNSUPPORTED[$property], true) || ($tagName === 'img' && in_array($property, ['max-width', 'max-height'], true))) {
                continue;
            }
            // The width of these boxes depends on their content.
            if ($property === 'min-width' && (str_starts_with(strtolower($styles['display'] ?? ''), 'inline-') || isset($styles['float']))) {
                continue;
            }
            if ($property === 'transform' && Transform::parse($value, 1.0, 1.0, 1.0, 1.0) !== null) {
                continue;
            }
            $name = in_array($property, ['display', 'position', 'transform'], true)
                ? "$property: " . mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 30)
                : $property;
            if (str_starts_with($property, 'border-')) {
                $name = 'border-style: ' . mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 30);
            }
            if (count($this->unsupported) < 30) {
                $this->unsupported[$name] = true;
            }
        }
    }

    /**
     * Create the element for "::before" or "::after", if the style sheets have content for it.
     */
    private function createPseudoElement(DOMElement $node, string $name): ?HtmlElement
    {
        [$normal, $important] = $this->styleSheet->match($node, $name);
        $styles = array_replace($normal, $important);
        $content = trim($styles['content'] ?? '');
        if ($content === '' || in_array(strtolower($content), ['none', 'normal'], true)) {
            return null;
        }
        unset($styles['content']);

        $element = new HtmlElement('span');
        foreach ($styles as $property => $value) {
            $element->setStyle($property, $value);
        }
        $this->findUnsupported($styles, 'span');

        $pattern = '/\G\s*(?:"((?:[^"\\\\]|\\\\.)*+)"|\'((?:[^\'\\\\]|\\\\.)*+)\'|counter\(\s*(pages?)\s*(?:,[^)]*)?\)|attr\(\s*([\w-]+)\s*\)|(\S+))/is';
        preg_match_all($pattern, $content, $parts, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($parts as $part) {
            if (($part[5] ?? null) !== null) {
                $this->unsupported['content: ' . mb_strimwidth(mb_scrub($part[5], 'UTF-8'), 0, 30)] = true;
                continue;
            }
            if (($part[3] ?? null) !== null) {
                $child = new HtmlElement(self::COUNTER, strtolower($part[3]));
            } else {
                $text = ($part[4] ?? null) !== null ? $node->getAttribute($part[4]) : self::unescape($part[1] ?? $part[2] ?? '');
                $this->textBytes += strlen($text);
                if ($this->textBytes > self::MAX_TEXT_BYTES) {
                    throw new ConversionException('The HTML has more than ' . self::MAX_TEXT_BYTES . ' bytes of text');
                }
                $child = new HtmlElement('text', $text);
            }
            if (++$this->count > self::MAX_ELEMENTS) {
                throw new ConversionException('The HTML has more than ' . self::MAX_ELEMENTS . ' elements');
            }
            $element->addChild($child);
        }

        return $element;
    }

    /**
     * Replace the escape sequences of a CSS string.
     */
    private static function unescape(string $text): string
    {
        return preg_replace_callback(
            '/\\\\(?:([0-9a-f]{1,6})\s?|(.))/isu',
            static fn(array $match): string => ($match[2] ?? '') !== ''
                ? $match[2]
                : (mb_chr((int) hexdec($match[1]), 'UTF-8') ?: "\u{FFFD}"),
            mb_scrub($text, 'UTF-8'),
        ) ?? '';
    }

    /**
     * Get styles from attributes, style sheets and the style attribute, with shorthands replaced.
     *
     * @return array<string, string>
     */
    private function getStyles(DOMElement $node): array
    {
        [$normal, $important] = $this->styleSheet->match($node);
        $style = $node->getAttribute('style');
        $this->findFunctions($style);
        [$inline, $inlineImportant] = Css::parseDeclarations($style);

        return array_replace(self::getAttributeStyles($node), $normal, $inline, $important, $inlineImportant);
    }

    /**
     * Get styles for presentational attributes.
     *
     * @return array<string, string>
     */
    private static function getAttributeStyles(DOMElement $node): array
    {
        $tagName = strtolower($node->tagName);
        $styles = [];

        foreach (['align' => 'text-align', 'valign' => 'vertical-align', 'bgcolor' => 'background-color'] as $name => $property) {
            if ($node->hasAttribute($name) && ($name !== 'align' || !in_array($tagName, ['table', 'img'], true))) {
                $styles[$property] = $node->getAttribute($name);
            }
        }
        if ($tagName === 'table') {
            $border = self::getTableBorder($node);
            if ($border > 0) {
                $styles['border'] = $border . 'px solid #000000';
            }
            $spacing = trim($node->getAttribute('cellspacing'));
            if (preg_match('/^\d+/', $spacing, $match) === 1) {
                $styles['border-spacing'] = $match[0] . 'px';
            }
            $align = strtolower(trim($node->getAttribute('align')));
            if ($align === 'center' || $align === 'right') {
                $styles['margin-left'] = 'auto';
                $styles['margin-right'] = $align === 'center' ? 'auto' : '0';
            }
        }
        if ($tagName === 'td' || $tagName === 'th') {
            for ($table = $node->parentNode; $table instanceof DOMElement; $table = $table->parentNode) {
                if (strtolower($table->tagName) === 'table') {
                    if (self::getTableBorder($table) > 0) {
                        $styles['border'] = '1px solid #000000';
                    }
                    break;
                }
            }
        }
        if ($tagName === 'font') {
            foreach (['color' => 'color', 'face' => 'font-family'] as $name => $property) {
                if ($node->hasAttribute($name)) {
                    $styles[$property] = $node->getAttribute($name);
                }
            }
        }
        if ($tagName === 'center') {
            $styles['text-align'] = 'center';
        }
        if ($tagName === 'ol' && $node->hasAttribute('type')) {
            $styles['list-style-type'] = match ($node->getAttribute('type')) {
                'a' => 'lower-alpha',
                'A' => 'upper-alpha',
                'i' => 'lower-roman',
                'I' => 'upper-roman',
                default => 'decimal',
            };
        }

        return Css::expand($styles);
    }

    /**
     * Get the border attribute of a table. Without a number it means one pixel.
     */
    private static function getTableBorder(DOMElement $table): int
    {
        if (!$table->hasAttribute('border')) {
            return 0;
        }
        $value = trim($table->getAttribute('border'));

        return preg_match('/^\+?\d/', $value) === 1 ? min(1000, (int) $value) : (str_starts_with($value, '-') ? 0 : 1);
    }
}
