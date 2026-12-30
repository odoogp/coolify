<?php

namespace App\Support;

use App\Models\GetOdooPlan;
use App\Models\GpshNotice;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TransactionalEmails\PlanRenewalReminder;
use App\Services\GetOdoo\GetOdooCheckout;

/**
 * Plans start with a one-time payment. This decides when to ask the client whether
 * GetCloud is useful, and when to remind them to renew or to make the plan monthly.
 */
class PlanRenewal
{
    /** Half a month in: is it useful? If so, make it monthly. */
    public const HALFWAY = 'halfway';

    /** The month is about to end and nothing will charge it. */
    public const DUE_SOON = 'due_soon';

    public const OVERDUE = 'overdue';

    /** Monthly was accepted, but n1co only takes the card on the day it charges. */
    public const NEEDS_CARD = 'needs_card';

    private const HALFWAY_DAYS_LEFT = 15;

    private const DUE_SOON_DAYS = 7;

    /** Nobody gets a reminder about something that expired long ago. */
    private const STOP_REMINDING_AFTER_DAYS = 7;

    public static function stage(?Team $team): ?string
    {
        if (! $team instanceof Team || (int) $team->id === 0 || ! $team->isGetOdooPlanTeam()) {
            return null;
        }

        $daysLeft = self::daysLeft($team);
        if ($daysLeft === null
            || $team->getodooPlanMonthlyAmount() <= 0
            || $team->getodooPlan?->charge_mode === GetOdooPlan::CHARGE_SUBSCRIPTION
            || $team->n1co_subscription_status === 'active') {
            return null;
        }

        if (self::canBeMonthly() && $team->prefersPlanRecurringBilling()) {
            return $daysLeft <= 0 ? self::NEEDS_CARD : null;
        }

        return match (true) {
            $daysLeft < 0 => self::OVERDUE,
            $daysLeft <= self::DUE_SOON_DAYS => self::DUE_SOON,
            $daysLeft <= self::HALFWAY_DAYS_LEFT && $team->plan_checkin_at === null && self::canBeMonthly() => self::HALFWAY,
            default => null,
        };
    }

    /**
     * What to ask on screen now, or null when it was already answered or closed.
     */
    public static function question(?Team $team): ?string
    {
        $stage = self::stage($team);

        return $stage !== null && $team->plan_prompt_closed !== self::key($team, $stage) ? $stage : null;
    }

    public static function close(Team $team, string $stage): void
    {
        $team->forceFill([
            'plan_prompt_closed' => self::key($team, $stage),
            'plan_checkin_at' => $stage === self::HALFWAY ? now() : $team->plan_checkin_at,
        ])->saveQuietly();
    }

    /** Only n1co can charge every month by itself. */
    public static function canBeMonthly(): bool
    {
        return app(GetOdooCheckout::class)->provider() === 'n1co';
    }

    /**
     * Bell notice and email, once per stage of each period.
     */
    public static function remind(Team $team): ?GpshNotice
    {
        $stage = self::stage($team);
        if ($stage === null
            || self::daysLeft($team) < -self::STOP_REMINDING_AFTER_DAYS
            || $team->plan_notice_sent === self::key($team, $stage)) {
            return null;
        }

        $text = self::text($team, $stage);
        $notice = GpshNotices::publish(
            null,
            'expiration',
            $text['title'],
            $text['body'],
            'clients',
            (int) $team->id,
            null,
            route('server.billing'),
            __('Open Billing'),
        );
        if (! $notice instanceof GpshNotice) {
            return null;
        }

        $team->forceFill(['plan_notice_sent' => self::key($team, $stage)])->saveQuietly();

        if ($stage !== self::HALFWAY) {
            $team->members()->wherePivotIn('role', ['owner', 'admin'])->get()
                ->each(fn (User $user) => $user->notify(new PlanRenewalReminder($text['title'], $text['body'])));
        }

        return $notice;
    }

    /**
     * @return array{title: string, body: string}
     */
    public static function text(Team $team, string $stage): array
    {
        $date = ['date' => $team->getodoo_plan_paid_until?->isoFormat('D MMM YYYY')];

        return match ($stage) {
            self::HALFWAY => [
                'title' => __('Is GetCloud being useful to you?'),
                'body' => __('You are halfway through your month. If it is helping you, make your plan monthly and keep your access, your administration and your data without interruptions.'),
            ],
            self::DUE_SOON => [
                'title' => __('Your plan ends on :date', $date),
                'body' => self::canBeMonthly()
                    ? __('Make it monthly and keep your access, your administration and your data without interruptions. You are not charged today.')
                    : __('Renew it and keep your access, your administration and your data without interruptions.'),
            ],
            self::OVERDUE => [
                'title' => __('Your plan ended on :date', $date),
                'body' => __('Renew it and keep your access, your administration and your data without interruptions.'),
            ],
            default => [
                'title' => __('Add your card to finish'),
                'body' => __('Your monthly payment starts now. Enter your card once at n1co and it is charged every month by itself.'),
            ],
        };
    }

    /**
     * The client said it is not helping: the owner should hear it while there is time.
     */
    public static function tellOwner(Team $team): void
    {
        GpshNotices::publish(
            null,
            'custom',
            __('A client is not getting value yet'),
            __(':team answered that GetCloud is not being useful yet. It is a good moment to write to them.', ['team' => $team->name]),
            'owner',
        );
    }

    private static function daysLeft(Team $team): ?int
    {
        $paidUntil = $team->getodoo_plan_paid_until;

        return $paidUntil === null ? null : (int) now()->startOfDay()->diffInDays($paidUntil->copy()->startOfDay(), false);
    }

    private static function key(Team $team, string $stage): string
    {
        return $team->getodoo_plan_paid_until?->toDateString().':'.$stage;
    }
}
