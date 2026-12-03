<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

// SubscriptionPlan referenced for default/required registration module keys.

class SubscriptionBillingSetting extends Model
{
    use HasUuids;

    public $incrementing = false;

    public $primaryKey = 'uuid';

    protected $keyType = 'string';

    public const DEFAULT_YEARLY_DISCOUNT = 66;

    public const DEFAULT_TWO_YEAR_DISCOUNT = 70;

    public const DEFAULT_FREE_TRIAL_DAYS = 30;

    protected $fillable = [
        'yearly_discount_percent',
        'two_year_discount_percent',
        'free_trial_days',
        'registration_module_keys',
    ];

    protected function casts(): array
    {
        return [
            'yearly_discount_percent' => 'integer',
            'two_year_discount_percent' => 'integer',
            'free_trial_days' => 'integer',
            'registration_module_keys' => 'array',
        ];
    }

    public static function current(): self
    {
        $row = static::query()->orderBy('created_at')->first();
        if ($row) {
            return $row;
        }

        return static::query()->create([
            'yearly_discount_percent' => self::DEFAULT_YEARLY_DISCOUNT,
            'two_year_discount_percent' => self::DEFAULT_TWO_YEAR_DISCOUNT,
            'free_trial_days' => self::DEFAULT_FREE_TRIAL_DAYS,
            'registration_module_keys' => SubscriptionPlan::DEFAULT_REGISTRATION_MODULES,
        ]);
    }

    /**
     * @return list<string>
     */
    public function registrationModuleKeys(): array
    {
        $keys = is_array($this->registration_module_keys) ? $this->registration_module_keys : [];
        $keys = array_values(array_unique(array_filter(array_map(
            static fn ($key) => is_string($key) ? trim($key) : '',
            $keys
        ))));

        if ($keys === []) {
            $keys = SubscriptionPlan::DEFAULT_REGISTRATION_MODULES;
        }

        foreach (SubscriptionPlan::REQUIRED_MODULES as $required) {
            if (! in_array($required, $keys, true)) {
                $keys[] = $required;
            }
        }

        $allowed = array_keys(SubscriptionPlan::MODULES);

        return array_values(array_filter($keys, static fn (string $key) => in_array($key, $allowed, true)));
    }

    public function freeTrialDays(): int
    {
        $days = (int) ($this->free_trial_days ?: self::DEFAULT_FREE_TRIAL_DAYS);

        return max(1, min(365, $days));
    }

    /**
     * @return list<array{id: string, label: string, months: int, discountPercent: int}>
     */
    public function billingCycles(): array
    {
        return [
            [
                'id' => 'monthly',
                'label' => 'Monthly',
                'months' => 1,
                'discountPercent' => 0,
            ],
            [
                'id' => 'yearly',
                'label' => 'Yearly',
                'months' => 12,
                'discountPercent' => (int) $this->yearly_discount_percent,
            ],
            [
                'id' => 'two_year',
                'label' => '2-Year',
                'months' => 24,
                'discountPercent' => (int) $this->two_year_discount_percent,
            ],
        ];
    }
}
