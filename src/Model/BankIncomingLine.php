<?php

namespace App\Model;

/**
 * Une ligne venue de la banque (fichier ou synchronisation), avant qu'elle ne devienne une operation.
 */
final class BankIncomingLine
{
    public function __construct(
        public readonly \DateTimeImmutable $date,
        public readonly float $amount,
        public readonly string $label,
        public readonly ?string $externalId = null,
    ) {
    }

    /** @return array{date: string, amount: float, label: string, external_id: ?string} */
    public function toArray(): array
    {
        return ['date' => $this->date->format('Y-m-d'), 'amount' => $this->amount, 'label' => $this->label, 'external_id' => $this->externalId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['date'] ?? ''));
        if (!$date || !is_numeric($data['amount'] ?? null)) {
            return null;
        }

        return new self($date, round((float) $data['amount'], 2), (string) ($data['label'] ?? ''), isset($data['external_id']) ? (string) $data['external_id'] : null);
    }
}
