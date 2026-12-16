<?php

namespace App\Services;

use App\Contracts\Services\InstallmentServiceInterface;
use App\Helpers\InstallmentDateHelper;
use App\Helpers\LimitsHelper;
use App\Jobs\SendInstallmentRemindersJob;
use App\Models\Customer;
use App\Models\Installment;
use App\Models\InstallmentItem;
use App\Models\User;
use App\Services\CreditScore\CreditScoreRecalculationDispatcher;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class InstallmentService implements InstallmentServiceInterface
{
    /**
     * Get installments for a specific user with pagination and optional filters.
     */
    public function getInstallmentsForUser(User $user, array $filters = []): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);
        $search = trim((string) ($filters['search'] ?? ''));
        $status = isset($filters['status']) ? (string) $filters['status'] : null;
        $customerId = isset($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $filterUserId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;

        $relations = ['customer', 'items'];
        if ($user->canManageMerchantData()) {
            $relations[] = 'user';
        }

        $query = Installment::query()
            ->with($relations)
            ->forUser($user);

        if ($user->canManageMerchantData() && $filterUserId > 0) {
            $query->where('installments.user_id', $filterUserId);
        }

        if ($customerId > 0) {
            $query->where('installments.customer_id', $customerId);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search, $user) {
                if (ctype_digit($search)) {
                    $builder->where('installments.id', (int) $search);
                }

                $builder->orWhereHas('customer', function ($customerQuery) use ($search) {
                    $customerQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });

                $builder->orWhere('notes', 'like', "%{$search}%");
                $builder->orWhere('name', 'like', "%{$search}%");

                if ($user->canManageMerchantData()) {
                    $builder->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
                }
            });
        }

        if ($status && $status !== 'all') {
            if (in_array($status, ['active', 'completed', 'cancelled'], true)) {
                $query->where('installments.status', $status);
            } elseif ($status === 'overdue') {
                $today = now()->startOfDay()->toDateString();
                $query
                    ->where('installments.status', 'active')
                    ->whereHas('items', function ($itemQuery) use ($today) {
                        $itemQuery
                            ->where('status', 'pending')
                            ->where('due_date', '<', $today);
                    });
            }
        }

        return $query->latest('installments.id')->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Find an installment by ID.
     */
    public function findInstallmentById(int $id): ?Installment
    {
        return Installment::with(['customer', 'items'])->find($id);
    }

    /**
     * Delete an installment.
     */
    public function deleteInstallment(int $id, User $user): bool
    {
        $installment = Installment::findOrFail($id);
        $owner = $installment->user;
        $customerId = $installment->customer_id;

        $deleted = DB::transaction(function () use ($installment) {
            return $installment->delete();
        });

        if ($deleted && $owner && ! $owner->isOwner()) {
            LimitsHelper::decrementUsage($installment->user_id, 'installments');
        }

        if ($deleted) {
            app(CreditScoreRecalculationDispatcher::class)->dispatchForCustomerId($customerId);
        }

        return $deleted;
    }

    /**
     * Update an installment.
     */
    public function updateInstallment(int $id, array $data, User $user): Installment
    {
        $installment = Installment::findOrFail($id);

        if (array_key_exists('name', $data)) {
            $installment->name = ! empty(trim((string) $data['name']))
                ? trim((string) $data['name'])
                : null;
        }

        if (array_key_exists('invoice_price', $data)) {
            $installment->invoice_price = $data['invoice_price'] !== null
                ? round((float) $data['invoice_price'], 2)
                : null;
        }

        if (array_key_exists('down_payment', $data)) {
            $installment->down_payment = $data['down_payment'] !== null
                ? round((float) $data['down_payment'], 2)
                : null;
        }

        $installment->save();

        return $installment->refresh()->load(['customer', 'items']);
    }

    /**
     * Create a new installment.
     */
    public function createInstallment(array $data, User $user, bool $notify = true): Installment
    {
        if (! $user->isOwner() && ! LimitsHelper::canCreate($user->id, 'installments')) {
            abort(403, LimitsHelper::getLimitExceededMessage('installments'));
        }

        $installment = DB::transaction(function () use ($data) {
            $start = Carbon::parse($data['start_date'])->startOfDay();
            $months = (int) $data['months'];
            $total = round((float) $data['total_amount'], 2);
            $base = floor(($total / $months) * 100) / 100;
            $remainder = round($total - ($base * $months), 2);

            $customer = Customer::query()->findOrFail($data['customer_id']);
            $merchantId = (int) $customer->user_id;
            $merchant = User::query()->findOrFail($merchantId);

            if (! $merchant->isOwner() && ! LimitsHelper::canCreate($merchantId, 'installments')) {
                abort(403, LimitsHelper::getLimitExceededMessage('installments'));
            }

            $installment = Installment::create([
                'user_id' => $merchantId,
                'customer_id' => $customer->id,
                'name' => ! empty(trim((string) ($data['name'] ?? '')))
                    ? trim((string) $data['name'])
                    : null,
                'total_amount' => $total,
                'invoice_price' => isset($data['invoice_price']) ? round((float) $data['invoice_price'], 2) : null,
                'down_payment' => isset($data['down_payment']) ? round((float) $data['down_payment'], 2) : null,
                'products' => $data['products'] ?? [],
                'start_date' => $start->toDateString(),
                'months' => $months,
                'end_date' => $start->copy()->addMonths($months - 1)->toDateString(),
                'status' => 'active',
                'notes' => $data['notes'] ?? null,
            ]);

            for ($i = 0; $i < $months; $i++) {
                $due = $start->copy()->addMonths($i);
                $amount = $base + ($i === ($months - 1) ? $remainder : 0.0);

                InstallmentItem::create([
                    'installment_id' => $installment->id,
                    'due_date' => $due->toDateString(),
                    'amount' => $amount,
                    'status' => 'pending',
                ]);
            }

            $prepaidMonths = array_values(array_unique(array_map(
                'intval',
                $data['prepaid_months'] ?? []
            )));
            if ($prepaidMonths !== []) {
                $items = $installment->items()
                    ->orderBy('due_date')
                    ->orderBy('id')
                    ->get()
                    ->values();

                foreach ($prepaidMonths as $monthNumber) {
                    $item = $items[$monthNumber - 1] ?? null;
                    if (! $item || $item->status === 'paid') {
                        continue;
                    }

                    $item->markPaid(
                        (float) $item->amount,
                        sprintf('PREPAY-%d-%d', $installment->id, $monthNumber),
                        'سداد عند إنشاء القسط'
                    );
                }

                if ($installment->items()->where('status', '!=', 'paid')->count() === 0) {
                    $installment->update(['status' => 'completed']);
                }
            }

            if (! $merchant->isOwner()) {
                LimitsHelper::incrementUsage($merchantId, 'installments');
            }

            return $installment->refresh()->load(['customer', 'items']);
        });

        // Bulk imports create many installments at once; a per-installment
        // notification/email storm would spam the merchant and their customers,
        // so the caller can opt out and send a single summary instead.
        if (! $notify) {
            app(CreditScoreRecalculationDispatcher::class)->dispatchForCustomerId($installment->customer_id);

            return $installment;
        }

        // Side effects AFTER commit — must never fail the create API response
        try {
            app(NotificationService::class)->notifyInstallmentCreated($user, $installment);
        } catch (\Throwable $e) {
            \Log::warning('Installment created but in-app notification failed', [
                'installment_id' => $installment->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Email is optional (MAIL_NOTIFICATIONS_ENABLED); skipped when disabled
        try {
            app(\App\Services\EmailNotificationService::class)
                ->sendInstallmentCreatedNotification($installment, $user);
        } catch (\Throwable $e) {
            \Log::warning('Installment created but email failed', [
                'installment_id' => $installment->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Invite customer to install the app when they have email but no portal account.
        try {
            app(\App\Services\EmailNotificationService::class)
                ->sendClientAppInviteIfNeeded($installment, $user);
        } catch (\Throwable $e) {
            \Log::warning('Installment created but client app invite failed', [
                'installment_id' => $installment->id,
                'error' => $e->getMessage(),
            ]);
        }

        app(CreditScoreRecalculationDispatcher::class)->dispatchForCustomerId($installment->customer_id);

        return $installment;
    }

    /**
     * Mark an installment item as paid.
     */
    public function markItemPaid(InstallmentItem $item, array $data, User $user): InstallmentItem
    {
        $paidAmount = round((float) $data['paid_amount'], 2);

        $item = DB::transaction(function () use ($item, $data, $paidAmount) {
            // Re-read under a row lock so two concurrent "mark paid" requests
            // cannot both pass the already-paid guard below.
            $locked = InstallmentItem::whereKey($item->getKey())->lockForUpdate()->firstOrFail();

            return app(InstallmentPaymentApplier::class)->apply(
                $locked,
                $paidAmount,
                $this->resolvePaymentReference($locked, $data['reference'] ?? null),
                isset($data['note']) ? trim((string) $data['note']) : null,
                filter_var($data['carry_remainder'] ?? false, FILTER_VALIDATE_BOOLEAN)
            );
        });

        // Side effects run only once the payment is durably committed, so a
        // rolled-back transaction can never leave a notification or email behind.
        try {
            app(\App\Services\NotificationService::class)
                ->notifyPaymentReceived($user, $item, $paidAmount);
        } catch (\Throwable $e) {
            \Log::warning('Payment saved but in-app notification failed', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(\App\Services\EmailNotificationService::class)
                ->sendPaymentReceivedConfirmation($item, $paidAmount, $user);
        } catch (\Throwable $e) {
            \Log::warning('Payment saved but email failed', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
            ]);
        }

        app(CreditScoreRecalculationDispatcher::class)->dispatchForInstallmentItem($item);

        return $item;
    }

    public function adjustPayment(InstallmentItem $item, array $data, User $user): InstallmentItem
    {
        $newPaidAmount = round((float) $data['new_paid_amount'], 2);

        $item = DB::transaction(function () use ($item, $data, $newPaidAmount) {
            $locked = InstallmentItem::whereKey($item->getKey())->lockForUpdate()->firstOrFail();

            return app(InstallmentPaymentApplier::class)->adjust(
                $locked,
                $newPaidAmount,
                isset($data['note']) ? trim((string) $data['note']) : null
            );
        });

        app(CreditScoreRecalculationDispatcher::class)->dispatchForInstallmentItem($item);

        return $item;
    }

    /**
     * Payment references are minted server-side so they can be relied on as an
     * identifier; the clients previously generated `PAY-<timestamp>` locally.
     */
    private function resolvePaymentReference(InstallmentItem $item, ?string $provided): string
    {
        $provided = is_string($provided) ? trim($provided) : '';

        if ($provided !== '') {
            return $provided;
        }

        return sprintf('PAY-%d-%s', $item->getKey(), now()->format('YmdHis'));
    }

    /**
     * Get dashboard analytics for a user.
     */
    public function getDashboardAnalytics(User $user, ?int $year = null, ?int $month = null): array
    {
        // With a year (and optional month) the figures cover items due in that
        // period, and money collected during it.
        $period = null;
        if ($year !== null) {
            $start = now()->setDate($year, $month ?? 1, 1)->startOfDay();
            $period = [$start, ($month !== null ? $start->copy()->endOfMonth() : $start->copy()->endOfYear())];
        }
        $dueInPeriod = fn ($query) => $period
            ? $query->whereDate('installment_items.due_date', '>=', $period[0]->toDateString())
                ->whereDate('installment_items.due_date', '<=', $period[1]->toDateString())
            : $query;

        $baseQuery = Installment::query()->forUser($user);
        $userInstallmentIds = Installment::query()->forUser($user)->select('installments.id');
        $paidAmountSql = 'COALESCE(installment_items.paid_amount, installment_items.amount, 0)';
        $now = now()->startOfDay();
        $soon = now()->addDays(7)->endOfDay();
        $thisMonth = $now->copy()->startOfMonth();
        $lastMonth = $now->copy()->subMonth()->startOfMonth();

        // Basic counts and amounts
        $dueSoon = $baseQuery->clone()
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->whereNull('installment_items.paid_at')
            ->where('installment_items.status', '!=', 'paid')
            ->where('installments.status', 'active')
            ->whereBetween('installment_items.due_date', [$now, $soon])
            ->tap($dueInPeriod)
            ->count('installment_items.id');

        $overdue = $baseQuery->clone()
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->whereNull('installment_items.paid_at')
            ->where('installment_items.status', '!=', 'paid')
            ->where('installments.status', 'active')
            ->where('installment_items.due_date', '<', $now)
            ->tap($dueInPeriod)
            ->count('installment_items.id');

        $outstanding = $baseQuery->clone()
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->whereNull('installment_items.paid_at')
            ->where('installments.status', 'active')
            ->tap($dueInPeriod)
            ->sum('installment_items.amount');

        $thisMonthStart = $thisMonth->copy()->startOfDay();
        $thisMonthEnd = $thisMonth->copy()->endOfMonth()->endOfDay();

        $collectedThisMonth = (float) InstallmentItem::query()
            ->whereIn('installment_id', $userInstallmentIds)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$thisMonthStart, $thisMonthEnd])
            ->sum(DB::raw($paidAmountSql));

        $totalCollected = (float) InstallmentItem::query()
            ->whereIn('installment_id', $userInstallmentIds)
            ->where('status', 'paid')
            ->sum(DB::raw($paidAmountSql));

        // Additional analytics
        $withItemsDue = fn () => $baseQuery->clone()
            ->when($period, fn ($query) => $query->whereHas('items', $dueInPeriod));

        $totalInstallments = $withItemsDue()->count();
        $activeInstallments = $baseQuery->clone()
            ->where('installments.status', 'active')
            ->when($period, fn ($query) => $query->whereHas('items', fn ($items) => $dueInPeriod($items->whereNull('paid_at'))))
            ->count();
        $completedInstallments = $withItemsDue()->where('installments.status', 'completed')->count();
        $uncompletedInstallments = $activeInstallments;

        $totalCustomers = $user->customers()->count();
        $activeCustomers = $user->customers()
            ->whereHas('installments', function ($query) {
                $query->where('installments.status', 'active');
            })->count();

        // Monthly collection comparison
        $lastMonthStart = $lastMonth->copy()->startOfDay();
        $lastMonthEnd = $lastMonth->copy()->endOfMonth()->endOfDay();

        $collectedLastMonth = (float) InstallmentItem::query()
            ->whereIn('installment_id', $userInstallmentIds)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$lastMonthStart, $lastMonthEnd])
            ->sum(DB::raw($paidAmountSql));

        $collectionGrowth = $lastMonth->isSameMonth($now) ? 0 : ($collectedLastMonth > 0 ? (($collectedThisMonth - $collectedLastMonth) / $collectedLastMonth) * 100 : 0);

        // Detailed upcoming payments table — show next-7-days first, fall back to nearest
        $upcomingBaseBuilder = fn () => $baseQuery->clone()
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->join('customers', 'customers.id', '=', 'installments.customer_id')
            ->whereNull('installment_items.paid_at')
            ->where('installment_items.status', '!=', 'paid')
            ->where('installments.status', 'active')
            ->where('installment_items.due_date', '>=', $now)
            ->tap($dueInPeriod)
            ->orderBy('installment_items.due_date')
            ->select(
                'installments.id as installment_id',
                'installments.total_amount',
                'installments.months',
                'installments.status',
                'installments.created_at',
                'installment_items.id as item_id',
                'installment_items.due_date',
                'installment_items.amount',
                'installment_items.status as item_status',
                'customers.name as customer_name',
                'customers.email as customer_email',
                'customers.phone as customer_phone'
            );

        $upcoming = $upcomingBaseBuilder()
            ->where('installment_items.due_date', '<=', $soon)
            ->limit(20)
            ->get();

        if ($upcoming->isEmpty()) {
            $upcoming = $upcomingBaseBuilder()->limit(10)->get();
        }

        $upcoming = $upcoming->map(function ($item) {
                return [
                    'item_id' => $item->item_id,
                    'installment_id' => $item->installment_id,
                    'customer_name' => $item->customer_name,
                    'customer_email' => $item->customer_email,
                    'customer_phone' => $item->customer_phone,
                    'total_amount' => $item->total_amount,
                    'months' => $item->months,
                    'due_date' => $item->due_date,
                    'amount' => $item->amount,
                    'status' => $item->status,
                    'item_status' => $item->item_status,
                    'created_at' => $item->created_at,
                    'days_until_due' => InstallmentDateHelper::daysUntilDue($item->due_date),
                ];
            });

        // Overdue payments table — one row per installment (merged like weekly digest)
        $overduePayments = $this->overduePaymentsForDashboard($user, $now, $dueInPeriod);

        // Recent payments table
        $recentPayments = $baseQuery->clone()
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->join('customers', 'customers.id', '=', 'installments.customer_id')
            ->where('installment_items.status', 'paid')
            ->orderBy('installment_items.paid_at', 'desc')
            ->select(
                'installments.id as installment_id',
                'installments.total_amount',
                'installment_items.id as item_id',
                'installment_items.due_date',
                'installment_items.amount',
                'installment_items.paid_amount',
                'installment_items.paid_at',
                'installment_items.reference',
                'customers.name as customer_name',
                'customers.email as customer_email'
            )
            ->limit(15)
            ->get()
            ->map(function ($item) {
                return [
                    'item_id' => $item->item_id,
                    'installment_id' => $item->installment_id,
                    'customer_name' => $item->customer_name,
                    'customer_email' => $item->customer_email,
                    'due_date' => $item->due_date,
                    'amount' => $item->amount,
                    'paid_amount' => $item->paid_amount,
                    'paid_at' => $item->paid_at,
                    'reference' => $item->reference,
                    'days_since_paid' => InstallmentDateHelper::daysSince($item->paid_at),
                ];
            });

        // Top customers by outstanding amount
        $topCustomers = $user->customers()
            ->withCount(['installments' => function ($query) {
                $query->where('installments.status', 'active');
            }])
            ->withSum(['installments as total_outstanding' => function ($query) {
                $query->where('installments.status', 'active')
                    ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
                    ->whereNull('installment_items.paid_at')
                    ->where('installment_items.status', '!=', 'paid');
            }], 'installment_items.amount')
            ->orderBy('total_outstanding', 'desc')
            ->limit(10)
            ->get()
            ->filter(fn ($customer) => $customer->total_outstanding > 0)
            ->values()
            ->map(function ($customer) {
                return [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'active_installments' => $customer->installments_count,
                    'total_outstanding' => $customer->total_outstanding ?? 0,
                ];
            });

        // Monthly collection trend (last 6 months, oldest → newest; last entry = current month)
        $monthlyTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = $now->copy()->startOfMonth()->subMonths($i);
            $monthStart = $month->copy()->startOfDay();
            $monthEnd = $month->copy()->endOfMonth()->endOfDay();

            $monthlyCollection = (float) InstallmentItem::query()
                ->whereIn('installment_id', $userInstallmentIds)
                ->whereNotNull('paid_at')
                ->whereBetween('paid_at', [$monthStart, $monthEnd])
                ->sum(DB::raw($paidAmountSql));

            $monthlyDue = (float) InstallmentItem::query()
                ->whereIn('installment_id', $userInstallmentIds)
                ->whereBetween('due_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->sum('amount');

            $isCurrentMonth = $month->isSameMonth($now);

            if ($isCurrentMonth) {
                $monthlyCollection = $collectedThisMonth;
            }

            $monthlyTrend[] = [
                'month' => $month->format('M Y'),
                'amount' => $monthlyCollection,
                'collected' => $monthlyCollection,
                'due' => $monthlyDue,
                'year' => $month->year,
                'month_number' => $month->month,
                'is_current' => $isCurrentMonth,
            ];
        }

        $periodCollected = $period
            ? (float) InstallmentItem::query()
                ->whereIn('installment_id', $userInstallmentIds)
                ->whereBetween('paid_at', $period)
                ->sum(DB::raw($paidAmountSql))
            : null;

        return [
            'period' => $period ? ['year' => $year, 'month' => $month] : null,

            // Summary stats
            'dueSoon' => $dueSoon,
            'overdue' => $overdue,
            'partial' => $this->partialItemsQuery($user)->tap($dueInPeriod)->count(),
            'outstanding' => $outstanding,
            'collectedThisMonth' => $periodCollected ?? $collectedThisMonth,
            'totalCollected' => $periodCollected ?? $totalCollected,
            'totalInstallments' => $totalInstallments,
            'activeInstallments' => $activeInstallments,
            'completedInstallments' => $completedInstallments,
            'uncompletedInstallments' => $uncompletedInstallments,
            'totalCustomers' => $totalCustomers,
            'activeCustomers' => $activeCustomers,
            'collectedLastMonth' => $collectedLastMonth,
            'collectionGrowth' => round($collectionGrowth, 2),

            // Detailed tables
            'upcoming' => $upcoming,
            'overduePayments' => $overduePayments,
            'recentPayments' => $recentPayments,
            'topCustomers' => $topCustomers,
            'monthlyTrend' => $monthlyTrend,
        ];
    }

    /**
     * One dashboard row per installment that has overdue items.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function overduePaymentsForDashboard(User $user, ?\DateTimeInterface $now = null, ?\Closure $scope = null)
    {
        $now = $now ? \Illuminate\Support\Carbon::parse($now)->startOfDay() : now()->startOfDay();

        return Installment::query()->forUser($user)
            ->join('installment_items', 'installment_items.installment_id', '=', 'installments.id')
            ->join('customers', 'customers.id', '=', 'installments.customer_id')
            ->whereNull('installment_items.paid_at')
            ->where('installment_items.status', '!=', 'paid')
            ->where('installments.status', 'active')
            ->where('installment_items.due_date', '<', $now)
            ->when($scope, fn ($query) => $query->tap($scope))
            ->orderBy('installment_items.due_date')
            ->select(
                'installments.id as installment_id',
                'installments.total_amount',
                'installments.months',
                'installments.status',
                'installments.created_at',
                'installment_items.id as item_id',
                'installment_items.due_date',
                'installment_items.amount',
                'installment_items.status as item_status',
                'customers.name as customer_name',
                'customers.email as customer_email',
                'customers.phone as customer_phone'
            )
            ->limit(500)
            ->get()
            ->groupBy('installment_id')
            ->map(function ($items) {
                $oldest = $items->sortBy('due_date')->first();
                $count = $items->count();

                return [
                    'item_id' => $oldest->item_id,
                    'item_ids' => $items->pluck('item_id')->values()->all(),
                    'installment_id' => $oldest->installment_id,
                    'customer_name' => $oldest->customer_name,
                    'customer_email' => $oldest->customer_email,
                    'customer_phone' => $oldest->customer_phone,
                    'total_amount' => $oldest->total_amount,
                    'months' => $oldest->months,
                    'due_date' => $oldest->due_date,
                    'amount' => round((float) $items->sum('amount'), 2),
                    'status' => $oldest->status,
                    'item_status' => $count > 1 ? 'overdue' : $oldest->item_status,
                    'created_at' => $oldest->created_at,
                    'days_overdue' => InstallmentDateHelper::daysOverdue($oldest->due_date),
                    'count' => $count,
                    'merged' => $count > 1,
                ];
            })
            ->sortByDesc('days_overdue')
            ->take(20)
            ->values();
    }

    /**
     * Get installment statistics.
     */
    public function getInstallmentStats(int $installmentId, User $user): array
    {
        $installment = $this->findInstallmentById($installmentId);

        if (! $installment) {
            return [];
        }

        // Load items with payment data
        $items = $installment->items()->get();

        $totalItems = $items->count();
        $paidItems = $items->where('status', 'paid')->count();
        $pendingItems = $items->where('status', '!=', 'paid')->count();

        $totalAmount = $installment->total_amount;
        $paidAmount = $items->sum(fn ($item) => (float) ($item->paid_amount ?? 0));
        $remainingAmount = $totalAmount - $paidAmount;
        $completionPercentage = $totalAmount > 0 ? ($paidAmount / $totalAmount) * 100 : 0;

        // Calculate payment progress
        $unpaid = $items->where('status', '!=', 'paid');
        $nextPayment = $unpaid->sortBy('due_date')->first();
        $lastPayment = $items->whereNotNull('paid_amount')->sortByDesc('updated_at')->first();

        // Get overdue count
        $overdueCount = $unpaid
            ->where('due_date', '<', now()->startOfDay())
            ->count();

        // Get due soon count (within 7 days)
        $dueSoonCount = $unpaid
            ->whereBetween('due_date', [now()->startOfDay(), now()->addDays(7)->endOfDay()])
            ->count();

        return [
            'installment_id' => $installment->id,
            'total_amount' => $totalAmount,
            'paid_amount' => $paidAmount,
            'remaining_amount' => $remainingAmount,
            'completion_percentage' => round($completionPercentage, 2),
            'total_items' => $totalItems,
            'paid_items' => $paidItems,
            'pending_items' => $pendingItems,
            'overdue_count' => $overdueCount,
            'due_soon_count' => $dueSoonCount,
            'next_payment_date' => $nextPayment?->due_date?->format('Y-m-d'),
            'next_payment_amount' => $nextPayment?->amount,
            'last_payment_date' => $lastPayment?->paid_at?->format('Y-m-d'),
            'last_payment_amount' => $lastPayment?->paid_amount,
            'status' => $installment->status,
            'start_date' => $installment->start_date->format('Y-m-d'),
            'end_date' => $installment->end_date?->format('Y-m-d'),
            'months' => $installment->months,
            'customer_id' => $installment->customer_id,
            'customer_name' => $installment->customer->name ?? null,
        ];
    }

    /**
     * Send due-date reminders for unpaid installment items (next due by default, or one item).
     */
    public function sendInstallmentDueReminders(int $installmentId, User $user, ?int $itemId = null): array
    {
        $installment = $this->findInstallmentById($installmentId);

        if (! $installment) {
            abort(404, 'القسط غير موجود');
        }

        if (! $user->receivesOperationalComms()) {
            return [
                'notifications_sent' => 0,
                'emails_sent' => 0,
                'items_reminded' => 0,
                'queued' => false,
                'inactive' => true,
            ];
        }

        $query = $installment->items()
            ->where('status', '!=', 'paid')
            ->whereNull('paid_at')
            ->orderBy('due_date');

        if ($itemId !== null) {
            $query->where('id', $itemId);
        }

        $items = $query->get();

        if ($items->isEmpty()) {
            return [
                'notifications_sent' => 0,
                'emails_sent' => 0,
                'items_reminded' => 0,
                'queued' => false,
            ];
        }

        $emailService = app(EmailNotificationService::class);
        $emailPreview = $emailService->buildReminderPreviewForItems($items);

        SendInstallmentRemindersJob::dispatch($installmentId, $user->id, $itemId);

        return [
            'notifications_sent' => $items->count(),
            'emails_sent' => $emailPreview['total_emails'],
            'items_reminded' => $items->count(),
            'due_reminders_sent' => $emailPreview['due_reminders_sent'],
            'overdue_notices_sent' => $emailPreview['overdue_notices_sent'],
            'queued' => true,
        ];
    }

    /**
     * Get all installments statistics summary.
     */
    public function getAllInstallmentsStats(User $user): array
    {
        $baseQuery = Installment::query()->forUser($user)->with('items');

        // Get all installments
        $allInstallments = $baseQuery->get();

        $stats = [
            'total_installments' => $allInstallments->count(),
            'active_installments' => $allInstallments->where('status', 'active')->count(),
            'completed_installments' => $allInstallments->where('status', 'completed')->count(),
            'total_amount' => $allInstallments->sum('total_amount'),
            'total_items' => 0,
            'paid_items' => 0,
            'pending_items' => 0,
            'overdue_items' => 0,
            'due_soon_items' => 0,
            'total_paid_amount' => 0,
            'total_remaining_amount' => 0,
            'overall_completion_percentage' => 0,
        ];

        foreach ($allInstallments as $installment) {
            $items = $installment->items;

            $stats['total_items'] += $items->count();
            $stats['paid_items'] += $items->where('status', 'paid')->count();
            $stats['pending_items'] += $items->where('status', 'pending')->count();
            $stats['overdue_items'] += $items
                ->where('status', 'pending')
                ->where('due_date', '<', now()->startOfDay())
                ->count();
            $stats['due_soon_items'] += $items
                ->where('status', 'pending')
                ->whereBetween('due_date', [now()->startOfDay(), now()->addDays(7)->endOfDay()])
                ->count();
            $stats['total_paid_amount'] += $items->where('status', 'paid')->sum('paid_amount') ?? 0;
        }

        $stats['total_remaining_amount'] = $stats['total_amount'] - $stats['total_paid_amount'];

        if ($stats['total_amount'] > 0) {
            $stats['overall_completion_percentage'] = round(
                ($stats['total_paid_amount'] / $stats['total_amount']) * 100,
                2
            );
        }

        // Add breakdown by status
        $stats['breakdown'] = [
            'active' => [
                'count' => $allInstallments->where('status', 'active')->count(),
                'total_amount' => $allInstallments->where('status', 'active')->sum('total_amount'),
            ],
            'completed' => [
                'count' => $allInstallments->where('status', 'completed')->count(),
                'total_amount' => $allInstallments->where('status', 'completed')->sum('total_amount'),
            ],
        ];

        return $stats;
    }

    /**
     * Get overdue items for a user.
     */
    public function getOverdueItems(User $user): Collection
    {
        $now = now()->startOfDay();

        return InstallmentItem::query()
            ->whereHas('installment', function ($query) use ($user) {
                $query->forUser($user)->where('installments.status', 'active');
            })
            ->whereNull('paid_at')
            ->where('status', '!=', 'paid')
            ->where('due_date', '<', $now)
            ->with(['installment.customer'])
            ->orderBy('due_date')
            ->get();
    }

    /**
     * Unpaid items that already received part of their amount.
     */
    public function getPartialItems(User $user): Collection
    {
        return $this->partialItemsQuery($user)
            ->with(['installment.customer'])
            ->orderBy('due_date')
            ->get();
    }

    /**
     * Matched on paid_amount, not status: the overdue job turns a late
     * partial item's status into "overdue".
     */
    private function partialItemsQuery(User $user)
    {
        return InstallmentItem::query()
            ->whereHas('installment', function ($query) use ($user) {
                $query->forUser($user)->where('installments.status', 'active');
            })
            ->whereNull('paid_at')
            ->where('status', '!=', 'paid')
            ->where('paid_amount', '>', 0);
    }

    /**
     * Get due soon items for a user.
     */
    public function getDueSoonItems(User $user): Collection
    {
        $now = now()->startOfDay();
        $soon = now()->addDays(7)->endOfDay();

        return InstallmentItem::query()
            ->whereHas('installment', function ($query) use ($user) {
                $query->forUser($user)->where('installments.status', 'active');
            })
            ->whereNull('paid_at')
            ->where('status', '!=', 'paid')
            ->whereBetween('due_date', [$now, $soon])
            ->with(['installment.customer'])
            ->orderBy('due_date')
            ->get();
    }
}
