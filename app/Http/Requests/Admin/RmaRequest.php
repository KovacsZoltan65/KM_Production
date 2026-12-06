<?php

namespace App\Http\Requests\Admin;

use App\Http\Middleware\PreserveRmaCommandInput;
use App\Models\User;
use App\Services\Admin\RmaCommandService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Shared HTTP transport only; domain validation remains in the Service. */
abstract class RmaRequest extends FormRequest
{
    public const TIMESTAMP = 'Y-m-d\\TH:i:s.uP';

    protected function prepareForValidation(): void
    {
        $key = $this->attributes->get(PreserveRmaCommandInput::class);
        // Empty strings retain Laravel's conversion to null and existing validation failure.
        if (is_string($key) && $key !== '') {
            $this->merge(['idempotency_key' => $key]);
        }
    }

    protected function actor(string $permission): User
    {
        return app(RmaCommandService::class)->actor($permission);
    }

    /** @return array<int, string|Closure> */
    protected function keyRules(): array
    {
        return ['present', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 128) {
                $fail(__('rma.validation.key_bytes'));
            }
        }];
    }

    public function timestamp(string $field): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::TIMESTAMP, $this->validated($field))->utc();
    }

    public function optionalId(string $field): ?int
    {
        $value = $this->validated($field);

        return $value === null ? null : (int) $value;
    }
}
