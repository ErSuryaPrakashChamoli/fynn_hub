<?php

namespace App\Http\Controllers\Finance;

use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Services\Clients\ProposalDocument;
use App\Services\Clients\ProposalManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The private page a client reads a proposal on and answers it from. The
 * link is signed, so it names one proposal and cannot be guessed; it
 * works without an account. Only a sent, unexpired proposal takes an
 * answer, and only once.
 */
class ProposalResponseController extends Controller
{
    public function show(int $proposal, ProposalDocument $documents): View
    {
        $record = $this->proposal($proposal);

        return TenantContext::run($record->organization_id, fn (): View => view('finance.proposal', [
            'proposal' => $record,
            'document' => $documents->data($record),
            'open' => $record->status === ProposalStatus::Sent && ! $record->isExpired(),
        ]));
    }

    public function answer(Request $request, int $proposal, ProposalManager $proposals): RedirectResponse
    {
        $record = $this->proposal($proposal);
        $data = $request->validate([
            'answer' => ['required', 'in:accept,decline'],
            'name' => ['exclude_unless:answer,accept', 'required', 'string', 'max:200'],
            'confirm' => ['exclude_unless:answer,accept', 'accepted'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Enter your name to accept.',
            'confirm.accepted' => 'Confirm that you accept the proposal.',
        ]);

        try {
            TenantContext::run($record->organization_id, fn (): Proposal => $data['answer'] === 'accept'
                ? $proposals->accept($record, $data['name'], ip: $request->ip())
                : $proposals->decline($record, $data['reason'] ?? null, ip: $request->ip()));
        } catch (ValidationException $exception) {
            return redirect()->to($request->fullUrl())->withErrors($exception->errors());
        }

        return redirect()->to($request->fullUrl());
    }

    private function proposal(int $id): Proposal
    {
        $proposal = Proposal::query()->withoutGlobalScopes()->with('organization')->findOrFail($id);

        abort_if($proposal->status === ProposalStatus::Draft, 404);

        return $proposal;
    }
}
