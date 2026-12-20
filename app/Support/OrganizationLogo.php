<?php

namespace App\Support;

/**
 * Logo URL of an organization: an uploaded logo (private disk, served by an authenticated route)
 * wins over a bundled logo under public/ (logo_path).
 */
class OrganizationLogo
{
    public static function url(int|string|null $organizationId, ?string $logoPath, ?string $storageKey): ?string
    {
        if ($organizationId !== null && $storageKey !== null) {
            return url('/api/organizations/'.$organizationId.'/logo').'?v='.substr(md5($storageKey), 0, 10);
        }

        return $logoPath ? asset($logoPath) : null;
    }

    /** Replaces the raw logo columns of a row selected with organization_id, logo_path and logo_storage_key. */
    public static function present(object $row, string $key = 'organization_logo_url'): object
    {
        $row->{$key} = self::url($row->organization_id ?? null, $row->logo_path ?? null, $row->logo_storage_key ?? null);
        unset($row->logo_path, $row->logo_storage_key);

        return $row;
    }
}
