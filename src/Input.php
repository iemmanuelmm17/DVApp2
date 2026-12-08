<?php
/**
 * Caller input collected by a Gather: DTMF digits or a speech transcript.
 * Speech is only used for address, ZIP, name and promo fields; everything
 * else is DTMF. Caller speech is always treated as data, never as
 * instructions.
 */
declare(strict_types=1);

namespace App;

final class Input
{
    public const NONE = 'none';
    public const DTMF = 'dtmf';
    public const SPEECH = 'speech';

    public function __construct(
        public readonly string $type,
        public readonly string $value,
    ) {
    }

    public static function none(): self
    {
        return new self(self::NONE, '');
    }

    public static function fromRequest(array $request): self
    {
        $speech = trim((string)($request['SpeechResult'] ?? $request['speechresult'] ?? ''));
        if ($speech !== '') {
            return new self(self::SPEECH, $speech);
        }
        $digits = Format::digits((string)($request['Digits'] ?? $request['digits'] ?? ''));
        if ($digits !== '') {
            return new self(self::DTMF, $digits);
        }
        return new self(self::NONE, '');
    }

    public function isNone(): bool
    {
        return $this->type === self::NONE || trim($this->value) === '';
    }

    public function isSpeech(): bool
    {
        return $this->type === self::SPEECH;
    }
}
