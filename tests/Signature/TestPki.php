<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Certificate;
use PdfLib\Tests\Support\TestOutput;

/**
 * A small public key infrastructure run by the openssl command line tool.
 *
 * Root CA -> Issuing CA -> signer and OCSP responder; Root CA -> timestamp server.
 * All responses come from openssl, so the library is not tested against itself.
 */
final class TestPki
{
    public const OCSP_URL = 'http://pki.test/ocsp';
    public const ROOT_OCSP_URL = 'http://pki.test/root-ocsp';
    public const CRL_URL = 'http://pki.test/issuing.crl';
    public const ROOT_CRL_URL = 'http://pki.test/root.crl';
    public const TSA_URL = 'http://pki.test/tsa';

    private static ?self $shared = null;

    private function __construct(private readonly string $openssl, private readonly string $directory)
    {
        $this->write('openssl.cnf', $this->getConfiguration());
        foreach (['root', 'issuing'] as $ca) {
            $this->write("$ca.index", '');
            $this->write("$ca.index.attr", 'unique_subject = no');
            $this->write("$ca.number", '1000');
        }

        $this->createKey('root');
        $this->run(
            'req',
            '-new',
            '-x509',
            '-key',
            'root.key',
            '-subj',
            '/CN=Test Root',
            '-days',
            '3650',
            '-extensions',
            'root_ca',
            '-config',
            'openssl.cnf',
            '-out',
            'root.crt',
        );
        $this->issue('issuing', 'Test Issuing CA', 'root', 'issuing_ca');
        $this->issue('tsa', 'Test Timestamps', 'root', 'timestamps');
        $this->issue('ocsp', 'Test Responder', 'issuing', 'responder');
        $this->issue('signer', 'Alice Signer', 'issuing', 'signer');
        $this->issue('tls', 'Not A Timestamp Server', 'root', 'signer_root');
        $this->issue('fake-ocsp', 'Unauthorized Responder', 'issuing', 'signer');
    }

    /**
     * Get the instance of this process, or null without a suitable openssl.
     */
    public static function get(): ?self
    {
        $openssl = self::findOpenSsl();

        return $openssl === null
            ? null
            : self::$shared ??= new self($openssl, TestOutput::directory('pki'));
    }

    public static function findOpenSsl(): ?string
    {
        static $found = false;
        if ($found === false) {
            $found = null;
            foreach ([getenv('OPENSSL_BIN'), '/opt/homebrew/opt/openssl@3/bin/openssl', 'openssl'] as $candidate) {
                $version = is_string($candidate)
                    ? exec(escapeshellarg($candidate) . ' version 2>/dev/null')
                    : '';
                if (is_string($version) && str_starts_with($version, 'OpenSSL 3')) {
                    $found = $candidate;
                    break;
                }
            }
        }

        return is_string($found) ? $found : null;
    }

    public function certificate(string $name): Certificate
    {
        return Certificate::fromPem($this->read("$name.crt"));
    }

    public function key(string $name): string
    {
        return $this->read("$name.key");
    }

    /**
     * Answer a timestamp request.
     */
    public function timestamp(string $request, string $signer = 'tsa', string $section = 'tsa'): string
    {
        $this->write('request.tsq', $request);
        $this->run(
            'ts',
            '-reply',
            '-config',
            'openssl.cnf',
            '-section',
            $section,
            '-queryfile',
            'request.tsq',
            '-signer',
            "$signer.crt",
            '-inkey',
            "$signer.key",
            '-chain',
            'root.crt',
            '-out',
            'reply.tsr',
        );

        return $this->read('reply.tsr');
    }

    /**
     * Answer an OCSP request.
     *
     * @param string $ca CA that is asked about: "issuing" or "root"
     * @param string $responder Certificate that signs; the CA itself or a delegate
     */
    public function ocsp(string $request, string $ca = 'issuing', string $responder = 'ocsp', string ...$options): string
    {
        $this->write('request.ocsp', $request);
        $this->run(
            'ocsp',
            '-index',
            "$ca.index",
            '-CA',
            "$ca.crt",
            '-rsigner',
            "$responder.crt",
            '-rkey',
            "$responder.key",
            '-reqin',
            'request.ocsp',
            '-respout',
            'response.ocsp',
            '-ndays',
            '7',
            ...$options,
        );

        return $this->read('response.ocsp');
    }

    public function crl(string $ca = 'issuing', string ...$options): string
    {
        $this->run('ca', '-gencrl', '-config', 'openssl.cnf', '-name', "ca_$ca", '-out', 'list.pem', ...$options);
        $this->run('crl', '-in', 'list.pem', '-outform', 'DER', '-out', 'list.der');

        return $this->read('list.der');
    }

    /**
     * Issue a certificate for a fresh key.
     *
     * @param string $section Extension section of the configuration
     */
    public function issue(string $name, string $subject, string $ca, string $section, string ...$options): void
    {
        $this->createKey($name);
        $this->run('req', '-new', '-key', "$name.key", '-subj', "/CN=$subject", '-config', 'openssl.cnf', '-out', "$name.csr");
        $this->run(
            'ca',
            '-batch',
            '-notext',
            '-config',
            'openssl.cnf',
            '-name',
            "ca_$ca",
            '-extensions',
            $section,
            '-in',
            "$name.csr",
            '-out',
            "$name.crt",
            ...($options ?: ['-days', '365']),
        );
    }

    public function revoke(string $name, string $ca = 'issuing'): void
    {
        $this->run('ca', '-config', 'openssl.cnf', '-name', "ca_$ca", '-revoke', "$name.crt");
    }

    /**
     * Get an HTTP client that serves the whole infrastructure.
     */
    public function client(): FakeHttpClient
    {
        return new FakeHttpClient([
            self::TSA_URL => fn(string $body): string => $this->timestamp($body),
            self::OCSP_URL => fn(string $body): string => $this->ocsp($body),
            self::ROOT_OCSP_URL => fn(string $body): string => $this->ocsp($body, 'root', 'root'),
            self::CRL_URL => fn(): string => $this->crl(),
            self::ROOT_CRL_URL => fn(): string => $this->crl('root'),
        ]);
    }

    /**
     * Run openssl in the directory of this infrastructure.
     */
    public function run(string ...$arguments): string
    {
        $process = proc_open(
            [$this->openssl, ...array_values($arguments)],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $this->directory,
            ['HOME' => $this->directory, 'PATH' => (string) getenv('PATH')],
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start openssl');
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('openssl ' . implode(' ', $arguments) . " failed:\n$output");
        }

        return $output;
    }

    public function write(string $file, string $content): void
    {
        file_put_contents("{$this->directory}/$file", $content);
    }

    public function read(string $file): string
    {
        return (string) file_get_contents("{$this->directory}/$file");
    }

    private function createKey(string $name): void
    {
        $this->run('genpkey', '-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256', '-out', "$name.key");
    }

    private function getConfiguration(): string
    {
        $configuration = <<<'CNF'
            [req]
            distinguished_name = name
            prompt = no
            string_mask = utf8only
            [name]
            CN = unused
            [policy]
            commonName = supplied

            [root_ca]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,keyCertSign,cRLSign,digitalSignature
            subjectKeyIdentifier = hash
            [issuing_ca]
            basicConstraints = critical,CA:TRUE,pathlen:0
            keyUsage = critical,keyCertSign,cRLSign
            subjectKeyIdentifier = hash
            authorityInfoAccess = OCSP;URI:http://pki.test/root-ocsp
            crlDistributionPoints = URI:http://pki.test/root.crl
            [timestamps]
            keyUsage = critical,digitalSignature
            extendedKeyUsage = critical,timeStamping
            crlDistributionPoints = URI:http://pki.test/root.crl
            [responder]
            keyUsage = critical,digitalSignature
            extendedKeyUsage = OCSPSigning
            noCheck = ignored
            [responder_checked]
            keyUsage = critical,digitalSignature
            extendedKeyUsage = OCSPSigning
            crlDistributionPoints = URI:http://pki.test/issuing.crl
            [signer]
            basicConstraints = CA:FALSE
            keyUsage = critical,digitalSignature,nonRepudiation
            authorityInfoAccess = OCSP;URI:http://pki.test/ocsp
            crlDistributionPoints = URI:http://pki.test/issuing.crl
            [signer_root]
            keyUsage = critical,digitalSignature
            [tls_server]
            keyUsage = critical,digitalSignature
            extendedKeyUsage = critical,serverAuth
            [document_signer]
            keyUsage = critical,digitalSignature
            extendedKeyUsage = critical,1.3.6.1.5.5.7.3.36
            [encipherment]
            keyUsage = critical,keyEncipherment

            [tsa]
            serial = tsa.serial
            default_policy = 1.2.3.4.1
            digests = sha256, sha384, sha512
            ess_cert_id_chain = no
            ess_cert_id_alg = sha256
            signer_digest = sha256
            CNF;

        foreach (['root', 'issuing'] as $ca) {
            $configuration .= "\n[ca_$ca]\ndatabase = $ca.index\nnew_certs_dir = .\ncertificate = $ca.crt\n"
                . "private_key = $ca.key\nrand_serial = yes\ncrlnumber = $ca.number\ndefault_md = sha256\n"
                . "default_days = 365\ndefault_crl_days = 30\npolicy = policy\n";
        }

        return $configuration;
    }
}
