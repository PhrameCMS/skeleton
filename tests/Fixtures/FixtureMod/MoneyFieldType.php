<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class MoneyFieldType implements FieldTypeInterface
{
    public const string TYPE = 'money';

    public function type(): string
    {
        return self::TYPE;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return [
            'type' => 'object',
            'required' => ['amount_cents', 'currency'],
            'properties' => [
                'amount_cents' => [
                    'type' => 'integer',
                    'minimum' => 0,
                ],
                'currency' => [
                    'type' => 'string',
                    'pattern' => '^[A-Z]{3}$',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
    {
        if (!is_array($value) || array_is_list($value)) {
            return ValidationResult::invalid([
                new ValidationError('', 'Money value must be an object with "amount_cents" and "currency".', 'type'),
            ]);
        }

        $errors = [];

        $amount = $value['amount_cents'] ?? null;
        if (!is_int($amount) || $amount < 0) {
            $errors[] = new ValidationError('/amount_cents', 'Money amount_cents must be a non-negative integer.', 'minimum');
        }

        $currency = $value['currency'] ?? null;
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            $errors[] = new ValidationError('/currency', 'Money currency must be a 3-letter uppercase ISO code.', 'pattern');
        }

        foreach (array_keys($value) as $key) {
            if ($key !== 'amount_cents' && $key !== 'currency') {
                $errors[] = new ValidationError('/' . (string) $key, 'Unknown money field property.', 'additionalProperties');
            }
        }

        return $errors === [] ? ValidationResult::valid() : ValidationResult::invalid($errors);
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $amount = $value['amount_cents'] ?? null;
        $currency = $value['currency'] ?? null;

        return [
            'amount_cents' => is_int($amount) ? $amount : 0,
            'currency' => is_string($currency) ? strtoupper(trim($currency)) : '',
        ];
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $amount = $value['amount_cents'] ?? 0;
        $currency = $value['currency'] ?? '';

        return [
            'amount_cents' => is_int($amount) ? $amount : (is_numeric($amount) ? (int) $amount : 0),
            'currency' => is_string($currency) ? strtoupper($currency) : '',
        ];
    }
}
