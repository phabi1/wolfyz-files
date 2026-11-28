<?php

namespace App\Test;

use App\Security\Signer;
use PHPUnit\Framework\TestCase;

class SignerTest extends TestCase
{
    public function testStringToSign(): void
    {
        $string = Signer::stringToSign('head', '/docs/été 2024/a+b.pdf', [
            'download' => '1',
            'content-type' => 'application/pdf',
            Signer::KEY => 'ignored',
            Signer::SIGNATURE => 'ignored',
        ], 'FKTEST', 1700000000);

        $this->assertSame(
            "FILES-HMAC-SHA256\nGET\n/docs/%C3%A9t%C3%A9%202024/a%2Bb.pdf\ncontent-type=application%2Fpdf&download=1\nFKTEST\n1700000000",
            $string,
        );
    }

    /**
     * Reference value: the copies of the signer in other applications (API)
     * must produce the same signature.
     */
    public function testSignature(): void
    {
        $this->assertSame(
            hash_hmac('sha256', "FILES-HMAC-SHA256\nPUT\n/api/a.txt\ncontent-type=text%2Fplain\nFKTEST\n1700000000", 'secret'),
            Signer::sign('secret', 'PUT', '/api/a.txt', ['content-type' => 'text/plain'], 'FKTEST', 1700000000),
        );
    }

    public function testArrayQueryValuesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Signer::canonicalQuery(['a' => ['b']]);
    }
}
