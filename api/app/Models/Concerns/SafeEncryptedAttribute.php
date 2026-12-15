<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use ESolution\DBEncryption\Traits\EncryptedAttribute;

/**
 * EncryptedAttribute + sanitização pós-decrypt.
 *
 * openssl_decrypt pode devolver false (sem throw) ou string com bytes inválidos em UTF-8
 * quando o ciphertext não abre / APP_KEY diverge / dado legado em Latin-1.
 * Sem isso, JsonResource estoura "Malformed UTF-8" e tipagens ?string quebram com false.
 */
trait SafeEncryptedAttribute
{
    use EncryptedAttribute {
        getAttribute as private getEncryptedAttribute;
        attributesToArray as private encryptedAttributesToArray;
        decryptAttribute as private decryptEncryptedAttributeRaw;
    }

    public function getAttribute($key)
    {
        $value = $this->getEncryptedAttribute($key);

        if ($this->isEncryptable($key)) {
            return self::sanitizeLgpdPlaintext($value);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesToArray()
    {
        $attributes = $this->encryptedAttributesToArray();

        foreach ($attributes as $key => $value) {
            if ($this->isEncryptable($key)) {
                $attributes[$key] = self::sanitizeLgpdPlaintext($value);
            }
        }

        return $attributes;
    }

    public function decryptAttribute($value)
    {
        return self::sanitizeLgpdPlaintext($this->decryptEncryptedAttributeRaw($value)) ?? '';
    }

    /**
     * Normaliza plaintext LGPD para string UTF-8 válida ou null.
     */
    public static function sanitizeLgpdPlaintext(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        if (! is_string($value)) {
            return null;
        }

        if ($value === '') {
            return '';
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252,ISO-8859-1');
        if (is_string($converted) && $converted !== '' && mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }

        return null;
    }
}
