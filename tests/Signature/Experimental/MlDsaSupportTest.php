<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature\Experimental;

use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\Experimental\MlDsaEngine;
use PdfLib\Security\Signature\SignatureException;
use PHPUnit\Framework\TestCase;

/**
 * Unlike the other tests here, these also run where ML-DSA is not supported.
 */
final class MlDsaSupportTest extends TestCase
{
    protected function tearDown(): void
    {
        MlDsa::disable();
    }

    public function testOldVersionsAreNamed(): void
    {
        self::assertNull(MlDsaEngine::checkVersion(0x30500000, 'OpenSSL 3.5.0 8 Apr 2025'));
        self::assertNull(MlDsaEngine::checkVersion(0x40000030, 'OpenSSL 4.0.3 29 Sep 2026'));
        self::assertSame(
            'ML-DSA signatures need OpenSSL 3.5 or later, but PHP uses OpenSSL 3.4.1 11 Feb 2025',
            MlDsaEngine::checkVersion(0x30400010, 'OpenSSL 3.4.1 11 Feb 2025'),
        );
        self::assertNotNull(MlDsaEngine::checkVersion(0x40000000, 'LibreSSL 4.0.0'));
    }

    public function testEnableThrowsIfAndOnlyIfUnsupported(): void
    {
        $reason = MlDsa::getUnsupportedReason();
        self::assertSame($reason === null, MlDsa::isSupported());
        self::assertFalse(openssl_error_string(), 'The test must not leave errors behind');
        if (OPENSSL_VERSION_NUMBER >= 0x40000000 && str_starts_with(OPENSSL_VERSION_TEXT, 'OpenSSL ')) {
            self::assertNull($reason, 'All other tests would be skipped');
        }

        if ($reason !== null) {
            $this->expectException(SignatureException::class);
            $this->expectExceptionMessage(OPENSSL_VERSION_TEXT);
        }
        MlDsa::enable();
        self::assertTrue(MlDsa::isEnabled());
    }
}
