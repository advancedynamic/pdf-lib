<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Document\PdfDocument;
use PdfLib\Font\Font;
use PdfLib\Page\PageSize;

/**
 * HTML to PDF Converter.
 *
 * Converts HTML content to PDF documents using pure PHP.
 * Supports common HTML elements and CSS styling, but not floats, positioning,
 * flexbox and grid.
 *
 * Safe for untrusted HTML: it can not read local files or reach the network
 * unless setImageDirectory() or allowRemoteImages() permits it. Images in data
 * URIs always work. JPEG and PNG are supported. An image that can not be loaded
 * is replaced by its alternative text, and getWarnings() tells why. HTML above 10
 * MB, 5 MB of text or 100000 elements, nested too deeply or with more pages than
 * setMaxPages() allows is refused with a ConversionException. Documents close to
 * these limits need several hundred MB of memory.
 *
 * @example
 * ```php
 * $converter = new HtmlConverter();
 * $pdf = $converter->convert('<h1>Hello World</h1><p>This is a paragraph.</p>');
 * $pdf->save('output.pdf');
 *
 * // Or with options
 * $converter = HtmlConverter::create()
 *     ->setPageSize('A4')
 *     ->setMargins(50, 50, 50, 50)
 *     ->setDefaultFont('Helvetica', 12);
 *
 * $pdf = $converter->convertFile('document.html');
 * ```
 */
class HtmlConverter
{
    private PageSize $pageSize;
    private float $marginTop = 50;
    private float $marginRight = 50;
    private float $marginBottom = 50;
    private float $marginLeft = 50;
    private string $defaultFontFamily = 'Helvetica';
    private float $defaultFontSize = 12;
    private string $defaultEncoding = 'UTF-8';
    private string $mediaType = 'print';

    private int $maxPages = 2000;

    /** @var array<string, array<string, mixed>> */
    private array $defaultStyles = [];

    private FontResolver $fonts;
    private HttpFetcher $fetcher;

    private ?string $baseUrl = null;
    /** @var list<string> */
    private array $imageDirectories = [];
    private bool $allowRemoteImages = false;
    private bool $enableImages = true;
    private bool $enableLinks = true;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct()
    {
        $this->pageSize = PageSize::a4();
        $this->fonts = new FontResolver();
        $this->fetcher = new HttpFetcher();
        $this->initDefaultStyles();
    }

    /**
     * Create a new converter instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Convert HTML string to PDF.
     *
     * @throws ConversionException If the HTML exceeds a limit
     */
    public function convert(string $html): PdfDocument
    {
        return $this->convertHtml($html, $this->defaultEncoding, $this->baseUrl, $this->imageDirectories);
    }

    /**
     * Convert HTML file to PDF.
     *
     * Images next to the file are only loaded if setImageDirectory() allows it.
     */
    public function convertFile(string $path): PdfDocument
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("HTML file not found: $path");
        }

        $html = file_get_contents($path);
        if ($html === false) {
            throw new \RuntimeException("Could not read HTML file: $path");
        }

        return $this->convert($html);
    }

    /**
     * Convert HTML from URL to PDF.
     *
     * Only public http and https servers are allowed, also after redirects, see
     * HttpFetcher for the limits. Images of the page are only downloaded after
     * allowRemoteImages(). Local images are never loaded for such a page.
     *
     * @throws ConversionException If the download is refused, fails or exceeds a limit
     */
    public function convertUrl(string $url): PdfDocument
    {
        $response = $this->fetcher->fetch($url);

        $html = $response['body'];
        $encoding = $this->defaultEncoding;
        if (preg_match('/;\s*charset\s*=\s*"?([\w.:-]+)/i', $response['contentType'], $match) === 1) {
            $converted = HtmlParser::decode($html, $match[1]);
            if ($converted !== null) {
                $html = "\xEF\xBB\xBF" . $converted;
            }
        }

        return $this->convertHtml($html, $encoding, $response['url'], []);
    }

    /**
     * Get messages about missing images and characters, and about CSS without effect, in the last document.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param list<string> $imageDirectories
     */
    private function convertHtml(string $html, string $encoding, ?string $baseUrl, array $imageDirectories): PdfDocument
    {
        $parser = new HtmlParser($html, $encoding, $this->mediaType);
        $elements = $parser->parse();
        $images = new ImageLoader($imageDirectories, $baseUrl, $this->allowRemoteImages ? $this->fetcher : null);

        $this->warnings = $parser->getWarnings();
        [$pageSize, $margins] = $this->getPageLayout($parser->getPageStyles());
        $layoutEngine = new LayoutEngine($pageSize, ...$margins);
        $layoutEngine->setDefaultFont($this->defaultFontFamily, $this->defaultFontSize)
            ->setDefaultStyles($this->enableLinks ? $this->defaultStyles : array_diff_key($this->defaultStyles, ['a' => true]))
            ->setRootStyles($parser->getRootStyles())
            ->setFontResolver($this->fonts)
            ->setMaxPages($this->maxPages)
            ->setImageLoader($this->enableImages ? $images->load(...) : null);

        $pages = $layoutEngine->layout($elements);
        $this->warnings = [
            ...$this->warnings,
            ...$layoutEngine->getWarnings(),
            ...$images->getWarnings(),
            ...FontResolver::describeMissing($layoutEngine->getMissingCharacters()),
        ];

        return (new LayoutRenderer($this->fonts, $this->enableLinks, $baseUrl))->render($pages, $pageSize);
    }

    /**
     * Get the page size and margins. Those of "@page" replace the ones of the converter.
     *
     * @param array<string, string> $css
     * @return array{PageSize, array{float, float, float, float}}
     */
    private function getPageLayout(array $css): array
    {
        $pageSize = $this->pageSize;
        if (isset($css['size'])) {
            $pageSize = self::parsePageSize($css['size'], $pageSize);
            if ($pageSize === null) {
                $pageSize = $this->pageSize;
                $this->warnings[] = 'CSS without effect: @page size: ' . mb_strimwidth(mb_scrub($css['size'], 'UTF-8'), 0, 40);
            }
        }

        $width = $pageSize->getWidth();
        $height = $pageSize->getHeight();
        $get = fn(string $side, float $default, float $percentOf): float => isset($css["margin-$side"])
            ? max(0.0, Css::length($css["margin-$side"], $this->defaultFontSize, $this->defaultFontSize, $percentOf) ?? $default)
            : $default;
        $margins = [
            $get('top', $this->marginTop, $height),
            $get('right', $this->marginRight, $width),
            $get('bottom', $this->marginBottom, $height),
            $get('left', $this->marginLeft, $width),
        ];

        // The document must not be able to leave no space, for example with a tiny page.
        if ($css !== [] && ($width - $margins[1] - $margins[3] < 36 || $height - $margins[0] - $margins[2] < 36)) {
            $this->warnings[] = 'The margins of the page are too large, smaller ones are used';
            $margins = [
                min($margins[0], $height / 10),
                min($margins[1], $width / 10),
                min($margins[2], $height / 10),
                min($margins[3], $width / 10),
            ];
        }

        return [$pageSize, $margins];
    }

    private static function parsePageSize(string $value, PageSize $default): ?PageSize
    {
        $size = null;
        $lengths = [];
        $orientation = '';
        foreach (preg_split('/\s+/', strtolower(trim($value))) ?: [] as $word) {
            $length = Css::length($word, 12.0, 12.0);
            if ($word === 'landscape' || $word === 'portrait') {
                $orientation = $word;
            } elseif ($length !== null) {
                $lengths[] = $length;
            } elseif ($word !== 'auto') {
                $size = match ($word) {
                    'a3' => PageSize::a3(),
                    'a4' => PageSize::a4(),
                    'a5' => PageSize::a5(),
                    'a6' => PageSize::fromMm(105, 148, 'A6'),
                    'b4' => PageSize::fromMm(250, 353, 'B4'),
                    'b5' => PageSize::fromMm(176, 250, 'B5'),
                    'letter' => PageSize::letter(),
                    'legal' => PageSize::legal(),
                    'ledger', 'tabloid' => PageSize::tabloid(),
                    default => null,
                };
                if ($size === null) {
                    return null;
                }
            }
        }
        if ($lengths !== []) {
            if (count($lengths) > 2 || min($lengths) < 48) {
                return null;
            }
            $size = PageSize::create($lengths[0], $lengths[1] ?? $lengths[0]);
        }
        $size ??= $default;

        return match ($orientation) {
            'landscape' => $size->landscape(),
            'portrait' => $size->portrait(),
            default => $size,
        };
    }

    /**
     * Set page size.
     *
     * @param string|PageSize $size Page size name or PageSize object
     */
    public function setPageSize(string|PageSize $size): self
    {
        if (is_string($size)) {
            $this->pageSize = match (strtolower($size)) {
                'a3' => PageSize::a3(),
                'a4' => PageSize::a4(),
                'a5' => PageSize::a5(),
                'letter' => PageSize::letter(),
                'legal' => PageSize::legal(),
                default => PageSize::a4(),
            };
        } else {
            $this->pageSize = $size;
        }

        return $this;
    }

    /**
     * Set landscape orientation.
     */
    public function setLandscape(bool $landscape = true): self
    {
        if ($landscape) {
            $this->pageSize = $this->pageSize->landscape();
        }

        return $this;
    }

    /**
     * Set page margins.
     */
    public function setMargins(
        float $top,
        float $right,
        float $bottom,
        float $left,
    ): self {
        $this->marginTop = $top;
        $this->marginRight = $right;
        $this->marginBottom = $bottom;
        $this->marginLeft = $left;

        return $this;
    }

    /**
     * Set uniform margins.
     */
    public function setMargin(float $margin): self
    {
        return $this->setMargins($margin, $margin, $margin, $margin);
    }

    /**
     * Set default font.
     */
    public function setDefaultFont(string $family, float $size = 12): self
    {
        $this->defaultFontFamily = $family;
        $this->defaultFontSize = $size;

        return $this;
    }

    /**
     * Register a font for a family name used in the HTML.
     *
     * Other families are mapped to Helvetica, Times or Courier. These only have
     * the characters of Western European languages.
     */
    public function registerFont(
        string $family,
        Font $regular,
        ?Font $bold = null,
        ?Font $italic = null,
        ?Font $boldItalic = null,
    ): self {
        $this->fonts->register($family, $regular, $bold, $italic, $boldItalic);

        return $this;
    }

    /**
     * Set the number of pages after which the conversion stops with an exception.
     */
    public function setMaxPages(int $pages): self
    {
        $this->maxPages = $pages;

        return $this;
    }

    /**
     * Set the encoding of HTML that does not declare one.
     */
    public function setEncoding(string $encoding): self
    {
        $this->defaultEncoding = $encoding;

        return $this;
    }

    /**
     * Set the media type for "@media" rules and style elements with a media attribute.
     *
     * The default is "print". With "screen", rules for print are ignored, like
     * dompdf does by default. Rules for all media always apply. Conditions such as
     * "(max-width: 600px)" are never met for other types than "print".
     */
    public function setMediaType(string $type): self
    {
        $type = strtolower(trim($type));
        if (preg_match('/^[a-z]+$/D', $type) !== 1 || in_array($type, ['all', 'not', 'only', 'and'], true)) {
            throw new \InvalidArgumentException('The media type must be a word such as "print" or "screen"');
        }
        $this->mediaType = $type;

        return $this;
    }

    /**
     * Set base URL for relative resources.
     *
     * A http or https URL is used for relative image sources. They are only
     * downloaded after allowRemoteImages(). A directory is the same as
     * setImageDirectory().
     */
    public function setBaseUrl(string $url): self
    {
        if (preg_match('~^https?://~i', $url) !== 1) {
            return $this->setImageDirectory($url);
        }

        $this->baseUrl = str_ends_with($url, '/') ? $url : $url . '/';

        return $this;
    }

    /**
     * Allow images from a local directory and the directories below it.
     *
     * Without this call the HTML can not read local files. Image sources are
     * taken relative to the directory, also if they start with a slash. Absolute
     * paths of files in it work too. Paths and links that lead out of it are
     * refused, unless they lead to another one of the directories.
     *
     * @param string|null $directory Null to allow no local images, which is the default
     * @param string ...$others More directories, in which an image is searched after the first one
     */
    public function setImageDirectory(?string $directory, string ...$others): self
    {
        $directories = $directory === null ? [] : [$directory, ...array_values($others)];
        foreach ($directories as $path) {
            if (!is_dir($path)) {
                throw new \InvalidArgumentException("Image directory not found: $path");
            }
        }
        $this->imageDirectories = $directories;

        return $this;
    }

    /**
     * Allow images to be downloaded. They are not by default.
     *
     * The limits of HttpFetcher apply: public http and https servers only, and
     * a limited size and time. At most 100 images are downloaded.
     */
    public function allowRemoteImages(bool $allow = true): self
    {
        $this->allowRemoteImages = $allow;

        return $this;
    }

    /**
     * Set the limits for convertUrl() and remote images.
     */
    public function setHttpFetcher(HttpFetcher $fetcher): self
    {
        $this->fetcher = $fetcher;

        return $this;
    }

    /**
     * Enable or disable image loading.
     */
    public function enableImages(bool $enable = true): self
    {
        $this->enableImages = $enable;

        return $this;
    }

    /**
     * Show links with their own style and make them clickable, or show them like
     * the text around them.
     *
     * Only http, https, mailto and tel links can be clicked. Relative ones need
     * setBaseUrl(). Links to other places in the same document are only drawn.
     */
    public function enableLinks(bool $enable = true): self
    {
        $this->enableLinks = $enable;

        return $this;
    }

    /**
     * Set default styles by tag name. Properties that are not given are kept.
     *
     * @param array<string, array<string, mixed>> $styles
     */
    public function setDefaultStyles(array $styles): self
    {
        foreach ($styles as $tag => $declarations) {
            $this->defaultStyles[$tag] = array_merge($this->defaultStyles[$tag] ?? [], $declarations);
        }

        return $this;
    }

    /**
     * Initialize default CSS styles for HTML elements.
     */
    private function initDefaultStyles(): void
    {
        $this->defaultStyles = [
            'body' => [
                'line-height' => '1.4',
                'color' => '#000000',
            ],
            'h1' => [
                'font-size' => '24pt',
                'font-weight' => 'bold',
                'margin-top' => '20pt',
                'margin-bottom' => '10pt',
            ],
            'h2' => [
                'font-size' => '20pt',
                'font-weight' => 'bold',
                'margin-top' => '18pt',
                'margin-bottom' => '8pt',
            ],
            'h3' => [
                'font-size' => '16pt',
                'font-weight' => 'bold',
                'margin-top' => '16pt',
                'margin-bottom' => '6pt',
            ],
            'h4' => [
                'font-size' => '14pt',
                'font-weight' => 'bold',
                'margin-top' => '14pt',
                'margin-bottom' => '4pt',
            ],
            'h5' => [
                'font-size' => '12pt',
                'font-weight' => 'bold',
                'margin-top' => '12pt',
                'margin-bottom' => '4pt',
            ],
            'h6' => [
                'font-size' => '10pt',
                'font-weight' => 'bold',
                'margin-top' => '10pt',
                'margin-bottom' => '4pt',
            ],
            'p' => [
                'margin-top' => '0pt',
                'margin-bottom' => '10pt',
            ],
            'ul' => [
                'margin-top' => '0pt',
                'margin-bottom' => '10pt',
                'padding-left' => '20pt',
            ],
            'ol' => [
                'margin-top' => '0pt',
                'margin-bottom' => '10pt',
                'padding-left' => '20pt',
            ],
            'li' => [
                'margin-bottom' => '4pt',
            ],
            'table' => [
                'border-collapse' => 'separate',
                'border-spacing' => '2px',
                'margin-bottom' => '10pt',
            ],
            'th' => [
                'font-weight' => 'bold',
                'padding' => '1px',
                'text-align' => 'center',
            ],
            'td' => [
                'padding' => '1px',
            ],
            'a' => [
                'color' => '#0000ff',
                'text-decoration' => 'underline',
            ],
            'strong' => [
                'font-weight' => 'bold',
            ],
            'b' => [
                'font-weight' => 'bold',
            ],
            'em' => [
                'font-style' => 'italic',
            ],
            'i' => [
                'font-style' => 'italic',
            ],
            'u' => [
                'text-decoration' => 'underline',
            ],
            'hr' => [
                'margin-top' => '10pt',
                'margin-bottom' => '10pt',
                'border-top' => '1pt solid #000000',
            ],
            'blockquote' => [
                'margin-left' => '20pt',
                'margin-right' => '20pt',
                'padding-left' => '10pt',
                'border-left' => '3pt solid #cccccc',
                'color' => '#666666',
            ],
            'code' => [
                'font-family' => 'Courier',
                'background-color' => '#f5f5f5',
                'padding' => '2pt',
            ],
            'pre' => [
                'font-family' => 'Courier',
                'background-color' => '#f5f5f5',
                'padding' => '10pt',
                'margin-bottom' => '10pt',
                'white-space' => 'pre',
            ],
            'img' => [
                'max-width' => '100%',
            ],
            'dd' => [
                'margin-left' => '20pt',
            ],
            'figure' => [
                'margin-bottom' => '10pt',
            ],
            'mark' => [
                'background-color' => '#ffff00',
            ],
            'caption' => [
                'text-align' => 'center',
                'margin-bottom' => '4pt',
            ],
            'kbd' => [
                'font-family' => 'Courier',
            ],
            'samp' => [
                'font-family' => 'Courier',
            ],
            'tt' => [
                'font-family' => 'Courier',
            ],
        ];
    }
}
