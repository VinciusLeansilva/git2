<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Core\Crypto;
use Loja\Core\HtmlSanitizer;
use Loja\Core\Totp;
use Loja\Payments\MercadoPago;
use PHPUnit\Framework\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    public function testTotpMatchesRfc6238Vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertSame('081804', Totp::code($secret, 1111111109));
        $this->assertTrue(Totp::verify($secret, '287082', 1, 59));
        $this->assertTrue(Totp::verify($secret, '287 082', 1, 89));
        $this->assertFalse(Totp::verify($secret, '287082', 1, 200));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }

    public function testEncryptionRoundTripAndTamperDetection(): void
    {
        $enc = Crypto::encrypt('APP_USR-segredo');
        $this->assertStringStartsWith('enc1:', $enc);
        $this->assertSame('APP_USR-segredo', Crypto::decrypt($enc));
        $raw = base64_decode(substr($enc, 5));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertNull(Crypto::decrypt('enc1:' . base64_encode($raw)));
        $this->assertSame('texto-plano', Crypto::decrypt('texto-plano'));
    }

    public function testSanitizerRemovesScriptsAndDangerousUrls(): void
    {
        $html = '<p onclick="x()">Oi <strong>forte</strong><script>alert(1)</script></p>'
            . '<a href="javascript:alert(1)">x</a><a href="https://ok.com" target="_blank">ok</a>'
            . '<img src="http://inseguro/x.png" onerror="y()"><img src="https://cdn/x.png" alt="a">'
            . '<iframe src="https://evil.com"></iframe><iframe src="https://www.youtube.com/embed/abc123"></iframe>'
            . '<style>body{}</style><svg onload="z()"></svg><custom>texto mantido</custom><!-- comentário -->';
        $out = HtmlSanitizer::clean($html);
        $this->assertStringNotContainsString('script', $out);
        $this->assertStringNotContainsString('onclick', $out);
        $this->assertStringNotContainsString('javascript:', $out);
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('evil.com', $out);
        $this->assertStringNotContainsString('<style', $out);
        $this->assertStringNotContainsString('<svg', $out);
        $this->assertStringNotContainsString('comentário', $out);
        $this->assertStringNotContainsString('http://inseguro', $out);
        $this->assertStringContainsString('<strong>forte</strong>', $out);
        $this->assertStringContainsString('rel="noopener noreferrer"', $out);
        $this->assertStringContainsString('youtube.com/embed/abc123', $out);
        $this->assertStringContainsString('texto mantido', $out);
        $this->assertStringContainsString('src="https://cdn/x.png"', $out);
    }

    public function testMercadoPagoWebhookSignature(): void
    {
        $secret = 'segredo-webhook';
        $ts = (string) time();
        $manifest = 'id:123456;request-id:req-1;ts:' . $ts . ';';
        $sig = hash_hmac('sha256', $manifest, $secret);
        $this->assertTrue(MercadoPago::validSignature('ts=' . $ts . ',v1=' . $sig, 'req-1', '123456', $secret));
        $this->assertFalse(MercadoPago::validSignature('ts=' . $ts . ',v1=' . $sig, 'req-1', '999999', $secret));
        $this->assertFalse(MercadoPago::validSignature('ts=' . $ts . ',v1=' . $sig, 'req-1', '123456', 'outro'));
        $old = (string) (time() - 3600);
        $oldSig = hash_hmac('sha256', 'id:123456;request-id:req-1;ts:' . $old . ';', $secret);
        $this->assertFalse(MercadoPago::validSignature('ts=' . $old . ',v1=' . $oldSig, 'req-1', '123456', $secret));
        $this->assertFalse(MercadoPago::validSignature('lixo', '', '', $secret));
    }
}
