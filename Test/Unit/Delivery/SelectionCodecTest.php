<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Delivery;

use KramKit\ProductAlerts\Model\SelectionCodec;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

final class SelectionCodecTest extends TestCase
{
    public function testSealsOptionsAndRestoresThemOnDecode(): void
    {
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->expects(self::once())->method('encrypt')->with('{"7":"Caf\\u00e9"}')->willReturn('ciphertext');
        $encryptor->expects(self::once())->method('decrypt')->with('ciphertext')->willReturn('{"7":"Caf\\u00e9"}');
        $codec = new SelectionCodec($encryptor);
        $values = ['qty' => 2, 'options' => [7 => 'Café']];
        $encoded = $codec->encode($values);
        self::assertStringNotContainsString('Caf', $encoded);
        self::assertSame(['qty' => 2, '_sealed' => 'ciphertext'], json_decode($encoded, true));
        self::assertSame($values, $codec->decode($encoded));
    }

    public function testRejectsOversizedSelection(): void
    {
        $codec = new SelectionCodec($this->createStub(EncryptorInterface::class));
        $this->expectException(\InvalidArgumentException::class);
        $codec->encode(['value' => str_repeat('a', 60000)]);
    }

    public function testRejectsMalformedSealedJson(): void
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn('invalid json');
        $this->expectException(\JsonException::class);
        (new SelectionCodec($encryptor))->decode('{"_sealed":"ciphertext"}');
    }
}
