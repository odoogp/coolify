<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Single source for the short sidebar, the Settings and Platform pages, and the
 * top bar path, so the three never disagree about what a person can open.
 *
 * @phpstan-type NavigationItem array{
 *     label: string,
 *     description: string,
 *     icon: string,
 *     href: string,
 *     routes: list<string>,
 *     fullLoad?: bool,
 *     newTab?: bool,
 * }
 */
class WorkspaceNavigation
{
    /** Settings page the platform owner opens from Billing, not from Platform. */
    private const BILLING_ROUTES = ['server.billing', 'settings.getodoo-purchases', 'settings.getodoo-client'];

    /**
     * @return Collection<string, Collection<int, NavigationItem>>
     */
    public static function settingsGroups(): Collection
    {
        $user = auth()->user();
        $billing = self::billing();

        return collect([
            __('Your account') => [
                [
                    'label' => __('Team'),
                    'description' => __('Who can come in and what they can do'),
                    'icon' => 'teams',
                    'href' => route('team.index'),
                    'routes' => ['team.*'],
                ],
                [
                    'label' => __('Notifications'),
                    'description' => __('How we tell you when something fails'),
                    'icon' => 'notifications',
                    'href' => route('notifications.email'),
                    'routes' => ['notifications.*'],
                ],
                $billing,
                isCloud() && $user?->isAdmin() ? [
                    'label' => __('Subscription'),
                    'description' => __('Your plan and how you pay for it'),
                    'icon' => 'subscription',
                    'href' => route('subscription.show'),
                    'routes' => ['subscription.*'],
                ] : null,
            ],
            __('Connections') => [
                [
                    'label' => __('S3 Storage'),
                    'description' => __('Where backups are kept outside the server'),
                    'icon' => 'storages',
                    'href' => route('storage.index'),
                    'routes' => ['storage.*'],
                ],
                [
                    'label' => __('Keys & Tokens'),
                    'description' => __('Access for servers and for the API'),
                    'icon' => 'keys',
                    'href' => route('security.private-key.index'),
                    'routes' => ['security.*'],
                ],
            ],
            __('Advanced') => [
                [
                    'label' => __('Shared Variables'),
                    'description' => __('Values that several projects use'),
                    'icon' => 'variables',
                    'href' => route('shared-variables.index'),
                    'routes' => ['shared-variables.*'],
                ],
                [
                    'label' => __('Destinations'),
                    'description' => __('Networks where apps are installed'),
                    'icon' => 'destinations',
                    'href' => route('destination.index'),
                    'routes' => ['destination.*'],
                ],
                [
                    'label' => __('Tags'),
                    'description' => __('To group resources'),
                    'icon' => 'tags',
                    'href' => route('tags.show'),
                    'routes' => ['tags.*'],
                ],
                ! isInstanceOwner() && $user?->isOwner() ? self::terminal() : null,
            ],
        ])->map(fn (array $items): Collection => collect($items)->filter()->values());
    }

    /**
     * Tools of whoever runs the platform. Empty for clients.
     *
     * @return Collection<int, NavigationItem>
     */
    public static function platformItems(): Collection
    {
        return collect([
            isInstanceAdmin() ? [
                'label' => __('Platform settings'),
                'description' => __('Plans, regions, email and updates'),
                'icon' => 'sliders',
                'href' => route('settings.index'),
                'routes' => ['settings.*'],
            ] : null,
            isInstanceOwner() ? [
                'label' => __('Sources'),
                'description' => __('The GitHub app and other repositories'),
                'icon' => 'sources',
                'href' => route('source.all'),
                'routes' => ['source.*'],
            ] : null,
            isInstanceOwner() ? self::terminal() : null,
            isInstanceOwner() ? [
                'label' => __('Owner Jupyter'),
                'description' => __('Opens in another tab'),
                'icon' => 'external-link',
                'href' => route('gpsh.owner-jupyter'),
                'routes' => [],
                'newTab' => true,
            ] : null,
            auth()->id() === 0 && (isCloud() || isDev()) ? [
                'label' => __('Admin'),
                'description' => __('Sign in as another user'),
                'icon' => 'fire',
                'href' => route('admin.index'),
                'routes' => ['admin.*'],
            ] : null,
        ])->filter()->values();
    }

    /**
     * @return NavigationItem|null
     */
    public static function billing(): ?array
    {
        $user = auth()->user();
        $canSeeBilling = isInstanceOwner()
            || $user?->canAddServers()
            || (currentTeam()?->isGetOdooPlanTeam() && $user?->isAdmin());

        if (! $canSeeBilling) {
            return null;
        }

        return [
            'label' => __('Billing'),
            'description' => __('Your plan, payments and invoices'),
            'icon' => 'calendar',
            'href' => isInstanceOwner() && (int) currentTeam()?->id === 0
                ? route('settings.getodoo-purchases')
                : route('server.billing'),
            'routes' => self::BILLING_ROUTES,
        ];
    }

    /**
     * The short sidebar. "pushed" marks where the group at the bottom starts.
     *
     * @return Collection<int, array{key: string, label: string, icon: string, href: string, active: bool, pushed: bool}>
     */
    public static function sidebar(): Collection
    {
        $area = self::area();
        $billing = self::billing();
        $hasPlatform = self::platformItems()->isNotEmpty();
        // Con un límite de ambientes solo quedan Inicio y Proyectos: lo demás es de todo el equipo.
        $restricted = EnvironmentAccess::currentUserIsRestricted();

        return collect([
            ['key' => 'home', 'label' => __('Home'), 'icon' => 'dashboard', 'href' => url('/')],
            ['key' => 'projects', 'label' => __('Projects'), 'icon' => 'projects', 'href' => route('project.index')],
            $restricted ? null : ['key' => 'servers', 'label' => __('Servers'), 'icon' => 'servers', 'href' => route('server.index')],
            $billing && ! $restricted ? ['key' => 'billing', 'label' => $billing['label'], 'icon' => $billing['icon'], 'href' => $billing['href']] : null,
            $hasPlatform && ! $restricted
                ? ['key' => 'platform', 'label' => __('Platform'), 'icon' => 'admin', 'href' => route('platform.index'), 'pushed' => true]
                : null,
            $restricted ? null : ['key' => 'settings', 'label' => __('Settings'), 'icon' => 'settings', 'href' => route('workspace.settings'), 'pushed' => ! $hasPlatform],
        ])->filter()->map(fn (array $entry): array => [
            'pushed' => false,
            ...$entry,
            'active' => $entry['key'] === $area,
        ])->values();
    }

    /**
     * Sidebar entry the current page belongs to.
     */
    public static function area(): ?string
    {
        return match (true) {
            request()->routeIs('dashboard') => 'home',
            request()->routeIs(...self::BILLING_ROUTES) => 'billing',
            request()->routeIs('project.*') => 'projects',
            request()->routeIs('server.*') => 'servers',
            request()->routeIs('workspace.settings') => 'settings',
            request()->routeIs('platform.index') => 'platform',
            self::currentIn(self::platformItems()) !== null => 'platform',
            self::currentIn(self::settingsGroups()->flatten(1)) !== null => 'settings',
            default => null,
        };
    }

    /**
     * Where a page listed in Settings or Platform hangs from.
     *
     * @return array{label: string, href: string, item: NavigationItem}|null
     */
    public static function trail(): ?array
    {
        $area = self::area();
        $item = match ($area) {
            'platform' => self::currentIn(self::platformItems()),
            'settings' => self::currentIn(self::settingsGroups()->flatten(1)),
            default => null,
        };

        if ($item === null) {
            return null;
        }

        return [
            'label' => $area === 'platform' ? __('Platform') : __('Settings'),
            'href' => $area === 'platform' ? route('platform.index') : route('workspace.settings'),
            'item' => $item,
        ];
    }

    /**
     * @return NavigationItem
     */
    private static function terminal(): array
    {
        return [
            'label' => __('Terminal'),
            'description' => __('Server console'),
            'icon' => 'browser-terminal',
            'href' => route('terminal'),
            'routes' => ['terminal'],
            // The terminal boots its own socket and scripts, so it needs a full page load.
            'fullLoad' => true,
        ];
    }

    /**
     * @param  Collection<int, NavigationItem>  $items
     * @return NavigationItem|null
     */
    private static function currentIn(Collection $items): ?array
    {
        return $items->first(fn (array $item): bool => $item['routes'] !== [] && request()->routeIs(...$item['routes']));
    }
}
