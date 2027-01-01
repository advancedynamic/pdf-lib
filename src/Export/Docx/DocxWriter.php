<?php

declare(strict_types=1);

namespace PdfLib\Export\Docx;

use PdfLib\Export\OfficePackage;
use PdfLib\Export\Xml;

/**
 * DOCX file writer.
 *
 * Creates valid DOCX files from structured content.
 * DOCX files are ZIP archives containing XML files following the
 * Office Open XML (OOXML) specification.
 */
class DocxWriter
{
    /** @var list<DocxParagraph|DocxTable> */
    private array $blocks = [];

    private string $defaultFont = 'Arial';
    private int $defaultFontSize = 24; // Half-points (12pt = 24)

    // Page settings (in twips: 1 inch = 1440 twips)
    private int $pageWidth = 12240;   // 8.5 inches
    private int $pageHeight = 15840;  // 11 inches
    private int $marginTop = 1440;    // 1 inch
    private int $marginRight = 1440;
    private int $marginBottom = 1440;
    private int $marginLeft = 1440;

    /**
     * Set page size to A4.
     */
    public function setPageSizeA4(): self
    {
        // A4: 210mm x 297mm = 11906 x 16838 twips
        $this->pageWidth = 11906;
        $this->pageHeight = 16838;

        return $this;
    }

    /**
     * Set page size to Letter.
     */
    public function setPageSizeLetter(): self
    {
        $this->pageWidth = 12240;
        $this->pageHeight = 15840;

        return $this;
    }

    /**
     * Set margins in inches.
     */
    public function setMargins(float $top, float $right, float $bottom, float $left): self
    {
        $this->marginTop = (int) ($top * 1440);
        $this->marginRight = (int) ($right * 1440);
        $this->marginBottom = (int) ($bottom * 1440);
        $this->marginLeft = (int) ($left * 1440);

        return $this;
    }

    /**
     * Set default font.
     */
    public function setDefaultFont(string $font, int $sizePt = 12): self
    {
        $this->defaultFont = $font;
        $this->defaultFontSize = $sizePt * 2; // Convert to half-points

        return $this;
    }

    /**
     * Add a paragraph.
     */
    public function addParagraph(DocxParagraph $paragraph): self
    {
        $this->blocks[] = $paragraph;

        return $this;
    }

    /**
     * Add a table.
     */
    public function addTable(DocxTable $table): self
    {
        $this->blocks[] = $table;

        return $this;
    }

    /**
     * Add simple text paragraph.
     */
    public function addText(
        string $text,
        ?string $style = null,
        bool $bold = false,
        bool $italic = false,
    ): self {
        $paragraph = new DocxParagraph();
        $paragraph->addRun($text, $bold, $italic);

        if ($style !== null) {
            $paragraph->setStyle($style);
        }

        $this->blocks[] = $paragraph;

        return $this;
    }

    /**
     * Add a heading.
     */
    public function addHeading(string $text, int $level = 1): self
    {
        $paragraph = new DocxParagraph();
        $paragraph->addRun($text, true);
        $paragraph->setStyle('Heading' . min(9, max(1, $level)));

        $this->blocks[] = $paragraph;

        return $this;
    }

    /**
     * Add a page break.
     */
    public function addPageBreak(): self
    {
        $paragraph = new DocxParagraph();
        $paragraph->setPageBreak(true);

        $this->blocks[] = $paragraph;

        return $this;
    }

    /**
     * Save the document.
     *
     * @throws \RuntimeException If the file cannot be written
     */
    public function save(string $path): void
    {
        $this->createPackage()->save($path);
    }

    /**
     * Get document as binary string.
     */
    public function getContent(): string
    {
        return $this->createPackage()->getContent();
    }

    private function createPackage(): OfficePackage
    {
        $package = new OfficePackage();
        $this->createContentTypes($package);
        $this->createRels($package);
        $this->createDocument($package);
        $this->createStyles($package);
        $this->createSettings($package);
        $this->createWebSettings($package);
        $this->createFontTable($package);
        $this->createTheme($package);

        return $package;
    }

    /**
     * Create [Content_Types].xml
     */
    private function createContentTypes(OfficePackage $package): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
    <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
    <Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>
    <Override PartName="/word/webSettings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.webSettings+xml"/>
    <Override PartName="/word/fontTable.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.fontTable+xml"/>
    <Override PartName="/word/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>
    <Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>
    <Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>
</Types>
XML;
        $package->add('[Content_Types].xml', $xml);
    }

    /**
     * Create _rels/.rels
     */
    private function createRels(OfficePackage $package): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>
    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML;
        $package->add('_rels/.rels', $xml);

        // Word rels
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>
    <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/webSettings" Target="webSettings.xml"/>
    <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/fontTable" Target="fontTable.xml"/>
    <Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="theme/theme1.xml"/>
</Relationships>
XML;
        $package->add('word/_rels/document.xml.rels', $xml);

        // Core properties
        $date = gmdate('Y-m-d\TH:i:s\Z');
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
    <dc:creator>PdfLib</dc:creator>
    <cp:lastModifiedBy>PdfLib</cp:lastModifiedBy>
    <dcterms:created xsi:type="dcterms:W3CDTF">{$date}</dcterms:created>
    <dcterms:modified xsi:type="dcterms:W3CDTF">{$date}</dcterms:modified>
</cp:coreProperties>
XML;
        $package->add('docProps/core.xml', $xml);

        // App properties
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">
    <Application>PdfLib</Application>
    <DocSecurity>0</DocSecurity>
    <ScaleCrop>false</ScaleCrop>
    <LinksUpToDate>false</LinksUpToDate>
    <SharedDoc>false</SharedDoc>
    <HyperlinksChanged>false</HyperlinksChanged>
</Properties>
XML;
        $package->add('docProps/app.xml', $xml);
    }

    /**
     * Create word/document.xml
     */
    private function createDocument(OfficePackage $package): void
    {
        $body = '';

        foreach ($this->blocks as $block) {
            $body .= $block->toXml();
        }

        // Add section properties
        $body .= <<<XML
        <w:sectPr>
            <w:pgSz w:w="{$this->pageWidth}" w:h="{$this->pageHeight}"/>
            <w:pgMar w:top="{$this->marginTop}" w:right="{$this->marginRight}" w:bottom="{$this->marginBottom}" w:left="{$this->marginLeft}" w:header="720" w:footer="720" w:gutter="0"/>
            <w:cols w:space="720"/>
            <w:docGrid w:linePitch="360"/>
        </w:sectPr>
XML;

        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <w:body>
{$body}
    </w:body>
</w:document>
XML;
        $package->add('word/document.xml', $xml);
    }

    /**
     * Create word/styles.xml
     */
    private function createStyles(OfficePackage $package): void
    {
        $font = Xml::escape($this->defaultFont);
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
    <w:docDefaults>
        <w:rPrDefault>
            <w:rPr>
                <w:rFonts w:ascii="{$font}" w:hAnsi="{$font}" w:cs="{$font}"/>
                <w:sz w:val="{$this->defaultFontSize}"/>
                <w:szCs w:val="{$this->defaultFontSize}"/>
            </w:rPr>
        </w:rPrDefault>
        <w:pPrDefault>
            <w:pPr>
                <w:spacing w:after="200" w:line="276" w:lineRule="auto"/>
            </w:pPr>
        </w:pPrDefault>
    </w:docDefaults>
    <w:style w:type="paragraph" w:styleId="Normal" w:default="1">
        <w:name w:val="Normal"/>
        <w:qFormat/>
    </w:style>
    <w:style w:type="paragraph" w:styleId="Heading1">
        <w:name w:val="Heading 1"/>
        <w:basedOn w:val="Normal"/>
        <w:qFormat/>
        <w:pPr>
            <w:spacing w:before="480" w:after="120"/>
            <w:outlineLvl w:val="0"/>
        </w:pPr>
        <w:rPr>
            <w:b/>
            <w:sz w:val="48"/>
            <w:szCs w:val="48"/>
        </w:rPr>
    </w:style>
    <w:style w:type="paragraph" w:styleId="Heading2">
        <w:name w:val="Heading 2"/>
        <w:basedOn w:val="Normal"/>
        <w:qFormat/>
        <w:pPr>
            <w:spacing w:before="360" w:after="80"/>
            <w:outlineLvl w:val="1"/>
        </w:pPr>
        <w:rPr>
            <w:b/>
            <w:sz w:val="36"/>
            <w:szCs w:val="36"/>
        </w:rPr>
    </w:style>
    <w:style w:type="paragraph" w:styleId="Heading3">
        <w:name w:val="Heading 3"/>
        <w:basedOn w:val="Normal"/>
        <w:qFormat/>
        <w:pPr>
            <w:spacing w:before="280" w:after="80"/>
            <w:outlineLvl w:val="2"/>
        </w:pPr>
        <w:rPr>
            <w:b/>
            <w:sz w:val="28"/>
            <w:szCs w:val="28"/>
        </w:rPr>
    </w:style>
</w:styles>
XML;
        $package->add('word/styles.xml', $xml);
    }

    /**
     * Create word/settings.xml
     */
    private function createSettings(OfficePackage $package): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
    <w:zoom w:percent="100"/>
    <w:defaultTabStop w:val="720"/>
    <w:characterSpacingControl w:val="doNotCompress"/>
    <w:compat>
        <w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/>
    </w:compat>
</w:settings>
XML;
        $package->add('word/settings.xml', $xml);
    }

    /**
     * Create word/webSettings.xml
     */
    private function createWebSettings(OfficePackage $package): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:webSettings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
    <w:optimizeForBrowser/>
    <w:allowPNG/>
</w:webSettings>
XML;
        $package->add('word/webSettings.xml', $xml);
    }

    /**
     * Create word/fontTable.xml
     */
    private function createFontTable(OfficePackage $package): void
    {
        $font = Xml::escape($this->defaultFont);
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:fonts xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
    <w:font w:name="{$font}">
        <w:panose1 w:val="020B0604020202020204"/>
        <w:charset w:val="00"/>
        <w:family w:val="swiss"/>
        <w:pitch w:val="variable"/>
    </w:font>
    <w:font w:name="Times New Roman">
        <w:panose1 w:val="02020603050405020304"/>
        <w:charset w:val="00"/>
        <w:family w:val="roman"/>
        <w:pitch w:val="variable"/>
    </w:font>
    <w:font w:name="Courier New">
        <w:panose1 w:val="02070309020205020404"/>
        <w:charset w:val="00"/>
        <w:family w:val="modern"/>
        <w:pitch w:val="fixed"/>
    </w:font>
</w:fonts>
XML;
        $package->add('word/fontTable.xml', $xml);
    }

    /**
     * Create word/theme/theme1.xml
     */
    private function createTheme(OfficePackage $package): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="Office Theme">
    <a:themeElements>
        <a:clrScheme name="Office">
            <a:dk1><a:sysClr val="windowText" lastClr="000000"/></a:dk1>
            <a:lt1><a:sysClr val="window" lastClr="FFFFFF"/></a:lt1>
            <a:dk2><a:srgbClr val="44546A"/></a:dk2>
            <a:lt2><a:srgbClr val="E7E6E6"/></a:lt2>
            <a:accent1><a:srgbClr val="4472C4"/></a:accent1>
            <a:accent2><a:srgbClr val="ED7D31"/></a:accent2>
            <a:accent3><a:srgbClr val="A5A5A5"/></a:accent3>
            <a:accent4><a:srgbClr val="FFC000"/></a:accent4>
            <a:accent5><a:srgbClr val="5B9BD5"/></a:accent5>
            <a:accent6><a:srgbClr val="70AD47"/></a:accent6>
            <a:hlink><a:srgbClr val="0563C1"/></a:hlink>
            <a:folHlink><a:srgbClr val="954F72"/></a:folHlink>
        </a:clrScheme>
        <a:fontScheme name="Office">
            <a:majorFont>
                <a:latin typeface="Calibri Light"/>
                <a:ea typeface=""/>
                <a:cs typeface=""/>
            </a:majorFont>
            <a:minorFont>
                <a:latin typeface="Calibri"/>
                <a:ea typeface=""/>
                <a:cs typeface=""/>
            </a:minorFont>
        </a:fontScheme>
        <a:fmtScheme name="Office">
            <a:fillStyleLst>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
            </a:fillStyleLst>
            <a:lnStyleLst>
                <a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>
                <a:ln w="12700"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>
                <a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>
            </a:lnStyleLst>
            <a:effectStyleLst>
                <a:effectStyle><a:effectLst/></a:effectStyle>
                <a:effectStyle><a:effectLst/></a:effectStyle>
                <a:effectStyle><a:effectLst/></a:effectStyle>
            </a:effectStyleLst>
            <a:bgFillStyleLst>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
                <a:solidFill><a:schemeClr val="phClr"/></a:solidFill>
            </a:bgFillStyleLst>
        </a:fmtScheme>
    </a:themeElements>
</a:theme>
XML;
        $package->add('word/theme/theme1.xml', $xml);
    }
}
