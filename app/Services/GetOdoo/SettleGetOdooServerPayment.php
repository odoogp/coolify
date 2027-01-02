<?php

namespace App\Services\GetOdoo;

use App\Models\GetOdooServerOrder;
use App\Models\Server;
use App\Support\GetOdooServerBilling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SettleGetOdooServerPayment
{
    public function __construct(private ProvisionGetOdooServer $provisioner, private GetOdooPaymentRecorder $payments) {}

    public function settle(GetOdooServerOrder $order, string $transactionId): ?Server
    {
        $alreadyPaid = in_array(GetOdooServerOrder::query()->whereKey($order->id)->value('status'), ['provisioned', 'paid'], true);
        $server = $this->apply($order, $transactionId, ['awaiting_payment', 'failed']);

        if ($server instanceof Server) {
            $alreadyPaid
                ? $this->payments->recordLate($order->refresh(), $transactionId)
                : $this->payments->recordOnline($order->refresh(), $transactionId);
        }

        return $server;
    }

    /**
     * The owner received the money another way. A new purchase creates its server, like an online payment;
     * a renewal can also be marked as paid without moving the date.
     */
    public function settleByHand(GetOdooServerOrder $order, bool $renew): bool
    {
        $payable = ['awaiting_payment', 'awaiting_transfer', 'failed'];

        if ($order->purpose === 'renewal' && ! $renew) {
            return GetOdooServerOrder::query()
                ->whereKey($order->id)
                ->whereIn('status', $payable)
                ->update(['status' => 'paid', 'wompi_link_url' => null]) === 1;
        }

        return $this->apply($order, null, $payable) instanceof Server
            && $order->update(['wompi_link_url' => null]);
    }

    /**
     * @param  list<string>  $payable
     */
    private function apply(GetOdooServerOrder $order, ?string $transactionId, array $payable): ?Server
    {
        $claim = DB::transaction(function () use ($order, $transactionId, $payable) {
            $fresh = GetOdooServerOrder::query()->whereKey($order->id)->lockForUpdate()->first();

            if (! $fresh instanceof GetOdooServerOrder) {
                return ['state' => 'missing'];
            }

            if (in_array($fresh->status, ['provisioned', 'paid'], true) && $fresh->server_id) {
                return ['state' => 'done', 'server_id' => $fresh->server_id];
            }

            if ($fresh->status === 'provisioning') {
                return ['state' => 'busy'];
            }

            if (! in_array($fresh->status, $payable, true)) {
                return ['state' => 'busy'];
            }

            $fresh->update([
                'status' => 'provisioning',
                'wompi_transaction_id' => $transactionId,
            ]);

            return ['state' => 'claimed'];
        });

        if ($claim['state'] === 'done') {
            return Server::query()->find($claim['server_id']);
        }

        if ($claim['state'] !== 'claimed') {
            return null;
        }

        $order->refresh();

        try {
            if ($order->purpose === 'renewal') {
                $server = $this->renew($order);
                $order->update(['status' => 'paid']);
                GetOdooServerBilling::syncSubscriptionFromOrder($server, $order->fresh());

                return $server;
            }

            $order->load('offer');
            $offer = $order->offer;

            if ($offer === null) {
                throw new RuntimeException('The GetOdoo server offer is gone.');
            }

            $server = $this->provisioner->launch(
                $offer,
                $order->server_name,
                $order->location,
                (int) $order->private_key_id,
                (int) $order->team_id,
                (float) $order->amount,
            );
            $this->extendPaidUntil($server);
            GetOdooServerBilling::stampPreference($server, forceInitial: true);
            $order->update([
                'server_id' => $server->id,
                'status' => 'provisioned',
            ]);
            GetOdooServerBilling::syncSubscriptionFromOrder($server, $order->fresh());

            return $server;
        } catch (Throwable $exception) {
            $order->update([
                'status' => 'failed',
                'wompi_transaction_id' => null,
            ]);

            throw $exception;
        }
    }

    public function recordRenewal(GetOdooServerOrder $order, ?string $reference = null): void
    {
        $order->refresh();
        $server = $order->server;

        if ($server instanceof Server) {
            $this->extendPaidUntil($server);
            GetOdooServerBilling::stampPreference($server);
            GetOdooServerBilling::syncSubscriptionFromOrder($server, $order);
            $this->payments->recordSubscriptionCharge($order, $reference);
        }
    }

    private function renew(GetOdooServerOrder $order): Server
    {
        $server = Server::query()->find($order->server_id);

        if (! $server instanceof Server || (int) $server->team_id !== (int) $order->team_id || $server->getodoo_offer_id === null) {
            throw new RuntimeException('The GetOdoo subscription is gone.');
        }

        $this->extendPaidUntil($server);
        // Never reset a client recurring choice on renewal.
        GetOdooServerBilling::stampPreference($server);
        GetOdooServerBilling::syncSubscriptionFromOrder($server, $order);

        return $server;
    }

    private function extendPaidUntil(Server $server): void
    {
        $processedAt = now()->startOfDay();
        $anchor = $server->getodoo_billing_anchor?->copy()->startOfDay();

        if (! $anchor instanceof Carbon) {
            $anchor = $server->getodoo_paid_until instanceof Carbon
                ? $server->getodoo_paid_until->copy()->startOfDay()->subMonth()
                : $processedAt;
        }

        $from = $server->getodoo_paid_until instanceof Carbon
            ? $server->getodoo_paid_until->copy()->startOfDay()
            : $anchor->copy();

        $next = $from->startOfMonth()->addMonthsNoOverflow(1);
        $next = $next->day(min($anchor->day, $next->daysInMonth))->startOfDay();

        $server->update([
            'getodoo_billing_anchor' => $anchor->toDateString(),
            'getodoo_paid_until' => $next->toDateString(),
        ]);
    }
}
