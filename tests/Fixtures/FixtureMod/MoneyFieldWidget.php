<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FormFieldDescriptor;

final readonly class MoneyFieldWidget implements FieldFormWidgetInterface
{
    public const string TEMPLATE = '@fixture_mod/widgets/money.html.twig';

    public function supports(string $fieldType): bool
    {
        return $fieldType === MoneyFieldType::TYPE;
    }

    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string {
        return 'text';
    }

    public function template(): string
    {
        return self::TEMPLATE;
    }

    public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
    {
        if ($rawValue === null) {
            return FieldCoercionResult::empty();
        }

        if (is_array($rawValue)) {
            $amount = $rawValue['amount_cents'] ?? null;
            $currency = $rawValue['currency'] ?? null;
            if (is_int($amount) && $amount >= 0 && is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1) {
                return FieldCoercionResult::value([
                    'amount_cents' => $amount,
                    'currency' => $currency,
                ]);
            }
        }

        if (!is_string($rawValue)) {
            return FieldCoercionResult::errors([
                new ValidationError($path, 'Money input must be formatted like "19.99 USD".', 'format'),
            ]);
        }

        $trimmed = trim($rawValue);
        if ($trimmed === '') {
            return FieldCoercionResult::empty();
        }

        if (preg_match('/\A(\d+)(?:\.(\d{1,2}))?\s+([A-Za-z]{3})\z/', $trimmed, $matches) !== 1) {
            return FieldCoercionResult::errors([
                new ValidationError($path, 'Money input must be formatted like "19.99 USD".', 'format'),
            ]);
        }

        $major = (int) $matches[1];
        $minorRaw = $matches[2];
        $minor = $minorRaw === '' ? 0 : (int) str_pad($minorRaw, 2, '0', STR_PAD_RIGHT);
        $currency = strtoupper($matches[3]);

        return FieldCoercionResult::value([
            'amount_cents' => ($major * 100) + $minor,
            'currency' => $currency,
        ]);
    }

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value)) {
            return '';
        }

        $amount = $value['amount_cents'] ?? null;
        $currency = $value['currency'] ?? null;

        if (!is_int($amount) || !is_string($currency) || $currency === '') {
            return '';
        }

        $major = intdiv($amount, 100);
        $minor = $amount % 100;

        return sprintf('%d.%02d %s', $major, $minor, strtoupper($currency));
    }
}
