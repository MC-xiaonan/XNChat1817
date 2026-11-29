<?php

namespace XN\Chat\Tests;

use PHPUnit\Framework\TestCase;
use XN\Chat\Api\ApiError;
use XN\Chat\CallValidation;

final class CallValidationTest extends TestCase
{
    public function testSdp64KiBBoundaryAndCanonicalFieldOrder(): void
    {
        self::assertSame(CallValidation::signal('offer', ['type' => 'offer', 'sdp' => 'v=0']), CallValidation::signal('offer', ['sdp' => 'v=0', 'type' => 'offer']));
        CallValidation::signal('offer', ['type' => 'offer', 'sdp' => str_repeat('a', 65536)]);
        $this->expectException(ApiError::class);
        CallValidation::signal('offer', ['type' => 'offer', 'sdp' => str_repeat('a', 65537)]);
    }

    public function testIce32CandidateBatchAndEmptyEndCandidate(): void
    {
        $ice = ['candidate' => '', 'sdpMid' => null, 'sdpMLineIndex' => null, 'usernameFragment' => null];
        CallValidation::signal('ice', ['candidates' => array_fill(0, 32, $ice)]);
        $this->expectException(ApiError::class);
        CallValidation::signal('ice', ['candidates' => array_fill(0, 33, $ice)]);
    }

    public function testIce16KiBBatchLimit(): void
    {
        $ice = ['candidate' => str_repeat('x', 1900), 'sdpMid' => '0', 'sdpMLineIndex' => 0];
        $this->expectException(ApiError::class);
        CallValidation::signal('ice', ['candidates' => array_fill(0, 9, $ice)]);
    }

    public function testCandidate2KiBWholeObjectLimit(): void
    {
        $this->expectException(ApiError::class);
        CallValidation::signal('ice', ['candidates' => [['candidate' => str_repeat('x', 2048), 'sdpMid' => '0', 'sdpMLineIndex' => 0]]]);
    }

    public function testUnknownSensitiveFieldsRejected(): void
    {
        $this->expectException(ApiError::class);
        CallValidation::signal('answer', ['type' => 'answer', 'sdp' => 'v=0', 'turnCredential' => 'secret']);
    }

    public function testUnbatchedIceRejected(): void
    {
        $this->expectException(ApiError::class);
        CallValidation::signal('ice', ['candidate' => 'candidate:1', 'sdpMid' => '0', 'sdpMLineIndex' => 0]);
    }
}
