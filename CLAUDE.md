# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
composer install
composer test                                # Full suite (phpunit.xml.dist)
composer test -- tests/ColorTest.php         # One test class
composer test -- --filter=testMethodName     # One test method
composer analyse                             # PHPStan, level max, src + tests
composer cs-check                            # PER-CS, config in .php-cs-fixer.dist.php
vendor/bin/php-cs-fixer fix path/to/File.php # Format one file
```

- `composer test` and `composer analyse` must be clean. Old PHPStan errors are in `phpstan-baseline.neon`; don't add new ones or regenerate it.
- `composer cs-check` still reports about 30 older files that only lack trailing commas. Don't mix a repo-wide fix into an unrelated change.
- CI runs PHP 8.1 to 8.4, so avoid newer syntax.
- Tests write only to the system temp directory (`tests/Support/TestOutput.php`). Nothing may write to `tests/output/` or `tests/target/`.
- Some tests use `qpdf`, `pdftotext`, `pdfinfo`, `verapdf` or the `openssl` command line tool, and are skipped without them. ML-DSA tests also need PHP linked to OpenSSL 4.0 (3.6.0 is not enough).

## Architecture

PHP 8.1+ library, `PdfLib\` -> `src/`, `PdfLib\Tests\` -> `tests/`. `phpseclib` is used only in `Security\Signature\Algorithm`.

**Shared object model.** `Parser\Object\*` (`PdfDictionary`, `PdfStream`, `PdfReference`, ...) is used for both reading and writing, and nearly every other namespace depends on it.

**Reading.** `Parser\PdfParser` follows the xref chain, resolves objects lazily, repairs damaged files and decrypts with a password. Always resolve objects through it, never by searching the bytes. `Extraction\TextExtractor` interprets content streams; `Export\*` (PDF to DOCX/XLSX) builds on it.

**New documents.** `Page` methods append operators to the page's `Content\ContentStream` and record fonts and images. `PdfDocument::render()`, `saveStreaming()` and `writeToStream()` go through `Document\DocumentAssembler` and `Writer\PdfWriter`. `Form\FormWriter` adds AcroForm fields, `Archive\*` PDF/A and attachments, `Structure\*` tags. `Html\HtmlConverter` and `Import\*` (DOCX, XLSX, PPTX to PDF) build on `PdfDocument` and `Page`.

**Existing documents.** There are two ways, and no class has its own serializer:
- Full rewrite: `Writer\ObjectCopier` copies objects from a parser into a `PdfWriter`. Used by loaded `PdfDocument`s and `Manipulation\*`. `Encryptor` must keep the object numbers, so it writes the objects itself with `ObjectWriter` and `XrefWriter`.
- Incremental update: `Writer\IncrementalWriter` appends to the original bytes, which must stay untouched or existing signatures break. Used by `Signer`, `FormFiller` and `FormFlattener`.

**Signatures.** `Signer` creates, `SignatureVerifier` verifies; `Signature\Pdf\RevisionComparer` decides which later changes are allowed. `Signature\Experimental\*` (ML-DSA) is off until `MlDsa::enable()`.

## Pitfalls

- Input files are untrusted. Guard against cycles, deep nesting, huge sizes and wrong types, and keep the existing limits.
- `PdfDocument::addPage()` returns the document, not the page. Use `getPage()` or `addPageObject()`.
- A rewritten file loses its signature values and, if changed, its PDF/A claim. `PdfDocument`'s class comment lists what is not kept.
- Encrypted files can be read with a password but not changed, unless `PdfDocument::removeEncryption()` is called. `Encryptor::encrypt()` always throws.
- `IncrementalWriter` and `Signer` refuse files whose xref had to be repaired.
- Pages from `PdfParser::getPage()`/`getPages()` can be copies with inherited attributes. Compare pages by object number.
- Page numbering is 0-based in `PdfParser`, `PageCollection`, `PdfDocument` and `TextExtractor`, and 1-based in `Manipulation\*`, form and signature fields, and the converters.
- Coordinates are in points with the origin at the bottom-left and Y increasing upward. The HTML layout engine works from the top down.
- Text arguments are UTF-8; invalid UTF-8 throws. The standard 14 fonts only cover WinAnsi characters.
- HTML and Office converters must not read local files or contact the network unless the caller allowed it.

## Conventions

- `declare(strict_types=1)` in every file.
- Setters and builder methods return `$this`.
- Unsupported cases throw a clear exception instead of writing wrong output.
- Every fix gets a regression test. Add user-visible changes to `CHANGELOG.md`.
