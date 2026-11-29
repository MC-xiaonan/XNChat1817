<?php

namespace XN\Chat\Tests;

use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\Validation;

final class ValidationTest extends TestCase
{
    public function testUuidNormalization(): void
    {
        self::assertSame('c9a8679e-8333-4abc-9445-cf618a8e50b2', Validation::uuid('C9A8679E-8333-4ABC-9445-CF618A8E50B2'));
    }

    public function testMalformedUuidRejected(): void
    {
        $this->expectException(ApiError::class);
        Validation::uuid('../device');
    }

    public function testBase64RequiresCanonicalEncodingAndLength(): void
    {
        self::assertSame(str_repeat("\0", 12), Validation::base64(base64_encode(str_repeat("\0", 12)), 12, 12));
        $this->expectException(ApiError::class);
        Validation::base64('AAAAAAAAAAAAAAAA\n', 12, 12);
    }

    public function testPrivateJwkRejected(): void
    {
        $this->expectException(ApiError::class);
        Validation::publicKey(['kty' => 'EC', 'crv' => 'P-256', 'd' => 'secret']);
    }

    public function testP256PublicJwkRoundTrip(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $ec = openssl_pkey_get_details($key)['ec'];
        $b64 = fn ($bytes) => rtrim(strtr(base64_encode(str_pad($bytes, 32, "\0", STR_PAD_LEFT)), '+/', '-_'), '=');
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => $b64($ec['x']), 'y' => $b64($ec['y'])];
        self::assertSame($jwk + ['ext' => true], Validation::publicKey($jwk));
    }

    public function testOffCurvePointRejected(): void
    {
        $this->expectException(ApiError::class);
        Validation::publicKey(['kty' => 'EC', 'crv' => 'P-256', 'x' => str_repeat('A', 43), 'y' => str_repeat('A', 43)]);
    }

    public function testCiphertextLimitBoundaryWithoutDatabase(): void
    {
        $ciphertext = str_repeat('x', 65536);
        self::assertSame($ciphertext, Validation::base64(base64_encode($ciphertext), 16, 65536));
        $this->expectException(ApiError::class);
        Validation::base64(base64_encode($ciphertext.'x'), 16, 65536);
    }

    public function testNullPrivateJwkPropertyIsAlsoRejected(): void
    {
        $this->expectException(ApiError::class);
        Validation::publicKey(['kty' => 'EC', 'crv' => 'P-256', 'd' => null]);
    }

    public function testUtf8TextAndIdsWithoutDatabase(): void
    {
        self::assertSame('你好', Validation::text(' 你好 ', 20));
        self::assertSame([1, 2], Validation::ids(['1', 1, '2']));
        $this->expectException(ApiError::class);
        Validation::text("\xFF", 20);
    }

    public function testAttachmentIdsNormalizeSortAndRejectDuplicates(): void
    {
        $a = 'c9a8679e-8333-4abc-9445-cf618a8e5001';
        $b = 'c9a8679e-8333-4abc-9445-cf618a8e5002';
        self::assertSame([$a, $b], Validation::attachmentIds([strtoupper($b), $a]));
        $this->expectException(ApiError::class);
        Validation::attachmentIds([$a, strtoupper($a)]);
    }

    public function testAttachmentListRejectsMoreThanTwo(): void
    {
        $this->expectException(ApiError::class);
        Validation::attachmentIds(['a', 'b', 'c']);
    }

    public function testConversationIdRequiresBoundedString(): void
    {
        self::assertSame('123', Validation::conversationId('123'));
        $this->expectException(ApiError::class);
        Validation::conversationId(123);
    }

    public function testUserIdsRejectOverflow(): void
    {
        $this->expectException(ApiError::class);
        Validation::ids(['4294967296']);
    }
}
