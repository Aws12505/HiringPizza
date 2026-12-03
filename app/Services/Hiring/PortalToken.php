<?php

namespace App\Services\Hiring;

use App\Models\Applicant;
use Illuminate\Support\Str;

/**
 * The applicant's secret link into the LC Portal. The plain token is what goes
 * in the URL; only its sha256 is indexed for lookup (the plain one is stored
 * encrypted on the applicant so the link can be sent again).
 */
class PortalToken
{
    /**
     * @return array{plain: string, hash: string}
     */
    public static function issue(): array
    {
        $plain = Str::random(40);

        return ['plain' => $plain, 'hash' => self::hash($plain)];
    }

    public static function find(string $plain): ?Applicant
    {
        if ($plain === '') {
            return null;
        }

        return Applicant::query()->where('portal_token_hash', self::hash($plain))->first();
    }

    public static function url(Applicant $applicant): string
    {
        return self::base().'/applicant/'.$applicant->portal_token;
    }

    public static function applyUrl(string $slug): string
    {
        return self::base().'/apply/'.$slug;
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    private static function base(): string
    {
        return rtrim((string) config('services.lc_portal.url'), '/');
    }
}
