<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature\Experimental;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\SignatureVerifier;
use PdfLib\Tests\Signature\SigningTestCase;
use PdfLib\Tests\Signature\TestPki;
use PdfLib\Tests\Support\TestOutput;

/**
 * Certificates come from the openssl command line tool, which also checks the signatures.
 *
 * @phpstan-import-type SignatureResult from SignatureVerifier
 * @phpstan-import-type PostQuantumResult from SignatureVerifier
 */
abstract class MlDsaTestCase extends SigningTestCase
{
    /** @var array<string, array{string, string}> */
    private static array $certificates = [];

    protected function setUp(): void
    {
        MlDsa::disable();
        if (!MlDsa::isSupported()) {
            self::markTestSkipped((string) MlDsa::getUnsupportedReason());
        }
        if (TestPki::findOpenSsl() === null
            || self::openssl(['genpkey', '-algorithm', 'ML-DSA-44', '-out', 'probe.pem'])[0] !== 0) {
            self::markTestSkipped('Needs the openssl command line tool, version 3.5 or later');
        }
        MlDsa::enable();
    }

    protected function tearDown(): void
    {
        MlDsa::disable();
    }

    /**
     * Get a certificate and key in PEM, made once per combination.
     *
     * @param string $algorithm "RSA", "EC" or a parameter set of ML-DSA
     * @param array{string, string}|null $issuer Null for self-signed
     *
     * @return array{string, string}
     */
    protected static function pair(
        string $algorithm,
        string $subject = 'Alice',
        ?array $issuer = null,
        string $section = 'signer',
    ): array {
        $key = implode('|', [$algorithm, $subject, $section, hash('sha256', $issuer[0] ?? '')]);
        if (isset(self::$certificates[$key])) {
            return self::$certificates[$key];
        }

        self::write('req.cnf', <<<'CNF'
            [req]
            distinguished_name = name
            string_mask = utf8only
            [name]
            [signer]
            basicConstraints = critical,CA:FALSE
            keyUsage = critical,digitalSignature
            [ca]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,keyCertSign
            [encipherment]
            keyUsage = critical,keyEncipherment
            CNF);
        $arguments = ['req', '-x509', '-config', 'req.cnf', '-extensions', $section, '-noenc', '-days', '30',
            '-subj', "/CN=$subject", '-keyout', 'new.key', '-out', 'new.crt', '-newkey', ...match ($algorithm) {
                'RSA' => ['rsa:2048'],
                'EC' => ['ec', '-pkeyopt', 'ec_paramgen_curve:P-256'],
                default => [$algorithm],
            }];
        if ($issuer !== null) {
            self::write('ca.crt', $issuer[0]);
            self::write('ca.key', $issuer[1]);
            array_push($arguments, '-CA', 'ca.crt', '-CAkey', 'ca.key');
        }
        [$status, $output] = self::openssl($arguments);
        self::assertSame(0, $status, $output);

        return self::$certificates[$key] = [self::read('new.crt'), self::read('new.key')];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string} Exit status and output
     */
    protected static function openssl(array $arguments): array
    {
        $process = proc_open(
            [(string) TestPki::findOpenSsl(), ...$arguments],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            TestOutput::directory('mldsa'),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    protected static function write(string $file, string $content): void
    {
        file_put_contents(TestOutput::directory('mldsa') . "/$file", $content);
    }

    protected static function read(string $file): string
    {
        return (string) file_get_contents(TestOutput::directory('mldsa') . "/$file");
    }

    /**
     * Check a raw signature with the command line tool: pure ML-DSA, empty context.
     */
    protected static function opensslVerifies(string $message, string $signature, string $certificate): bool
    {
        self::write('raw.msg', $message);
        self::write('raw.sig', $signature);
        self::write('raw.crt', $certificate);

        return self::openssl(['pkeyutl', '-verify', '-certin', '-inkey', 'raw.crt', '-rawin',
            '-in', 'raw.msg', '-sigfile', 'raw.sig'])[0] === 0;
    }

    /**
     * Check the ordinary signature of a PDF with the command line tool.
     */
    protected static function opensslVerifiesCms(string $pdf, string $trusted): bool
    {
        $parts = self::extract($pdf);
        self::write('cms.der', $parts['signature']);
        self::write('cms.data', $parts['data']);
        self::write('cms.crt', $trusted);

        return self::openssl(['cms', '-verify', '-cades', '-binary', '-inform', 'DER', '-in', 'cms.der',
            '-content', 'cms.data', '-CAfile', 'cms.crt', '-purpose', 'any', '-out', '/dev/null'])[0] === 0;
    }

    /**
     * Verify a document with one signature.
     *
     * @param array{string, string} ...$trusted
     *
     * @return array{SignatureResult, PostQuantumResult, bool} Signature, its layer, and the overall "postQuantumProtected"
     */
    protected static function check(string $pdf, array ...$trusted): array
    {
        $result = (new SignatureVerifier(array_values(array_map(
            static fn(array $pair): Certificate => Certificate::fromPem($pair[0]),
            $trusted,
        ))))->verify($pdf);
        self::assertCount(1, $result['signatures'], implode("\n", $result['errors']));
        $layer = $result['signatures'][0]['postQuantum'];
        self::assertNotNull($layer);

        return [$result['signatures'][0], $layer, $result['postQuantumProtected']];
    }

    /**
     * Get the fields of the SignerInfo in a signed document.
     *
     * @return list<Asn1Node>
     */
    protected static function signerFields(string $pdf): array
    {
        $signedData = Asn1Node::parsePrefix(self::extract($pdf)['signature'])->getSequence()[1]->getOnlyChild();
        $fields = $signedData->getSequence();

        return $fields[count($fields) - 1]->getOnlyChild()->getSequence();
    }

    /**
     * Get the encoded unsigned attributes.
     *
     * @return list<string>
     */
    protected static function unsignedAttributes(string $pdf): array
    {
        $attributes = self::signerFields($pdf)[6] ?? null;

        return array_map(static fn(Asn1Node $node): string => $node->getDer(), $attributes?->getChildren() ?? []);
    }

    /**
     * Replace the unsigned attributes, which needs no key.
     *
     * @param list<string> $attributes
     * @param list<string> $certificates PEM certificates to add
     */
    protected static function withUnsignedAttributes(string $pdf, array $attributes, array $certificates = []): string
    {
        $parts = self::extract($pdf);
        $signedData = Asn1Node::parsePrefix($parts['signature'])->getSequence()[1]->getOnlyChild()->getSequence();
        $signer = array_map(
            static fn(Asn1Node $node): string => $node->getDer(),
            array_slice(self::signerFields($pdf), 0, 6),
        );
        if ($attributes !== []) {
            $signer[] = Der::setOf($attributes, 0xA1);
        }
        $embedded = array_map(static fn(Asn1Node $node): string => $node->getDer(), $signedData[3]->getChildren());
        foreach ($certificates as $certificate) {
            $embedded[] = Certificate::fromPem($certificate)->getDer();
        }

        $cms = Der::sequence(Der::oid('1.2.840.113549.1.7.2'), Der::context(0, Der::sequence(
            $signedData[0]->getDer(),
            $signedData[1]->getDer(),
            $signedData[2]->getDer(),
            Der::setOf($embedded, 0xA0),
            Der::setOf([Der::sequence(...$signer)]),
        )));
        $size = $parts['end'] - $parts['start'] - 2;

        return substr_replace($pdf, str_pad(bin2hex($cms), $size, '0'), $parts['start'] + 1, $size);
    }

    /**
     * Change one bit at a position of a signature value inside the document.
     */
    protected static function damage(string $pdf, string $signature): string
    {
        $hex = strtoupper(bin2hex($signature));
        $position = strpos($pdf, $hex);
        self::assertIsInt($position);
        // Late in the value, so that an ML-DSA signature stays well-formed.
        $position += 2 * intdiv(strlen($signature), 2);
        $pdf[$position + 1] = $pdf[$position + 1] === '0' ? '1' : '0';

        return $pdf;
    }
}
