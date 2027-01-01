# Changelog

All notable changes to this project are documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.13.1] - 2027-01-01

### Fixed
- DOCX to PDF: a long list marker that many paragraphs repeat did not count as text and could use all time and memory. Update if you convert DOCX files from others.
- DOCX to PDF: a list with a very large first number caused a `TypeError`.
- PDF/A: veraPDF refused documents with some accented letters, for example "À" in DejaVu Sans, because of a wrong `CIDSet`.
- PDF/A: malformed numbers in raw page content, such as `1e5`, are refused.
- PDF to DOCX: lines before a word with accented or other non-ASCII letters were sometimes joined although they are separate.
- XLSX to PDF: very large numbers are shown as in a spreadsheet (`1E+20`) or as written in the file instead of `INF`, and dates after the year 9999 as numbers in workbooks that count from 1904.

## [0.13.0] - 2027-01-01

### Added
- HTML: `float` and `clear`. Lines, tables and blocks with `overflow: hidden` are placed next to the floats.
- HTML: `position: absolute`, relative to the nearest positioned block or to the page.
- HTML: dashed and dotted borders. `getWarnings()` names other styles, which are drawn as solid lines.
- HTML: `white-space: nowrap`. Text that is wider than its box is still broken instead of cut off.
- HTML: `max-height` of images and `min-width` of inline blocks and floats.

### Changed
- HTML: the margin and padding of `<body>` are on every page, not only at the start of the document. The bottom padding of other blocks is kept free at the end of each page on which they continue. Documents can have more pages than before.

### Fixed
- HTML: a `<br>` with `display: table-cell` or similar inside an inline element used all memory. Update if you convert HTML from others.
- HTML: an image with `display: table-cell` or similar showed its address as text.
- HTML: an element with `position: fixed` and `display: table-cell` or similar was a part of the text instead of being on each page.
- HTML: a rotated watermark with `left: 50%` and `white-space: nowrap` was broken into two lines.
- HTML: an empty page at the end of a document when only the margin inside of the last box did not fit. A box whose last margin or border does not fit is closed on the page of its last line.

## [0.12.0] - 2027-01-01

### Added
- HTML: `:not()` with one or more simple selectors.
- `HtmlConverter::setMediaType()` for `@media` rules, for example `screen` for templates written for dompdf.

### Changed
- HTML: a `<style>` element with a `media` attribute for other media is ignored.

### Fixed
- HTML: colors with transparency show what is behind them. They were mixed with white, so white text on a transparent background could disappear.
- HTML: a very long word in a table no longer breaks the words in the other columns.

## [0.11.0] - 2027-01-01

### Added
- HTML: `transform`, `transform-origin`, `opacity`, `border-radius` and `letter-spacing`.
- HTML: margin, padding, borders and round corners of inline text that fits on one line, for example for badges.
- `HtmlConverter::setImageDirectory()` takes several directories, and images can have absolute paths in them. A link from one of the directories to another one is followed.

## [0.10.0] - 2027-01-01

### Added
- HTML: `display: table`, `table-row`, `table-cell` and the other table values, also if parts of the table are missing.
- HTML: `display: inline-block` with width, padding, borders and `vertical-align`.
- HTML: the height of table cells, from styles and the `height` attribute.
- HTML: `@page` with `size` and `margin`, including landscape and custom sizes.
- HTML: `position: fixed` shows an element on every page, for headers, footers and watermarks.
- HTML: `::before` and `::after` with text, `attr()`, and in fixed elements `counter(page)` and `counter(pages)`.
- HTML: `:first-child`, `:last-child`, `:only-child`, `:nth-child()`, `:nth-last-child()` and the same for `of-type`.
- HTML: the `<thead>` of a table is repeated on each page on which the table continues.

### Changed
- `HtmlConverter::getWarnings()` also names CSS that has no effect.
- HTML: `@page` replaces the page size and margins of the converter, and the margin and padding of `body` are used.

### Fixed
- HTML table rows and cells with `display: none` are not shown.
- HTML: a height in percent was taken from the width.

## [0.9.2] - 2027-01-01

### Changed
- HTML table cells have a space of 2 pixels between them, like in browsers, unless the document sets `border-collapse: collapse`, `border-spacing` or the `cellspacing` attribute. Borders of separate cells take up room inside the cell, and the padding of such a table is used.

### Fixed
- Text in neighboring HTML table cells without padding was read and copied as one word, because nothing separated the cells.

## [0.9.1] - 2027-01-01

### Changed
- `SignatureVerifier` reports filled form fields as `form-fields` in `laterChanges`; before, they were `other`.
- phpseclib 4 can be used as well as phpseclib 3.
- HTML tables have no borders and no background unless the document asks for them, with the `border` attribute or with styles. Cells have a padding of 1 pixel instead of 5 points, header cells are centered, and content is placed in the vertical middle. To get the old look, add `td, th { border: 1pt solid #000; padding: 5pt; vertical-align: top } th { background: #eee; text-align: left }`.
- HTML tables without a width are as wide as their content instead of the whole page. Use `width: 100%` for the old behavior.

### Fixed
- A document that was certified with form filling allowed stays valid when its form is filled. This includes forms that were filled and saved in Adobe Acrobat Reader, which also updates the dates and the metadata. Read-only fields, fields locked by the certification, and fields filled after an ordinary signature still make it invalid.
- Later changes that contain a dictionary with a repeated entry make a signed document invalid, because readers differ in which entry they use.

## [0.9.0] - 2027-01-01

First tagged release, published on Packagist as `advancedynamic/pdf-lib`. If you used an earlier copy of the repository, read the section [Breaking changes](#breaking-changes) first.

### Added

**Documents**
- `FontFactory::fromFile()` embeds TrueType fonts as subsets, with text in Unicode. Fonts that forbid embedding are refused unless `ignoreEmbeddingRestrictions` is set.
- `PdfDocument::setPdfA()` writes PDF/A-2b and PDF/A-3b, and `attachFile()` adds attachments.
- `PdfDocument::enableTagging()` makes tagged PDFs. `Page::drawArtifact()` marks decoration.
- `PdfDocument::saveStreaming()` and `writeToStream()` write large documents without holding the output in memory.
- `Page::addLink()` adds clickable areas, and `Page::drawBehind()` draws behind the existing content.
- `Table::renderCell()` draws a single cell.

**Reading**
- `Extraction\TextExtractor` returns text with positions, lines, blocks and tables.
- Encrypted files (RC4, AES-128, AES-256) can be read with a password: `PdfDocument::load()`, `PdfParser`, `TextExtractor` and the converters accept one. `PdfDocument::removeEncryption()` writes a document without protection.
- Cross-reference streams with predictors, hybrid files and damaged files are supported.

**Signatures**
- `Signer::verify()` and `SignatureVerifier` report integrity, later changes, trust, timestamps and revocation for every signature. Trusted root certificates can be passed.
- ECDSA keys, certification signatures, timestamps with verified tokens, and long-term validation with checked OCSP responses and CRLs.
- `Signer::allowLowerLevel()`, `getRequestedLevel()`, `getWarnings()`, `setHttpClient()`, `setDocumentSigningPurposes()` and `SignatureField::setFont()`.
- **Experimental:** ML-DSA (FIPS 204) signatures, alone or as an additional layer on an RSA or ECDSA signature. Off until `MlDsa::enable()` is called. Common PDF viewers cannot validate them, and the format may change in any release. They need a PHP linked to an OpenSSL that supports them through its CMS functions: 4.0.3 works, 3.6.0 does not.

**Forms**
- Field appearances are generated when forms are filled, including list boxes. `FormFiller::setFont()` and `FormFlattener::setFont()` embed a font for characters that the standard fonts do not contain.

**Converters**
- New layout engine for HTML with measured line breaks, a CSS cascade, tables with spanning cells, page breaks inside elements, images and clickable links.
- `HtmlConverter`: `setImageDirectory()`, `allowRemoteImages()`, `setHttpFetcher()`, `registerFont()`, `getWarnings()` and `setMaxPages()`.
- DOCX, XLSX and PPTX to PDF: `registerFont()`, `getWarnings()` and `setLimits()` with `OfficeLimits`.
- PDF to DOCX and XLSX: `setPassword()`. DOCX output can contain tables.
- `XlsxSheet::setText()` stores text that never becomes a formula or a number.

### Fixed

- Loading a PDF and saving it again no longer gives blank pages. Content, resources, annotations, form fields, bookmarks and layers are kept.
- `Stamper` keeps the original page content.
- Merging, splitting, rotating, cropping and optimizing keep shared resources, inherited attributes, form fields and links, and write valid files for input with object streams.
- Objects that were replaced by a newer revision are no longer used.
- Numeric dictionary keys, short octal escapes, line continuations in strings and indirect `/Kids` and `/Length` values are read correctly.
- Malformed and hostile input no longer causes endless loops, deep recursion or unbounded memory use in the parser.
- `/Resources` is always written, so blank pages are valid.
- Encryption writes correct files in all four modes. Signature values are left unencrypted as the standard demands.
- Signing keeps earlier signatures valid and works on files with cross-reference streams. Failed timestamps are no longer ignored silently.
- Verification really checks the signature, and detects changes made after signing, also if the changed document was signed again, as well as documents that were prepared for a later change of their appearance.
- Form values are read and written as Unicode. Nested fields have their full names, and fields their real page number.
- JavaScript actions escape all values, and `calculateFormula()` no longer uses `eval`.
- Table text wraps, column widths fit the content, and `Table::setCellPadding()` moves the text instead of only making the rows higher.
- JPEG and PNG images with wrong or extreme header values are refused.
- HTML and Office files can no longer read local files or reach internal servers, and ZIP bombs are refused.
- Text from a PDF cannot become a formula in the XLSX output.

### Breaking changes

**General**
- All text is UTF-8. Text that is not valid UTF-8 throws an `InvalidArgumentException`; do not convert it to Windows-1252 before.
- Numbers that are infinite or undefined throw instead of giving a damaged file.

**Loading and manipulating**
- An encrypted file without its password throws an `InvalidPasswordException`; it used to return objects that were still encrypted.
- Encrypted files cannot be changed: `Merger`, `Splitter`, `Rotator`, `Cropper`, `Stamper`, `Optimizer`, `FormFiller` and `FormFlattener` refuse them, and so does `PdfDocument` until `removeEncryption()` is called.
- Saving a loaded, signed document removes the signature values. `Optimizer` refuses signed documents.
- Saving a changed document drops its XMP metadata if that would contradict the document metadata, and its PDF/A claim.
- Page selections that match nothing, reversed ranges and malformed ranges throw an `InvalidArgumentException`. So do empty page boxes.
- `Splitter::splitToFiles()` uses its prefix; the default gives `page_1.pdf`.
- `Rotator::getPageRotation()` includes the rotation in the file, and `resetPageRotation()` sets it to 0.
- `Stamper` measures text with the real font and rotates it around its center, so stamps move slightly.
- `Optimizer` drops unused objects at every level and returns the original file if the result is not smaller.
- `PdfDocument::split(0)` throws an `InvalidArgumentException`.
- `Merger` writes the highest PDF version of its sources, but at least 1.7.
- `Rotator` and `Cropper` keep the document information of the source. The producer and creation date of a loaded file stay null if they are missing.
- `Page::getFonts()` is keyed by resource name.

**Parser and writer**
- `PdfParser::getPage()` and `getPages()` may return copies that include inherited attributes. Compare pages by object number.
- `getPageCount()` counts the pages that exist instead of trusting `/Count`.
- References with the wrong generation number resolve to null.
- Streams that decode to more than 100 MiB throw a `ParseException` unless a higher limit is passed.
- `Lexer::readNumber()` and `Lexer::setPosition()` throw for invalid input. `PdfStream::setData()` removes `Filter` and `DecodeParms`.
- Setting an entry of a `PdfDictionary` without a key (`$dictionary[] = $value`) throws an `InvalidArgumentException`.
- `PdfNull::getValue()` is declared as `mixed`.
- `PdfWriter::write()` throws if only one of `setEncryption()` and `setEncrypt()` was called, or if a reserved object was never set. The default `/ID` is 16 raw bytes.
- `StreamWriter::createContentStream($content, false)` really leaves the data uncompressed.
- `ObjectWriter` refuses streams inside other objects and nesting deeper than 500. `XrefWriter::setFormat()` refuses unknown formats. ASCII85 output has no `<~` prefix.

**Encryption**
- `Encryptor::encrypt()` always throws a `LogicException`, because it returned a blank document without protection. Use `encryptToString()` or `save()`.
- Files that are already encrypted are refused unless their password is passed.
- Streams with their own crypt filter are refused by `PdfWriter` when it encrypts.
- Encryption dictionaries that are invalid or not supported throw a `ParseException`.
- RC4 and AES-128 passwords with characters outside PDFDocEncoding throw an `InvalidArgumentException`.
- `Aes256Handler::computeEncryptionKey()`, `computeOwnerKey()` and `computeUserKey()` throw a `LogicException`; use `generateEncryptionData()`.

**Signatures**
- `Signer::verify()`: `valid` is false if anything but further signatures and validation data was added after one of the signatures (also filled form fields), if it is damaged, or if it was prepared for a change of its appearance. `signer` comes from the certificate, no longer from the `/Name` entry.
- `Signer::sign()` throws a `SignatureException` if the requested timestamp or validation data cannot be added. Call `allowLowerLevel()` to accept a lower level, and check `getSignatureLevel()` then. A revoked certificate always stops signing.
- `getSignatureLevel()` returns the level that was achieved, or null before signing. Use `getRequestedLevel()` for the requested one.
- Long-term validation needs a timestamp.
- `Signer` refuses encrypted documents, documents with a damaged cross-reference table, missing pages, field names that are in use, keys that do not match the certificate, and certificates that are not meant for signing documents (extended key usage). It also throws if the signature is larger than the reserved space; see `reserveSignatureSize()`.
- A visible signature with text in a PDF/A document needs a font from `SignatureField::setFont()`.
- New signatures have the `ETSI.CAdES.detached` format. Files with `adbe.pkcs7.detached` can still be verified.
- `LtvValidator::checkRevocation()` returns "good" only for answers with a valid signature. `Certificate::getIssuerNameHash()` hashes the DER form of the name.

**Forms**
- `FormFiller::fill()` throws a `FormException` for unknown fields, values that are not an option, and text that is too long. Null removes a value.
- `FormFiller` and `FormFlattener` refuse files with a damaged cross-reference table, because updates cannot be appended to them. Load and save such a file with `PdfDocument` first.
- `FormFiller` removes XFA data when it fills a form.
- `FormParser` returns values as UTF-8, full names of nested fields and the real page number. Before, it returned raw bytes and always page 1.
- `FormFlattener` throws for unknown names and for fields that it cannot draw. The name of a parent selects all fields below it. The form is removed from the document when no field is left.
- Fields with a font outside the standard 14 throw when the document is written.
- `JavaScriptAction::calculateFormula()` accepts only `{field}` placeholders, numbers, operators, comparisons and the members of `Math`. Other code, and unsafe variable names in `addGlobalVariables()`, throw an `InvalidArgumentException`.

**Fonts, colors, images and tables**
- Header cells of tables are bold, text wraps, and `setCellPadding()` applies to the text. Tables can therefore be higher than before.
- `Table::setFontFamily()` throws for unknown names. Column and row spans are limited to 1000 and 65534. An empty table has the height 0.
- `RgbColor::fromHex()` refuses invalid digits, and `ColorFactory::parse('transparent')` throws.
- `Image::fromRawData()` needs the exact data length and a valid color space.
- `ImageFactory::fromFile()` reads only local files up to 64 MB, and `fromUrl()` contacts only public addresses by default.
- Images with more than 65535 pixels per side or 100 million pixels, PNGs over 128 MiB when decoded, interlaced PNGs, and 12-bit, lossless or arithmetic-coded JPEGs are refused.
- Palette PNGs are stored as 8-bit RGB.
- CMYK JPEGs are inverted only if they have an Adobe marker.
- The last line of a justified paragraph is no longer stretched.

**HTML and Office to PDF**
- Images from local files need `setImageDirectory()` or a directory in `setBaseUrl()`, also in `convertFile()`. Remote images need `allowRemoteImages()`.
- `convertUrl()` contacts only public HTTP and HTTPS servers and does not use proxy settings from the environment.
- An unknown HTML encoding throws an `InvalidArgumentException`.
- HTML over 10 MB, and documents with too many elements, pages or levels, throw a `ConversionException`.
- `setDefaultStyles()` merges with the default styles instead of replacing them. `enableLinks(false)` draws links like the text around them.
- `HtmlParser` expands CSS shorthands, so `getStyle('margin')`, `getStyle('padding')` and `getStyle('border')` return no value.
- Page layout differs from before: images have their natural size, `width` and `height` are pixels, and XLSX cells wrap instead of being cut.
- Office files over the `OfficeLimits` or with a DOCTYPE, and workbooks with invalid cell references, throw a `ConversionException`. `setPages()`, `setSheets()` and `setSlides()` throw if none of the selected pages exist, and so do margins that leave no space.
- PPTX slides follow the order of the presentation and are scaled from their real size.

**PDF to DOCX and XLSX**
- `PdfToDocxConverter::extractImages(true)` throws a `ParseException`, because images were never exported. `setPageSize()` accepts only A4 and Letter.
- PDFs without pages, and pages with an extreme amount of text, are refused.
- Fonts with a Chinese, Japanese or Korean character collection but without a ToUnicode map throw a `ParseException`, because their text cannot be identified.
- Numeric strings become numbers in XLSX only if Excel shows them in the same way. `00123`, `1.10`, `1e5` and numbers with more than 15 digits stay text.
- `XlsxWriter::addSheet()` refuses invalid and duplicate names. `XlsxSheet` refuses cells outside the sheet, text over 32767 characters and unsupported values.
- `DocxWriter::save()` and `XlsxWriter::save()` throw if the file cannot be written.
- The default tolerances of `PdfToXlsxConverter` depend on the font size.
