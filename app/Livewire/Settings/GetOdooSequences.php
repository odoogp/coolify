<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooDocumentType;
use App\Models\GetOdooJournal;
use App\Models\GetOdooSequence;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Owner-only numbering: the sequences, and which one each kind of invoice and each journal uses.
 */
class GetOdooSequences extends Component
{
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $prefix = '';

    public string $padding = '5';

    public string $nextNumber = '1';

    public bool $resetsYearly = false;

    /** @var array<int|string, string> */
    public array $documentSequences = [];

    /** @var array<int|string, string> */
    public array $journalSequences = [];

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function mount(): void
    {
        $this->loadAssignments();
    }

    public function create(): void
    {
        $this->closeForm();
        $this->showForm = true;
    }

    public function edit(int $sequenceId): void
    {
        $sequence = GetOdooSequence::query()->findOrFail($sequenceId);
        $this->closeForm();
        $this->editingId = $sequence->id;
        $this->name = $sequence->name;
        $this->prefix = $sequence->prefix;
        $this->padding = (string) $sequence->padding;
        $this->nextNumber = (string) $sequence->counter();
        $this->resetsYearly = $sequence->resets_yearly;
        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->reset('showForm', 'editingId', 'name', 'prefix', 'padding', 'nextNumber', 'resetsYearly');
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->name = trim($this->name);
        $this->prefix = trim($this->prefix);
        $this->validate([
            'name' => ['required', 'string', 'max:80'],
            'prefix' => ['required', 'string', 'max:30', 'regex:/\A(?:[A-Za-z0-9\/_.-]|\{year\}|\{month\})+\z/', Rule::unique('get_odoo_sequences', 'prefix')->ignore($this->editingId)],
            'padding' => ['required', 'integer', 'between:1,10'],
            'nextNumber' => ['required', 'integer', 'between:1,9999999999'],
        ], [
            'prefix.regex' => __('Use letters, numbers, - / _ . and {year} or {month}.'),
            'prefix.unique' => __('Another sequence already uses this prefix.'),
        ], [
            'name' => __('Name'),
            'prefix' => __('Prefix'),
            'padding' => __('Digits'),
            'nextNumber' => __('Next number'),
        ]);

        if ($this->resetsYearly && ! str_contains($this->prefix, '{year}')) {
            $this->addError('prefix', __('To start again every year, the prefix needs {year}. Otherwise the numbers would repeat.'));

            return;
        }

        GetOdooSequence::query()->updateOrCreate(['id' => $this->editingId], [
            'name' => $this->name,
            'prefix' => $this->prefix,
            'padding' => (int) $this->padding,
            'next_number' => (int) $this->nextNumber,
            'resets_yearly' => $this->resetsYearly,
            'last_year' => now(config('app.timezone'))->year,
        ]);

        $this->closeForm();
        $this->dispatch('success', __('Sequence saved. Documents already issued keep their number.'));
    }

    public function updatedDocumentSequences(string $value, string $id): void
    {
        $this->assign(GetOdooDocumentType::query()->findOrFail((int) $id), $value);
    }

    public function updatedJournalSequences(string $value, string $id): void
    {
        $this->assign(GetOdooJournal::query()->findOrFail((int) $id), $value);
    }

    public function render(): View
    {
        return view('livewire.settings.getodoo-sequences', [
            'sequences' => GetOdooSequence::query()->orderBy('id')->get(),
            'documentTypes' => GetOdooDocumentType::query()->orderBy('id')->get(),
            'journals' => GetOdooJournal::query()->orderBy('id')->get(),
        ]);
    }

    private function assign(GetOdooDocumentType|GetOdooJournal $document, string $sequenceId): void
    {
        $sequence = GetOdooSequence::query()->find((int) $sequenceId);

        if ($sequence instanceof GetOdooSequence) {
            $document->update(['sequence_id' => $sequence->id]);
            $this->dispatch('success', __('Saved. The next number is :number.', ['number' => $sequence->preview()]));
        }

        $this->loadAssignments();
    }

    private function loadAssignments(): void
    {
        $asText = fn (?int $id): string => (string) $id;
        $this->documentSequences = GetOdooDocumentType::query()->pluck('sequence_id', 'id')->map($asText)->all();
        $this->journalSequences = GetOdooJournal::query()->pluck('sequence_id', 'id')->map($asText)->all();
    }
}
