<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Models\GetOdooSequence;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Owner-only list of journals: where the money comes in.
 */
class GetOdooJournals extends Component
{
    public string $journalName = '';

    public string $journalType = 'bank';

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function addJournal(): void
    {
        $this->journalName = trim($this->journalName);
        $this->validate([
            'journalName' => ['required', 'string', 'max:80', Rule::unique('get_odoo_journals', 'name')],
            'journalType' => ['required', Rule::in(array_diff(GetOdooJournal::TYPES, ['gateway']))],
        ], [], ['journalName' => __('Name'), 'journalType' => __('Type')]);

        DB::transaction(function (): void {
            $journal = GetOdooJournal::query()->create([
                'code' => Str::limit(Str::slug($this->journalName), 30, '').'-'.Str::lower(Str::random(5)),
                'name' => $this->journalName,
                'type' => $this->journalType,
            ]);

            // Its own numbering from the first payment; the owner can change it in Sequences.
            $prefix = Str::upper(Str::limit(Str::slug($this->journalName, ''), 4, '')) ?: 'D';
            $prefix .= GetOdooSequence::query()->where('prefix', $prefix.'-')->exists() ? $journal->id.'-' : '-';
            $journal->update(['sequence_id' => GetOdooSequence::query()->create(['name' => $journal->name, 'prefix' => $prefix])->id]);
        });

        $this->reset('journalName', 'journalType');
        $this->dispatch('success', __('Journal created.'));
    }

    public function toggleJournal(int $journalId): void
    {
        $journal = GetOdooJournal::query()->findOrFail($journalId);

        if (! $journal->isGateway()) {
            $journal->update(['is_active' => ! $journal->is_active]);
        }
    }

    public function render(): View
    {
        return view('livewire.settings.getodoo-journals', [
            'journals' => GetOdooJournal::query()->orderBy('id')->get(),
            'journalTotals' => GetOdooPayment::query()->posted()->selectRaw('journal_id, sum(amount) as total')->groupBy('journal_id')->pluck('total', 'journal_id'),
        ]);
    }
}
