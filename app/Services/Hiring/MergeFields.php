<?php

namespace App\Services\Hiring;

use App\Enums\BookingStatus;
use App\Models\Applicant;

/**
 * Fills {{merge_fields}} in messages and documents. Values are HTML-escaped
 * when the text is HTML, so an applicant's name can never inject markup into
 * an email or a PDF. Unknown fields are left as they are.
 */
class MergeFields
{
    public static function render(string $text, Applicant $applicant, array $extra = [], bool $html = true): string
    {
        $values = array_merge(self::values($applicant, $extra), $extra);

        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $match) use ($values, $html) {
            if (! array_key_exists($match[1], $values)) {
                return $match[0];
            }

            $value = (string) $values[$match[1]];

            return $html ? e($value) : $value;
        }, $text);
    }

    /**
     * @return array<string, string>
     */
    private static function values(Applicant $applicant, array $extra): array
    {
        $opening = $applicant->opening()->first();

        $values = [
            'first_name' => (string) $applicant->first_name,
            'last_name' => (string) $applicant->last_name,
            'full_name' => $applicant->fullName(),
            'email' => (string) $applicant->email,
            'phone' => (string) $applicant->phone,
            'opening' => (string) $opening?->title,
            'store' => (string) $opening?->store()->value('store_number'),
            'location' => (string) $opening?->location_label,
            'portal_link' => PortalToken::url($applicant),
            'today' => now()->format('F j, Y'),
        ];

        if (! array_key_exists('interview_time', $extra) || ! array_key_exists('interview_location', $extra)) {
            $slot = $applicant->bookings()
                ->where('status', BookingStatus::Booked->value)
                ->whereHas('slot', fn ($query) => $query->where('starts_at', '>=', now()))
                ->with('slot')
                ->get()
                ->map->slot
                ->sortBy('starts_at')
                ->first();

            $values['interview_time'] = $slot ? $slot->starts_at->timezone(config('services.hiring.timezone'))->format('l, F j, Y \a\t g:i A T') : '';
            $values['interview_location'] = (string) $slot?->location;
        }

        return $values;
    }
}
