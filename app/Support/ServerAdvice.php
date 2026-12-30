<?php

namespace App\Support;

use App\Models\GetOdooServerOffer;
use App\Models\GpshNotice;
use App\Models\GpshNoticeSetting;
use App\Models\Team;

/**
 * Now and then, tells a client why buying a server here is the easy way. One short
 * tip at a time, only when there is something to sell and the plan has room for it.
 */
class ServerAdvice
{
    /** A new client looks around first. */
    public const FIRST_AFTER_DAYS = 2;

    public static function announce(Team $team): ?GpshNotice
    {
        $from = self::cheapestMonthly();
        if ($from === null || ! self::isDue($team)) {
            return null;
        }

        $tips = self::tips($team, $from);
        $tip = $tips[(int) $team->server_advice_count % count($tips)];

        $notice = GpshNotices::publish(
            null,
            'advice',
            $tip['title'],
            $tip['body'],
            'clients',
            (int) $team->id,
            null,
            route('server.create.type', ['type' => 'getodoo']),
            __('See servers'),
        );

        if ($notice instanceof GpshNotice) {
            $team->forceFill([
                'server_advice_at' => now(),
                'server_advice_count' => (int) $team->server_advice_count + 1,
            ])->saveQuietly();
        }

        return $notice;
    }

    public static function isDue(Team $team): bool
    {
        if ((int) $team->id === 0 || $team->getodoo_plan_id === null) {
            return false;
        }

        if ($team->created_at?->gt(now()->subDays(self::FIRST_AFTER_DAYS))) {
            return false;
        }

        $everyDays = max(1, (int) GpshNoticeSetting::current()->advice_every_days);
        if ($team->server_advice_at?->gt(now()->subDays($everyDays))) {
            return false;
        }

        // Nobody wants an offer while an invoice is overdue.
        if ($team->getodoo_plan_paid_until?->copy()->endOfDay()->isPast()) {
            return false;
        }

        return ! Team::serverLimitReached($team)
            && $team->servers->whereNotNull('getodoo_offer_id')->isEmpty();
    }

    private static function cheapestMonthly(): ?float
    {
        $prices = GetOdooServerOffer::query()->forAdmins()->get()
            ->map(fn (GetOdooServerOffer $offer): float => $offer->sellPrice($offer->location))
            ->filter(fn (float $price): bool => $price > 0);

        return $prices->isEmpty() ? null : (float) $prices->min();
    }

    /**
     * @return non-empty-list<array{title: string, body: string}>
     */
    private static function tips(Team $team, float $from): array
    {
        $price = ['price' => '$'.number_format($from, 2)];

        $tips = [
            [
                'title' => __('Your server, without the technical part'),
                'body' => __('Choose the size and we create it and connect it to your account. No commands and no ports to open. From :price a month.', $price),
            ],
            [
                'title' => __('Everything in the same place'),
                'body' => __('Buy your server here and its payment appears in Billing next to your plan, without another account at another provider. From :price a month.', $price),
            ],
        ];

        if ($team->servers->isNotEmpty()) {
            $tips[] = [
                'title' => __('Test without slowing down your business'),
                'body' => __('With another server, your tests do not use the power your customers need. Add it from here, from :price a month.', $price),
            ];
        }

        return $tips;
    }
}
