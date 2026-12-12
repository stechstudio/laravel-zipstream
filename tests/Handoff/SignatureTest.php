<?php

namespace STS\ZipStream\Tests\Handoff;

use PHPUnit\Framework\TestCase;
use STS\ZipStream\Handoff\Signature;

class SignatureTest extends TestCase
{
    public function test_sign_matches_shared_vector()
    {
        $this->assertSame(
            '00fd961923af80f87dd5b43adf0802e250b251524e3bb05fff8958f57355f713',
            Signature::sign('test-secret', 1700000000, '{"v":1}')
        );
    }

    public function test_verify_rejects_skew_and_mismatch()
    {
        $sig = Signature::sign('s', 1000, 'body');

        $this->assertTrue(Signature::verify('s', '1000', $sig, 'body', 1000));
        $this->assertTrue(Signature::verify('s', '1000', $sig, 'body', 1300));
        $this->assertTrue(Signature::verify('s', '1000', $sig, 'body', 700));
        $this->assertFalse(Signature::verify('s', '1000', $sig, 'body', 1301));
        $this->assertFalse(Signature::verify('s', '1000', $sig, 'body', 699));
        $this->assertFalse(Signature::verify('s', '1000', $sig, 'other', 1000));
        $this->assertFalse(Signature::verify('wrong', '1000', $sig, 'body', 1000));
        $this->assertFalse(Signature::verify('s', null, $sig, 'body', 1000));
        $this->assertFalse(Signature::verify('s', '1000', null, 'body', 1000));
        $this->assertFalse(Signature::verify('s', 'abc', $sig, 'body', 1000));
    }

    public function test_headers_sign_now()
    {
        $headers = Signature::headers('s', 'body');
        $ts = (int) $headers['X-Zipstream-Timestamp'];

        $this->assertEqualsWithDelta(time(), $ts, 2);
        $this->assertSame(Signature::sign('s', $ts, 'body'), $headers['X-Zipstream-Signature']);
    }
}
