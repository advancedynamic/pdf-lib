# PDF-Lib

A PHP 8.1+ library for creating, parsing, and manipulating PDF documents. Pure PHP: no external tools are called. The only Composer dependency is `phpseclib`, which is used for signatures.

## Support

Please consider supporting this project by making a donation via PayPal: https://paypal.me/abahido

## Features

- **Document creation** - Text, embedded TrueType fonts, images, tables, graphics, links
- **PDF/A and accessibility** - PDF/A-2b and PDF/A-3b output, attachments, tagged PDF
- **PDF parsing** - Read structure, metadata and text, including encrypted and damaged files
- **Manipulation** - Merge, split, rotate, crop, stamp, and optimize PDFs
- **Digital signatures** - Sign with X.509 certificates (PAdES B-B, B-T, B-LT) and verify signatures
- **Encryption** - Password protection with RC4, AES-128, and AES-256
- **Forms** - Create, fill and flatten AcroForms
- **HTML and Office to PDF** - Convert HTML/CSS, DOCX, XLSX and PPTX
- **PDF to Office** - Export PDFs to DOCX and XLSX

Changes between versions, including breaking ones, are listed in [CHANGELOG.md](CHANGELOG.md).

## Requirements

- PHP 8.1 or higher with the `ctype`, `mbstring`, `openssl` and `zlib` extensions
- `curl` for timestamps, OCSP and CRLs
- `gd` or `imagick` only if you pass `GdImage` or Imagick objects to `ImageFactory`
- `dom`, `xmlreader` and `zip` for the converters, and `dom` for PDF/A
- `intl` is optional; it normalizes non-ASCII AES-256 passwords

## Installation

```bash
composer require advancedynamic/pdf-lib
```

## Quick Start

### Creating a PDF

`addPage()` adds a page and returns the document. Get the page itself with `getPage()`, which counts from 0.

```php
use PdfLib\Document\PdfDocument;

$pdf = PdfDocument::create()
    ->setTitle('My Document')
    ->setAuthor('John Doe')
    ->addPage();

$pdf->getPage(0)
    ->addText('Hello World!', 100, 750, ['fontSize' => 24])
    ->addText('Welcome to PDF-Lib', 100, 700);

$pdf->save('document.pdf');
```

### Reading a PDF

```php
use PdfLib\Document\PdfDocument;
use PdfLib\Extraction\TextExtractor;

$pdf = PdfDocument::load('document.pdf');
echo 'Pages: ' . $pdf->getPageCount() . "\n";
echo 'Title: ' . $pdf->getMetadata()->getTitle() . "\n";

echo TextExtractor::fromFile('document.pdf')->extractText(0);
```

### Merging PDFs

```php
use PdfLib\Manipulation\Merger;

(new Merger())
    ->addFile('document1.pdf')
    ->addFile('document2.pdf')
    ->addFile('document3.pdf', pages: [1, 3, 5])  // Specific pages
    ->save('merged.pdf');
```

### Signing a PDF

```php
use PdfLib\Security\Signature\Signer;

(new Signer())
    ->loadFile('document.pdf')
    ->loadCertificate('certificate.p12', 'password')
    ->setReason('Document Approval')
    ->signToFile('signed.pdf');
```

### Encrypting a PDF

```php
use PdfLib\Security\Encryption\Encryptor;

(new Encryptor('document.pdf'))
    ->setPasswords('user-password', 'owner-password')
    ->setEncryptionMode(Encryptor::AES_256)
    ->save('encrypted.pdf');
```

---

## Table of Contents

- [Coordinate System](#coordinate-system)
- [Document Creation](#document-creation)
- [Text & Fonts](#text--fonts)
- [Images](#images)
- [Tables](#tables)
- [Graphics](#graphics)
- [PDF/A, Attachments and Tagged PDF](#pdfa-attachments-and-tagged-pdf)
- [PDF Parsing](#pdf-parsing)
- [Manipulation](#manipulation)
- [Digital Signatures](#digital-signatures)
- [Encryption](#encryption)
- [Forms](#forms)
- [Converters](#converters)
- [Testing](#testing)

---

## Coordinate System

PDF uses a coordinate system where:
- **Origin (0, 0)** is at the **bottom-left** corner of the page
- **X axis** increases to the **right**
- **Y axis** increases **upward**
- Units are in **points** (1 point = 1/72 inch)

```
    ┌─────────────────────────────────┐  ← Top of page (y = 842 for A4)
    │                                 │
    │     (100, 700)                  │
    │         ●  ← Text/Image here    │
    │                                 │
    │                                 │
    │     (100, 400)                  │
    │         ●  ← Another element    │
    │                                 │
    │                                 │
    │                                 │
    └─────────────────────────────────┘
  (0,0)                              (595, 0) for A4
  Origin (bottom-left)
```

### Common Page Sizes (in points)

| Size | Width | Height | Notes |
|------|-------|--------|-------|
| A4 | 595 | 842 | Standard international |
| Letter | 612 | 792 | US standard |
| Legal | 612 | 1008 | US legal |
| A3 | 842 | 1191 | Double A4 |

### Page Numbers

`PdfDocument`, `PdfParser` and `TextExtractor` count pages from **0**. The classes in `PdfLib\Manipulation`, form fields, signature fields and the converters count from **1**.

### Positioning Elements

```php
// A4 page dimensions
$width = 595;   // points
$height = 842;  // points

// Position at top-left area
$page->addText('Top Left', 50, 800);

// Position at top-right area
$page->addText('Top Right', 450, 800);

// Position at center
$page->addText('Center', $width / 2 - 30, $height / 2);

// Position at bottom
$page->addText('Bottom', 50, 50);
```

### Positioning Images (QR Code, Logo, etc.)

```php
// drawImage(path, x, y, width, height)

// QR Code at top-right corner
$page->drawImage('qrcode.png', 450, 750, 100, 100);

// Logo at top-left
$page->drawImage('logo.png', 50, 780, 120, 50);

// Signature image at bottom-right
$page->drawImage('signature.png', 400, 50, 150, 60);

// Center an image horizontally
$imageWidth = 200;
$pageWidth = 595;
$x = ($pageWidth - $imageWidth) / 2;  // = 197.5
$page->drawImage('photo.jpg', $x, 400, 200, 150);
```

### Visual Position Reference (A4 Page)

```php
// Common positions on A4 (595 x 842 points)

// Header area (top of page)
$headerY = 800;  // Near top

// Content area
$contentStartY = 750;  // Below header
$contentEndY = 100;    // Above footer

// Footer area
$footerY = 50;   // Near bottom

// Margins
$leftMargin = 50;
$rightMargin = 545;  // 595 - 50

// Example: Invoice layout
$page->drawImage('logo.png', 50, 780, 100, 40);           // Logo top-left
$page->addText('INVOICE', 450, 800, ['fontSize' => 24]); // Title top-right
$page->drawImage('qrcode.png', 480, 50, 80, 80);          // QR code bottom-right
$page->addText('Page 1', 280, 30);                        // Page number bottom-center
```

### Positioning from the Top

```php
$pageHeight = 842;
$margin = 50;

// 100 points from the top
$page->addText('100 points from top', $margin, $pageHeight - 100);

// An image of 100 x 100 points in the top-right corner
$size = 100;
$page->drawImage('qrcode.png', 595 - $margin - $size, $pageHeight - $margin - $size, $size, $size);
```

---

## Document Creation

### Basic Document

```php
use PdfLib\Document\PdfDocument;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;

$document = PdfDocument::create()
    ->setTitle('My Document')
    ->setAuthor('Author Name')
    ->setSubject('Document Subject')
    ->setCreator('My application');

$page = new Page(PageSize::a4());
$page->addText('Hello World', 100, 750);
$document->addPageObject($page);

$document->save('output.pdf');
```

### Page Sizes

```php
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;

$page = new Page(PageSize::a4());                // 595 x 842 points
$page = new Page(PageSize::letter());            // 612 x 792 points
$page = new Page(PageSize::create(400, 600));    // Custom size in points
$page = new Page(PageSize::fromMm(100, 150));    // Custom size in millimeters
$page = new Page(PageSize::a4()->landscape());
```

### Changing an Existing Document

Pages of a loaded document keep their content. New content is drawn over it, or behind it with `drawBehind()`.

```php
use PdfLib\Document\PdfDocument;
use PdfLib\Page\Page;

$pdf = PdfDocument::load('document.pdf');

$pdf->getPage(0)
    ->addText('Received', 450, 800)
    ->drawBehind(fn(Page $page) => $page->drawImage('logo.png', 200, 400, 200, 80));
$pdf->movePage(2, 0);

$pdf->save('changed.pdf');
```

The result is a new file, so existing signatures are removed; only the empty signature fields stay. See the class comment of `PdfDocument` for everything else that is not kept.

### Large Documents

`saveStreaming()` and `writeToStream()` write object by object instead of building the whole file in memory. The pages themselves, their content and images, are still held in memory. `saveStreaming()` needs a writable directory, because it writes a temporary file first.

```php
$pdf->saveStreaming('large.pdf');

$handle = fopen('php://output', 'wb');
$bytes = $pdf->writeToStream($handle);
fclose($handle);
```

---

## Text & Fonts

All text is passed as UTF-8.

### Adding Text

```php
use PdfLib\Content\Text\TextStyle;
use PdfLib\Font\FontFactory;

$page->addText('Simple text', 100, 750);

// Options: font, fontSize, color, rotation (degrees), opacity (0 to 1)
$page->addText('Styled text', 100, 700, [
    'font' => FontFactory::create('Helvetica-Bold'),
    'fontSize' => 16,
    'color' => '#0000FF',       // Or [0, 0, 1], with values from 0 to 1
]);

// Text that wraps at 400 points
$style = new TextStyle(FontFactory::create('Times-Roman'), 12);
$page->addParagraph('A long text that is broken into lines ...', 100, 650, 400, $style);

// Clickable area: x, y, width, height, URI
$page->addText('Our website', 100, 560);
$page->addLink(100, 556, 70, 16, 'https://example.com/');
```

### Standard Fonts

`FontFactory::create()` knows the 14 standard PDF fonts:

- Helvetica, Helvetica-Bold, Helvetica-Oblique, Helvetica-BoldOblique
- Times-Roman, Times-Bold, Times-Italic, Times-BoldItalic
- Courier, Courier-Bold, Courier-Oblique, Courier-BoldOblique
- Symbol, ZapfDingbats

They are not embedded and contain only Western European characters. For other characters, and for PDF/A, embed a font.

### Embedding Fonts

```php
use PdfLib\Font\FontFactory;

$font = FontFactory::fromFile('NotoSans-Regular.ttf');
$page->addText('Zażółć gęślą jaźń, Ελληνικά', 100, 750, ['font' => $font, 'fontSize' => 14]);
```

TrueType fonts are supported, but not OpenType fonts with PostScript (CFF) outlines. Only the characters that are used are embedded. Arabic, Indic and other scripts that need shaping are not laid out correctly.

A font whose license flags forbid embedding is refused with a `FontException`. If you have a license that allows it, pass `ignoreEmbeddingRestrictions: true`.

---

## Images

```php
use PdfLib\Content\Image\ImageFactory;

// drawImage(image, x, y, width, height); x and y are the lower left corner.
// The aspect ratio is kept if the height is left out.
$page->drawImage('photo.jpg', 100, 500, 200, 150);
$page->drawImage('logo.png', 50, 780, 120);

// From binary data
$image = ImageFactory::fromString(file_get_contents('photo.jpg'));
$page->drawImage($image, 100, 300, 200, 150);
```

Supported are JPEG and PNG. Convert other formats first, for example with GD: `ImageFactory::fromGd(imagecreatefromgif('logo.gif'))`.

`ImageFactory::fromUrl()` downloads an image. It contacts only public Internet addresses, also after a redirect; pass `allowPrivateHosts: true` for a URL that you trust. Paths given to `fromFile()` and `drawImage()` are not restricted, so check paths that come from users.

### QR Codes and Barcodes

The library does not create codes; it places an image that you have.

```php
// QR Code positioning examples (A4 page: 595 x 842)

// Top-right corner
$page->drawImage('qrcode.png', 480, 750, 80, 80);

// Bottom-right corner
$page->drawImage('qrcode.png', 480, 50, 80, 80);

// Bottom-left corner
$page->drawImage('qrcode.png', 50, 50, 80, 80);

// Next to text
$page->addText('Scan QR Code:', 50, 600);
$page->drawImage('qrcode.png', 180, 560, 100, 100);
```

### Common Layout Patterns

```php
// Invoice/Document header layout
$page->drawImage('company_logo.png', 50, 780, 150, 50);    // Logo left
$page->drawImage('qrcode.png', 470, 760, 80, 80);          // QR right

// Certificate layout - centered elements
$pageWidth = 595;
$logoWidth = 100;
$page->drawImage('seal.png', ($pageWidth - $logoWidth) / 2, 700, $logoWidth, $logoWidth);

// Footer with multiple images
$page->drawImage('facebook.png', 50, 30, 20, 20);
$page->drawImage('twitter.png', 80, 30, 20, 20);
$page->drawImage('linkedin.png', 110, 30, 20, 20);

// Signature with stamp
$page->drawImage('signature.png', 350, 150, 150, 50);
$page->drawImage('stamp.png', 380, 100, 80, 80);
```

### Position Reference Chart

```
┌─────────────────────────────────────────┐
│  Logo (50, 780)          QR (470, 760)  │  ← Header area
│  ┌─────┐                      ┌────┐    │
│  │     │                      │ QR │    │
│  └─────┘                      └────┘    │
│                                         │
│         Content Area                    │
│         Images at (x, y)                │
│                                         │
│  ┌──────────────┐                       │
│  │   Photo      │  ← (50, 400, 200, 150)│
│  │   200x150    │                       │
│  └──────────────┘                       │
│                                         │
│  Signature (350, 100)    Stamp (430, 80)│  ← Footer area
│  ┌──────────┐            ┌─────┐        │
│  │ Sign     │            │Stamp│        │
│  └──────────┘            └─────┘        │
└─────────────────────────────────────────┘
(0,0)
```

---

## Tables

```php
use PdfLib\Content\Table\Table;

Table::create()
    ->setPosition(50, 700)               // Upper left corner
    ->setWidth(450)
    ->setColumnWidths([150, 200, 100])
    ->setCellPadding(8)
    ->setBorderColor('#C8C8C8')
    ->setHeaderBackgroundColor('#428BCA')
    ->setHeaderTextColor('#FFFFFF')
    ->addHeaderRow(['Name', 'Email', 'Status'])
    ->addRow(['John Doe', 'john@example.com', 'Active'])
    ->addRow(['Jane Smith', 'jane@example.com', 'Pending'])
    ->render($page);
```

---

## Graphics

```php
use PdfLib\Color\RgbColor;

$page->setFillColor(RgbColor::fromHex('#C8C8FF'))
    ->setStrokeColor(new RgbColor(0, 0, 1))          // Values from 0 to 1
    ->drawRectangle(100, 600, 200, 100, fill: true)
    ->drawCircle(400, 650, 50, fill: true, stroke: false)
    ->drawLine(100, 400, 400, 400);
```

For more control, draw on the canvas of the page:

```php
use PdfLib\Color\RgbColor;

$canvas = $page->getCanvas()
    ->setFillColor(new RgbColor(0.8, 1.0, 0.8))
    ->setStrokeColor(new RgbColor(0, 0.5, 0))
    ->setLineWidth(2)
    ->polygon([[100, 300], [150, 350], [200, 300], [150, 250]], fill: true, stroke: true)
    ->roundedRect(250, 250, 150, 100, 12);

$page->applyCanvas($canvas);
```

---

## PDF/A, Attachments and Tagged PDF

### PDF/A

```php
use PdfLib\Archive\Attachment;
use PdfLib\Archive\AttachmentRelationship;
use PdfLib\Archive\PdfAConformance;
use PdfLib\Document\PdfDocument;
use PdfLib\Font\FontFactory;

$pdf = PdfDocument::create()->setTitle('Invoice 2024-001')->addPage();
$pdf->getPage(0)->addText('Invoice', 100, 750, [
    'font' => FontFactory::fromFile('NotoSans-Regular.ttf'),
]);

$pdf->setPdfA(PdfAConformance::PdfA3b)
    ->attachFile(Attachment::fromFile('invoice.xml', 'text/xml', AttachmentRelationship::Alternative))
    ->save('invoice.pdf');
```

- `PdfA2b` cannot have attachments; `PdfA3b` can.
- All fonts have to be embedded.
- Form fields, CMYK colors, ICC-based and separation colors, JPEG 2000 and pages from existing files are not supported in PDF/A. `save()` throws a `PdfAException` or another `WriteException` instead of writing a file that does not conform.
- Changing a PDF/A file removes its PDF/A claim, because the result is not checked again. Signing keeps it, but a visible signature with text then needs an embedded font: see `SignatureField::setFont()`.

Attachments also work without PDF/A.

### Tagged PDF

Tags give assistive technology the reading order and the meaning of the content.

```php
use PdfLib\Content\Table\Table;
use PdfLib\Document\PdfDocument;
use PdfLib\Page\Page;

$pdf = PdfDocument::create()->setTitle('Annual report')->addPage();
$page = $pdf->getPage(0);

$root = $pdf->enableTagging('en');
$root->addHeading($page, 1, 'Annual report', 50, 780);
$root->addParagraph($page, 'This year was a good one.', 50, 740, 495);
$root->addFigure($page, 'chart.png', 'Revenue rose from 10 to 12 million', 50, 500, 300, 200);
$root->addTable($page, Table::create()
    ->setPosition(50, 450)
    ->setWidth(400)
    ->addHeaderRow(['Year', 'Revenue'])
    ->addRow(['2023', '10'])
    ->addRow(['2024', '12']));

// Decoration that is not read aloud
$page->drawArtifact(fn(Page $page) => $page->addText('Page 1', 280, 30));

$pdf->save('tagged.pdf');
```

Content drawn directly with the methods of `Page` is marked as decoration. Only documents created with this library can be tagged. Lists and links have no helpers of their own; use `addElement()` and `addContent()`. Content added with `Page::addContentStream()` is not marked. The output does not claim PDF/UA.

---

## PDF Parsing

### Document Information

```php
use PdfLib\Parser\PdfParser;

$parser = PdfParser::parseFile('document.pdf');
// Or: PdfParser::parseString($content)

echo 'Pages: ' . $parser->getPageCount() . "\n";
echo 'Title: ' . $parser->getInfo()?->get('Title')?->getValue() . "\n";  // Raw bytes, often UTF-16

$page = $parser->getPage(0);          // First page, as a PdfDictionary
$content = $parser->getPageContent(0);
```

Damaged files are repaired as far as possible. For text in UTF-8, use `PdfDocument::load()` and `getMetadata()`.

### Text Extraction

```php
use PdfLib\Extraction\TextExtractor;

$extractor = TextExtractor::fromFile('document.pdf');

echo $extractor->extractText(0);      // First page

foreach ($extractor->extractPositionedText(0) as $text) {
    printf("%.1f %.1f %s\n", $text->x, $text->y, $text->text);
}
```

`extractLines()` and `extractBlocks()` return larger units with their positions. Characters that the document does not identify are returned as U+FFFD. Chinese, Japanese and Korean fonts that rely on a predefined character collection without a ToUnicode map are not supported and throw a `ParseException`. Scans without a text layer have no text; there is no OCR.

### Encrypted Files

Pass the user or owner password. Files with an empty user password open without one.

```php
use PdfLib\Document\PdfDocument;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Parser\PdfParser;

$parser = PdfParser::parseFile('encrypted.pdf', 'password');
$text = TextExtractor::fromFile('encrypted.pdf', 'password')->extractText(0);

// Write the document without protection
PdfDocument::load('encrypted.pdf', 'password')->removeEncryption()->save('decrypted.pdf');
```

A wrong password throws an `InvalidPasswordException`. The permissions of the document are not enforced; check `PdfParser::getPermissions()` if that matters to you. An encrypted document cannot be changed unless `removeEncryption()` is called.

---

## Manipulation

The classes here count pages from 1. They refuse encrypted files.

### Merging

```php
use PdfLib\Manipulation\Merger;

$merger = new Merger();
$merger->addFile('document1.pdf');
$merger->addFile('document2.pdf', pages: '1-3,5');
$merger->addContent(file_get_contents('document3.pdf'));

$merger->save('merged.pdf');
$content = $merger->merge();    // Or as a string
```

### Splitting

```php
use PdfLib\Manipulation\Splitter;

$splitter = new Splitter('document.pdf');

$splitter->extractPages([1, 3, 5])->save('extracted.pdf');
$splitter->extractRange(2, 4)->save('range.pdf');
$splitter->extractFirst(5)->save('first.pdf');
$splitter->extractOddPages()->save('odd.pdf');

foreach ($splitter->splitByPageCount(10) as $i => $chunk) {
    $chunk->save("chunk-$i.pdf");
}
```

### Rotating

```php
use PdfLib\Manipulation\Rotator;

(new Rotator('document.pdf'))->rotatePages(90)->save('rotated.pdf');

(new Rotator('document.pdf'))
    ->rotatePage(1, 90)
    ->rotatePage(3, 180)
    ->save('rotated.pdf');
```

`rotateClockwise()`, `rotateCounterClockwise()`, `rotateUpsideDown()`, `rotateOddPages()` and `rotateEvenPages()` are shortcuts.

### Cropping

```php
use PdfLib\Manipulation\Cropper;

(new Cropper('document.pdf'))->cropToSize('A5')->save('cropped.pdf');
(new Cropper('document.pdf'))->setCropBox(0, 0, 400, 600)->save('cropped.pdf');

(new Cropper('document.pdf'))->addMargin(50)->save('margins.pdf');
(new Cropper('document.pdf'))->addMargins(50, 30, 50, 30)->save('margins.pdf');  // Top, right, bottom, left
```

Cropping only hides content. It stays in the file, so it is not a way to remove confidential parts.

### Stamping & Watermarks

```php
use PdfLib\Manipulation\Stamper;

(new Stamper('document.pdf'))
    ->addWatermark('CONFIDENTIAL', rotation: 45, opacity: 0.3)
    ->addHeader('Company Name')
    ->addPageNumbers('Page {page} of {total}', position: Stamper::POSITION_BOTTOM_CENTER)
    ->addDateStamp('Y-m-d', position: Stamper::POSITION_TOP_RIGHT)
    ->addTextStamp('PAID', ['x' => 100, 'y' => 200, 'fontSize' => 36, 'color' => '#FF0000'])
    ->save('stamped.pdf');
```

The last argument of these methods is an array of options: `font`, `fontSize`, `color`, `opacity`, `rotation`, `position`, `margin`, `x`, `y`, `pages` and `layer`. Watermarks are drawn behind the page content; use `['layer' => Stamper::LAYER_FOREGROUND]` for pages with an opaque background, such as scans.

### Optimization

```php
use PdfLib\Manipulation\Optimizer;

$optimizer = (new Optimizer('document.pdf'))->setLevel(Optimizer::LEVEL_MAXIMUM);
$optimizer->save('optimized.pdf');

$stats = $optimizer->getStatistics();
echo "{$stats['originalSize']} -> {$stats['optimizedSize']} bytes ({$stats['compressionRatio']}% less)\n";
```

Signed documents are refused, because their signatures would become invalid.

---

## Digital Signatures

### Signing

```php
use PdfLib\Security\Signature\SignatureField;
use PdfLib\Security\Signature\Signer;

$field = SignatureField::create('Signature1')
    ->setPage(1)
    ->setPosition(100, 100)
    ->setSize(200, 50)
    ->setSignerName('John Doe');

(new Signer())
    ->loadFile('document.pdf')
    ->loadCertificate('certificate.p12', 'password')
    ->setReason('Document Approval')
    ->setLocation('New York, USA')
    ->setContactInfo('john@example.com')
    ->setSignatureField($field)          // Leave out for an invisible signature
    ->signToFile('signed.pdf');
```

`sign()` returns the PDF as a string. The signature is appended to the file, so earlier signatures stay valid. Encrypted files, files with a damaged cross-reference table and documents certified against changes are refused.

### Certificate Formats

```php
use PdfLib\Security\Signature\Signer;

$signer = new Signer();

// PKCS#12 (.p12, .pfx)
$signer->loadCertificate('certificate.p12', 'password');

// PEM files: certificate, password of the key, key
$signer->loadCertificate('certificate.pem', '', 'private-key.pem');

// PEM strings
$signer->setCertificateFromPem(file_get_contents('certificate.pem'), file_get_contents('private-key.pem'));
```

RSA and ECDSA keys are supported. The certificate must be meant for signing documents: if it has an extended key usage, this has to include document signing, e-mail protection or a similar purpose. Certificates only for TLS servers are refused. `setDocumentSigningPurposes()` changes the accepted list.

### Timestamps and Long-Term Validation

```php
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Signer;

$signer = (new Signer())
    ->loadFile('document.pdf')
    ->loadCertificate('certificate.p12', 'password')
    ->addCertificateToChain(Certificate::fromFile('intermediate.pem'))
    ->enableTimestamp('https://tsa.example.com')
    ->enableLtv();                       // Embeds certificates, OCSP responses and CRLs

$signer->signToFile('signed.pdf');
echo $signer->getSignatureLevel();       // Signer::LEVEL_LTV
```

| Level | Needs | Constant |
|-------|-------|----------|
| PAdES B-B | Certificate | `Signer::LEVEL_B` |
| PAdES B-T | `enableTimestamp()` | `Signer::LEVEL_T` |
| PAdES B-LT | `enableTimestamp()` and `enableLtv()` | `Signer::LEVEL_LTV` |

If the requested level cannot be reached, for example because the timestamp server does not answer, `sign()` throws a `SignatureException`. With `allowLowerLevel()` it returns a signature of a lower level instead. Always check `getSignatureLevel()` and `getWarnings()` then. A revoked certificate makes `sign()` fail in both cases.

### Multiple Signatures

```php
use PdfLib\Security\Signature\Signer;

$signed = Signer::multiSign('contract.pdf', [
    ['cert' => 'user1.p12', 'password' => 'pass1', 'reason' => 'Approved by Department', 'location' => 'New York'],
    ['cert' => 'user2.p12', 'password' => 'pass2', 'reason' => 'Reviewed for Compliance', 'location' => 'Chicago'],
]);

file_put_contents('multi-signed.pdf', $signed);
```

If people sign one after another, each of them loads the file signed by the previous one:

```php
use PdfLib\Security\Signature\Signer;

$first = (new Signer())
    ->loadFile('contract.pdf')
    ->loadCertificate('user1.p12', 'pass1')
    ->sign();

$second = (new Signer())
    ->loadContent($first)                // Keeps the first signature
    ->loadCertificate('user2.p12', 'pass2')
    ->sign();

$third = (new Signer())
    ->loadContent($second)
    ->loadCertificate('user3.p12', 'pass3')
    ->sign();

file_put_contents('contract_final.pdf', $third);
```

### Verifying

```php
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Signer;

$result = Signer::verify('signed.pdf', [Certificate::fromFile('root.pem')]);

if ($result['valid'] && $result['trusted']) {
    echo "Signed by {$result['signer']}\n";
}
foreach ($result['signatures'] as $signature) {
    echo "{$signature['field']}: {$signature['trust']['status']}\n";
}
print_r($result['errors']);
```

- **`valid`** means that all signatures are intact and that the document was not changed after any of them. It does **not** tell who signed: anybody can create a certificate with any name.
- **Several signatures:** `valid` is `true` only if nothing but further signatures and validation data was added after each signature. Signing a changed document again does not make it valid. Form fields may be filled after a certification that allows it (`asCertifyFormFill()` or `asCertifyAnnotate()`), but not after an ordinary signature: if you expect that, look at `intact` and `laterChanges` of each signature instead. A new signature can have a visible appearance anywhere on a page, so always check `trusted` too.
- **`trusted`** means that the certificates lead to one of the root certificates you pass. Without roots it is always `false`. No list of roots is included.
- **`signatures`** has the details of each signature, such as `intact`, `laterChanges`, `timestamp` and `trust`. See `SignatureVerifier` for all entries.

Nothing is fetched from the network. Revocation is checked only with the data in the document.

### Post-Quantum Signatures (Experimental)

> **Experimental.** The PDF standard does not define ML-DSA (FIPS 204) signatures. Common PDF viewers cannot validate them, and the format may change in any release. Do not rely on them for documents that have to be verified later.

Everything is off until `MlDsa::enable()` is called, which applies to the whole process. The recommended hybrid mode adds an ML-DSA layer to an ordinary RSA or ECDSA signature. Viewers validate the ordinary signature and ignore the layer.

```php
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\Experimental\MlDsaCounterSigner;
use PdfLib\Security\Signature\Signer;

MlDsa::enable();    // Throws a SignatureException if PHP's OpenSSL cannot do it

(new Signer())
    ->loadFile('document.pdf')
    ->setCertificate('ecdsa-cert.pem', 'ecdsa-key.pem')
    ->setCounterSigner(MlDsaCounterSigner::fromFiles('mldsa-cert.pem', 'mldsa-key.pem'))
    ->signToFile('hybrid.pdf');

// The certificates of both layers have to be trusted
$result = Signer::verify('hybrid.pdf', [
    Certificate::fromFile('root.pem'),
    Certificate::fromFile('mldsa-cert.pem'),
]);
var_dump($result['valid'], $result['postQuantumProtected']);
```

- Anybody can remove the layer without making the ordinary signature invalid. If you depend on it, check `postQuantumProtected`, not only `valid`. It is `true` only if the ML-DSA certificate is trusted, so verification needs its root certificate (or the certificate itself, if it is self-signed).
- Both certificates need the same subject. `enableLtv()` does not collect revocation data for the ML-DSA certificate, and the timestamp covers only the ordinary signature.
- PHP has to be linked to an OpenSSL that can create CMS signatures with ML-DSA. Version 3.5 or later alone is not enough: 4.0.3 works, 3.6.0 does not; other versions were not tested. `MlDsa::isSupported()` tries it, and `MlDsa::getUnsupportedReason()` tells what is missing.

---

## Encryption

```php
use PdfLib\Security\Encryption\Encryptor;
use PdfLib\Security\Encryption\Permissions;

$encryptor = (new Encryptor())
    ->loadFile('document.pdf')
    ->setUserPassword('user123')         // Needed to open the file
    ->setOwnerPassword('admin456')       // Gives full access
    ->setEncryptionMode(Encryptor::AES_256)
    ->setPermissions(Permissions::denyAll()->allowPrinting()->allowAnnotations());

$encryptor->save('encrypted.pdf');
$content = $encryptor->encryptToString();    // Or as a string
```

Single permissions can also be set on the encryptor, for example with `allowCopying(false)`.

| Mode | Note |
|------|------|
| `Encryptor::AES_256` | Recommended |
| `Encryptor::AES_128` | Default |
| `Encryptor::RC4_128`, `Encryptor::RC4_40` | Insecure, only for old readers |

To change the passwords of an encrypted file, give its current password as the second argument of `loadFile()`. Encrypting removes the effect of existing signatures, and encrypted files cannot be signed.

`encrypt()` throws a `LogicException`, because it cannot return a protected `PdfDocument`. Use `encryptToString()` or `save()`.

Permissions are a request to the reader software, not protection. Everyone who can open the file can read its content.

---

## Forms

### Creating Forms

```php
use PdfLib\Document\PdfDocument;

$pdf = PdfDocument::create()->addPage();
$pdf->getPage(0)->addText('Name:', 50, 705)->addText('Country:', 50, 665);

// The second argument is the page, counted from 1
$pdf->addTextField('name', 1)
    ->setPosition(120, 700)
    ->setSize(200, 20);
$pdf->addDropdown('country', 1)
    ->setPosition(120, 660)
    ->setSize(200, 20)
    ->setOptions(['ID' => 'Indonesia', 'US' => 'United States']);

$pdf->save('form.pdf');
```

`addCheckbox()`, `addListBox()` and `addRadioGroup()` work in the same way.

### Filling and Flattening

```php
use PdfLib\Form\FormFiller;
use PdfLib\Form\FormFlattener;

$filler = FormFiller::load('form.pdf');      // new FormFiller() takes the content of a file
print_r($filler->getFieldNames());
print_r($filler->getFieldValues());

$filled = $filler
    ->setFieldValue('name', 'John Doe')
    ->setFieldValue('country', 'US')
    ->fill();

// Turn the fields into ordinary page content
$flattened = FormFlattener::fromContent($filled)->flattenAll()->getContent();
file_put_contents('flattened.pdf', $flattened);
```

Set a checkbox with `true` or `false`. `flatten(['name'])` flattens only some fields, and `exclude()` leaves some out. Call `setFont()` on either class with a font from `FontFactory::fromFile()` if values have characters that the standard fonts do not contain.

### Using Form Fields as Placeholders

Create a template with form fields in any program, then place content at their positions:

```php
use PdfLib\Document\PdfDocument;
use PdfLib\Form\FormParser;

$placeholder = FormParser::fromFile('form.pdf')->getField('name');

$pdf = PdfDocument::create()->addPage();
$pdf->getPage($placeholder->getPage() - 1)->drawImage(
    'logo.png',
    $placeholder->getX(),
    $placeholder->getY(),
    $placeholder->getWidth(),
    $placeholder->getHeight(),
);
$pdf->save('invoice.pdf');
```

---

## Converters

### HTML to PDF

```php
use PdfLib\Font\FontFactory;
use PdfLib\Html\HtmlConverter;

$converter = HtmlConverter::create()
    ->setPageSize('A4')
    ->setMargins(50, 50, 50, 50)
    ->setDefaultFont('Helvetica', 12)
    ->registerFont('Noto Sans', FontFactory::fromFile('NotoSans-Regular.ttf'))
    ->setImageDirectory('images')
    ->setMaxPages(200);

$pdf = $converter->convert('<h1>Hello World</h1><p style="font-family: Noto Sans">Dzień dobry</p><img src="photo.jpg">');
$pdf->save('output.pdf');

foreach ($converter->getWarnings() as $warning) {
    echo "$warning\n";                   // Missing images and characters
}

$converter->convertFile('document.html')->save('from-file.pdf');
```

`convertUrl('https://example.com/page.html')` loads a page from the web.

Supported are headings, paragraphs, lists, tables, blockquotes, code blocks, images, links and rules, with inline styles and `<style>` elements for colors, fonts, sizes, margins, padding, backgrounds and borders. `display: table` and its parts, `display: inline-block`, `float` with `clear`, and `position: absolute` work as well. Flexbox, grid and JavaScript are not supported; `getWarnings()` names CSS that has no effect.

For documents with several pages:

- `@page { size: A4 landscape; margin: 20mm }` sets the paper and its margins, and replaces those of the converter. Sizes like `80mm 200mm` work too.
- The margin and padding of `<body>` are kept free on every page, and the bottom padding of other blocks at the end of each page on which they continue. Use them to keep the text away from a fixed footer.
- Elements with `position: fixed` appear on every page, for example as header and footer. Negative offsets place them in the margins.
- `content: "Page " counter(page) " of " counter(pages)` in `::before` or `::after` shows page numbers inside of such elements.
- The `<thead>` of a table is repeated on each page on which the table continues.

`opacity`, `transform` (rotate, scale, translate, skew and matrix), `border-radius` and `letter-spacing` work too, for example for a watermark: `position: fixed; top: 40%; left: 20%; transform: rotate(-45deg); opacity: 0.15`.

You can also draw on the pages after the conversion:

```php
$pdf = $converter->convert($html);
$logo = ImageFactory::fromFile('logo.png');
$count = $pdf->getPageCount();

for ($i = 0; $i < $count; $i++) {
    $page = $pdf->getPage($i);
    $page->drawImage($logo, 50, $page->getHeight() - 60, 200, 50);      // Lower left corner
    $page->addText('Page ' . ($i + 1) . " of $count", 50, 30);          // Baseline of the text
}
```

The converter does not read local files or contact the network unless you allow it:

- `setImageDirectory()` allows images from one or more directories, including the directories below them. Images in data URIs always work. SVG is not supported.
- `allowRemoteImages()` allows images over HTTP and HTTPS. They are loaded only from public addresses.
- `setHttpFetcher()` replaces the client for images and `convertUrl()`, for example with other limits: `new HttpFetcher(maxBytes: 2_000_000, timeout: 5.0)`.
- `setMaxPages()` limits the output. HTML that is too large, or that gives too many pages, throws a `ConversionException`.

Links to `http`, `https`, `mailto` and `tel` addresses are clickable. Relative links need `setBaseUrl()`. Links inside the document (`#section`) are only drawn. Turn links off with `enableLinks(false)`.

### DOCX, XLSX and PPTX to PDF

```php
use PdfLib\Import\Docx\DocxToPdfConverter;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\Pptx\PptxToPdfConverter;
use PdfLib\Import\Xlsx\XlsxToPdfConverter;

$converter = DocxToPdfConverter::create()->setLimits(new OfficeLimits(maxPages: 100));
$converter->convert('report.docx', 'report.pdf');
print_r($converter->getWarnings());

XlsxToPdfConverter::create()->setLandscape()->showGridlines()->convert('table.xlsx', 'table.pdf');
PptxToPdfConverter::create()->setHandoutMode(4)->convert('slides.pptx', 'slides.pdf');
```

Text, tables and pictures are converted; the layout is simplified, so the result does not match that of an office suite. Use `registerFont()` for characters that the standard fonts do not contain. Files that exceed the `OfficeLimits`, such as ZIP bombs, throw a `ConversionException`.

### PDF to DOCX

```php
use PdfLib\Export\Docx\PdfToDocxConverter;

$converter = PdfToDocxConverter::create()
    ->setPageSize('A4')                  // "A4" or "Letter"
    ->setFont('Times New Roman', 12)
    ->preserveLayout()
    ->setPages([1, 2, 3])
    ->setPassword(null);                 // For encrypted files

$converter->convert('document.pdf', 'output.docx');
$content = $converter->convertToString('document.pdf');    // For an HTTP response
```

Only text is exported. Images are not supported, and `extractImages(true)` throws a `ParseException`.

**Create DOCX directly:**

```php
use PdfLib\Export\Docx\DocxParagraph;
use PdfLib\Export\Docx\DocxWriter;

$writer = (new DocxWriter())
    ->setPageSizeA4()
    ->setDefaultFont('Arial', 12)
    ->addHeading('Document Title', 1)
    ->addText('This is body text.');

$writer->addParagraph((new DocxParagraph())
    ->addRun('Normal text, ')
    ->addRun('bold text', bold: true)
    ->addRun(' and ')
    ->addRun('italic text', italic: true));

$writer->addPageBreak()->save('document.docx');
```

### PDF to XLSX

```php
use PdfLib\Export\Xlsx\PdfToXlsxConverter;

PdfToXlsxConverter::create()
    ->detectTables()
    ->setSheetPerPage()
    ->setColumnTolerance(15)
    ->setRowTolerance(8)
    ->convert('document.pdf', 'output.xlsx');
```

`setPassword()` opens encrypted files. Text from the PDF is never written as a formula.

**Create XLSX directly:**

```php
use PdfLib\Export\Xlsx\XlsxWriter;

$writer = new XlsxWriter();
$sheet = $writer->addSheet('Sales Data');

$sheet->setRow(1, ['Product', 'Q1', 'Q2', 'Total'], 1);       // Style 1 = bold
$sheet->setRow(2, ['Widget A', 1000, 1200, '=SUM(B2:C2)']);
$sheet->setRow(3, ['Widget B', 800, 900, '=SUM(B3:C3)']);
$sheet->setColumnWidth(1, 15);

// Text from users: never becomes a formula or a number
$sheet->setText(4, 1, '=HYPERLINK("https://example.com")');

$summary = $writer->addSheet('Summary');
$summary->setCellByAddress('A1', 'Total sales');
$summary->setCellByAddress('B1', "=SUM('Sales Data'!D2:D3)");

$writer->save('report.xlsx');
```

`setCell()`, `setRow()` and `addRow()` store a string that starts with `=` as a formula, so use `setText()` for text from an untrusted source. A numeric string is stored as a number only if Excel shows it in the same way: `"00123"`, `"1e5"`, `"1.50"` and numbers with more than 15 digits stay text.

---

## Testing

```bash
composer test                                   # All tests
composer test -- tests/ColorTest.php            # One test class
composer test -- --filter=testMethodName        # One test method
composer analyse                                # PHPStan, level max
composer cs-check                               # Code style
```

Some tests need `qpdf`, `pdftotext` and `pdfinfo` (poppler), `verapdf` or the `openssl` command line tool, and are skipped without them.

---

## License

MIT License. See [LICENSE](LICENSE) for details.

---

## Contributing

Contributions are welcome.

1. Fork the repository
2. Create a feature branch
3. Write tests for your changes
4. Ensure that `composer test` and `composer analyse` pass
5. Submit a pull request
