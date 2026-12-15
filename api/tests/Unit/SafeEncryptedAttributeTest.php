<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\TestCase;

class SafeEncryptedAttributeTest extends TestCase
{
    public function test_sanitize_null_e_false(): void
    {
        $this->assertNull(User::sanitizeLgpdPlaintext(null));
        $this->assertNull(User::sanitizeLgpdPlaintext(false));
    }

    public function test_sanitize_nao_string(): void
    {
        $this->assertNull(User::sanitizeLgpdPlaintext(123));
        $this->assertNull(User::sanitizeLgpdPlaintext(['x']));
    }

    public function test_sanitize_string_vazia_e_utf8(): void
    {
        $this->assertSame('', User::sanitizeLgpdPlaintext(''));
        $this->assertSame('Maria Silva', User::sanitizeLgpdPlaintext('Maria Silva'));
        $this->assertSame('José', User::sanitizeLgpdPlaintext('José'));
    }

    public function test_sanitize_converte_latin1_para_utf8(): void
    {
        $latin1 = mb_convert_encoding('José', 'ISO-8859-1', 'UTF-8');
        $this->assertFalse(mb_check_encoding($latin1, 'UTF-8'));

        $this->assertSame('José', User::sanitizeLgpdPlaintext($latin1));
    }

    public function test_sanitize_bytes_invalidos_retornam_utf8_ou_null(): void
    {
        $garbage = "\xC0\xAF\xFF\xFE";
        $result = User::sanitizeLgpdPlaintext($garbage);
        $this->assertTrue($result === null || (is_string($result) && mb_check_encoding($result, 'UTF-8')));
    }
}
