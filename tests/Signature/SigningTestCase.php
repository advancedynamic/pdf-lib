<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\SignatureField;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PHPUnit\Framework\TestCase;

/**
 * Helpers for tests that sign documents.
 */
abstract class SigningTestCase extends TestCase
{
    use QpdfAssertions {
        assertQpdfAccepts as protected;
    }

    /** @var array<string, array{string, string}> */
    private static array $identities = [];

    /**
     * Create a self-signed certificate once per name.
     *
     * @param string|null $curve Null for RSA
     * @return array{string, string} Certificate and key in PEM
     */
    protected static function identity(string $name = 'Alice', ?string $curve = 'prime256v1', int $bits = 2048): array
    {
        $options = ['digest_alg' => 'sha256', 'private_key_bits' => $bits]
            + ($curve === null
                ? ['private_key_type' => OPENSSL_KEYTYPE_RSA]
                : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);

        return self::$identities["$name/$curve/$bits"] ??= (static function () use ($name, $options): array {
            $key = openssl_pkey_new($options);
            self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
            $request = openssl_csr_new(['commonName' => $name], $key, $options);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
            $certificate = openssl_csr_sign($request, null, $key, 30, $options, random_int(1, PHP_INT_MAX));
            self::assertInstanceOf(\OpenSSLCertificate::class, $certificate);
            openssl_x509_export($certificate, $certificatePem);
            openssl_pkey_export($key, $keyPem);
            self::assertIsString($certificatePem);
            self::assertIsString($keyPem);

            return [$certificatePem, $keyPem];
        })();
    }

    protected static function certificate(string $name = 'Alice'): Certificate
    {
        return Certificate::fromPem(self::identity($name)[0]);
    }

    protected static function onePage(): string
    {
        return PdfBuilder::withTable(PdfBuilder::onePage());
    }

    protected static function signer(string $pdf, string $name = 'Alice', ?SignatureField $field = null): Signer
    {
        $signer = (new Signer())->loadContent($pdf)->setCertificateFromPem(...self::identity($name));

        return $field === null ? $signer : $signer->setSignatureField($field);
    }

    protected static function field(string $name): SignatureField
    {
        return SignatureField::create($name)->setPosition(50, 50)->setSize(150, 60);
    }

    /**
     * Get the value of a path such as "AcroForm/Fields/0/T", starting at the catalog.
     */
    protected static function lookup(string $pdf, string $path): ?PdfObject
    {
        $parser = PdfParser::parseString($pdf);
        $object = $parser->getTrailer()?->get('Root');
        foreach ([...explode('/', $path), null] as $key) {
            while ($object instanceof PdfReference) {
                $object = $parser->resolveReference($object);
            }
            if ($key !== null) {
                $object = match (true) {
                    $object instanceof PdfDictionary => $object->get($key),
                    $object instanceof PdfArray => $object->get((int) $key),
                    default => null,
                };
            }
        }

        return $object;
    }

    protected static function countItems(string $pdf, string $path): int
    {
        $array = self::lookup($pdf, $path);

        return $array instanceof PdfArray ? $array->count() : 0;
    }

    /**
     * Get the signature value and signed bytes of the only or last signature.
     *
     * @return array{signature: string, data: string, start: int, end: int}
     */
    protected static function extract(string $pdf): array
    {
        self::assertGreaterThan(0, preg_match_all('/\/ByteRange \[0 (\d+) (\d+) (\d+) *\]/', $pdf, $matches, PREG_SET_ORDER));
        $match = $matches[count($matches) - 1];
        [$start, $end, $rest] = [(int) $match[1], (int) $match[2], (int) $match[3]];

        return [
            'signature' => (string) hex2bin(substr($pdf, $start + 1, $end - $start - 2)),
            'data' => substr($pdf, 0, $start) . substr($pdf, $end, $rest),
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * Verify the last signature with the openssl command line tool, if available.
     */
    protected static function assertOpenSslAccepts(string $pdf, string $caPem): void
    {
        $openssl = TestPki::findOpenSsl();
        if ($openssl === null) {
            return;
        }

        $directory = TestOutput::directory('cms');
        $parts = self::extract($pdf);
        file_put_contents("$directory/signature.der", $parts['signature']);
        file_put_contents("$directory/data", $parts['data']);
        file_put_contents("$directory/ca.pem", $caPem);
        exec(implode(' ', array_map(escapeshellarg(...), [
            $openssl, 'cms', '-verify', '-cades', '-binary', '-inform', 'DER', '-in', "$directory/signature.der",
            '-content', "$directory/data", '-CAfile', "$directory/ca.pem", '-purpose', 'any', '-out', '/dev/null',
        ])) . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
    }
}
