<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use Magento\Framework\Encryption\EncryptorInterface;

class SelectionCodec
{
    /**
     * @param EncryptorInterface $encryptor
     */
    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    /**
     * Keep personalized option content out of reporting fields and cleartext storage.
     *
     * @param array $values
     */
    public function encode(#[\SensitiveParameter] array $values): string
    {
        if (isset($values['options'])) {
            $values['_sealed'] = $this->encryptor->encrypt(json_encode($values['options'], JSON_THROW_ON_ERROR));
            unset($values['options']);
        }
        $encoded = json_encode($values, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 60000) {
            throw new \InvalidArgumentException('Selection is too large.');
        }
        return $encoded;
    }

    /**
     * Restore the exact selection, including encrypted values when present.
     *
     * @param string $selection
     */
    public function decode(string $selection): array
    {
        $values = json_decode($selection, true, 16, JSON_THROW_ON_ERROR);
        if (isset($values['_sealed'])) {
            $options = $this->encryptor->decrypt($values['_sealed']);
            $values['options'] = json_decode($options, true, 12, JSON_THROW_ON_ERROR);
            unset($values['_sealed']);
        }
        return $values;
    }
}
