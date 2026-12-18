<?php

namespace App\Domains\Receivables\Http\Controllers\Company;

use App\Domains\Accounts\Models\CompanyBankAccount;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Money\Models\Currency;
use App\Domains\Receivables\Application\BankStatementParser;
use App\Domains\Receivables\Application\BankTransactionMatcher;
use App\Domains\Receivables\Application\FioBankSyncService;
use App\Domains\Receivables\Http\Requests\ImportBankStatementRequest;
use App\Domains\Receivables\Http\Requests\MatchBankTransactionRequest;
use App\Domains\Receivables\Http\Requests\SyncFioBankRequest;
use App\Domains\Receivables\Http\Resources\BankTransactionResource;
use App\Domains\Receivables\Http\Resources\PaymentResource;
use App\Domains\Receivables\Models\BankTransaction;
use App\Domains\Receivables\Models\Payment;
use App\Platform\Http\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankTransactionsController extends Controller
{
    public function __construct(
        private readonly BankStatementParser $parser,
        private readonly BankTransactionMatcher $matcher,
        private readonly FioBankSyncService $fioSync,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Payment::class);

        $companyId = (int) $request->header('company');
        $status = $request->input('match_status');
        $accountId = $request->input('company_bank_account_id');
        $search = trim((string) $request->input('search', ''));
        $direction = $request->input('direction', BankTransaction::DIRECTION_CREDIT);

        $query = BankTransaction::query()
            ->with(['currency', 'bankAccount.currency', 'payment.allocations.invoice'])
            ->where('company_id', $companyId)
            ->when($direction && $direction !== 'all', fn ($q) => $q->where('direction', $direction))
            ->when($status && $status !== 'all', fn ($q) => $q->where('match_status', $status))
            ->when($accountId, fn ($q) => $q->where('company_bank_account_id', (int) $accountId))
            ->when($search !== '', function ($q) use ($search): void {
                $needle = '%'.$search.'%';
                $q->where(function ($sub) use ($needle): void {
                    $sub->where('variable_symbol', 'LIKE', $needle)
                        ->orWhere('counter_name', 'LIKE', $needle)
                        ->orWhere('counter_account', 'LIKE', $needle)
                        ->orWhere('message', 'LIKE', $needle);
                });
            })
            ->orderByDesc('booking_date')
            ->orderByDesc('id');

        $paginator = $query->paginate((int) $request->input('limit', 20));

        $openInvoices = $this->matcher->openPayableInvoices($companyId);
        foreach ($paginator->getCollection() as $tx) {
            if ($tx->match_status === BankTransaction::STATUS_PENDING) {
                $tx->setAttribute('suggested_invoices', $this->matcher->suggestedInvoices($tx, $openInvoices));
            } else {
                $tx->setAttribute('suggested_invoices', []);
            }
        }

        $counts = BankTransaction::query()
            ->where('company_id', $companyId)
            ->where('direction', BankTransaction::DIRECTION_CREDIT)
            ->selectRaw('match_status, COUNT(*) as aggregate')
            ->groupBy('match_status')
            ->pluck('aggregate', 'match_status');

        return BankTransactionResource::collection($paginator)->additional([
            'meta' => [
                'counts' => [
                    'pending' => (int) ($counts[BankTransaction::STATUS_PENDING] ?? 0),
                    'matched' => (int) ($counts[BankTransaction::STATUS_MATCHED] ?? 0),
                    'ignored' => (int) ($counts[BankTransaction::STATUS_IGNORED] ?? 0),
                ],
            ],
        ]);
    }

    public function import(ImportBankStatementRequest $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $companyId = (int) $request->header('company');
        $bankAccountId = $request->filled('company_bank_account_id')
            ? (int) $request->input('company_bank_account_id')
            : null;

        $account = $bankAccountId
            ? CompanyBankAccount::query()->with('currency')->where('company_id', $companyId)->find($bankAccountId)
            : null;

        $defaultCurrencyCode = $account?->currency?->code;
        if (! $defaultCurrencyCode) {
            $homeCurrencyId = CompanySetting::getSetting('currency', $companyId);
            $defaultCurrencyCode = $homeCurrencyId ? Currency::find($homeCurrencyId)?->code : 'CZK';
        }

        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $rawContent = (string) file_get_contents($uploaded->getRealPath());
            $filename = $uploaded->getClientOriginalName();
        } else {
            $rawContent = (string) $request->input('content', '');
            $filename = $request->input('filename');
        }

        $parsed = $this->parser->parse($rawContent, $filename, $defaultCurrencyCode);
        $autoMatch = $request->boolean('auto_match', true);

        $summary = $this->matcher->ingest(
            companyId: $companyId,
            bankAccountId: $account?->id,
            parsedRows: $parsed,
            userId: (int) $request->user()->id,
            autoMatch: $autoMatch,
        );

        return response()->json([
            'success' => true,
            'parsed' => count($parsed),
            ...$summary,
        ]);
    }

    public function autoMatch(Request $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $companyId = (int) $request->header('company');
        $matched = $this->matcher->autoMatchPending($companyId, (int) $request->user()->id);

        return response()->json([
            'success' => true,
            'matched' => $matched,
        ]);
    }

    public function syncFio(SyncFioBankRequest $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $companyId = (int) $request->header('company');
        $account = CompanyBankAccount::query()
            ->with('currency')
            ->where('company_id', $companyId)
            ->findOrFail((int) $request->validated('company_bank_account_id'));

        $summary = $this->fioSync->sync(
            account: $account,
            userId: (int) $request->user()->id,
            fromDate: $request->validated('from_date'),
            toDate: $request->validated('to_date'),
        );

        return response()->json([
            'success' => true,
            ...$summary,
        ]);
    }

    public function match(MatchBankTransactionRequest $request, BankTransaction $bankTransaction): PaymentResource
    {
        $this->authorize('create', Payment::class);

        abort_unless((int) $bankTransaction->company_id === (int) $request->header('company'), 404);

        $payment = $this->matcher->manualMatch(
            tx: $bankTransaction,
            requestedAllocations: $request->validated('allocations'),
            userId: (int) $request->user()->id,
            exchangeRate: $request->filled('exchange_rate') ? (float) $request->validated('exchange_rate') : null,
        );

        return new PaymentResource($payment);
    }

    public function ignore(Request $request, BankTransaction $bankTransaction): BankTransactionResource
    {
        $this->authorize('create', Payment::class);

        abort_unless((int) $bankTransaction->company_id === (int) $request->header('company'), 404);

        if ($bankTransaction->match_status !== BankTransaction::STATUS_MATCHED) {
            $nextStatus = $bankTransaction->match_status === BankTransaction::STATUS_IGNORED
                ? BankTransaction::STATUS_PENDING
                : BankTransaction::STATUS_IGNORED;

            $bankTransaction->update(['match_status' => $nextStatus]);
        }

        return new BankTransactionResource($bankTransaction->fresh(['currency', 'bankAccount.currency']));
    }
}
