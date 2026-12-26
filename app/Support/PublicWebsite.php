<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The marketing site that visitors see at the panel's bare address.
 * Signed-in users, deep links and the installed app never leave the panel.
 */
class PublicWebsite
{
    public const APP_QUERY = 'app';

    /**
     * Null when no site is set, or when it lives on the panel's own host (that would loop).
     */
    public static function url(): ?string
    {
        $url = rtrim(trim((string) (instanceSettings()->public_website_url ?? '')), '/');
        if ($url === '' || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return self::isPanelHost($url, (string) instanceSettings()->fqdn) ? null : $url;
    }

    public static function plansUrl(): ?string
    {
        $url = self::url();

        return $url === null ? null : $url.'/#planes';
    }

    /**
     * The user guide on the website, optionally at one of its sections.
     * Panels without a website keep pointing at the upstream docs.
     */
    public static function guideUrl(?string $section = null): string
    {
        $url = self::url();
        if ($url === null) {
            return 'https://coolify.io/docs';
        }

        return $url.'/guia/'.($section === null ? '' : '#'.$section);
    }

    /**
     * Where a signed-out visitor of this request goes, or null to keep the login page.
     */
    public static function urlForGuest(Request $request): ?string
    {
        if (! $request->isMethodSafe() || ! $request->is('/') || $request->hasHeader('X-Livewire-Navigate')) {
            return null;
        }

        $url = $request->query->has(self::APP_QUERY) ? null : self::url();

        return $url !== null && self::isPanelHost($url, $request->root()) ? null : $url;
    }

    public static function isPanelHost(string $websiteUrl, string $panelUrl): bool
    {
        $website = strtolower((string) parse_url($websiteUrl, PHP_URL_HOST));

        return $website !== '' && $website === strtolower((string) parse_url($panelUrl, PHP_URL_HOST));
    }
}
