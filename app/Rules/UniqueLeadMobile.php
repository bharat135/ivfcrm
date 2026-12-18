<?php

namespace App\Rules;

use App\Models\Lead;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * One mobile number belongs to one lead (`leads.mobile` is unique). Compares
 * the normalised ten digits, so "+91 98765 43210" clashes with "9876543210",
 * and counts deleted leads too, because the index does.
 */
class UniqueLeadMobile implements ValidationRule
{
    public function __construct(private ?int $ignoreLeadId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $mobile = PhoneNumber::indian((string) $value);

        if ($mobile === null) {
            return;
        }

        $other = Lead::withTrashed()
            ->where('mobile', $mobile)
            ->when($this->ignoreLeadId, fn ($q) => $q->where('id', '!=', $this->ignoreLeadId))
            ->first(['id', 'name', 'deleted_at']);

        if ($other) {
            $fail($other->trashed()
                ? "This mobile number belongs to deleted lead #{$other->id}."
                : "This mobile number already belongs to lead #{$other->id}" . ($other->name ? " ({$other->name})" : '') . '.');
        }
    }
}
